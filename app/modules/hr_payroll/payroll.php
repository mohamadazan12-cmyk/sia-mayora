<?php
/**
 * Modul SDM & Penggajian: Pemrosesan Gaji & Rekap Payroll (Payroll Processing)
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

require_once __DIR__ . '/../../services/payroll_service.php';
require_once __DIR__ . '/../../includes/document_pdf.php';

// Helper functions for Indonesian PTKP & PPh 21 Calculation (UU HPP & PP 58/2023)
if (!function_exists('getAnnualPtkp')) {
    function getAnnualPtkp($ptkpCode) {
        $code = strtoupper(trim((string)$ptkpCode));
        $ptkpTable = [
            'TK/0' => 54000000,
            'TK/1' => 58500000,
            'TK/2' => 63000000,
            'TK/3' => 67500000,
            'K/0'  => 58500000,
            'K/1'  => 63000000,
            'K/2'  => 67500000,
            'K/3'  => 72000000,
        ];
        return $ptkpTable[$code] ?? 54000000;
    }
}

if (!function_exists('calcAnnualPph21')) {
    function calcAnnualPph21($annualPkp) {
        if ($annualPkp <= 0) return 0.0;
        
        $tax = 0.0;
        $remaining = $annualPkp;

        // Layer 1: s/d 60 jt @ 5%
        $l1 = min($remaining, 60000000);
        $tax += $l1 * 0.05;
        $remaining -= $l1;

        // Layer 2: 60 jt s/d 250 jt @ 15%
        if ($remaining > 0) {
            $l2 = min($remaining, 190000000);
            $tax += $l2 * 0.15;
            $remaining -= $l2;
        }

        // Layer 3: 250 jt s/d 500 jt @ 25%
        if ($remaining > 0) {
            $l3 = min($remaining, 250000000);
            $tax += $l3 * 0.25;
            $remaining -= $l3;
        }

        // Layer 4: > 500 jt @ 30%
        if ($remaining > 0) {
            $tax += $remaining * 0.30;
        }

        return $tax;
    }
}

if (!function_exists('calculateMonthlyPph21')) {
    function calculateMonthlyPph21($grossMonthly, $ptkpCode, $bpjsTkDeduction = 0) {
        // Biaya Jabatan 5%, maksimal 500.000 / bulan
        $biayaJabatan = min(500000, $grossMonthly * 0.05);
        $nettoMonthly = max(0, $grossMonthly - $biayaJabatan - $bpjsTkDeduction);
        $nettoAnnual = $nettoMonthly * 12;
        $ptkpAnnual = getAnnualPtkp($ptkpCode);
        $pkpAnnual = max(0, $nettoAnnual - $ptkpAnnual);
        
        $annualTax = calcAnnualPph21($pkpAnnual);
        return round($annualTax / 12, 2);
    }
}

$pageTitle = 'Proses Penggajian (Payroll)';
$breadcrumbCategory = 'SDM & Penggajian';

$db = getDbConnection();
$user = currentUser();

$selectedPeriodId = (int)($_GET['period_id'] ?? 0);

// Handle Create New Payroll Period
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_create_period'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll'])) {
        setFlash('error', 'Akses ditolak.');
        header('Location: index.php?page=hr_payroll/payroll');
        exit;
    }

    $month = (int)($_POST['period_month'] ?? date('n'));
    $year = (int)($_POST['period_year'] ?? date('Y'));
    $startDate = trim($_POST['start_date'] ?? date('Y-m-01'));
    $endDate = trim($_POST['end_date'] ?? date('Y-m-t'));
    $notes = trim($_POST['notes'] ?? '');

    $periodCode = sprintf('PR-%04d%02d', $year, $month);

    try {
        // Check if period code already exists
        $stmtCheck = $db->prepare("SELECT id FROM payroll_periods WHERE period_code = :code");
        $stmtCheck->execute([':code' => $periodCode]);
        if ($stmtCheck->fetchColumn()) {
            throw new Exception("Periode penggajian {$periodCode} sudah pernah dibuat.");
        }

        $stmtIns = $db->prepare("
            INSERT INTO payroll_periods 
            (period_code, period_month, period_year, start_date, end_date, status, notes, created_by, created_at)
            VALUES 
            (:code, :month, :year, :s_date, :e_date, 'draft', :notes, :uid, NOW())
        ");
        $stmtIns->execute([
            ':code'   => $periodCode,
            ':month'  => $month,
            ':year'   => $year,
            ':s_date' => $startDate,
            ':e_date' => $endDate,
            ':notes'  => $notes,
            ':uid'    => $user['id'],
        ]);
        $newPeriodId = $db->lastInsertId();

        logAudit($user['id'], 'create_payroll_period', 'payroll_periods', $newPeriodId, null, [
            'period_code' => $periodCode,
        ]);

        setFlash('success', "Periode Payroll {$periodCode} berhasil dibuat. Silakan klik 'Hitung Gaji' untuk memulai kalkulasi.");
        header("Location: index.php?page=hr_payroll/payroll&period_id={$newPeriodId}");
        exit;
    } catch (Exception $e) {
        setFlash('error', $e->getMessage());
        header('Location: index.php?page=hr_payroll/payroll');
        exit;
    }
}

// Handle Calculate / Recalculate Payroll for the Period
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_calculate_payroll'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll'])) {
        setFlash('error', 'Akses ditolak: Anda tidak berwenang menghitung payroll.');
        header('Location: index.php?page=hr_payroll/payroll');
        exit;
    }

    $periodId = (int)($_POST['period_id'] ?? 0);
    $preserveManual = !isset($_POST['overwrite_manual']) || $_POST['overwrite_manual'] !== '1';

    try {
        $db->beginTransaction();

        $stmtPeriod = $db->prepare("SELECT * FROM payroll_periods WHERE id = :id FOR UPDATE");
        $stmtPeriod->execute([':id' => $periodId]);
        $period = $stmtPeriod->fetch();

        if (!$period || in_array($period['status'], ['approved', 'transferred', 'closed'])) {
            throw new Exception('Periode penggajian tidak valid atau sudah disetujui / ditutup.');
        }

        $policy = PayrollService::getActivePolicy($db);
        $compMap = PayrollService::getComponentMap($db);

        $employees = $db->query("
            SELECT e.*, d.name AS department_name, p.name AS position_name 
            FROM employees e
            JOIN departments d ON e.department_id = d.id
            JOIN positions p ON e.position_id = p.id
            WHERE e.status = 'active'
        ")->fetchAll();

        foreach ($employees as $emp) {
            PayrollService::calculateSingleEmployee($db, $periodId, $period, $emp, $policy, $compMap, $preserveManual);
        }

        // Advance Period Status to 'review'
        $db->prepare("UPDATE payroll_periods SET status = 'review', updated_at = NOW(), updated_by = :uid WHERE id = :id")
           ->execute([':uid' => $user['id'], ':id' => $periodId]);

        logAudit($user['id'], 'calculate_payroll', 'payroll_periods', $periodId, null, [
            'employees_count' => count($employees),
            'preserve_manual' => $preserveManual,
            'status'          => 'review',
        ]);

        if (class_exists('NotificationService')) {
            NotificationService::create([
                'user_id'   => null,
                'role_code' => 'hr',
                'title'     => "Payroll Siap Direview: {$period['period_code']}",
                'message'   => "Perhitungan gaji {$period['period_code']} (" . count($employees) . " karyawan) telah selesai dan siap diverifikasi.",
                'type'      => 'info',
                'category'  => 'hr',
                'link'      => "index.php?page=hr_payroll/payroll&period_id={$periodId}",
                'ref_type'  => 'payroll_review',
                'ref_id'    => $periodId,
            ]);
        }

        $db->commit();
        setFlash('success', "Kalkulasi payroll periode {$period['period_code']} berhasil diselesaikan untuk " . count($employees) . " karyawan.");
        header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
        exit;

    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', 'Gagal memproses gaji: ' . $e->getMessage());
        header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
        exit;
    }
}

// Handle Recalculate Single Employee Attendance & Salary
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_recalculate_single'])) {
    requireCsrf();
    if (!hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll'])) {
        setFlash('error', 'Akses ditolak.');
        header('Location: index.php?page=hr_payroll/payroll');
        exit;
    }
    $periodId = (int)($_POST['period_id'] ?? 0);
    $empId = (int)($_POST['employee_id'] ?? 0);
    $preserveManual = !isset($_POST['overwrite_manual']) || $_POST['overwrite_manual'] !== '1';
    try {
        $db->beginTransaction();
        $stmtP = $db->prepare("SELECT * FROM payroll_periods WHERE id = :id FOR UPDATE");
        $stmtP->execute([':id' => $periodId]);
        $period = $stmtP->fetch();
        if (!$period || !in_array($period['status'], ['draft', 'review'], true)) {
            throw new Exception('Hitung ulang hanya diperbolehkan pada periode Draft atau Review.');
        }
        $stmtE = $db->prepare("SELECT e.*, d.name AS department_name, p.name AS position_name FROM employees e JOIN departments d ON e.department_id = d.id JOIN positions p ON e.position_id = p.id WHERE e.id = :eid");
        $stmtE->execute([':eid' => $empId]);
        $emp = $stmtE->fetch();
        if (!$emp) {
            throw new Exception('Karyawan tidak ditemukan.');
        }
        $policy = PayrollService::getActivePolicy($db);
        $compMap = PayrollService::getComponentMap($db);
        PayrollService::calculateSingleEmployee($db, $periodId, $period, $emp, $policy, $compMap, $preserveManual);
        logAudit($user['id'], 'recalculate_single_payroll', 'payroll_periods', $periodId, null, ['employee_id' => $empId, 'preserve_manual' => $preserveManual]);
        $db->commit();
        setFlash('success', "Gaji {$emp['full_name']} berhasil dihitung ulang berdasarkan data absensi terbaru.");
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', $e->getMessage());
    }
    header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
    exit;
}

// Handle Manual Edit Salary Components by HRD / Payroll / Admin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_edit_salary'])) {
    requireCsrf();
    if (!hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll'])) {
        http_response_code(403);
        setFlash('error', 'Akses ditolak: Anda tidak memiliki wewenang mengedit komponen gaji.');
        header('Location: index.php?page=hr_payroll/payroll');
        exit;
    }
    $periodId = (int)($_POST['period_id'] ?? 0);
    $recordId = (int)($_POST['record_id'] ?? 0);
    $reason   = trim($_POST['adjustment_reason'] ?? '');
    $amounts  = $_POST['comp'] ?? [];

    try {
        $db->beginTransaction();
        $res = PayrollService::saveManualAdjustment($db, $recordId, is_array($amounts) ? $amounts : [], $reason, (int)$user['id']);
        if (class_exists('NotificationService')) {
            NotificationService::create([
                'user_id'   => null,
                'role_code' => 'payroll',
                'title'     => "Penyesuaian Gaji: {$res['emp_name']}",
                'message'   => "Komponen gaji {$res['emp_name']} ({$res['period_code']}) disesuaikan oleh {$user['full_name']}. Alasan: {$reason}",
                'type'      => 'info',
                'category'  => 'hr',
                'link'      => "index.php?page=hr_payroll/payroll&period_id={$periodId}",
                'ref_type'  => 'payroll_adjustment',
                'ref_id'    => $recordId,
            ]);
        }
        $db->commit();
        setFlash('success', "Penyesuaian gaji {$res['emp_name']} berhasil disimpan (Gaji Bersih: " . formatRupiah($res['net_salary']) . ").");
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', 'Gagal menyimpan penyesuaian gaji: ' . $e->getMessage());
    }
    header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
    exit;
}

// Handle Submit to Finance
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_submit_finance'])) {
    requireCsrf();
    $periodId = (int)($_POST['period_id'] ?? 0);

    $db->prepare("UPDATE payroll_periods SET status = 'pending_finance', updated_at = NOW(), updated_by = :uid WHERE id = :id")
       ->execute([':uid' => $user['id'], ':id' => $periodId]);

    $db->prepare("
        INSERT INTO payroll_approvals (payroll_period_id, approval_type, status, decided_by, decided_at, notes, created_at)
        VALUES (:p_id, 'hr_review', 'approved', :uid, NOW(), 'Gaji telah direview HR dan diteruskan ke Finance/Direksi', NOW())
    ")->execute([':p_id' => $periodId, ':uid' => $user['id']]);

    if (class_exists('NotificationService')) {
        $pCode = $db->query("SELECT period_code FROM payroll_periods WHERE id = " . (int)$periodId)->fetchColumn();
        NotificationService::create([
            'user_id'   => null,
            'role_code' => 'finance',
            'title'     => "Persetujuan Gaji Diperlukan: {$pCode}",
            'message'   => "Rekap payroll {$pCode} telah diajukan oleh HR/Payroll dan menunggu otorisasi Finance.",
            'type'      => 'warning',
            'category'  => 'finance',
            'link'      => "index.php?page=hr_payroll/approvals",
            'ref_type'  => 'payroll_finance_approval',
            'ref_id'    => $periodId,
        ]);
    }

    setFlash('success', 'Rekap payroll telah diteruskan ke Finance Manager untuk persetujuan pencairan dana.');
    header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
    exit;
}

// Handle Reset Calculation for Period (Back to Draft)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_reset_calculation'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll'])) {
        setFlash('error', 'Akses ditolak: Hanya administrator atau HR yang berwenang mereset kalkulasi penggajian.');
        header('Location: index.php?page=hr_payroll/payroll');
        exit;
    }

    $periodId = (int)($_POST['period_id'] ?? 0);

    try {
        $db->beginTransaction();

        $stmtPeriod = $db->prepare("SELECT * FROM payroll_periods WHERE id = :id FOR UPDATE");
        $stmtPeriod->execute([':id' => $periodId]);
        $period = $stmtPeriod->fetch();

        if (!$period) {
            throw new Exception('Periode penggajian tidak ditemukan.');
        }

        if (in_array($period['status'], ['approved', 'transferred', 'closed'])) {
            throw new Exception('Periode penggajian sudah disetujui / ditransfer dan tidak dapat direset langsung.');
        }

        // Delete existing payroll records (cascades to payroll_record_components)
        $db->prepare("DELETE FROM payroll_records WHERE payroll_period_id = :id")->execute([':id' => $periodId]);

        // Remove pending approvals if any
        $db->prepare("DELETE FROM payroll_approvals WHERE payroll_period_id = :id AND status = 'pending'")->execute([':id' => $periodId]);

        // Revert status to draft
        $db->prepare("UPDATE payroll_periods SET status = 'draft', updated_at = NOW(), updated_by = :uid WHERE id = :id")
           ->execute([':uid' => $user['id'], ':id' => $periodId]);

        logAudit($user['id'], 'reset_payroll_calculation', 'payroll_periods', $periodId, ['old_status' => $period['status']], ['new_status' => 'draft']);

        $db->commit();
        setFlash('success', "Kalkulasi payroll periode {$period['period_code']} berhasil direset. Status periode kembali ke Draft.");
        header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', $e->getMessage());
        header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
        exit;
    }
}

// Handle Delete Payroll Period (Draft / Review only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_delete_period'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll'])) {
        setFlash('error', 'Akses ditolak: Hanya administrator atau HR yang berwenang menghapus periode penggajian.');
        header('Location: index.php?page=hr_payroll/payroll');
        exit;
    }

    $periodId = (int)($_POST['period_id'] ?? 0);

    try {
        $db->beginTransaction();

        $stmtPeriod = $db->prepare("SELECT * FROM payroll_periods WHERE id = :id FOR UPDATE");
        $stmtPeriod->execute([':id' => $periodId]);
        $period = $stmtPeriod->fetch();

        if (!$period) {
            throw new Exception('Periode penggajian tidak ditemukan.');
        }

        if (!in_array($period['status'], ['draft', 'review'])) {
            throw new Exception('Hanya periode berstatus Draft atau Review yang dapat dihapus.');
        }

        // Check if payslips exist
        $stmtSlips = $db->prepare("SELECT COUNT(*) FROM payslips WHERE payroll_period_id = :id");
        $stmtSlips->execute([':id' => $periodId]);
        if ((int)$stmtSlips->fetchColumn() > 0) {
            throw new Exception('Periode penggajian tidak dapat dihapus karena sudah ada slip gaji yang diterbitkan.');
        }

        // Check if journal entries exist
        $stmtJe = $db->prepare("SELECT COUNT(*) FROM journal_entries WHERE ref_type IN ('payroll_accrual', 'payroll_payment') AND ref_id = :id AND status = 'posted'");
        $stmtJe->execute([':id' => $periodId]);
        if ((int)$stmtJe->fetchColumn() > 0) {
            throw new Exception('Periode penggajian tidak dapat dihapus karena telah memiliki jurnal transaksi di Buku Besar.');
        }

        // Delete records and period
        $db->prepare("DELETE FROM payroll_records WHERE payroll_period_id = :id")->execute([':id' => $periodId]);
        $db->prepare("DELETE FROM payroll_approvals WHERE payroll_period_id = :id")->execute([':id' => $periodId]);
        $db->prepare("DELETE FROM payroll_periods WHERE id = :id")->execute([':id' => $periodId]);

        logAudit($user['id'], 'delete_payroll_period', 'payroll_periods', $periodId, $period, null);

        $db->commit();
        setFlash('success', "Periode penggajian {$period['period_code']} berhasil dihapus permanen.");
        header('Location: index.php?page=hr_payroll/payroll');
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', $e->getMessage());
        header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
        exit;
    }
}

// Handle Reverse Finance Approval (Rollback Journal Accrual)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_reverse_approval'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'Finance/Treasury', 'Supervisor/Manajer', 'Supervisor / Manajer', 'admin', 'finance', 'manajer', 'manager'])) {
        setFlash('error', 'Akses ditolak: Hanya bagian Finance atau Administrator yang berwenang membatalkan persetujuan payroll.');
        header('Location: index.php?page=hr_payroll/payroll');
        exit;
    }

    $periodId = (int)($_POST['period_id'] ?? 0);
    $reversalReason = trim($_POST['reversal_reason'] ?? '');

    if (empty($reversalReason)) {
        setFlash('error', 'Alasan pembatalan persetujuan payroll wajib diisi.');
        header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
        exit;
    }

    try {
        $db->beginTransaction();

        $stmtPeriod = $db->prepare("SELECT * FROM payroll_periods WHERE id = :id FOR UPDATE");
        $stmtPeriod->execute([':id' => $periodId]);
        $period = $stmtPeriod->fetch();

        if (!$period) {
            throw new Exception('Periode penggajian tidak ditemukan.');
        }

        if ($period['status'] !== 'approved') {
            throw new Exception('Hanya periode dengan status Disetujui (Approved) yang dapat dibatalkan melalui fitur ini.');
        }

        // Check if disbursement already occurred
        $stmtPay = $db->prepare("SELECT COUNT(*) FROM journal_entries WHERE ref_type = 'payroll_payment' AND ref_id = :id AND status = 'posted'");
        $stmtPay->execute([':id' => $periodId]);
        if ((int)$stmtPay->fetchColumn() > 0) {
            throw new Exception('Periode ini sudah diproses transfer bank/pembayaran gaji. Reversal persetujuan tidak dapat dilakukan.');
        }

        // Check if payslips already generated
        $stmtSlips = $db->prepare("SELECT COUNT(*) FROM payslips WHERE payroll_period_id = :id");
        $stmtSlips->execute([':id' => $periodId]);
        if ((int)$stmtSlips->fetchColumn() > 0) {
            throw new Exception('Slip gaji untuk periode ini telah diterbitkan. Reversal persetujuan tidak dapat dilakukan.');
        }

        // Reverse the payroll_accrual journal entry
        $reverseNote = "Pembatalan persetujuan akrual payroll {$period['period_code']}: {$reversalReason}";
        $revEntry = JournalService::reverseEntryByRef('payroll_accrual', $periodId, $reverseNote, $user['id'], $db);

        // Revert period status to review
        $db->prepare("UPDATE payroll_periods SET status = 'review', updated_at = NOW(), updated_by = :uid WHERE id = :id")
           ->execute([':uid' => $user['id'], ':id' => $periodId]);

        // Insert approval audit trail
        $db->prepare("
            INSERT INTO payroll_approvals (payroll_period_id, approval_type, status, decided_by, decided_at, notes, created_at)
            VALUES (:p_id, 'finance_approval', 'revision', :uid, NOW(), :notes, NOW())
        ")->execute([
            ':p_id'  => $periodId,
            ':uid'   => $user['id'],
            ':notes' => "Reversal Persetujuan Finance: {$reversalReason}",
        ]);

        logAudit($user['id'], 'reverse_payroll_approval', 'payroll_periods', $periodId, $period, [
            'status'              => 'review',
            'reversal_reason'     => $reversalReason,
            'journal_reversal_id' => $revEntry,
        ]);

        $db->commit();
        setFlash('success', "Persetujuan Finance periode {$period['period_code']} berhasil dibatalkan dan jurnal akrual telah dibalik (reversed). Status periode kembali ke Review.");
        header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', $e->getMessage());
        header("Location: index.php?page=hr_payroll/payroll&period_id={$periodId}");
        exit;
    }
}

// Fetch all Periods
$periods = $db->query("
    SELECT pp.*, u.full_name AS creator_name,
           (SELECT COUNT(*) FROM payroll_records pr WHERE pr.payroll_period_id = pp.id) AS emp_count,
           (SELECT SUM(pr.net_salary) FROM payroll_records pr WHERE pr.payroll_period_id = pp.id) AS total_net_payroll
    FROM payroll_periods pp
    LEFT JOIN users u ON pp.created_by = u.id
    ORDER BY pp.period_year DESC, pp.period_month DESC
")->fetchAll();

if ($selectedPeriodId <= 0 && !empty($periods)) {
    $selectedPeriodId = (int)$periods[0]['id'];
}

// Fetch selected period details & records
$selectedPeriod = null;
$records = [];
$periodTotals = ['gross' => 0.0, 'deductions' => 0.0, 'net' => 0.0];

if ($selectedPeriodId > 0) {
    $stmtP = $db->prepare("SELECT * FROM payroll_periods WHERE id = :id");
    $stmtP->execute([':id' => $selectedPeriodId]);
    $selectedPeriod = $stmtP->fetch();

    if ($selectedPeriod) {
        $stmtRecs = $db->prepare("
            SELECT pr.*, e.code AS employee_code, e.full_name, e.bank_name, e.bank_account,
                   d.name AS department_name, p.name AS position_name
            FROM payroll_records pr
            JOIN employees e ON pr.employee_id = e.id
            JOIN departments d ON e.department_id = d.id
            JOIN positions p ON e.position_id = p.id
            WHERE pr.payroll_period_id = :p_id
            ORDER BY d.name ASC, e.full_name ASC
        ");
        $stmtRecs->execute([':p_id' => $selectedPeriodId]);
        $records = $stmtRecs->fetchAll();

        foreach ($records as $r) {
            $periodTotals['gross'] += (float)$r['total_earnings'];
            $periodTotals['deductions'] += (float)$r['total_deductions'];
            $periodTotals['net'] += (float)$r['net_salary'];
        }

        // Preload components & adjustment logs for this period
        $componentsByRecord = [];
        $logsByRecord = [];
        if (!empty($records)) {
            $recIds = array_map(function($x) { return (int)$x['id']; }, $records);
            $inSql = implode(',', $recIds);
            $compRows = $db->query("
                SELECT prc.*, pc.code, pc.name, pc.type, COALESCE(u.full_name, '-') AS editor_name
                FROM payroll_record_components prc
                JOIN payroll_components pc ON prc.payroll_component_id = pc.id
                LEFT JOIN users u ON prc.updated_by = u.id
                WHERE prc.payroll_record_id IN ({$inSql})
                ORDER BY pc.sort_order ASC, pc.id ASC
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($compRows as $cr) {
                $componentsByRecord[(int)$cr['payroll_record_id']][] = $cr;
            }

            try {
                $logRows = $db->query("
                    SELECT pal.*, COALESCE(u.full_name, 'Sistem') AS changer_name
                    FROM payroll_adjustment_logs pal
                    LEFT JOIN users u ON pal.changed_by = u.id
                    WHERE pal.payroll_record_id IN ({$inSql})
                    ORDER BY pal.changed_at DESC, pal.id DESC
                ")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($logRows as $lr) {
                    $logsByRecord[(int)$lr['payroll_record_id']][] = $lr;
                }
            } catch (Throwable $e) {
                // Table may not exist before migration
            }
        }
    }
}
$canEditSalaryRole = hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll']);
$isPeriodEditable = $selectedPeriod && in_array($selectedPeriod['status'], ['draft', 'review'], true);
$allStdComponents = $db->query("SELECT code, name, type FROM payroll_components WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Proses Penggajian (Payroll Engine)</h1>
        <div class="page-subtitle">Siklus SDM &bull; Perhitungan Otomatis Komponen Gaji, BPJS Ketenagakerjaan, BPJS Kesehatan, dan Lembur</div>
    </div>
    <div class="page-actions" style="display:flex; gap:10px;">
        <a href="index.php?page=hr_payroll/approvals" class="btn btn-secondary">
            Persetujuan &amp; Otorisasi Gaji &rarr;
        </a>
        <?php if ($selectedPeriod): ?>
            <?= docPdfButton('payroll_period', (int)$selectedPeriod['id'], 'Rekap Periode PDF A4', 'btn btn-outline-secondary') ?>
        <?php endif; ?>
    </div>
</div>

<!-- Period Selection and Creator Accordion -->
<div class="card mb-4">
    <div class="card-body" style="display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:15px;">
        <!-- Selector -->
        <form action="index.php" method="GET" style="display:flex; gap:10px; align-items:center; flex:1; min-width:280px;">
            <input type="hidden" name="page" value="hr_payroll/payroll">
            <label style="font-weight:600; white-space:nowrap;">Pilih Periode:</label>
            <select name="period_id" onchange="this.form.submit()" style="flex:1;">
                <?php foreach ($periods as $p): ?>
                    <option value="<?= $p['id'] ?>" <?= $selectedPeriodId === (int)$p['id'] ? 'selected' : '' ?>>
                        <?= e($p['period_code']) ?> &bull; <?= e(formatDate($p['start_date'])) ?> s/d <?= e(formatDate($p['end_date'])) ?> (<?= $p['status'] ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary btn-sm">Buka</button>
        </form>

        <!-- Create New Period Collapsible -->
        <?php if (hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll'])): ?>
            <details style="position:relative;">
                <summary class="btn btn-primary" style="cursor:pointer; list-style:none;">
                    + Buat Periode Gaji Baru
                </summary>
                <div style="position:absolute; right:0; margin-top:8px; background:#fff; border:1px solid #cbd5e1; border-radius:8px; box-shadow:0 10px 15px -3px rgba(0,0,0,0.1); padding:20px; width:340px; z-index:50;">
                    <h4 style="margin:0 0 12px 0;">Buat Periode Payroll Baru</h4>
                    <form action="index.php?page=hr_payroll/payroll" method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="action_create_period" value="1">
                        <div class="form-group" style="margin-bottom:10px;">
                            <label style="font-size:12px;">Bulan</label>
                            <select name="period_month" style="font-size:12px;">
                                <?php for ($m = 1; $m <= 12; $m++): ?>
                                    <option value="<?= $m ?>" <?= date('n') == $m ? 'selected' : '' ?>>Bulan <?= $m ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom:10px;">
                            <label style="font-size:12px;">Tahun</label>
                            <input type="number" name="period_year" value="<?= date('Y') ?>" style="font-size:12px;" required>
                        </div>
                        <div class="form-group" style="margin-bottom:10px;">
                            <label style="font-size:12px;">Tanggal Mulai</label>
                            <input type="date" name="start_date" value="<?= date('Y-m-01') ?>" style="font-size:12px;" required>
                        </div>
                        <div class="form-group" style="margin-bottom:10px;">
                            <label style="font-size:12px;">Tanggal Selesai</label>
                            <input type="date" name="end_date" value="<?= date('Y-m-t') ?>" style="font-size:12px;" required>
                        </div>
                        <div class="form-group" style="margin-bottom:15px;">
                            <label style="font-size:12px;">Catatan Periode</label>
                            <input type="text" name="notes" placeholder="Payroll rutin bulanan" style="font-size:12px;">
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary" style="width:100%;">Buat Periode Baru</button>
                    </form>
                </div>
            </details>
        <?php endif; ?>
    </div>
</div>

<?php if ($selectedPeriod): ?>
    <!-- Active Period Summary Metrics -->
    <div class="metrics-grid mb-4" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));">
        <div class="metric-card">
            <div class="metric-value"><?= count($records) ?></div>
            <div class="metric-label">Jumlah Karyawan Terkalkulasi</div>
        </div>
        <div class="metric-card">
            <div class="metric-value" style="color:#0284c7;"><?= formatRupiah($periodTotals['gross']) ?></div>
            <div class="metric-label">Total Penghasilan Bruto</div>
        </div>
        <div class="metric-card">
            <div class="metric-value" style="color:#dc2626;"><?= formatRupiah($periodTotals['deductions']) ?></div>
            <div class="metric-label">Total Potongan (BPJS / PPh / Absen)</div>
        </div>
        <div class="metric-card" style="background:#f0fdf4; border:1px solid #bbf7d0;">
            <div class="metric-value" style="color:#16a34a;"><?= formatRupiah($periodTotals['net']) ?></div>
            <div class="metric-label font-bold" style="color:#166534;">Total Gaji Bersih (Take Home Pay)</div>
        </div>
    </div>

    <!-- Actions & Process Bar -->
    <div class="card mb-4" style="background:#f8fafc;">
        <div class="card-body" style="display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:15px;">
            <div>
                <strong>Status Periode <?= e($selectedPeriod['period_code']) ?>:</strong>
                <span style="margin-left:5px;"><?= statusBadge($selectedPeriod['status']) ?></span>
                <div class="text-muted" style="font-size:12px; margin-top:3px;">
                    Rentang: <?= formatDate($selectedPeriod['start_date']) ?> s/d <?= formatDate($selectedPeriod['end_date']) ?>
                </div>
            </div>

            <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                <?php if (in_array($selectedPeriod['status'], ['draft', 'calculating', 'review'])): ?>
                    <form action="index.php?page=hr_payroll/payroll" method="POST" data-confirm="Jalankan kalkulasi ulang komponen gaji untuk seluruh karyawan aktif?" data-confirm-title="Konfirmasi Tindakan">
                        <?= csrfField() ?>
                        <input type="hidden" name="action_calculate_payroll" value="1">
                        <input type="hidden" name="period_id" value="<?= $selectedPeriod['id'] ?>">
                        <button type="submit" class="btn btn-primary">
                            ⚙️ <?= empty($records) ? 'Hitung Gaji Karyawan' : 'Hitung Ulang (Recalculate)' ?>
                        </button>
                    </form>
                <?php endif; ?>

                <?php if ($selectedPeriod['status'] === 'review' && !empty($records)): ?>
                    <form action="index.php?page=hr_payroll/payroll" method="POST" data-confirm="Kirim rekap gaji ini ke Finance Manager untuk persetujuan pencairan?" data-confirm-title="Konfirmasi Tindakan">
                        <?= csrfField() ?>
                        <input type="hidden" name="action_submit_finance" value="1">
                        <input type="hidden" name="period_id" value="<?= $selectedPeriod['id'] ?>">
                        <button type="submit" class="btn btn-success">
                            ✓ Ajukan ke Finance &amp; Otorisasi &rarr;
                        </button>
                    </form>
                <?php endif; ?>

                <?php if (in_array($selectedPeriod['status'], ['review', 'pending_finance']) && hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll'])): ?>
                    <form action="index.php?page=hr_payroll/payroll" method="POST" data-confirm="Reset hasil kalkulasi gaji periode ini? Seluruh rincian gaji karyawan akan dihapus dan status kembali ke Draft." data-confirm-title="Konfirmasi Tindakan">
                        <?= csrfField() ?>
                        <input type="hidden" name="action_reset_calculation" value="1">
                        <input type="hidden" name="period_id" value="<?= $selectedPeriod['id'] ?>">
                        <button type="submit" class="btn btn-warning">
                            🔄 Reset Kalkulasi
                        </button>
                    </form>
                <?php endif; ?>

                <?php if ($selectedPeriod['status'] === 'approved' && hasRole(['Administrator', 'Finance/Treasury', 'Supervisor/Manajer', 'Supervisor / Manajer', 'admin', 'finance', 'manajer', 'manager'])): ?>
                    <button type="button" class="btn btn-danger" onclick="openReverseApprovalModal(<?= $selectedPeriod['id'] ?>, '<?= htmlspecialchars(addslashes($selectedPeriod['period_code'])) ?>')">
                        ↩️ Batalkan Persetujuan (Reversal)
                    </button>
                <?php endif; ?>

                <?php if (in_array($selectedPeriod['status'], ['draft', 'review']) && hasRole(['Administrator', 'HR / Payroll', 'admin', 'hr', 'payroll'])): ?>
                    <button type="button" class="btn btn-outline-danger" onclick="openDeletePeriodModal(<?= $selectedPeriod['id'] ?>, '<?= htmlspecialchars(addslashes($selectedPeriod['period_code'])) ?>')">
                        🗑️ Hapus Periode
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Employee Breakdown Table -->
    <div class="card mb-4">
        <div class="card-header">
            <h2 class="card-title">Rincian Komponen Gaji per Karyawan</h2>
        </div>
        <div class="card-body" style="padding:0;">
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>NIK</th>
                            <th>Nama Karyawan</th>
                            <th>Departemen</th>
                            <th>Jabatan</th>
                            <th class="text-right">Gaji Pokok</th>
                            <th class="text-right">Total Pendapatan (Bruto)</th>
                            <th class="text-right">Total Potongan</th>
                            <th class="text-right">Gaji Bersih (Net)</th>
                            <th>Rekening Bank</th>
                            <th class="text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($records)): ?>
                            <tr>
                                <td colspan="10" class="text-center" style="padding:30px; color:#64748b;">
                                    Belum ada data gaji yang dihitung untuk periode ini. Silakan klik tombol <strong>"Hitung Gaji Karyawan"</strong> di atas.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($records as $rec):
                                $recId = (int)$rec['id'];
                                $recComps = $componentsByRecord[$recId] ?? [];
                                $recLogs = $logsByRecord[$recId] ?? [];
                                $payload = [
                                    'record_id'       => $recId,
                                    'employee_id'     => (int)$rec['employee_id'],
                                    'employee_code'   => $rec['employee_code'],
                                    'full_name'       => $rec['full_name'],
                                    'department_name' => $rec['department_name'],
                                    'position_name'   => $rec['position_name'],
                                    'period_code'     => $selectedPeriod['period_code'],
                                    'base_salary'     => (float)$rec['base_salary'],
                                    'total_earnings'  => (float)$rec['total_earnings'],
                                    'total_deductions'=> (float)$rec['total_deductions'],
                                    'net_salary'      => (float)$rec['net_salary'],
                                    'has_manual'      => (int)($rec['has_manual_adjustment'] ?? 0),
                                    'attendance'      => [
                                        'working_days_effective'  => (int)($rec['working_days_effective'] ?? 22),
                                        'days_present'            => (int)($rec['days_present'] ?? 0),
                                        'days_late'               => (int)($rec['days_late'] ?? 0),
                                        'days_sick'               => (int)($rec['days_sick'] ?? 0),
                                        'days_izin_paid'          => (int)($rec['days_izin_paid'] ?? 0),
                                        'days_izin_unpaid'        => (int)($rec['days_izin_unpaid'] ?? 0),
                                        'days_leave_paid'         => (int)($rec['days_leave_paid'] ?? 0),
                                        'days_leave_unpaid'       => (int)($rec['days_leave_unpaid'] ?? 0),
                                        'days_alpha'              => (int)($rec['days_alpha'] ?? 0),
                                        'days_holiday'            => (int)($rec['days_holiday'] ?? 0),
                                        'approved_overtime_hours' => (float)($rec['approved_overtime_hours'] ?? 0),
                                    ],
                                    'components'      => $recComps,
                                    'logs'            => $recLogs,
                                ];
                                $jsonPayload = json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                            ?>
                                <tr>
                                    <td><strong><?= e($rec['employee_code']) ?></strong></td>
                                    <td>
                                        <strong><a href="index.php?page=hr_payroll/employee_detail&id=<?= $rec['employee_id'] ?>"><?= e($rec['full_name']) ?></a></strong>
                                        <?php if (!empty($rec['has_manual_adjustment'])): ?>
                                            <div><span class="badge" style="background:#fef3c7; color:#92400e; font-size:10px;">Penyesuaian Manual</span></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($rec['department_name']) ?></td>
                                    <td><?= e($rec['position_name']) ?></td>
                                    <td class="text-right font-medium"><?= formatRupiah((float)$rec['base_salary']) ?></td>
                                    <td class="text-right font-medium" style="color:#0284c7;"><?= formatRupiah((float)$rec['total_earnings']) ?></td>
                                    <td class="text-right font-medium" style="color:#dc2626;"><?= formatRupiah((float)$rec['total_deductions']) ?></td>
                                    <td class="text-right font-bold" style="color:#16a34a;"><?= formatRupiah((float)$rec['net_salary']) ?></td>
                                    <td>
                                        <div><?= e($rec['bank_name'] ?: '-') ?></div>
                                        <small class="text-muted"><?= e($rec['bank_account'] ?: '') ?></small>
                                    </td>
                                    <td class="text-center" style="white-space:nowrap;">
                                        <button type="button" class="btn btn-sm btn-secondary" onclick='openPayrollDetailModal(<?= $jsonPayload ?>)'>Detail Gaji</button>
                                        <?= docPdfButton('payroll_record', (int)$rec['id'], 'Slip A4', 'btn btn-sm btn-outline-secondary') ?>
                                        <?php if ($canEditSalaryRole && $isPeriodEditable): ?>
                                            <button type="button" class="btn btn-sm btn-primary" onclick='openEditSalaryModal(<?= $jsonPayload ?>)'>Edit Gaji</button>
                                        <?php endif; ?>
                                        <button type="button" class="btn btn-sm btn-secondary" onclick='openAdjustmentHistoryModal(<?= $jsonPayload ?>)'>
                                            Riwayat<?= !empty($recLogs) ? ' (' . count($recLogs) . ')' : '' ?>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <?php if (!empty($records)): ?>
                        <tfoot>
                            <tr style="background:#f8fafc; font-weight:bold; font-size:14px;">
                                <td colspan="5" class="text-right">Total Keseluruhan Payroll:</td>
                                <td class="text-right" style="color:#0284c7;"><?= formatRupiah($periodTotals['gross']) ?></td>
                                <td class="text-right" style="color:#dc2626;"><?= formatRupiah($periodTotals['deductions']) ?></td>
                                <td class="text-right" style="color:#16a34a;"><?= formatRupiah($periodTotals['net']) ?></td>
                                <td colspan="2"></td>
                            </tr>
                        </tfoot>
                    <?php endif; ?>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Modal Reversal Persetujuan Finance -->
<div id="modal-reverse-approval" class="modal" style="display:none; position:fixed; z-index:9999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5); align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:90%; max-width:520px; padding:25px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2);">
        <h3 style="margin-top:0; color:#dc2626;">↩️ Batalkan Persetujuan Finance (Reversal Jurnal)</h3>
        <p style="font-size:14px; color:#475569; line-height:1.6;">
            Batalkan persetujuan anggaran payroll untuk periode <strong id="rev-period-code"></strong>?
        </p>
        <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:6px; padding:12px; margin-bottom:15px; font-size:13px; color:#991b1b;">
            ⚠️ <strong>Reversal Otomatis Jurnal Akuntansi:</strong><br>
            Sistem akan secara otomatis membalikkan (reversal entry) jurnal akrual beban gaji (<em>payroll_accrual</em>) di Buku Besar dan mengembalikan status periode payroll ke <strong>Review</strong> untuk penyesuaian ulang.
        </div>
        <form action="index.php?page=hr_payroll/payroll" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action_reverse_approval" value="1">
            <input type="hidden" name="period_id" id="rev-period-id" value="">
            
            <div class="form-group" style="margin-bottom:15px;">
                <label style="font-size:12px; font-weight:600;">Alasan Pembatalan / Reversal *</label>
                <input type="text" name="reversal_reason" placeholder="Misal: Kesalahan kalkulasi lembur divisi produksi" required>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
                <button type="button" class="btn btn-secondary" onclick="closeReverseApprovalModal()">Batal</button>
                <button type="submit" class="btn btn-danger">Ya, Batalkan &amp; Reversal Jurnal</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Hapus Periode Payroll -->
<div id="modal-delete-period" class="modal" style="display:none; position:fixed; z-index:9999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5); align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:90%; max-width:480px; padding:25px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2);">
        <h3 style="margin-top:0; color:#dc2626;">🗑️ Hapus Periode Penggajian</h3>
        <p style="font-size:14px; color:#475569; line-height:1.6;">
            Hapus periode penggajian <strong id="del-period-code"></strong> secara permanen beserta seluruh rincian kalkulasi di dalamnya?
        </p>
        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:12px; margin-bottom:15px; font-size:12px; color:#64748b;">
            ℹ️ Tindakan ini hanya diizinkan untuk periode yang berstatus <strong>Draft</strong> atau <strong>Review</strong> dan belum diposting ke jurnal akuntansi atau diterbitkan slip gaji.
        </div>
        <form action="index.php?page=hr_payroll/payroll" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action_delete_period" value="1">
            <input type="hidden" name="period_id" id="del-period-id" value="">
            
            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
                <button type="button" class="btn btn-secondary" onclick="closeDeletePeriodModal()">Batal</button>
                <button type="submit" class="btn btn-danger">Ya, Hapus Periode</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Detail Gaji & Rekap Kehadiran -->
<div id="modal-payroll-detail" class="modal" style="display:none; position:fixed; z-index:9999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5); align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:94%; max-width:780px; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2); max-height:90vh; overflow-y:auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:12px; margin-bottom:16px;">
            <div>
                <h3 style="margin:0; font-size:17px;">Detail Gaji &amp; Rekap Kehadiran</h3>
                <div id="dtl-emp-sub" style="font-size:12.5px; color:#64748b; margin-top:2px;"></div>
            </div>
            <button type="button" class="btn btn-sm btn-secondary" onclick="closeModalById('modal-payroll-detail')">Tutup</button>
        </div>

        <h4 style="margin:0 0 8px; font-size:13px; color:#1e293b; text-transform:uppercase; letter-spacing:0.4px;">Ringkasan Kehadiran &amp; Sumber Data</h4>
        <div id="dtl-att-grid" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(135px, 1fr)); gap:8px; margin-bottom:16px;"></div>

        <div style="display:grid; grid-template-columns: 1fr 1fr; gap:16px; margin-bottom:16px;">
            <div>
                <h4 style="margin:0 0 8px; font-size:13px; color:#0284c7;">Komponen Penghasilan</h4>
                <table class="table" style="font-size:12px;">
                    <tbody id="dtl-earn-body"></tbody>
                </table>
            </div>
            <div>
                <h4 style="margin:0 0 8px; font-size:13px; color:#dc2626;">Komponen Potongan</h4>
                <table class="table" style="font-size:12px;">
                    <tbody id="dtl-ded-body"></tbody>
                </table>
            </div>
        </div>

        <div id="dtl-totals-bar" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:12px 16px; display:flex; justify-content:space-between; flex-wrap:wrap; gap:10px; font-size:13px; margin-bottom:16px;"></div>

        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
            <?php if ($canEditSalaryRole && $isPeriodEditable): ?>
                <form action="index.php?page=hr_payroll/payroll" method="POST" style="display:inline;" data-confirm="Hitung ulang gaji karyawan ini berdasarkan data absensi terbaru? Penyesuaian manual akan dipertahankan." data-confirm-title="Konfirmasi Tindakan">
                    <?= csrfField() ?>
                    <input type="hidden" name="action_recalculate_single" value="1">
                    <input type="hidden" name="period_id" value="<?= (int)($selectedPeriod['id'] ?? 0) ?>">
                    <input type="hidden" name="employee_id" id="dtl-recalc-emp-id" value="">
                    <button type="submit" class="btn btn-sm btn-primary">Hitung Ulang Absensi Karyawan Ini</button>
                </form>
            <?php else: ?>
                <span></span>
            <?php endif; ?>
            <button type="button" class="btn btn-sm btn-secondary" onclick="closeModalById('modal-payroll-detail')">Tutup</button>
        </div>
    </div>
</div>

<!-- Modal Edit Komponen Gaji -->
<div id="modal-edit-salary" class="modal" style="display:none; position:fixed; z-index:9999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5); align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:94%; max-width:760px; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2); max-height:90vh; overflow-y:auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:12px; margin-bottom:16px;">
            <div>
                <h3 style="margin:0; font-size:17px;">Edit Komponen Gaji Karyawan</h3>
                <div id="edit-emp-sub" style="font-size:12.5px; color:#64748b; margin-top:2px;"></div>
            </div>
            <button type="button" class="btn btn-sm btn-secondary" onclick="closeModalById('modal-edit-salary')">Batal</button>
        </div>

        <form action="index.php?page=hr_payroll/payroll" method="POST" id="form-edit-salary">
            <?= csrfField() ?>
            <input type="hidden" name="action_edit_salary" value="1">
            <input type="hidden" name="period_id" value="<?= (int)($selectedPeriod['id'] ?? 0) ?>">
            <input type="hidden" name="record_id" id="edit-record-id" value="">

            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:18px; margin-bottom:16px;">
                <div>
                    <h4 style="margin:0 0 10px; font-size:13px; color:#0284c7; border-bottom:1px solid #e2e8f0; padding-bottom:4px;">Komponen Penghasilan</h4>
                    <div id="edit-earn-fields"></div>
                </div>
                <div>
                    <h4 style="margin:0 0 10px; font-size:13px; color:#dc2626; border-bottom:1px solid #e2e8f0; padding-bottom:4px;">Komponen Potongan</h4>
                    <div id="edit-ded-fields"></div>
                </div>
            </div>

            <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:12px 16px; display:flex; justify-content:space-between; flex-wrap:wrap; gap:10px; font-size:13px; margin-bottom:14px;">
                <div>Total Bruto: <strong id="edit-sum-gross" style="color:#0284c7;">Rp 0</strong></div>
                <div>Total Potongan: <strong id="edit-sum-ded" style="color:#dc2626;">Rp 0</strong></div>
                <div>Total Gaji Bersih: <strong id="edit-sum-net" style="color:#16a34a;">Rp 0</strong></div>
            </div>

            <div class="form-group" style="margin-bottom:16px;">
                <label style="font-size:12.5px; font-weight:600;">Alasan Penyesuaian Manual *</label>
                <input type="text" name="adjustment_reason" required maxlength="255" placeholder="Misal: Penyesuaian bonus target produksi / Koreksi potongan kasbon">
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="btn btn-secondary" onclick="closeModalById('modal-edit-salary')">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Perubahan Gaji</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Riwayat Perubahan Gaji -->
<div id="modal-adjustment-history" class="modal" style="display:none; position:fixed; z-index:9999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5); align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:94%; max-width:700px; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2); max-height:90vh; overflow-y:auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:12px; margin-bottom:16px;">
            <div>
                <h3 style="margin:0; font-size:17px;">Riwayat Perubahan Komponen Gaji</h3>
                <div id="hist-emp-sub" style="font-size:12.5px; color:#64748b; margin-top:2px;"></div>
            </div>
            <button type="button" class="btn btn-sm btn-secondary" onclick="closeModalById('modal-adjustment-history')">Tutup</button>
        </div>
        <div id="hist-body"></div>
    </div>
</div>

<script>
const ALL_STD_COMPONENTS = <?= json_encode($allStdComponents, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function fmtRp(n) {
    return 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
}
function closeModalById(id) {
    const m = document.getElementById(id);
    if (m) m.style.display = 'none';
}

function openPayrollDetailModal(data) {
    document.getElementById('dtl-emp-sub').textContent = data.employee_code + ' • ' + data.full_name + ' (' + data.department_name + ' - ' + data.position_name + ') • Periode ' + data.period_code;
    const recalcEl = document.getElementById('dtl-recalc-emp-id');
    if (recalcEl) recalcEl.value = data.employee_id;

    const a = data.attendance || {};
    const compByCode = {};
    (data.components || []).forEach(c => { compByCode[c.code] = c; });
    const otPay = compByCode['UPH-LMB'] ? Number(compByCode['UPH-LMB'].amount) : 0;
    const potAbs = compByCode['POT_ALPHA'] ? Number(compByCode['POT_ALPHA'].amount) : 0;
    const potCuti = compByCode['POT-CUTI'] ? Number(compByCode['POT-CUTI'].amount) : 0;

    const metrics = [
        ['Hari Kerja Efektif', (a.working_days_effective || 22) + ' hari'],
        ['Hari Hadir', (a.days_present || 0) + ' hari'],
        ['Hari Terlambat', (a.days_late || 0) + ' hari'],
        ['Hari Sakit', (a.days_sick || 0) + ' hari'],
        ['Izin (Berbayar/Tdk)', (a.days_izin_paid || 0) + ' / ' + (a.days_izin_unpaid || 0)],
        ['Cuti Berbayar', (a.days_leave_paid || 0) + ' hari'],
        ['Cuti Tdk Berbayar', (a.days_leave_unpaid || 0) + ' hari'],
        ['Hari Alpha', (a.days_alpha || 0) + ' hari'],
        ['Hari Libur', (a.days_holiday || 0) + ' hari'],
        ['Jam Lembur Disetujui', (a.approved_overtime_hours || 0) + ' jam'],
        ['Total Upah Lembur', fmtRp(otPay)],
        ['Potongan Absensi', fmtRp(potAbs)],
        ['Potongan Cuti/Izin Tdk Berbayar', fmtRp(potCuti)],
    ];
    document.getElementById('dtl-att-grid').innerHTML = metrics.map(m =>
        `<div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px 10px;">
            <div style="font-size:10.5px; color:#64748b;">${m[0]}</div>
            <div style="font-size:13px; font-weight:700; color:#0f172a; margin-top:2px;">${m[1]}</div>
        </div>`
    ).join('');

    let earnHtml = '';
    let dedHtml = '';
    (data.components || []).forEach(c => {
        const srcBadge = Number(c.is_manual) === 1
            ? '<span class="badge" style="background:#fef3c7; color:#92400e; font-size:9.5px;">Manual</span>'
            : '<span class="badge" style="background:#e0f2fe; color:#0369a1; font-size:9.5px;">Otomatis</span>';
        const row = `<tr>
            <td><div><strong>${c.name}</strong> ${srcBadge}</div><small style="color:#64748b;">${c.notes || ''}</small></td>
            <td class="text-right" style="white-space:nowrap; font-weight:600;">${fmtRp(c.amount)}</td>
        </tr>`;
        if (c.component_type === 'penghasilan') earnHtml += row;
        else dedHtml += row;
    });
    document.getElementById('dtl-earn-body').innerHTML = earnHtml || '<tr><td colspan="2" class="text-muted">-</td></tr>';
    document.getElementById('dtl-ded-body').innerHTML = dedHtml || '<tr><td colspan="2" class="text-muted">-</td></tr>';

    document.getElementById('dtl-totals-bar').innerHTML = `
        <div>Total Bruto: <strong style="color:#0284c7;">${fmtRp(data.total_earnings)}</strong></div>
        <div>Total Potongan: <strong style="color:#dc2626;">${fmtRp(data.total_deductions)}</strong></div>
        <div>Gaji Bersih: <strong style="color:#16a34a;">${fmtRp(data.net_salary)}</strong></div>
    `;
    document.getElementById('modal-payroll-detail').style.display = 'flex';
}

function recalcEditSummary() {
    let gross = 0, ded = 0;
    document.querySelectorAll('#form-edit-salary input[data-ctype]').forEach(inp => {
        const v = Math.max(0, Number(inp.value) || 0);
        if (inp.getAttribute('data-ctype') === 'penghasilan') gross += v;
        else ded += v;
    });
    document.getElementById('edit-sum-gross').textContent = fmtRp(gross);
    document.getElementById('edit-sum-ded').textContent = fmtRp(ded);
    document.getElementById('edit-sum-net').textContent = fmtRp(gross - ded);
}

function openEditSalaryModal(data) {
    document.getElementById('edit-record-id').value = data.record_id;
    document.getElementById('edit-emp-sub').textContent = data.employee_code + ' • ' + data.full_name + ' (' + data.department_name + ' - ' + data.position_name + ') • Periode ' + data.period_code;

    const compByCode = {};
    (data.components || []).forEach(c => { compByCode[c.code] = c; });

    let earnFields = '';
    let dedFields = '';
    ALL_STD_COMPONENTS.forEach(sc => {
        const existing = compByCode[sc.code];
        const amt = existing ? Number(existing.amount) : 0;
        const isMan = existing && Number(existing.is_manual) === 1;
        const badge = isMan
            ? '<span class="badge" style="background:#fef3c7; color:#92400e; font-size:9.5px;">Manual</span>'
            : '<span class="badge" style="background:#e0f2fe; color:#0369a1; font-size:9.5px;">Otomatis</span>';
        const html = `<div class="form-group" style="margin-bottom:8px;">
            <label style="font-size:11.5px; display:flex; justify-content:space-between; align-items:center;">
                <span>${sc.name}</span> ${badge}
            </label>
            <input type="number" step="1" min="0" name="comp[${sc.code}]" data-ctype="${sc.type}" value="${amt}" oninput="recalcEditSummary()" style="font-size:12.5px; padding:6px 8px;">
        </div>`;
        if (sc.type === 'penghasilan') earnFields += html;
        else dedFields += html;
    });

    document.getElementById('edit-earn-fields').innerHTML = earnFields;
    document.getElementById('edit-ded-fields').innerHTML = dedFields;
    recalcEditSummary();
    document.getElementById('modal-edit-salary').style.display = 'flex';
}

function openAdjustmentHistoryModal(data) {
    document.getElementById('hist-emp-sub').textContent = data.employee_code + ' • ' + data.full_name + ' • Periode ' + data.period_code;
    const logs = data.logs || [];
    if (!logs.length) {
        document.getElementById('hist-body').innerHTML = '<div style="padding:24px; text-align:center; color:#64748b;">Belum ada riwayat penyesuaian manual untuk data gaji ini.</div>';
    } else {
        document.getElementById('hist-body').innerHTML = `
            <table class="table" style="font-size:12px;">
                <thead><tr><th>Waktu</th><th>Pengubah</th><th>Komponen</th><th class="text-right">Nilai Lama</th><th class="text-right">Nilai Baru</th><th>Alasan</th></tr></thead>
                <tbody>
                    ${logs.map(l => `<tr>
                        <td>${l.changed_at}</td>
                        <td>${l.changer_name}</td>
                        <td><strong>${l.component_name}</strong></td>
                        <td class="text-right">${fmtRp(l.old_amount)}</td>
                        <td class="text-right" style="font-weight:700; color:#0284c7;">${fmtRp(l.new_amount)}</td>
                        <td>${l.reason}</td>
                    </tr>`).join('')}
                </tbody>
            </table>`;
    }
    document.getElementById('modal-adjustment-history').style.display = 'flex';
}

function openReverseApprovalModal(id, code) {
    document.getElementById('rev-period-id').value = id;
    document.getElementById('rev-period-code').textContent = code;
    const modal = document.getElementById('modal-reverse-approval');
    if (modal) modal.style.display = 'flex';
}
function closeReverseApprovalModal() {
    const modal = document.getElementById('modal-reverse-approval');
    if (modal) modal.style.display = 'none';
}

function openDeletePeriodModal(id, code) {
    document.getElementById('del-period-id').value = id;
    document.getElementById('del-period-code').textContent = code;
    const modal = document.getElementById('modal-delete-period');
    if (modal) modal.style.display = 'flex';
}
function closeDeletePeriodModal() {
    const modal = document.getElementById('modal-delete-period');
    if (modal) modal.style.display = 'none';
}

window.addEventListener('click', function(e) {
    const revM = document.getElementById('modal-reverse-approval');
    if (e.target === revM) closeReverseApprovalModal();
    const delM = document.getElementById('modal-delete-period');
    if (e.target === delM) closeDeletePeriodModal();
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
