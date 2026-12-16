<?php
/**
 * Modul SDM & Penggajian: Pengajuan Cuti & Lembur (Leave & Overtime Requests)
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

$pageTitle = 'Pengajuan Cuti & Lembur';
$breadcrumbCategory = 'SDM & Penggajian';

$db = getDbConnection();
$user = currentUser();
require_once __DIR__ . '/../../includes/document_pdf.php';
$myEmpId = currentEmployeeId();
$roleCode = strtolower(trim((string)($user['role_code'] ?? '')));
$isAdmin = ($roleCode === 'admin' || strcasecmp((string)($user['role_name'] ?? ''), 'Administrator') === 0);
$isAtasan = in_array($roleCode, ['atasan', 'atasan langsung'], true);
$isManager = in_array($roleCode, ['manager', 'manajer'], true);
$isHr = in_array($roleCode, ['hr', 'hrd', 'hr / payroll'], true);
$canDecide = $isAdmin || $isAtasan || $isManager;

$searchQuery  = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$typeFilter   = trim((string)($_GET['type'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$dateFrom     = trim((string)($_GET['date_from'] ?? ''));
$dateTo       = trim((string)($_GET['date_to'] ?? ''));
$sortKey      = trim((string)($_GET['sort'] ?? 'newest'));
$pageNum      = max(1, (int)($_GET['p'] ?? 1));

if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = '';
if ($dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) $dateTo = '';
if (!in_array($typeFilter, ['', 'cuti', 'izin', 'lembur'], true)) $typeFilter = '';
if (!in_array($statusFilter, ['', 'draft', 'pending', 'approved', 'rejected', 'cancelled'], true)) $statusFilter = '';

// Helper: cek apakah atasan berwenang memproses pengajuan karyawan ini
$canDecideForEmployee = function(array $req) use ($isAdmin, $isManager, $isAtasan, $myEmpId): bool {
    if ($myEmpId !== null && (int)$req['employee_id'] === (int)$myEmpId) {
        return false; // Tidak boleh menyetujui/menolak pengajuan sendiri
    }
    if ($isAdmin || $isManager) {
        return true;
    }
    if ($isAtasan) {
        return $myEmpId !== null && (int)($req['supervisor_id'] ?? 0) === (int)$myEmpId;
    }
    return false;
};

// Handle Create Request (disabled for on-behalf-of others; redirect employees to Layanan Saya)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_create_request'])) {
    requireCsrf();
    setFlash('warning', 'Pengajuan cuti, izin, dan lembur wajib diajukan oleh karyawan yang bersangkutan melalui menu Layanan Saya.');
    header('Location: index.php?page=hr_payroll/my_requests');
    exit;
}

// Handle Approval / Rejection by Supervisor or HR
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_decide_request'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'Supervisor/Manajer', 'Supervisor / Manajer', 'Atasan Langsung', 'admin', 'atasan', 'manajer', 'manager'])) {
        setFlash('error', 'Hanya atasan langsung atau manajer yang berwenang memproses persetujuan cuti/lembur.');
        header('Location: index.php?page=hr_payroll/leave_overtime');
        exit;
    }

    $reqId = (int)($_POST['request_id'] ?? 0);
    $decision = $_POST['decision'] ?? 'rejected';
    $notes = trim($_POST['decision_notes'] ?? '');

    try {
        $db->beginTransaction();

        $stmtReq = $db->prepare("
            SELECT lot.*, e.supervisor_id, e.user_id AS emp_user_id, e.full_name AS emp_name
            FROM leave_overtime_requests lot
            JOIN employees e ON lot.employee_id = e.id
            WHERE lot.id = :id
            FOR UPDATE
        ");
        $stmtReq->execute([':id' => $reqId]);
        $req = $stmtReq->fetch();

        if (!$req || $req['status'] !== 'pending') {
            throw new Exception('Permintaan tidak ditemukan atau sudah diproses.');
        }

        if ($myEmpId !== null && (int)$req['employee_id'] === (int)$myEmpId) {
            throw new Exception('Anda tidak dapat menyetujui atau menolak pengajuan Anda sendiri.');
        }

        if (!$canDecideForEmployee($req)) {
            throw new Exception('Anda hanya berwenang memproses pengajuan karyawan yang menjadi bawahan langsung Anda.');
        }

        $labelType = ($req['request_type'] === 'cuti') ? 'Cuti' : ($req['request_type'] === 'izin' ? 'Izin' : 'Lembur');

        if ($decision === 'approved') {
            // Cegah approval pada periode payroll yang sudah ditutup / disetujui
            $stmtClosed = $db->prepare("
                SELECT pp.period_code
                FROM payroll_periods pp
                JOIN payroll_records pr ON pr.payroll_period_id = pp.id
                WHERE pr.employee_id = :eid
                  AND :req_date BETWEEN pp.start_date AND pp.end_date
                  AND pp.status IN ('approved', 'transferred', 'closed')
                LIMIT 1
            ");
            $stmtClosed->execute([':eid' => $req['employee_id'], ':req_date' => $req['start_date']]);
            $closedPeriod = $stmtClosed->fetchColumn();
            if ($closedPeriod) {
                throw new Exception("Pengajuan tidak dapat disetujui langsung karena periode payroll {$closedPeriod} sudah disetujui/ditutup. Gunakan prosedur koreksi payroll.");
            }

            $db->prepare("
                UPDATE leave_overtime_requests 
                SET status = 'approved', decided_by = :uid, decided_at = NOW(), decision_notes = :notes, updated_at = NOW(), updated_by = :uid
                WHERE id = :id
            ")->execute([
                ':notes' => $notes ?: 'Disetujui',
                ':uid'   => $user['id'],
                ':id'    => $reqId,
            ]);

            // Sync with attendance_records tanpa menimpa presensi aktual (check_in / hadir)
            if (in_array($req['request_type'], ['cuti', 'izin'], true)) {
                $cur = strtotime($req['start_date']);
                $end = strtotime($req['end_date']);
                while ($cur <= $end) {
                    $dStr = date('Y-m-d', $cur);
                    $stmtAttExist = $db->prepare("SELECT id, status, check_in, check_out FROM attendance_records WHERE employee_id = :eid AND attendance_date = :dt LIMIT 1");
                    $stmtAttExist->execute([':eid' => $req['employee_id'], ':dt' => $dStr]);
                    $attExist = $stmtAttExist->fetch();
                    $noteTag = ucfirst($req['request_type']) . " disetujui ({$req['request_number']})";
                    if (!$attExist) {
                        $db->prepare("
                            INSERT INTO attendance_records (employee_id, attendance_date, status, notes, created_by, created_at)
                            VALUES (:emp_id, :att_date, :att_status, :notes, :uid, NOW())
                        ")->execute([
                            ':emp_id'     => $req['employee_id'],
                            ':att_date'   => $dStr,
                            ':att_status' => $req['request_type'],
                            ':notes'      => $noteTag,
                            ':uid'        => $user['id'],
                        ]);
                    } elseif (empty($attExist['check_in']) && empty($attExist['check_out']) && $attExist['status'] !== 'hadir') {
                        $db->prepare("
                            UPDATE attendance_records
                            SET status = :att_status, notes = CONCAT_WS(' | ', NULLIF(notes,''), :notes), updated_at = NOW(), updated_by = :uid
                            WHERE id = :id
                        ")->execute([
                            ':att_status' => $req['request_type'],
                            ':notes'      => $noteTag,
                            ':uid'        => $user['id'],
                            ':id'         => $attExist['id'],
                        ]);
                    } else {
                        // Presensi aktual (hadir/check-in) tidak ditimpa, hanya dicatat pada catatan
                        $db->prepare("
                            UPDATE attendance_records
                            SET notes = CONCAT_WS(' | ', NULLIF(notes,''), :notes), updated_at = NOW(), updated_by = :uid
                            WHERE id = :id
                        ")->execute([
                            ':notes' => "Catatan: {$noteTag} (presensi aktual dipertahankan)",
                            ':uid'   => $user['id'],
                            ':id'    => $attExist['id'],
                        ]);
                    }
                    $cur = strtotime('+1 day', $cur);
                }
            } elseif ($req['request_type'] === 'lembur') {
                $noteTag = "Lembur disetujui ({$req['request_number']})";
                $stmtAttExist = $db->prepare("SELECT id, notes FROM attendance_records WHERE employee_id = :eid AND attendance_date = :dt LIMIT 1");
                $stmtAttExist->execute([':eid' => $req['employee_id'], ':dt' => $req['start_date']]);
                $attExist = $stmtAttExist->fetch();
                if (!$attExist) {
                    $db->prepare("
                        INSERT INTO attendance_records (employee_id, attendance_date, status, overtime_hours, notes, created_by, created_at)
                        VALUES (:emp_id, :att_date, 'hadir', :ot, :notes, :uid, NOW())
                    ")->execute([
                        ':emp_id'   => $req['employee_id'],
                        ':att_date' => $req['start_date'],
                        ':ot'       => $req['hours'],
                        ':notes'    => $noteTag,
                        ':uid'      => $user['id'],
                    ]);
                } elseif (strpos((string)($attExist['notes'] ?? ''), $req['request_number']) === false) {
                    $db->prepare("
                        UPDATE attendance_records
                        SET overtime_hours = overtime_hours + :ot,
                            notes = CONCAT_WS(' | ', NULLIF(notes,''), :notes),
                            updated_at = NOW(),
                            updated_by = :uid
                        WHERE id = :id
                    ")->execute([
                        ':ot'    => $req['hours'],
                        ':notes' => $noteTag,
                        ':uid'   => $user['id'],
                        ':id'    => $attExist['id'],
                    ]);
                }
            }

            ApprovalService::approve('leave_overtime', $reqId, $req['request_number'], $user['id'], $notes ?: 'Disetujui', $db);
            if (class_exists('NotificationService')) {
                NotificationService::resolveNotification('leave_overtime', $reqId);
                if (!empty($req['emp_user_id'])) {
                    NotificationService::create([
                        'user_id'   => (int)$req['emp_user_id'],
                        'role_code' => null,
                        'title'     => "{$labelType} Disetujui: {$req['request_number']}",
                        'message'   => "Pengajuan {$labelType} Anda ({$req['request_number']}) telah disetujui atasan dan diteruskan ke HRD untuk verifikasi administrasi.",
                        'type'      => 'success',
                        'category'  => 'hr',
                        'link'      => 'index.php?page=hr_payroll/my_requests',
                        'ref_type'  => 'leave_overtime',
                        'ref_id'    => $reqId,
                    ]);
                }
                NotificationService::create([
                    'user_id'   => null,
                    'role_code' => 'hr',
                    'title'     => "Verifikasi HRD: {$labelType} {$req['emp_name']}",
                    'message'   => "Pengajuan {$labelType} ({$req['request_number']}) telah disetujui atasan dan menunggu verifikasi administrasi HRD.",
                    'type'      => 'info',
                    'category'  => 'hr',
                    'link'      => 'index.php?page=hr_payroll/leave_overtime',
                    'ref_type'  => 'leave_overtime_hr',
                    'ref_id'    => $reqId,
                ]);
            }
            setFlash('success', "Pengajuan {$req['request_number']} berhasil disetujui dan diteruskan ke HRD untuk verifikasi.");
        } else {
            if (empty($notes)) {
                throw new Exception('Alasan penolakan pengajuan wajib diisi.');
            }
            $db->prepare("
                UPDATE leave_overtime_requests 
                SET status = 'rejected', decided_by = :uid, decided_at = NOW(), decision_notes = :notes, updated_at = NOW(), updated_by = :uid
                WHERE id = :id
            ")->execute([
                ':notes' => $notes,
                ':uid'   => $user['id'],
                ':id'    => $reqId,
            ]);

            ApprovalService::reject('leave_overtime', $reqId, $req['request_number'], $user['id'], $notes, $db);
            if (class_exists('NotificationService')) {
                NotificationService::resolveNotification('leave_overtime', $reqId);
                if (!empty($req['emp_user_id'])) {
                    NotificationService::create([
                        'user_id'   => (int)$req['emp_user_id'],
                        'role_code' => null,
                        'title'     => "{$labelType} Ditolak: {$req['request_number']}",
                        'message'   => "Pengajuan {$labelType} Anda ({$req['request_number']}) ditolak. Alasan: {$notes}",
                        'type'      => 'danger',
                        'category'  => 'hr',
                        'link'      => 'index.php?page=hr_payroll/my_requests',
                        'ref_type'  => 'leave_overtime',
                        'ref_id'    => $reqId,
                    ]);
                }
            }
            setFlash('warning', "Pengajuan {$req['request_number']} ditolak.");
        }

        $db->commit();
        header('Location: index.php?page=hr_payroll/leave_overtime');
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', $e->getMessage());
        header('Location: index.php?page=hr_payroll/leave_overtime');
        exit;
    }
}

// Handle HRD Administrative Verification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_hr_verify_request'])) {
    requireCsrf();
    if (!$isHr && !$isAdmin) {
        setFlash('error', 'Hanya HRD yang berwenang melakukan verifikasi administrasi pengajuan.');
        header('Location: index.php?page=hr_payroll/leave_overtime');
        exit;
    }
    $reqId = (int)($_POST['request_id'] ?? 0);
    $hrNotes = trim($_POST['hr_verification_notes'] ?? '');
    try {
        $stmtReq = $db->prepare("SELECT lot.*, e.user_id AS emp_user_id, e.full_name AS emp_name FROM leave_overtime_requests lot JOIN employees e ON lot.employee_id = e.id WHERE lot.id = :id LIMIT 1");
        $stmtReq->execute([':id' => $reqId]);
        $req = $stmtReq->fetch();
        if (!$req || $req['status'] !== 'approved') {
            throw new Exception('Hanya pengajuan yang sudah disetujui atasan yang dapat diverifikasi HRD.');
        }
        $db->prepare("
            UPDATE leave_overtime_requests
            SET hr_verified_by = :uid, hr_verified_at = NOW(), hr_verification_notes = :notes, updated_at = NOW(), updated_by = :uid2
            WHERE id = :id
        ")->execute([
            ':uid'   => $user['id'],
            ':notes' => $hrNotes ?: 'Terverifikasi administrasi HRD',
            ':uid2'  => $user['id'],
            ':id'    => $reqId,
        ]);
        logAudit($user['id'], 'verify_leave_overtime_request', 'leave_overtime_requests', $reqId, null, [
            'request_number' => $req['request_number'],
            'notes'          => $hrNotes ?: 'Terverifikasi administrasi HRD',
        ]);
        if (class_exists('NotificationService')) {
            NotificationService::resolveNotification('leave_overtime_hr', $reqId);
            if (!empty($req['emp_user_id'])) {
                NotificationService::create([
                    'user_id'   => (int)$req['emp_user_id'],
                    'role_code' => null,
                    'title'     => "Verifikasi HRD Selesai: {$req['request_number']}",
                    'message'   => "Pengajuan {$req['request_number']} telah diverifikasi secara administratif oleh HRD dan siap masuk rekap payroll.",
                    'type'      => 'success',
                    'category'  => 'hr',
                    'link'      => 'index.php?page=hr_payroll/my_requests',
                    'ref_type'  => 'leave_overtime_hr_done',
                    'ref_id'    => $reqId,
                ]);
            }
        }
        setFlash('success', "Pengajuan {$req['request_number']} berhasil diverifikasi secara administratif oleh HRD.");
    } catch (Exception $e) {
        setFlash('error', $e->getMessage());
    }
    header('Location: index.php?page=hr_payroll/leave_overtime');
    exit;
}

// Handle Cancel Request (by Requester, Supervisor, or HR)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_cancel_request'])) {
    requireCsrf();

    $reqId = (int)($_POST['request_id'] ?? 0);
    $cancelReason = trim($_POST['cancel_reason'] ?? '');

    if (empty($cancelReason)) {
        setFlash('error', 'Alasan pembatalan permohonan wajib diisi.');
        header('Location: index.php?page=hr_payroll/leave_overtime');
        exit;
    }

    try {
        $db->beginTransaction();

        $stmtReq = $db->prepare("SELECT lot.*, e.supervisor_id FROM leave_overtime_requests lot JOIN employees e ON lot.employee_id = e.id WHERE lot.id = :id FOR UPDATE");
        $stmtReq->execute([':id' => $reqId]);
        $req = $stmtReq->fetch();

        if (!$req) {
            throw new Exception('Data pengajuan tidak ditemukan.');
        }

        // Check permission
        $canCancel = $canDecideForEmployee($req) || ($req['created_by'] == $user['id']);
        if (!$canCancel) {
            throw new Exception('Anda tidak memiliki izin untuk membatalkan pengajuan ini.');
        }

        if (!in_array($req['status'], ['pending', 'approved'])) {
            throw new Exception('Hanya pengajuan dengan status Pending atau Disetujui yang dapat dibatalkan.');
        }

        // If previously approved, rollback attendance records
        if ($req['status'] === 'approved') {
            // Check if period is closed/approved
            $stmtClosedPeriod = $db->prepare("
                SELECT pp.period_code 
                FROM payroll_periods pp
                JOIN payroll_records pr ON pr.payroll_period_id = pp.id
                WHERE pr.employee_id = :eid 
                  AND :req_date BETWEEN pp.start_date AND pp.end_date 
                  AND pp.status IN ('approved', 'transferred', 'closed')
                LIMIT 1
            ");
            $stmtClosedPeriod->execute([':eid' => $req['employee_id'], ':req_date' => $req['start_date']]);
            $closedPeriod = $stmtClosedPeriod->fetchColumn();
            if ($closedPeriod) {
                throw new Exception("Pengajuan {$req['request_number']} tidak dapat dibatalkan karena periode penggajian ({$closedPeriod}) untuk tanggal terkait sudah disetujui / ditransfer.");
            }

                if (in_array($req['request_type'], ['cuti', 'izin'], true)) {
                $cur = strtotime($req['start_date']);
                $end = strtotime($req['end_date']);
                while ($cur <= $end) {
                    $dStr = date('Y-m-d', $cur);
                    $stmtAtt = $db->prepare("SELECT id, check_in, check_out FROM attendance_records WHERE employee_id = :eid AND attendance_date = :dt");
                    $stmtAtt->execute([':eid' => $req['employee_id'], ':dt' => $dStr]);
                    $attRow = $stmtAtt->fetch();
                    if ($attRow) {
                        if (empty($attRow['check_in']) && empty($attRow['check_out'])) {
                            // Delete record entirely
                            $db->prepare("DELETE FROM attendance_records WHERE id = :id")->execute([':id' => $attRow['id']]);
                        } else {
                            // Revert status to hadir
                            $db->prepare("UPDATE attendance_records SET status = 'hadir', notes = CONCAT_WS(' | ', notes, 'Cuti dibatalkan'), updated_at = NOW(), updated_by = :uid WHERE id = :id")
                               ->execute([':uid' => $user['id'], ':id' => $attRow['id']]);
                        }
                    }
                    $cur = strtotime('+1 day', $cur);
                }
            } elseif ($req['request_type'] === 'lembur') {
                // Deduct overtime hours
                $db->prepare("
                    UPDATE attendance_records 
                    SET overtime_hours = GREATEST(0, overtime_hours - :hrs),
                        notes = CONCAT_WS(' | ', notes, 'Lembur dibatalkan'),
                        updated_at = NOW(),
                        updated_by = :uid
                    WHERE employee_id = :eid AND attendance_date = :dt
                ")->execute([
                    ':hrs' => $req['hours'],
                    ':uid' => $user['id'],
                    ':eid' => $req['employee_id'],
                    ':dt'  => $req['start_date'],
                ]);
            }
        }

        $newNotes = 'Dibatalkan: ' . $cancelReason;
        if (!empty($req['decision_notes'])) {
            $newNotes = $req['decision_notes'] . ' | ' . $newNotes;
        }

        $db->prepare("
            UPDATE leave_overtime_requests 
            SET status = 'cancelled', updated_at = NOW(), updated_by = :uid, decision_notes = :notes 
            WHERE id = :id
        ")->execute([
            ':notes' => $newNotes,
            ':uid'   => $user['id'],
            ':id'    => $reqId,
        ]);

        logAudit($user['id'], 'cancel_leave_overtime_request', 'leave_overtime_requests', $reqId, $req, [
            'status'        => 'cancelled',
            'cancel_reason' => $cancelReason,
        ]);

        $db->commit();
        setFlash('success', "Pengajuan {$req['request_number']} berhasil dibatalkan" . ($req['status'] === 'approved' ? ' dan sinkronisasi presensi/lembur telah dipulihkan.' : '.'));
        header('Location: index.php?page=hr_payroll/leave_overtime');
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', $e->getMessage());
        header('Location: index.php?page=hr_payroll/leave_overtime');
        exit;
    }
}

// Fetch list of requests with Smart Search, Filters, Sorting, and Pagination
$where = ['1=1'];
$params = [];

if ($isAtasan && !$isAdmin && !$isManager && !$isHr) {
    // Atasan Langsung hanya melihat pengajuan bawahan langsungnya
    if ($myEmpId) {
        $where[] = 'e.supervisor_id = :sup_emp_id';
        $params[':sup_emp_id'] = (int)$myEmpId;
    } else {
        $where[] = '1=0';
    }
}

if ($searchQuery !== '') {
    $escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($searchQuery, 'UTF-8'));
    $likeVal = '%' . $escapedQ . '%';
    $where[] = "(
        LOWER(lot.request_number) LIKE :q1
        OR LOWER(e.full_name) LIKE :q2
        OR LOWER(e.code) LIKE :q3
        OR LOWER(d.name) LIKE :q4
        OR LOWER(p.name) LIKE :q5
        OR LOWER(lot.request_type) LIKE :q6
        OR LOWER(lot.reason) LIKE :q7
    )";
    for ($qi = 1; $qi <= 7; $qi++) {
        $params[":q{$qi}"] = $likeVal;
    }
}

if ($typeFilter !== '') {
    $where[] = 'lot.request_type = :type';
    $params[':type'] = $typeFilter;
}
if ($statusFilter !== '') {
    $where[] = 'lot.status = :status';
    $params[':status'] = $statusFilter;
}
if ($dateFrom !== '') {
    $where[] = 'lot.end_date >= :date_from';
    $params[':date_from'] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = 'lot.start_date <= :date_to';
    $params[':date_to'] = $dateTo;
}

$sortMap = [
    'newest'    => 'lot.id DESC',
    'oldest'    => 'lot.id ASC',
    'date_desc' => 'lot.start_date DESC, lot.id DESC',
    'date_asc'  => 'lot.start_date ASC, lot.id ASC',
    'name_asc'  => 'e.full_name ASC, lot.id DESC',
];
$orderSql = $sortMap[$sortKey] ?? 'lot.id DESC';
if (!isset($sortMap[$sortKey])) $sortKey = 'newest';

$whereSql = implode(' AND ', $where);
$baseJoinSql = "
    FROM leave_overtime_requests lot
    JOIN employees e ON lot.employee_id = e.id
    JOIN departments d ON e.department_id = d.id
    JOIN positions p ON e.position_id = p.id
    LEFT JOIN users ud ON lot.decided_by = ud.id
    LEFT JOIN users uc ON lot.created_by = uc.id
    LEFT JOIN users uh ON lot.hr_verified_by = uh.id
    WHERE {$whereSql}
";

$stmtCount = $db->prepare("SELECT COUNT(*) {$baseJoinSql}");
$stmtCount->execute($params);
$totalRows = (int)$stmtCount->fetchColumn();
$pag = paginate($totalRows, $pageNum, 15);

$stmtList = $db->prepare("
    SELECT lot.*, e.code AS employee_code, e.full_name AS employee_name, e.supervisor_id,
           d.name AS department_name, p.name AS position_name,
           ud.full_name AS approver_name, uc.full_name AS creator_name,
           uh.full_name AS hr_verifier_name
    {$baseJoinSql}
    ORDER BY {$orderSql}
    LIMIT " . (int)$pag['per_page'] . " OFFSET " . (int)$pag['offset']
);
$stmtList->execute($params);
$requests = $stmtList->fetchAll();

// Preload audit activity history for visible rows
$activityByReq = [];
if (!empty($requests)) {
    $reqIds = array_map(function($r) { return (int)$r['id']; }, $requests);
    $inSql = implode(',', $reqIds);
    $stmtAct = $db->query("
        SELECT al.entity_id, al.action, al.new_values, al.created_at, COALESCE(u.full_name, 'Sistem') AS actor_name
        FROM audit_logs al
        LEFT JOIN users u ON al.user_id = u.id
        WHERE al.entity_type IN ('leave_overtime_requests', 'leave_overtime')
          AND al.entity_id IN ({$inSql})
        ORDER BY al.created_at ASC, al.id ASC
    ");
    foreach ($stmtAct->fetchAll(PDO::FETCH_ASSOC) as $ar) {
        $activityByReq[(int)$ar['entity_id']][] = $ar;
    }
}

$hasActiveFilter = ($searchQuery !== '' || $typeFilter !== '' || $statusFilter !== '' || $dateFrom !== '' || $dateTo !== '' || $sortKey !== 'newest');

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Pengajuan Cuti &amp; Lembur Karyawan</h1>
        <div class="page-subtitle">Siklus SDM &bull; Pengelolaan Izin Cuti Tahunan, Surat Perintah Lembur, dan Otorisasi Berjenjang</div>
    </div>
</div>

<div class="alert alert-info mb-4" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
    <div>
        <strong>Alur Resmi Pengajuan Cuti, Izin &amp; Lembur:</strong>
        Karyawan mengajukan mandiri melalui <em>Layanan Saya</em> &rarr; Atasan Langsung menyetujui/menolak &rarr; HRD melakukan verifikasi administrasi &rarr; Presensi &amp; Payroll diperbarui otomatis.
    </div>
    <?php if ($myEmpId): ?>
        <a href="index.php?page=hr_payroll/my_requests" class="btn btn-sm btn-primary">Ajukan untuk Diri Sendiri (Layanan Saya) &rarr;</a>
    <?php endif; ?>
</div>

<!-- Filter & Smart Search Bar -->
<style>
.lo-filter-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 12px 14px;
    margin-bottom: 16px;
}
.lo-filter-bar .lo-search-wrap {
    flex: 2 1 220px;
    min-width: 200px;
}
.lo-filter-bar .lo-field {
    flex: 1 1 135px;
    min-width: 130px;
}
.lo-filter-bar .lo-date-wrap {
    display: flex;
    align-items: center;
    gap: 6px;
    flex: 1.4 1 230px;
    min-width: 210px;
}
.lo-filter-bar input[type="text"],
.lo-filter-bar input[type="date"],
.lo-filter-bar select {
    width: 100%;
    height: 36px;
    padding: 6px 10px;
    font-size: 13px;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    background: #fff;
    color: #1e293b;
    box-sizing: border-box;
}
.lo-filter-bar .lo-actions {
    display: flex;
    align-items: center;
    gap: 6px;
    flex: 0 0 auto;
}
.lo-filter-bar .lo-actions .btn {
    height: 36px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    white-space: nowrap;
}
@media (max-width: 768px) {
    .lo-filter-bar .lo-search-wrap,
    .lo-filter-bar .lo-field,
    .lo-filter-bar .lo-date-wrap,
    .lo-filter-bar .lo-actions {
        flex: 1 1 100%;
        min-width: 100%;
    }
    .lo-filter-bar .lo-actions .btn {
        flex: 1;
    }
}
</style>
<form action="index.php" method="GET" id="lo-filter-form" class="lo-filter-bar">
    <input type="hidden" name="page" value="hr_payroll/leave_overtime">
    <div class="lo-search-wrap">
        <input type="text" name="q" id="smart-search-leave" value="<?= e($searchQuery) ?>"
               placeholder="Cari No. Pengajuan, Nama, NIK, Dept, Jabatan, Alasan..."
               aria-label="Smart Search Pengajuan">
    </div>
    <div class="lo-field">
        <select name="type" aria-label="Filter Jenis Pengajuan">
            <option value="">Semua Jenis</option>
            <option value="cuti" <?= $typeFilter === 'cuti' ? 'selected' : '' ?>>Cuti</option>
            <option value="izin" <?= $typeFilter === 'izin' ? 'selected' : '' ?>>Izin</option>
            <option value="lembur" <?= $typeFilter === 'lembur' ? 'selected' : '' ?>>Lembur (SPKL)</option>
        </select>
    </div>
    <div class="lo-field">
        <select name="status" aria-label="Filter Status Pengajuan">
            <option value="">Semua Status</option>
            <option value="draft" <?= $statusFilter === 'draft' ? 'selected' : '' ?>>Draf</option>
            <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Menunggu Persetujuan</option>
            <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Disetujui</option>
            <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Ditolak</option>
            <option value="cancelled" <?= $statusFilter === 'cancelled' ? 'selected' : '' ?>>Dibatalkan</option>
        </select>
    </div>
    <div class="lo-date-wrap">
        <input type="date" name="date_from" value="<?= e($dateFrom) ?>" title="Dari Tanggal" aria-label="Dari Tanggal">
        <span style="color:#64748b; font-size:12px;">s/d</span>
        <input type="date" name="date_to" value="<?= e($dateTo) ?>" title="Sampai Tanggal" aria-label="Sampai Tanggal">
    </div>
    <div class="lo-field">
        <select name="sort" aria-label="Urutkan">
            <option value="newest" <?= $sortKey === 'newest' ? 'selected' : '' ?>>Urut: Terbaru</option>
            <option value="oldest" <?= $sortKey === 'oldest' ? 'selected' : '' ?>>Urut: Terlama</option>
            <option value="date_desc" <?= $sortKey === 'date_desc' ? 'selected' : '' ?>>Tgl Mulai Terbaru</option>
            <option value="date_asc" <?= $sortKey === 'date_asc' ? 'selected' : '' ?>>Tgl Mulai Terlama</option>
            <option value="name_asc" <?= $sortKey === 'name_asc' ? 'selected' : '' ?>>Nama Karyawan (A-Z)</option>
        </select>
    </div>
    <div class="lo-actions">
        <button type="submit" class="btn btn-primary btn-sm">Filter</button>
        <?php if ($hasActiveFilter): ?>
            <a href="index.php?page=hr_payroll/leave_overtime" class="btn btn-secondary btn-sm">Reset</a>
        <?php endif; ?>
    </div>
</form>

<!-- Table of Requests -->
<div class="card mb-4">
    <div class="card-header">
        <h2 class="card-title">Daftar Permohonan Cuti &amp; Surat Perintah Lembur</h2>
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>No. Pengajuan</th>
                        <th>Karyawan</th>
                        <th>Departemen</th>
                        <th>Jenis</th>
                        <th>Tanggal Pelaksanaan</th>
                        <th class="text-right">Jam Lembur</th>
                        <th>Alasan &amp; Keperluan</th>
                        <th>Status</th>
                        <th class="text-center">Aksi / Otorisasi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($requests)): ?>
                        <tr>
                            <td colspan="9" class="text-center" style="padding:32px; color:#64748b;">
                                <?php if ($hasActiveFilter): ?>
                                    Tidak ada data permohonan yang cocok dengan kata kunci / filter yang dipilih.
                                    <div style="margin-top:8px;">
                                        <a href="index.php?page=hr_payroll/leave_overtime" class="btn btn-sm btn-secondary">Tampilkan Semua Data</a>
                                    </div>
                                <?php else: ?>
                                    Tidak ada pengajuan cuti, izin, atau lembur yang ditemukan.
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($requests as $req):
                            $startTs = strtotime($req['start_date']);
                            $endTs   = strtotime($req['end_date']);
                            $durationDays = ($startTs && $endTs && $endTs >= $startTs) ? ((int)round(($endTs - $startTs) / 86400) + 1) : 1;
                            $isPaidFlag = isset($req['is_paid']) ? (int)$req['is_paid'] : 1;
                            $rawDecNotes = (string)($req['decision_notes'] ?? '');
                            $cancelReasonText = '-';
                            if ($req['status'] === 'cancelled' || stripos($rawDecNotes, 'Dibatalkan') !== false) {
                                if (preg_match('/Dibatalkan:\s*(.+)$/i', $rawDecNotes, $cm)) {
                                    $cancelReasonText = trim($cm[1]);
                                } elseif ($rawDecNotes !== '') {
                                    $cancelReasonText = $rawDecNotes;
                                }
                            }
                            $hrStatusText = 'Belum Diverifikasi';
                            if ($req['status'] !== 'approved') {
                                $hrStatusText = 'Tidak Berlaku (' . ucfirst((string)$req['status']) . ')';
                            } elseif (!empty($req['hr_verified_at'])) {
                                $hrStatusText = 'Terverifikasi (' . ($req['hr_verifier_name'] ?: 'HRD') . ' • ' . formatDateTime($req['hr_verified_at']) . ')';
                            } else {
                                $hrStatusText = 'Menunggu Verifikasi HRD';
                            }

                            $actTimeline = [];
                            $actTimeline[] = [
                                'time'  => formatDateTime($req['created_at']),
                                'actor' => $req['creator_name'] ?: $req['employee_name'],
                                'desc'  => 'Pengajuan dibuat (' . strtoupper($req['request_type']) . ')',
                            ];
                            if (!empty($req['decided_at'])) {
                                $actLabel = $req['status'] === 'rejected' ? 'Ditolak oleh Atasan' : ($req['status'] === 'cancelled' ? 'Diproses / Dibatalkan' : 'Disetujui oleh Atasan');
                                $actTimeline[] = [
                                    'time'  => formatDateTime($req['decided_at']),
                                    'actor' => $req['approver_name'] ?: '-',
                                    'desc'  => $actLabel . ($rawDecNotes !== '' ? ' — ' . $rawDecNotes : ''),
                                ];
                            }
                            if (!empty($req['hr_verified_at'])) {
                                $actTimeline[] = [
                                    'time'  => formatDateTime($req['hr_verified_at']),
                                    'actor' => $req['hr_verifier_name'] ?: 'HRD',
                                    'desc'  => 'Verifikasi Administrasi HRD' . (!empty($req['hr_verification_notes']) ? ' — ' . $req['hr_verification_notes'] : ''),
                                ];
                            }
                            foreach ($activityByReq[(int)$req['id']] ?? [] as $alRow) {
                                $actTimeline[] = [
                                    'time'  => formatDateTime($alRow['created_at']),
                                    'actor' => $alRow['actor_name'],
                                    'desc'  => 'Audit: ' . str_replace('_', ' ', $alRow['action']),
                                ];
                            }

                            $detailPayload = [
                                'id'             => (int)$req['id'],
                                'request_number' => $req['request_number'],
                                'request_type'   => $req['request_type'],
                                'employee_name'  => $req['employee_name'],
                                'employee_code'  => $req['employee_code'],
                                'department'     => $req['department_name'],
                                'position'       => $req['position_name'],
                                'start_date'     => formatDate($req['start_date']),
                                'end_date'       => formatDate($req['end_date']),
                                'duration_days'  => $durationDays,
                                'hours'          => (float)$req['hours'],
                                'is_paid_label'  => ($req['request_type'] === 'lembur') ? 'Berbayar (Lembur)' : ($isPaidFlag ? 'Berbayar' : 'Tidak Berbayar'),
                                'reason'         => $req['reason'],
                                'status'         => $req['status'],
                                'status_badge'   => statusBadge($req['status']),
                                'creator_name'   => $req['creator_name'] ?: '-',
                                'created_at'     => formatDateTime($req['created_at']),
                                'updated_at'     => !empty($req['updated_at']) ? formatDateTime($req['updated_at']) : '-',
                                'approver_name'  => $req['approver_name'] ?: '-',
                                'decided_at'     => $req['decided_at'] ? formatDateTime($req['decided_at']) : '-',
                                'decision_notes' => $rawDecNotes !== '' ? $rawDecNotes : '-',
                                'cancel_reason'  => $cancelReasonText,
                                'hr_status'      => $hrStatusText,
                                'hr_notes'       => !empty($req['hr_verification_notes']) ? $req['hr_verification_notes'] : '-',
                                'activities'     => $actTimeline,
                            ];
                            $detailAttr = htmlspecialchars(
                                json_encode($detailPayload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                                ENT_QUOTES,
                                'UTF-8'
                            );
                        ?>
                            <tr>
                                <td><strong><?= e($req['request_number']) ?></strong></td>
                                <td>
                                    <strong><?= e($req['employee_name']) ?></strong>
                                    <div class="text-muted" style="font-size:11px;"><?= e($req['employee_code']) ?></div>
                                </td>
                                <td><?= e($req['department_name']) ?></td>
                                <td>
                                    <?php if ($req['request_type'] === 'cuti'): ?>
                                        <span class="badge" style="background:#e0f2fe; color:#0369a1;">🏖️ Cuti</span>
                                    <?php elseif ($req['request_type'] === 'izin'): ?>
                                        <span class="badge" style="background:#ede9fe; color:#6d28d9;">📝 Izin</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:#fef3c7; color:#b45309;">⏱️ Lembur</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= formatDate($req['start_date']) ?>
                                    <?php if ($req['start_date'] !== $req['end_date'] && in_array($req['request_type'], ['cuti', 'izin'], true)): ?>
                                        s/d <?= formatDate($req['end_date']) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right font-medium">
                                    <?= (float)$req['hours'] > 0 ? formatNumber((float)$req['hours']) . ' jam' : '-' ?>
                                </td>
                                <td>
                                    <div><?= e($req['reason']) ?></div>
                                    <?php if ($req['decision_notes']): ?>
                                        <small class="text-muted" style="display:block; margin-top:2px;">Catatan: <?= e($req['decision_notes']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= statusBadge($req['status']) ?>
                                    <?php if ($req['status'] === 'approved'): ?>
                                        <div style="margin-top:4px;">
                                            <?php if (!empty($req['hr_verified_at'])): ?>
                                                <span class="badge" style="background:#dcfce7; color:#15803d; font-size:10px;">HRD: Terverifikasi</span>
                                            <?php else: ?>
                                                <span class="badge" style="background:#fef3c7; color:#b45309; font-size:10px;">HRD: Menunggu Verifikasi</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center" style="white-space:nowrap;">
                                    <button type="button" class="btn btn-sm btn-secondary btn-detail-request" data-detail="<?= $detailAttr ?>">
                                        Detail
                                    </button>
                                    <?= docPdfButton('leave_overtime', (int)$req['id'], 'PDF A4', 'btn btn-sm btn-outline-secondary') ?>

                                    <?php if ($req['status'] === 'pending' && $canDecideForEmployee($req)): ?>
                                        <details style="display:inline-block; text-align:left;">
                                            <summary class="btn btn-sm btn-primary" style="cursor:pointer; list-style:none;">
                                                Otorisasi &darr;
                                            </summary>
                                            <div style="position:absolute; right:30px; margin-top:5px; background:#fff; border:1px solid #cbd5e1; border-radius:8px; box-shadow:0 10px 15px -3px rgba(0,0,0,0.1); padding:15px; width:300px; z-index:50;">
                                                <h4 style="margin:0 0 10px 0; font-size:14px;">Persetujuan / Penolakan</h4>
                                                <form action="index.php?page=hr_payroll/leave_overtime" method="POST">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action_decide_request" value="1">
                                                    <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                                    <div class="form-group" style="margin-bottom:10px;">
                                                        <label style="font-size:11px;">Catatan Persetujuan / Alasan Penolakan</label>
                                                        <input type="text" name="decision_notes" placeholder="Opsional / Wajib jika ditolak" style="font-size:12px; padding:6px;">
                                                    </div>
                                                    <div style="display:flex; gap:8px;">
                                                        <button type="submit" name="decision" value="approved" class="btn btn-sm btn-success" style="flex:1;">
                                                            Setujui
                                                        </button>
                                                        <button type="submit" name="decision" value="rejected" class="btn btn-sm btn-danger" style="flex:1;">
                                                            Tolak
                                                        </button>
                                                    </div>
                                                </form>
                                            </div>
                                        </details>
                                    <?php endif; ?>

                                    <?php if ($req['status'] === 'approved' && empty($req['hr_verified_at']) && ($isHr || $isAdmin)): ?>
                                        <form action="index.php?page=hr_payroll/leave_overtime" method="POST" style="display:inline;">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action_hr_verify_request" value="1">
                                            <input type="hidden" name="request_id" value="<?= (int)$req['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-success" title="Verifikasi Administrasi HRD untuk Payroll">
                                                Verifikasi HRD
                                            </button>
                                        </form>
                                    <?php endif; ?>

                                    <?php 
                                    $canCancelRow = in_array($req['status'], ['pending', 'approved']) && 
                                                    ($canDecideForEmployee($req) || $req['created_by'] == $user['id']);
                                    ?>
                                    <?php if ($canCancelRow): ?>
                                        <button type="button" class="btn btn-sm btn-danger" onclick="openCancelModal(<?= (int)$req['id'] ?>, '<?= htmlspecialchars(addslashes($req['request_number'])) ?>', '<?= htmlspecialchars(addslashes($req['employee_name'])) ?>', '<?= $req['status'] ?>', '<?= $req['request_type'] ?>')">
                                            ✕ Batalkan
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pag['total_pages'] > 1): ?>
            <div style="padding: 12px 16px; border-top: 1px solid #e2e8f0;">
                <?= renderPagination($pag, 'index.php?page=hr_payroll/leave_overtime', array_filter([
                    'q'         => $searchQuery,
                    'type'      => $typeFilter,
                    'status'    => $statusFilter,
                    'date_from' => $dateFrom,
                    'date_to'   => $dateTo,
                    'sort'      => $sortKey !== 'newest' ? $sortKey : '',
                ])) ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Modal Detail Pengajuan -->
<div id="modal-detail-request" class="modal-backdrop" style="display:none; z-index:9998;" role="dialog" aria-modal="true" aria-labelledby="dtl-req-number">
    <div class="modal-dialog" style="width:94%; max-width:680px; max-height:90vh; overflow-y:auto; padding:24px; background:#fff; border-radius:10px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2);">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; margin-bottom:16px; border-bottom:1px solid #e2e8f0; padding-bottom:12px;">
            <div>
                <h3 style="margin:0; font-size:18px; color:#0f172a;" id="dtl-req-number"></h3>
                <div style="display:flex; flex-wrap:wrap; align-items:center; gap:6px; margin-top:6px;">
                    <span id="dtl-req-type" class="badge"></span>
                    <span id="dtl-req-status"></span>
                    <span id="dtl-paid-badge" class="badge"></span>
                </div>
            </div>
            <button type="button" id="btn-close-detail-x" aria-label="Tutup Modal"
                    style="background:#f1f5f9; border:1px solid #cbd5e1; color:#334155; border-radius:6px; width:32px; height:32px; font-size:18px; line-height:1; cursor:pointer; display:inline-flex; align-items:center; justify-content:center;">
                &times;
            </button>
        </div>

        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:12px; margin-bottom:14px; font-size:13px;">
            <div>
                <span class="text-muted" style="display:block; font-size:11px;">Karyawan &amp; NIK:</span>
                <strong id="dtl-emp-name" style="font-size:14px;"></strong>
                <div class="text-muted" id="dtl-emp-code" style="font-size:11.5px;"></div>
            </div>
            <div>
                <span class="text-muted" style="display:block; font-size:11px;">Departemen &amp; Jabatan:</span>
                <strong id="dtl-dept-pos"></strong>
            </div>
            <div>
                <span class="text-muted" style="display:block; font-size:11px;">Tanggal Mulai &amp; Selesai:</span>
                <strong id="dtl-dates"></strong>
            </div>
            <div>
                <span class="text-muted" style="display:block; font-size:11px;">Durasi &amp; Jam Lembur:</span>
                <strong id="dtl-duration"></strong>
            </div>
        </div>

        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:12px; margin-bottom:12px;">
            <div class="text-muted" style="font-size:11px; margin-bottom:4px; font-weight:600;">ALASAN PENGAJUAN:</div>
            <div id="dtl-reason" style="font-size:13px; line-height:1.5; color:#1e293b;"></div>
        </div>

        <div id="dtl-cancel-box" style="display:none; background:#fef2f2; border:1px solid #fecaca; border-radius:6px; padding:12px; margin-bottom:12px;">
            <div style="font-size:11px; margin-bottom:4px; font-weight:700; color:#991b1b;">ALASAN PEMBATALAN:</div>
            <div id="dtl-cancel-reason" style="font-size:13px; color:#7f1d1d;"></div>
        </div>

        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:12px; margin-bottom:12px; font-size:12.5px;">
            <div class="text-muted" style="font-size:11px; margin-bottom:8px; font-weight:600;">OTORISASI ATASAN &amp; VERIFIKASI HRD:</div>
            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap:8px;">
                <div>Diajukan Oleh: <strong id="dtl-creator"></strong></div>
                <div>Waktu Pengajuan: <strong id="dtl-created-at"></strong></div>
                <div>Nama Penyetuju / Pemroses: <strong id="dtl-approver"></strong></div>
                <div>Waktu Keputusan: <strong id="dtl-decided-at"></strong></div>
                <div style="grid-column: 1 / -1;">Status Verifikasi HRD: <strong id="dtl-hr-status"></strong></div>
            </div>
            <div style="margin-top:8px; padding-top:8px; border-top:1px dashed #cbd5e1;">
                Catatan Persetujuan / Penolakan: <span id="dtl-decision-notes" style="font-style:italic; color:#334155;"></span>
            </div>
        </div>

        <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:6px; padding:12px; margin-bottom:16px; font-size:12px;">
            <div class="text-muted" style="font-size:11px; margin-bottom:6px; font-weight:600;">TANGGAL &amp; RIWAYAT AKTIVITAS:</div>
            <ul id="dtl-activity-list" style="margin:0; padding-left:18px; color:#334155; line-height:1.6;"></ul>
        </div>

        <div style="display:flex; justify-content:flex-end;">
            <button type="button" id="btn-close-detail-footer" class="btn btn-secondary btn-sm">Tutup</button>
        </div>
    </div>
</div>

<!-- Modal Pembatalan Pengajuan -->
<div id="modal-cancel-request" class="modal" style="display:none; position:fixed; z-index:9999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5); align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:90%; max-width:500px; padding:25px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2);">
        <h3 style="margin-top:0; color:#dc2626;">Pembatalan Pengajuan Cuti / Lembur</h3>
        <p style="font-size:14px; color:#475569; line-height:1.6;">
            Batalkan pengajuan <strong id="cancel-req-num"></strong> untuk karyawan <strong id="cancel-emp-name"></strong>?
        </p>
        <div id="cancel-rollback-notice" style="display:none; background:#fef2f2; border:1px solid #fecaca; border-radius:6px; padding:12px; margin-bottom:15px; font-size:13px; color:#991b1b;">
            ⚠️ <strong>Pemulihan Otomatis Data Presensi:</strong><br>
            Pengajuan ini berstatus <strong>Disetujui</strong>. Pembatalan akan otomatis mengembalikan sinkronisasi presensi harian karyawan (menghapus status cuti atau mengurangkan jam lembur yang telah tercatat).
        </div>
        <form action="index.php?page=hr_payroll/leave_overtime" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action_cancel_request" value="1">
            <input type="hidden" name="request_id" id="cancel-req-id" value="">
            
            <div class="form-group" style="margin-bottom:15px;">
                <label style="font-size:12px; font-weight:600;">Alasan Pembatalan *</label>
                <input type="text" name="cancel_reason" placeholder="Misal: Salah jadwal / Dibatalkan oleh yang bersangkutan" required>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
                <button type="button" class="btn btn-secondary" onclick="closeCancelModal()">Batal</button>
                <button type="submit" class="btn btn-danger">Ya, Batalkan Pengajuan</button>
            </div>
        </form>
    </div>
</div>

<script>
function openDetailModal(data) {
    if (!data) return;
    document.getElementById('dtl-req-number').textContent = data.request_number || '-';

    const typeEl = document.getElementById('dtl-req-type');
    if (data.request_type === 'cuti') {
        typeEl.textContent = 'Cuti';
        typeEl.style.background = '#e0f2fe';
        typeEl.style.color = '#0369a1';
    } else if (data.request_type === 'izin') {
        typeEl.textContent = 'Izin';
        typeEl.style.background = '#ede9fe';
        typeEl.style.color = '#6d28d9';
    } else {
        typeEl.textContent = 'Lembur (SPKL)';
        typeEl.style.background = '#fef3c7';
        typeEl.style.color = '#b45309';
    }

    document.getElementById('dtl-req-status').innerHTML = data.status_badge || '';

    const paidBadge = document.getElementById('dtl-paid-badge');
    paidBadge.textContent = data.is_paid_label || 'Berbayar';
    if ((data.is_paid_label || '').indexOf('Tidak') !== -1) {
        paidBadge.style.background = '#fee2e2';
        paidBadge.style.color = '#991b1b';
    } else {
        paidBadge.style.background = '#dcfce7';
        paidBadge.style.color = '#166534';
    }

    document.getElementById('dtl-emp-name').textContent = data.employee_name || '-';
    document.getElementById('dtl-emp-code').textContent = 'NIK: ' + (data.employee_code || '-');
    document.getElementById('dtl-dept-pos').textContent = (data.department || '-') + ' — ' + (data.position || '-');

    if (data.request_type === 'cuti' || data.request_type === 'izin') {
        const range = (data.start_date || '-') + (data.end_date && data.end_date !== data.start_date ? ' s/d ' + data.end_date : '');
        document.getElementById('dtl-dates').textContent = range;
        document.getElementById('dtl-duration').textContent = (data.duration_days || 1) + ' hari (Jam lembur: ' + (Number(data.hours) > 0 ? data.hours + ' jam' : '0 jam') + ')';
    } else {
        document.getElementById('dtl-dates').textContent = data.start_date || '-';
        document.getElementById('dtl-duration').textContent = (data.hours || 0) + ' jam lembur';
    }

    document.getElementById('dtl-reason').textContent = data.reason || '-';
    document.getElementById('dtl-creator').textContent = data.creator_name || '-';
    document.getElementById('dtl-created-at').textContent = data.created_at || '-';
    document.getElementById('dtl-approver').textContent = data.approver_name || '-';
    document.getElementById('dtl-decided-at').textContent = data.decided_at || '-';
    document.getElementById('dtl-hr-status').textContent = data.hr_status || '-';
    document.getElementById('dtl-decision-notes').textContent = data.decision_notes || '-';

    const cancelBox = document.getElementById('dtl-cancel-box');
    const cancelReasonEl = document.getElementById('dtl-cancel-reason');
    if (data.status === 'cancelled' || (data.cancel_reason && data.cancel_reason !== '-')) {
        cancelBox.style.display = 'block';
        cancelReasonEl.textContent = data.cancel_reason && data.cancel_reason !== '-' ? data.cancel_reason : (data.decision_notes || 'Dibatalkan');
    } else {
        cancelBox.style.display = 'none';
        cancelReasonEl.textContent = '';
    }

    const actList = document.getElementById('dtl-activity-list');
    actList.innerHTML = '';
    const acts = Array.isArray(data.activities) ? data.activities : [];
    if (acts.length === 0) {
        const li = document.createElement('li');
        li.textContent = 'Belum ada catatan aktivitas.';
        actList.appendChild(li);
    } else {
        acts.forEach(function(a) {
            const li = document.createElement('li');
            const strong = document.createElement('strong');
            strong.textContent = (a.time || '-') + ' (' + (a.actor || 'Sistem') + '): ';
            li.appendChild(strong);
            li.appendChild(document.createTextNode(a.desc || ''));
            actList.appendChild(li);
        });
    }

    const modal = document.getElementById('modal-detail-request');
    if (modal) modal.style.display = 'flex';
}

function closeDetailModal() {
    const modal = document.getElementById('modal-detail-request');
    if (modal) modal.style.display = 'none';
}

function openCancelModal(id, reqNum, empName, status, reqType) {
    document.getElementById('cancel-req-id').value = id;
    document.getElementById('cancel-req-num').textContent = reqNum;
    document.getElementById('cancel-emp-name').textContent = empName;

    const notice = document.getElementById('cancel-rollback-notice');
    if (notice) {
        notice.style.display = (status === 'approved') ? 'block' : 'none';
    }

    const modal = document.getElementById('modal-cancel-request');
    if (modal) modal.style.display = 'flex';
}

function closeCancelModal() {
    const modal = document.getElementById('modal-cancel-request');
    if (modal) modal.style.display = 'none';
}

document.addEventListener('DOMContentLoaded', function() {
    const dtlModal = document.getElementById('modal-detail-request');
    const canModal = document.getElementById('modal-cancel-request');
    const btnCloseX = document.getElementById('btn-close-detail-x');
    const btnCloseFooter = document.getElementById('btn-close-detail-footer');

    if (btnCloseX) btnCloseX.addEventListener('click', closeDetailModal);
    if (btnCloseFooter) btnCloseFooter.addEventListener('click', closeDetailModal);

    document.addEventListener('click', function(e) {
        const btn = e.target.closest('.btn-detail-request');
        if (btn) {
            const raw = btn.getAttribute('data-detail');
            if (raw) {
                try {
                    openDetailModal(JSON.parse(raw));
                } catch (err) {
                    console.error('Gagal mem-parsing data detail pengajuan:', err);
                }
            }
            return;
        }
        if (dtlModal && e.target === dtlModal) {
            closeDetailModal();
        }
        if (canModal && e.target === canModal) {
            closeCancelModal();
        }
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            if (dtlModal && dtlModal.style.display === 'flex') closeDetailModal();
            if (canModal && canModal.style.display === 'flex') closeCancelModal();
        }
    });

    // Debounced Smart Search
    const searchInput = document.getElementById('smart-search-leave');
    const filterForm = document.getElementById('lo-filter-form');
    if (searchInput && filterForm) {
        let debounceTimer = null;
        let initialVal = searchInput.value;
        searchInput.addEventListener('input', function() {
            clearTimeout(debounceTimer);
            const curVal = searchInput.value;
            if (curVal === initialVal) return;
            debounceTimer = setTimeout(function() {
                filterForm.submit();
            }, 550);
        });
    }
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
