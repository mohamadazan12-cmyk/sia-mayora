<?php
/**
 * Modul Laporan & Audit: Buku Jurnal Umum & Buku Besar Akun (General Journal & Ledger)
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Sesuai Acuan Desain: Buku Besar & Riwayat Jurnal (Produksi).png & Buku Besar - Tab View (Produksi).png
 */

$pageTitle = 'Buku Jurnal Umum & Buku Besar Akun';
$breadcrumbCategory = 'Laporan & Audit';

$db = getDbConnection();
$user = currentUser();

$activeTab = $_GET['tab'] ?? 'journal';
$detailId  = (int)($_GET['detail_id'] ?? 0);
$editId    = (int)($_GET['edit_id'] ?? 0);

$isFinanceJournalRole = hasRole(['Finance/Treasury', 'finance', 'akuntansi', 'Administrator', 'admin']);
$isManagerJournalRole = hasRole(['Supervisor/Manajer', 'Supervisor / Manajer', 'manajer', 'manager', 'Administrator', 'admin']);

if (!function_exists('getManualJournalWorkflowState')) {
    function getManualJournalWorkflowState(PDO $db, int $journalId): array {
        $stmt = $db->prepare("
            SELECT a.*, u.full_name AS actor_name
            FROM approvals a
            LEFT JOIN users u ON a.approved_by = u.id
            WHERE a.entity_type = 'manual_journal' AND a.entity_id = :id
            ORDER BY a.id ASC
        ");
        $stmt->execute([':id' => $journalId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $wf = [
            'state' => 'draft',
            'submitted_by' => null,
            'submitted_by_name' => null,
            'submitted_at' => null,
            'decided_by' => null,
            'decided_by_name' => null,
            'decided_at' => null,
            'reason' => null,
        ];
        foreach ($rows as $r) {
            if ($r['decision'] === 'pending') {
                $wf['state'] = 'pending';
                $wf['submitted_by'] = $r['approved_by'] ? (int)$r['approved_by'] : null;
                $wf['submitted_by_name'] = $r['actor_name'] ?: null;
                $wf['submitted_at'] = $r['created_at'];
                $wf['decided_by'] = null;
                $wf['decided_by_name'] = null;
                $wf['decided_at'] = null;
                $wf['reason'] = $r['reason'];
            } elseif ($r['decision'] === 'approved') {
                $wf['state'] = 'approved';
                $wf['decided_by'] = $r['approved_by'] ? (int)$r['approved_by'] : null;
                $wf['decided_by_name'] = $r['actor_name'] ?: null;
                $wf['decided_at'] = $r['decided_at'] ?: $r['created_at'];
                $wf['reason'] = $r['reason'];
            } elseif ($r['decision'] === 'rejected') {
                $wf['state'] = 'rejected';
                $wf['decided_by'] = $r['approved_by'] ? (int)$r['approved_by'] : null;
                $wf['decided_by_name'] = $r['actor_name'] ?: null;
                $wf['decided_at'] = $r['decided_at'] ?: $r['created_at'];
                $wf['reason'] = $r['reason'];
            }
        }
        return $wf;
    }
}

// ==============================================================
// POST HANDLERS: MANUAL JOURNAL WORKFLOW & REVERSAL
// ==============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    requireCsrf();
    $postAction = $_POST['action'];

    // 1. Create Manual Journal Draft (Finance / Admin only)
    if ($postAction === 'create_manual_draft') {
        if (!$isFinanceJournalRole) {
            setFlash('error', 'Akses ditolak: Hanya Finance/Akuntansi yang berwenang membuat jurnal manual.');
            header('Location: index.php?page=reports/journals&tab=journal');
            exit;
        }
        $subToken = trim((string)($_POST['submission_token'] ?? ''));
        if ($subToken !== '') {
            if (!isset($_SESSION['used_manual_jnl_tokens'])) $_SESSION['used_manual_jnl_tokens'] = [];
            if (in_array($subToken, $_SESSION['used_manual_jnl_tokens'], true)) {
                setFlash('warning', 'Pengiriman ganda terdeteksi dan dicegah.');
                header('Location: index.php?page=reports/journals&tab=journal');
                exit;
            }
        }

        $entryDate   = trim((string)($_POST['entry_date'] ?? ''));
        $refNumber   = trim((string)($_POST['ref_number'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $submitNow   = ($_POST['submit_mode'] ?? 'draft') === 'submit';

        $accIds    = $_POST['account_id'] ?? [];
        $lineDescs = $_POST['line_description'] ?? [];
        $debits    = $_POST['debit'] ?? [];
        $credits   = $_POST['credit'] ?? [];

        $rawLines = [];
        $maxLen = max(count($accIds), count($debits), count($credits));
        for ($i = 0; $i < $maxLen; $i++) {
            $aid = (int)($accIds[$i] ?? 0);
            $dr  = trim((string)($debits[$i] ?? '0'));
            $cr  = trim((string)($credits[$i] ?? '0'));
            $ld  = trim((string)($lineDescs[$i] ?? ''));
            if ($aid === 0 && (float)$dr == 0 && (float)$cr == 0 && $ld === '') {
                continue;
            }
            $rawLines[] = [
                'account_id'  => $aid,
                'description' => $ld,
                'debit'       => $dr === '' ? 0 : $dr,
                'credit'      => $cr === '' ? 0 : $cr,
            ];
        }

        try {
            if ($description === '') {
                throw new InvalidArgumentException('Keterangan / memo jurnal wajib diisi.');
            }
            $db->beginTransaction();
            $validDate = JournalService::validateEntryDateAndPeriod($entryDate, $db);
            $validated = JournalService::validateManualLines($rawLines, $db);

            // Prevent accidental duplicate manual journal within 15 seconds
            $stmtDup = $db->prepare("
                SELECT id FROM journal_entries
                WHERE ref_type = 'manual_journal' AND entry_date = :ed AND description = :ds
                  AND ABS(total_debit - :td) <= 0.01 AND created_by = :cb
                  AND created_at >= DATE_SUB(NOW(), INTERVAL 15 SECOND)
                LIMIT 1
            ");
            $stmtDup->execute([
                ':ed' => $validDate,
                ':ds' => $description,
                ':td' => $validated['total_debit'],
                ':cb' => $user['id'],
            ]);
            if ($stmtDup->fetchColumn()) {
                throw new Exception('Duplikasi jurnal terdeteksi: jurnal identik baru saja disimpan.');
            }

            $newId = (int)JournalService::createEntry(
                $validDate,
                'manual_journal',
                null,
                $refNumber !== '' ? $refNumber : null,
                $description,
                $validated['lines'],
                $user['id'],
                false, // Always Draft first!
                $db
            );

            $stmtNum = $db->prepare("SELECT entry_number FROM journal_entries WHERE id = :id");
            $stmtNum->execute([':id' => $newId]);
            $entryNum = (string)$stmtNum->fetchColumn();

            if ($submitNow) {
                $appId = ApprovalService::submit('manual_journal', $newId, $entryNum, 'Pengajuan persetujuan jurnal manual oleh Finance', $db);
                $db->prepare("UPDATE approvals SET approved_by = :uid WHERE id = :aid")->execute([':uid' => $user['id'], ':aid' => $appId]);
                logAudit($user['id'], 'submit_manual_journal', 'journal_entries', $newId, null, ['entry_number' => $entryNum]);
                if (class_exists('NotificationService')) {
                    NotificationService::create('manajer', 'Pengajuan Jurnal Manual: ' . $entryNum, "Finance mengajukan jurnal manual {$entryNum} sebesar Rp " . number_format($validated['total_debit'], 0, ',', '.'), 'info', 'accounting', 'index.php?page=reports/journals&detail_id=' . $newId, 'manual_journal', $newId);
                }
            }

            if ($subToken !== '') {
                $_SESSION['used_manual_jnl_tokens'][] = $subToken;
                if (count($_SESSION['used_manual_jnl_tokens']) > 30) array_shift($_SESSION['used_manual_jnl_tokens']);
            }

            $db->commit();
            setFlash('success', $submitNow
                ? "Jurnal manual {$entryNum} berhasil disimpan & diajukan ke Manager untuk persetujuan."
                : "Draft jurnal manual {$entryNum} berhasil disimpan (belum memengaruhi Buku Besar).");
            header('Location: index.php?page=reports/journals&detail_id=' . $newId);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', 'Gagal menyimpan jurnal manual: ' . $e->getMessage());
            header('Location: index.php?page=reports/journals&tab=journal');
            exit;
        }
    }

    // 2. Update Draft Manual Journal (Finance / Admin only, strictly draft & not pending)
    if ($postAction === 'update_manual_draft') {
        if (!$isFinanceJournalRole) {
            setFlash('error', 'Akses ditolak: Hanya Finance/Akuntansi yang dapat mengedit draft jurnal.');
            header('Location: index.php?page=reports/journals&tab=journal');
            exit;
        }
        $journalId   = (int)($_POST['journal_id'] ?? 0);
        $entryDate   = trim((string)($_POST['entry_date'] ?? ''));
        $refNumber   = trim((string)($_POST['ref_number'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $accIds      = $_POST['account_id'] ?? [];
        $lineDescs   = $_POST['line_description'] ?? [];
        $debits      = $_POST['debit'] ?? [];
        $credits     = $_POST['credit'] ?? [];

        $rawLines = [];
        $maxLen = max(count($accIds), count($debits), count($credits));
        for ($i = 0; $i < $maxLen; $i++) {
            $aid = (int)($accIds[$i] ?? 0);
            $dr  = trim((string)($debits[$i] ?? '0'));
            $cr  = trim((string)($credits[$i] ?? '0'));
            $ld  = trim((string)($lineDescs[$i] ?? ''));
            if ($aid === 0 && (float)$dr == 0 && (float)$cr == 0 && $ld === '') continue;
            $rawLines[] = ['account_id' => $aid, 'description' => $ld, 'debit' => $dr === '' ? 0 : $dr, 'credit' => $cr === '' ? 0 : $cr];
        }

        try {
            if ($description === '') throw new InvalidArgumentException('Keterangan jurnal wajib diisi.');
            $db->beginTransaction();
            $wf = getManualJournalWorkflowState($db, $journalId);
            if ($wf['state'] === 'pending') {
                throw new Exception('Jurnal sedang menunggu approval Manager dan tidak dapat diedit.');
            }
            JournalService::updateDraftEntry($journalId, $entryDate, $refNumber !== '' ? $refNumber : null, $description, $rawLines, $user['id'], $db);
            $db->commit();
            setFlash('success', 'Draft jurnal manual berhasil diperbarui.');
            header('Location: index.php?page=reports/journals&detail_id=' . $journalId);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', 'Gagal memperbarui draft jurnal: ' . $e->getMessage());
            header('Location: index.php?page=reports/journals&detail_id=' . $journalId);
            exit;
        }
    }

    // 3. Submit Draft Manual Journal for Manager Approval (Finance / Admin only)
    if ($postAction === 'submit_manual_journal') {
        if (!$isFinanceJournalRole) {
            setFlash('error', 'Akses ditolak: Hanya Finance/Akuntansi yang berwenang mengajukan jurnal.');
            header('Location: index.php?page=reports/journals&tab=journal');
            exit;
        }
        $journalId = (int)($_POST['journal_id'] ?? 0);
        try {
            $db->beginTransaction();
            $stmt = $db->prepare("SELECT * FROM journal_entries WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $journalId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$entry || $entry['status'] !== 'draft') {
                throw new Exception('Hanya jurnal berstatus DRAFT yang dapat diajukan.');
            }
            $wf = getManualJournalWorkflowState($db, $journalId);
            if ($wf['state'] === 'pending') {
                throw new Exception('Jurnal ini sudah berstatus Menunggu Approval Manager.');
            }
            JournalService::validateEntryDateAndPeriod($entry['entry_date'], $db);
            $stmtL = $db->prepare("SELECT account_id, description, debit, credit FROM journal_entry_lines WHERE journal_entry_id = :id");
            $stmtL->execute([':id' => $journalId]);
            JournalService::validateManualLines($stmtL->fetchAll(PDO::FETCH_ASSOC), $db);

            $appId = ApprovalService::submit('manual_journal', $journalId, $entry['entry_number'], 'Pengajuan approval jurnal manual oleh Finance', $db);
            $db->prepare("UPDATE approvals SET approved_by = :uid WHERE id = :aid")->execute([':uid' => $user['id'], ':aid' => $appId]);
            logAudit($user['id'], 'submit_manual_journal', 'journal_entries', $journalId, null, ['entry_number' => $entry['entry_number']]);
            if (class_exists('NotificationService')) {
                NotificationService::create('manajer', 'Pengajuan Jurnal Manual: ' . $entry['entry_number'], "Finance mengajukan jurnal manual {$entry['entry_number']} sebesar Rp " . number_format((float)$entry['total_debit'], 0, ',', '.'), 'info', 'accounting', 'index.php?page=reports/journals&detail_id=' . $journalId, 'manual_journal', $journalId);
            }
            $db->commit();
            setFlash('success', "Jurnal {$entry['entry_number']} berhasil diajukan ke Manager.");
            header('Location: index.php?page=reports/journals&detail_id=' . $journalId);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', $e->getMessage());
            header('Location: index.php?page=reports/journals&detail_id=' . $journalId);
            exit;
        }
    }

    // 4. Approve & Post Manual Journal (Manager / Admin only, No Self-Approval)
    if ($postAction === 'approve_manual_journal') {
        if (!$isManagerJournalRole) {
            setFlash('error', 'Akses ditolak: Hanya Manager/Supervisor yang berwenang menyetujui jurnal.');
            header('Location: index.php?page=reports/journals&tab=journal');
            exit;
        }
        $journalId = (int)($_POST['journal_id'] ?? 0);
        $notes     = trim((string)($_POST['approval_notes'] ?? 'Disetujui Manager & diposting ke Buku Besar.'));
        try {
            $db->beginTransaction();
            $stmt = $db->prepare("SELECT * FROM journal_entries WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $journalId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$entry) throw new Exception('Jurnal tidak ditemukan.');
            if ($entry['status'] !== 'draft') throw new Exception('Jurnal sudah diproses sebelumnya.');

            $wf = getManualJournalWorkflowState($db, $journalId);
            if ($wf['state'] !== 'pending') {
                throw new Exception('Jurnal harus diajukan terlebih dahulu oleh Finance sebelum disetujui.');
            }
            $submitterId = $wf['submitted_by'] ?: (int)$entry['created_by'];
            if ($submitterId === (int)$user['id']) {
                throw new Exception('Pemisahan tugas (SoD): Pengaju/pembuat jurnal tidak diperbolehkan menyetujui jurnal miliknya sendiri.');
            }

            ApprovalService::approve('manual_journal', $journalId, $entry['entry_number'], $user['id'], $notes, $db);
            JournalService::postDraftEntry($journalId, $user['id'], $db);
            logAudit($user['id'], 'approve_manual_journal', 'journal_entries', $journalId, null, ['entry_number' => $entry['entry_number'], 'notes' => $notes]);
            $db->commit();
            setFlash('success', "Jurnal {$entry['entry_number']} disetujui Manager dan berhasil diposting ke Buku Besar.");
            header('Location: index.php?page=reports/journals&detail_id=' . $journalId);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', $e->getMessage());
            header('Location: index.php?page=reports/journals&detail_id=' . $journalId);
            exit;
        }
    }

    // 5. Reject Manual Journal (Manager / Admin only)
    if ($postAction === 'reject_manual_journal') {
        if (!$isManagerJournalRole) {
            setFlash('error', 'Akses ditolak: Hanya Manager/Supervisor yang berwenang menolak jurnal.');
            header('Location: index.php?page=reports/journals&tab=journal');
            exit;
        }
        $journalId = (int)($_POST['journal_id'] ?? 0);
        $reason    = trim((string)($_POST['rejection_reason'] ?? ''));
        try {
            if ($reason === '') throw new InvalidArgumentException('Alasan penolakan wajib diisi.');
            $db->beginTransaction();
            $stmt = $db->prepare("SELECT * FROM journal_entries WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $journalId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$entry || $entry['status'] !== 'draft') throw new Exception('Jurnal tidak valid untuk ditolak.');

            $wf = getManualJournalWorkflowState($db, $journalId);
            if ($wf['state'] !== 'pending') {
                throw new Exception('Hanya jurnal berstatus Menunggu Approval yang dapat ditolak.');
            }
            $submitterId = $wf['submitted_by'] ?: (int)$entry['created_by'];
            if ($submitterId === (int)$user['id']) {
                throw new Exception('Pemisahan tugas (SoD): Pengaju jurnal tidak dapat menolak pengajuan miliknya sendiri.');
            }

            ApprovalService::reject('manual_journal', $journalId, $entry['entry_number'], $user['id'], $reason, $db);
            logAudit($user['id'], 'reject_manual_journal', 'journal_entries', $journalId, null, ['entry_number' => $entry['entry_number'], 'reason' => $reason]);
            if (class_exists('NotificationService')) {
                NotificationService::create('finance', 'Jurnal Manual Ditolak: ' . $entry['entry_number'], "Manager menolak jurnal {$entry['entry_number']}: {$reason}", 'warning', 'accounting', 'index.php?page=reports/journals&detail_id=' . $journalId, 'manual_journal', $journalId);
            }
            $db->commit();
            setFlash('warning', "Jurnal {$entry['entry_number']} ditolak Manager dan dikembalikan ke Finance untuk revisi.");
            header('Location: index.php?page=reports/journals&detail_id=' . $journalId);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', $e->getMessage());
            header('Location: index.php?page=reports/journals&detail_id=' . $journalId);
            exit;
        }
    }

    // 6. Reversal Action (Finance & Manager & Admin only, posted only)
    if ($postAction === 'reverse') {
        requireRole(['Administrator', 'admin', 'Finance/Treasury', 'finance', 'Supervisor/Manajer', 'Supervisor / Manajer', 'manajer', 'manager', 'akuntansi']);
        $journalId = (int)($_POST['journal_id'] ?? 0);
        $reason = trim($_POST['reason'] ?? 'Pembalikan transaksi pembatalan/koreksi');

        if ($journalId <= 0) {
            setFlash('error', 'ID Jurnal tidak valid.');
            header('Location: index.php?page=reports/journals&tab=' . $activeTab);
            exit;
        }

        try {
            $stmtChk = $db->prepare("SELECT status FROM journal_entries WHERE id = :id");
            $stmtChk->execute([':id' => $journalId]);
            $st = $stmtChk->fetchColumn();
            if ($st !== 'posted') {
                throw new Exception('Hanya jurnal berstatus POSTED yang dapat dibalik (reversal).');
            }
            $reversalId = JournalService::reverseEntry($journalId, $reason, $user['id'], $db);
            logAudit($user['id'], 'reverse', 'journal_entries', $journalId, null, [
                'reversal_id' => $reversalId,
                'reason'      => $reason,
            ]);
            setFlash('success', 'Voucher jurnal berhasil dibalik (reversal entry berhasil dicatat).');
            header('Location: index.php?page=reports/journals&detail_id=' . $journalId);
            exit;
        } catch (Exception $e) {
            setFlash('error', 'Gagal membalik jurnal: ' . $e->getMessage());
            header('Location: index.php?page=reports/journals&tab=' . $activeTab);
            exit;
        }
    }
}

// Global Filter Variables
$startDate      = trim($_GET['start_date'] ?? date('Y-01-01'));
$endDate        = trim($_GET['end_date'] ?? date('Y-m-t'));
$refTypeFilter  = trim($_GET['ref_type'] ?? '');
$statusFilter   = trim($_GET['status'] ?? '');
$search         = trim($_GET['q'] ?? '');

// ==============================================================
// 1. DATA UNTUK TAB 1: JURNAL UMUM (GENERAL JOURNAL ENTRIES)
// ==============================================================
$where = ["1=1"];
$params = [];

if ($startDate !== '') {
    $where[] = "je.entry_date >= :start_date";
    $params[':start_date'] = $startDate;
}
if ($endDate !== '') {
    $where[] = "je.entry_date <= :end_date";
    $params[':end_date'] = $endDate;
}
if ($refTypeFilter !== '') {
    $where[] = "je.ref_type = :ref_type";
    $params[':ref_type'] = $refTypeFilter;
}
if ($statusFilter !== '') {
    $where[] = "je.status = :status";
    $params[':status'] = $statusFilter;
}
if ($search !== '') {
    $where[] = "(je.entry_number LIKE :q OR je.ref_number LIKE :q OR je.description LIKE :q)";
    $params[':q'] = "%{$search}%";
}

$whereSql = implode(' AND ', $where);

// Handle CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $stmtExport = $db->prepare("
        SELECT je.entry_number, je.entry_date, je.ref_type, je.ref_number, je.description AS header_desc,
               je.status, a.code AS account_code, a.name AS account_name,
               jel.description AS line_desc, jel.debit, jel.credit
        FROM journal_entries je
        JOIN journal_entry_lines jel ON je.id = jel.journal_entry_id
        JOIN accounts a ON jel.account_id = a.id
        WHERE {$whereSql}
        ORDER BY je.entry_date DESC, je.id DESC, jel.id ASC
    ");
    $stmtExport->execute($params);
    $rows = $stmtExport->fetchAll();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=jurnal_umum_' . date('Ymd_His') . '.csv');

    $fp = fopen('php://output', 'w');
    fprintf($fp, chr(0xEF).chr(0xBB).chr(0xBF));

    fputcsv($fp, ['No. Jurnal', 'Tanggal', 'Tipe Referensi', 'No. Referensi', 'Keterangan Jurnal', 'Status', 'Kode Akun', 'Nama Akun', 'Keterangan Baris', 'Debit', 'Kredit']);

    foreach ($rows as $r) {
        fputcsv($fp, [
            $r['entry_number'],
            formatDate($r['entry_date']),
            $r['ref_type'],
            $r['ref_number'] ?: '-',
            $r['header_desc'],
            strtoupper($r['status']),
            $r['account_code'],
            $r['account_name'],
            $r['line_desc'],
            $r['debit'],
            $r['credit']
        ]);
    }
    fclose($fp);
    exit;
}

// Summary Metrics Jurnal Umum
$stmtMetrics = $db->prepare("
    SELECT 
        COUNT(DISTINCT je.id) AS total_entries,
        COALESCE(SUM(je.total_debit), 0) AS total_debit,
        COALESCE(SUM(je.total_credit), 0) AS total_credit
    FROM journal_entries je
    WHERE {$whereSql}
");
$stmtMetrics->execute($params);
$metrics = $stmtMetrics->fetch();

$totalDebitSum  = (float)$metrics['total_debit'];
$totalCreditSum = (float)$metrics['total_credit'];
$isBalanced     = (abs($totalDebitSum - $totalCreditSum) <= 0.01);

// Pagination Tab 1
$stmtCount = $db->prepare("SELECT COUNT(DISTINCT je.id) FROM journal_entries je WHERE {$whereSql}");
$stmtCount->execute($params);
$totalRows = (int)$stmtCount->fetchColumn();

$currentPage = max(1, (int)($_GET['p'] ?? 1));
$perPage = 10;
$pagination = paginate($totalRows, $currentPage, $perPage);

// Fetch Journal Headers
$stmtHeaders = $db->prepare("
    SELECT je.*, u.full_name AS creator_name, p_u.full_name AS poster_name
    FROM journal_entries je
    LEFT JOIN users u ON je.created_by = u.id
    LEFT JOIN users p_u ON je.posted_by = p_u.id
    WHERE {$whereSql}
    ORDER BY je.entry_date DESC, je.id DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) {
    $stmtHeaders->bindValue($k, $v);
}
$stmtHeaders->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
$stmtHeaders->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
$stmtHeaders->execute();
$journals = $stmtHeaders->fetchAll();

// Fetch lines for current page vouchers
$journalIds = array_column($journals, 'id');
$journalLinesMap = [];

if (!empty($journalIds)) {
    $inPlaceholders = implode(',', array_fill(0, count($journalIds), '?'));
    $stmtLines = $db->prepare("
        SELECT jel.*, a.code AS account_code, a.name AS account_name, a.type AS account_type
        FROM journal_entry_lines jel
        JOIN accounts a ON jel.account_id = a.id
        WHERE jel.journal_entry_id IN ({$inPlaceholders})
        ORDER BY jel.journal_entry_id ASC, jel.id ASC
    ");
    $stmtLines->execute($journalIds);
    $allLines = $stmtLines->fetchAll();

    foreach ($allLines as $line) {
        $journalLinesMap[$line['journal_entry_id']][] = $line;
    }
}

// Distinct ref types for filter
$refTypes = $db->query("SELECT DISTINCT ref_type FROM journal_entries WHERE ref_type IS NOT NULL AND ref_type != '' ORDER BY ref_type ASC")->fetchAll(PDO::FETCH_COLUMN);

// ==============================================================
// 2. DATA UNTUK TAB 2: BUKU BESAR T-ACCOUNT (GENERAL LEDGER)
// ==============================================================
$allAccounts = $db->query("SELECT id, code, name, type FROM accounts WHERE is_active = 1 ORDER BY code ASC")->fetchAll();

$selectedAccId = (int)($_GET['account_id'] ?? 0);
if ($selectedAccId <= 0) {
    // Default ke akun Barang Dalam Proses (WIP 1-1320) atau Bahan Baku (1-1310)
    foreach ($allAccounts as $acc) {
        if ($acc['code'] === '1-1320') {
            $selectedAccId = (int)$acc['id'];
            break;
        }
    }
    if ($selectedAccId <= 0 && !empty($allAccounts)) {
        $selectedAccId = (int)$allAccounts[0]['id'];
    }
}

$activeAccount = null;
$ledgerLines = [];
$totalMutasiDebit = 0.0;
$totalMutasiCredit = 0.0;
$endingBalance = 0.0;

if ($selectedAccId > 0) {
    foreach ($allAccounts as $acc) {
        if ($acc['id'] == $selectedAccId) {
            $activeAccount = $acc;
            break;
        }
    }

    if ($activeAccount) {
        $stmtLedger = $db->prepare("
            SELECT jel.*, je.entry_number, je.entry_date, je.ref_type, je.ref_number, je.description AS header_desc,
                   je.status AS entry_status, u.full_name AS creator_name
            FROM journal_entry_lines jel
            JOIN journal_entries je ON jel.journal_entry_id = je.id
            LEFT JOIN users u ON je.created_by = u.id
            WHERE jel.account_id = :acc_id AND je.status = 'posted'
              AND je.entry_date >= :sdate AND je.entry_date <= :edate
            ORDER BY je.entry_date ASC, je.id ASC, jel.id ASC
        ");
        $stmtLedger->execute([
            ':acc_id' => $selectedAccId,
            ':sdate'  => $startDate,
            ':edate'  => $endDate,
        ]);
        $rawLines = $stmtLedger->fetchAll();

        $runningBal = 0.0;
        $isDebitNormal = in_array($activeAccount['type'], ['asset', 'expense']);

        foreach ($rawLines as $row) {
            $dr = (float)$row['debit'];
            $cr = (float)$row['credit'];
            $totalMutasiDebit += $dr;
            $totalMutasiCredit += $cr;

            if ($isDebitNormal) {
                $runningBal += ($dr - $cr);
            } else {
                $runningBal += ($cr - $dr);
            }

            $row['running_balance'] = $runningBal;
            $ledgerLines[] = $row;
        }

        $endingBalance = $runningBal;
    }
}

// ==============================================================
// 3. DATA UNTUK TAB 3: NERACA SALDO (TRIAL BALANCE - POSTED ONLY)
// ==============================================================
$trialBalanceRows = [];
$tbTotalMutasiDr = 0.0;
$tbTotalMutasiCr = 0.0;
$tbTotalSaldoDr  = 0.0;
$tbTotalSaldoCr  = 0.0;

if ($activeTab === 'trial_balance') {
    $stmtTb = $db->prepare("
        SELECT a.id, a.code, a.name, a.type,
               COALESCE(SUM(CASE WHEN je.status = 'posted' AND je.entry_date >= :sdate AND je.entry_date <= :edate THEN jel.debit ELSE 0 END), 0) AS sum_dr,
               COALESCE(SUM(CASE WHEN je.status = 'posted' AND je.entry_date >= :sdate2 AND je.entry_date <= :edate2 THEN jel.credit ELSE 0 END), 0) AS sum_cr
        FROM accounts a
        LEFT JOIN journal_entry_lines jel ON a.id = jel.account_id
        LEFT JOIN journal_entries je ON jel.journal_entry_id = je.id
        WHERE a.is_active = 1
        GROUP BY a.id, a.code, a.name, a.type
        HAVING sum_dr > 0 OR sum_cr > 0
        ORDER BY a.code ASC
    ");
    $stmtTb->execute([
        ':sdate'  => $startDate,
        ':edate'  => $endDate,
        ':sdate2' => $startDate,
        ':edate2' => $endDate,
    ]);
    foreach ($stmtTb->fetchAll(PDO::FETCH_ASSOC) as $tb) {
        $dr = (float)$tb['sum_dr'];
        $cr = (float)$tb['sum_cr'];
        $net = $dr - $cr;
        $saldoDr = $net > 0 ? $net : 0.0;
        $saldoCr = $net < 0 ? abs($net) : 0.0;
        $tb['sum_dr'] = $dr;
        $tb['sum_cr'] = $cr;
        $tb['saldo_dr'] = $saldoDr;
        $tb['saldo_cr'] = $saldoCr;
        $tbTotalMutasiDr += $dr;
        $tbTotalMutasiCr += $cr;
        $tbTotalSaldoDr  += $saldoDr;
        $tbTotalSaldoCr  += $saldoCr;
        $trialBalanceRows[] = $tb;
    }
}

// ==============================================================
// 4. WORKFLOW MAP & DETAIL / EDIT DRAFT MANUAL JURNAL
// ==============================================================
$manualWfMap = [];
foreach ($journals as $jv) {
    $manualWfMap[$jv['id']] = getManualJournalWorkflowState($db, (int)$jv['id']);
}

$nextEntryNumberPreview = JournalService::previewNextEntryNumber(date('Y-m-d'), $db);
$manualSubmissionToken  = bin2hex(random_bytes(12));

$focusId = $detailId > 0 ? $detailId : $editId;
$focusJournal = null;
$focusLines = [];
$focusWf = null;
if ($focusId > 0) {
    $stmtFj = $db->prepare("
        SELECT je.*, u.full_name AS creator_name, p_u.full_name AS poster_name
        FROM journal_entries je
        LEFT JOIN users u ON je.created_by = u.id
        LEFT JOIN users p_u ON je.posted_by = p_u.id
        WHERE je.id = :id
    ");
    $stmtFj->execute([':id' => $focusId]);
    $focusJournal = $stmtFj->fetch(PDO::FETCH_ASSOC);
    if ($focusJournal) {
        $stmtFl = $db->prepare("
            SELECT jel.*, a.code AS account_code, a.name AS account_name
            FROM journal_entry_lines jel
            JOIN accounts a ON jel.account_id = a.id
            WHERE jel.journal_entry_id = :id
            ORDER BY jel.id ASC
        ");
        $stmtFl->execute([':id' => $focusId]);
        $focusLines = $stmtFl->fetchAll(PDO::FETCH_ASSOC);
        $focusWf = getManualJournalWorkflowState($db, $focusId);
    }
}

include __DIR__ . '/../../includes/header.php';
?>

<style>
.tab-nav-container {
    display: flex;
    gap: 8px;
    border-bottom: 2px solid #e2e8f0;
    margin-bottom: 24px;
}
.tab-nav-item {
    padding: 10px 18px;
    font-size: 13.5px;
    font-weight: 700;
    color: #64748b;
    text-decoration: none;
    border-bottom: 2px solid transparent;
    margin-bottom: -2px;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    transition: all 0.15s ease;
}
.tab-nav-item:hover { color: #EE2726; }
.tab-nav-item.active { color: #EE2726; border-bottom-color: #EE2726; }

.ledger-summary-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    margin-bottom: 20px;
}
@media (max-width: 900px) {
    .ledger-summary-grid { grid-template-columns: repeat(2, 1fr); }
}
.ledger-summary-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 14px 18px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
}
@media print {
    .sidebar, header.top, .page-actions, .tab-nav-container, .no-print { display: none !important; }
    .main { margin-left: 0 !important; padding: 0 !important; }
}
</style>

<!-- Header & Actions -->
<div class="page-header" style="margin-bottom: 18px;">
    <div>
        <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
            Buku Besar &amp; Riwayat Jurnal
        </h1>
        <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
            Pencatatan akuntansi double-entry otomatis &amp; jurnal manual internal, Buku Besar, dan Neraca Saldo
        </div>
    </div>
    <div class="page-actions no-print" style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php if ($isFinanceJournalRole): ?>
            <button type="button" class="btn btn-primary" onclick="openManualJournalModal();" style="background: #EE2726; border-color: #EE2726; font-size: 13px; font-weight: 700;">
                + Tambah Jurnal
            </button>
        <?php endif; ?>
        <a href="index.php?page=production/hpp_summary" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
            &laquo; Dashboard HPP
        </a>
        <a href="index.php?page=reports/journals&export=csv<?= $startDate ? '&start_date='.$startDate : '' ?><?= $endDate ? '&end_date='.$endDate : '' ?><?= $refTypeFilter ? '&ref_type='.$refTypeFilter : '' ?><?= $statusFilter ? '&status='.$statusFilter : '' ?><?= $search ? '&q='.urlencode($search) : '' ?>" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
            Ekspor Jurnal (CSV)
        </a>
    </div>
</div>

<?php if ($focusJournal): ?>
    <?php
    $fjStatus = $focusJournal['status'];
    $fjWfState = $focusWf['state'] ?? 'draft';
    $fjIsManual = ($focusJournal['ref_type'] === 'manual_journal');
    $fjSubmitterId = ($focusWf['submitted_by'] ?? null) ?: (int)$focusJournal['created_by'];
    $fjIsSelfSubmitter = ($fjSubmitterId === (int)$user['id']);
    $fjCanEditDraft = $isFinanceJournalRole && $fjStatus === 'draft' && $fjWfState !== 'pending';
    ?>
    <div class="card mb-4" style="border-radius: 10px; overflow: hidden; box-shadow: 0 2px 6px rgba(0,0,0,0.06);">
        <div class="card-header" style="background: #f8fafc; padding: 14px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
            <div>
                <span style="font-family: monospace; font-weight: 800; font-size: 16px; color: #0284c7;"><?= e($focusJournal['entry_number']) ?></span>
                <span style="margin-left: 10px; font-size: 13px; color: #475569;">Tanggal: <strong><?= formatDate($focusJournal['entry_date']) ?></strong></span>
                <span style="margin-left: 8px;" class="badge badge-secondary"><?= e(strtoupper(str_replace('_', ' ', $focusJournal['ref_type'] ?: 'manual'))) ?></span>
                <?php if ($fjStatus === 'draft' && $fjWfState === 'pending'): ?>
                    <span class="badge" style="background:#dbeafe; color:#1d4ed8; font-weight:700; margin-left:6px;">Menunggu Approval Manager</span>
                <?php elseif ($fjStatus === 'draft' && $fjWfState === 'rejected'): ?>
                    <span class="badge" style="background:#fee2e2; color:#b91c1c; font-weight:700; margin-left:6px;">Ditolak Manager (Revisi)</span>
                <?php else: ?>
                    <span style="margin-left:6px;"><?= getStatusBadge($fjStatus) ?></span>
                <?php endif; ?>
            </div>
            <div class="no-print" style="display: flex; gap: 8px; flex-wrap: wrap;">
                <a href="index.php?page=reports/journals&tab=journal" class="btn btn-secondary btn-sm">&laquo; Daftar Jurnal</a>
                <button type="button" class="btn btn-secondary btn-sm" onclick="window.print();">Cetak Voucher (PDF)</button>
                <?php if ($fjCanEditDraft && $editId <= 0): ?>
                    <a href="index.php?page=reports/journals&edit_id=<?= $focusJournal['id'] ?>" class="btn btn-secondary btn-sm">Edit Draft</a>
                    <form action="index.php?page=reports/journals" method="POST" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="submit_manual_journal">
                        <input type="hidden" name="journal_id" value="<?= $focusJournal['id'] ?>">
                        <button type="submit" class="btn btn-primary btn-sm" style="background:#EE2726; border-color:#EE2726;">Ajukan ke Manager</button>
                    </form>
                <?php endif; ?>
                <?php if ($isManagerJournalRole && $fjStatus === 'draft' && $fjWfState === 'pending' && !$fjIsSelfSubmitter): ?>
                    <form action="index.php?page=reports/journals" method="POST" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="approve_manual_journal">
                        <input type="hidden" name="journal_id" value="<?= $focusJournal['id'] ?>">
                        <button type="submit" class="btn btn-primary btn-sm" style="background:#15803d; border-color:#15803d;">✓ Setujui &amp; Posting</button>
                    </form>
                    <button type="button" class="btn btn-danger btn-sm" onclick="document.getElementById('modalRejectManualJnl').style.display='flex';">✗ Tolak</button>
                <?php endif; ?>
                <?php if ($fjStatus === 'posted' && ($isFinanceJournalRole || $isManagerJournalRole)): ?>
                    <button type="button" class="btn btn-danger btn-sm" onclick="document.getElementById('modalReverseFocusJnl').style.display='flex';">↺ Void / Reversal</button>
                <?php endif; ?>
            </div>
        </div>

        <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; background: #fff; font-size: 13px;">
            <div><strong>Referensi:</strong> <?= e($focusJournal['ref_number'] ?: '-') ?> &nbsp;|&nbsp; <strong>Keterangan:</strong> <?= e($focusJournal['description']) ?></div>
            <div style="margin-top: 6px; color: #64748b; font-size: 12px;">
                Dibuat oleh: <strong><?= e($focusJournal['creator_name'] ?: 'Sistem') ?></strong> (<?= formatDateTime($focusJournal['created_at']) ?>)
                <?php if (!empty($focusWf['submitted_by_name'])): ?>
                    &bull; Diajukan: <strong><?= e($focusWf['submitted_by_name']) ?></strong> (<?= formatDateTime($focusWf['submitted_at']) ?>)
                <?php endif; ?>
                <?php if (!empty($focusWf['decided_by_name'])): ?>
                    &bull; <?= $fjWfState === 'rejected' ? 'Ditolak' : 'Disetujui' ?>: <strong><?= e($focusWf['decided_by_name']) ?></strong> (<?= formatDateTime($focusWf['decided_at']) ?>)
                <?php endif; ?>
                <?php if (!empty($focusJournal['poster_name'])): ?>
                    &bull; Diposting: <strong><?= e($focusJournal['poster_name']) ?></strong> (<?= formatDateTime($focusJournal['posted_at']) ?>)
                <?php endif; ?>
            </div>
            <?php if ($fjWfState === 'rejected' && !empty($focusWf['reason'])): ?>
                <div style="margin-top: 8px; padding: 8px 12px; background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; border-radius: 6px;">
                    <strong>Alasan Penolakan Manager:</strong> <?= e($focusWf['reason']) ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($editId > 0 && $fjCanEditDraft): ?>
            <!-- Form Edit Draft -->
            <form action="index.php?page=reports/journals" method="POST" style="padding: 20px;" id="formEditDraftJournal">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_manual_draft">
                <input type="hidden" name="journal_id" value="<?= $focusJournal['id'] ?>">
                <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label class="form-label required">Tanggal Jurnal</label>
                        <input type="date" name="entry_date" class="form-control" value="<?= e($focusJournal['entry_date']) ?>" required>
                    </div>
                    <div>
                        <label class="form-label">No. Referensi</label>
                        <input type="text" name="ref_number" class="form-control" value="<?= e($focusJournal['ref_number'] ?? '') ?>" placeholder="Opsional">
                    </div>
                    <div>
                        <label class="form-label required">Keterangan / Memo</label>
                        <input type="text" name="description" class="form-control" value="<?= e($focusJournal['description']) ?>" required>
                    </div>
                </div>
                <table class="table" style="font-size: 13px;" id="editDraftLinesTable">
                    <thead>
                        <tr style="background:#f8fafc;">
                            <th>Akun COA</th>
                            <th>Keterangan Baris</th>
                            <th style="width:150px;">Debit (Rp)</th>
                            <th style="width:150px;">Kredit (Rp)</th>
                            <th style="width:60px;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($focusLines as $fl): ?>
                            <tr class="jnl-row">
                                <td>
                                    <select name="account_id[]" class="form-control" required>
                                        <option value="">-- Pilih Akun COA --</option>
                                        <?php foreach ($allAccounts as $acc): ?>
                                            <option value="<?= $acc['id'] ?>" <?= (int)$fl['account_id'] === (int)$acc['id'] ? 'selected' : '' ?>>
                                                [<?= e($acc['code']) ?>] <?= e($acc['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td><input type="text" name="line_description[]" class="form-control" value="<?= e($fl['description'] ?? '') ?>"></td>
                                <td><input type="number" step="0.01" min="0" name="debit[]" class="form-control text-right jnl-dr" value="<?= (float)$fl['debit'] ?>" oninput="recalcTableTotals('editDraftLinesTable','editDrTot','editCrTot','editDiff')"></td>
                                <td><input type="number" step="0.01" min="0" name="credit[]" class="form-control text-right jnl-cr" value="<?= (float)$fl['credit'] ?>" oninput="recalcTableTotals('editDraftLinesTable','editDrTot','editCrTot','editDiff')"></td>
                                <td><button type="button" class="btn btn-danger btn-sm" onclick="removeJnlRow(this,'editDraftLinesTable','editDrTot','editCrTot','editDiff')">&times;</button></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-top:12px;">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="addJnlRow('editDraftLinesTable','editDrTot','editCrTot','editDiff')">+ Tambah Baris</button>
                    <div style="font-size:13px; font-weight:700;">
                        Debit: <span id="editDrTot">Rp <?= number_format((float)$focusJournal['total_debit'], 2, ',', '.') ?></span> &nbsp;|&nbsp;
                        Kredit: <span id="editCrTot">Rp <?= number_format((float)$focusJournal['total_credit'], 2, ',', '.') ?></span> &nbsp;|&nbsp;
                        Selisih: <span id="editDiff">Rp 0,00</span>
                    </div>
                    <button type="submit" class="btn btn-primary" style="background:#EE2726; border-color:#EE2726;">Simpan Perubahan Draft</button>
                </div>
            </form>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table" style="margin-bottom: 0; font-size: 13px;">
                    <thead>
                        <tr style="background: #f8fafc;">
                            <th style="padding: 10px 14px;">Kode Akun</th>
                            <th style="padding: 10px 14px;">Nama Akun</th>
                            <th style="padding: 10px 14px;">Keterangan Baris</th>
                            <th class="text-right" style="padding: 10px 14px;">Debit (Dr)</th>
                            <th class="text-right" style="padding: 10px 14px;">Kredit (Cr)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($focusLines as $fl): ?>
                            <tr>
                                <td style="font-family:monospace; font-weight:600; padding:10px 14px;"><?= e($fl['account_code']) ?></td>
                                <td style="padding:10px 14px;"><?= e($fl['account_name']) ?></td>
                                <td style="padding:10px 14px; color:#64748b;"><?= e($fl['description'] ?: '-') ?></td>
                                <td class="text-right" style="padding:10px 14px;"><?= (float)$fl['debit'] > 0 ? formatRupiah($fl['debit']) : '-' ?></td>
                                <td class="text-right" style="padding:10px 14px;"><?= (float)$fl['credit'] > 0 ? formatRupiah($fl['credit']) : '-' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr style="background:#f8fafc; font-weight:700; border-top:2px solid #e2e8f0;">
                            <td colspan="3" class="text-right" style="padding:10px 14px;">TOTAL:</td>
                            <td class="text-right" style="padding:10px 14px;"><?= formatRupiah((float)$focusJournal['total_debit']) ?></td>
                            <td class="text-right" style="padding:10px 14px;"><?= formatRupiah((float)$focusJournal['total_credit']) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- Modal Reject Manual Journal -->
    <div id="modalRejectManualJnl" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.5); align-items:center; justify-content:center; padding:16px;">
        <div style="background:#fff; border-radius:10px; max-width:460px; width:100%; overflow:hidden;">
            <div style="background:#fef2f2; padding:14px 18px; border-bottom:1px solid #fecaca; display:flex; justify-content:space-between;">
                <h5 style="margin:0; font-size:15px; font-weight:700; color:#991b1b;">Tolak Jurnal Manual</h5>
                <button type="button" onclick="document.getElementById('modalRejectManualJnl').style.display='none';" style="background:none; border:none; font-size:20px; cursor:pointer;">&times;</button>
            </div>
            <form action="index.php?page=reports/journals" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reject_manual_journal">
                <input type="hidden" name="journal_id" value="<?= $focusJournal['id'] ?>">
                <div style="padding:18px;">
                    <label class="form-label required">Alasan Penolakan</label>
                    <textarea name="rejection_reason" class="form-control" rows="3" required placeholder="Jelaskan alasan penolakan untuk revisi Finance..."></textarea>
                </div>
                <div style="padding:12px 18px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('modalRejectManualJnl').style.display='none';">Batal</button>
                    <button type="submit" class="btn btn-danger btn-sm">Tolak &amp; Kembalikan ke Finance</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Reverse Focus Journal -->
    <div id="modalReverseFocusJnl" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.5); align-items:center; justify-content:center; padding:16px;">
        <div style="background:#fff; border-radius:10px; max-width:460px; width:100%; overflow:hidden;">
            <div style="background:#fef2f2; padding:14px 18px; border-bottom:1px solid #fecaca; display:flex; justify-content:space-between;">
                <h5 style="margin:0; font-size:15px; font-weight:700; color:#991b1b;">Void / Reversal Jurnal Posted</h5>
                <button type="button" onclick="document.getElementById('modalReverseFocusJnl').style.display='none';" style="background:none; border:none; font-size:20px; cursor:pointer;">&times;</button>
            </div>
            <form action="index.php?page=reports/journals" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reverse">
                <input type="hidden" name="journal_id" value="<?= $focusJournal['id'] ?>">
                <div style="padding:18px;">
                    <label class="form-label required">Alasan Pembalikan / Void</label>
                    <input type="text" name="reason" class="form-control" required placeholder="Contoh: Koreksi kesalahan posting akun">
                </div>
                <div style="padding:12px 18px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('modalReverseFocusJnl').style.display='none';">Batal</button>
                    <button type="submit" class="btn btn-danger btn-sm">Proses Reversal</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<!-- Kartu KPI Ringkasan Double-Entry -->
<div class="metrics-grid mb-4 no-print" style="grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));">
    <div class="metric-card">
        <div class="metric-value"><?= formatNumber($metrics['total_entries'] ?? 0, 0) ?> Voucher</div>
        <div class="metric-label">Jumlah Dokumen Jurnal</div>
    </div>
    <div class="metric-card">
        <div class="metric-value" style="color:#0284c7;"><?= formatRupiah($totalDebitSum) ?></div>
        <div class="metric-label">Total Debit Terakumulasi</div>
    </div>
    <div class="metric-card">
        <div class="metric-value" style="color:#0284c7;"><?= formatRupiah($totalCreditSum) ?></div>
        <div class="metric-label">Total Kredit Terakumulasi</div>
    </div>
    <div class="metric-card" style="border: <?= $isBalanced ? '1px solid #bbf7d0; background:#f0fdf4;' : '1px solid #fecaca; background:#fef2f2;' ?>">
        <div class="metric-value" style="color: <?= $isBalanced ? '#16a34a' : '#dc2626' ?>;">
            <?= $isBalanced ? '✓ BERIMBANG' : '✗ TIDAK SEIMBANG' ?>
        </div>
        <div class="metric-label">
            <?= $isBalanced ? 'Double-Entry Terverifikasi Pas' : 'Selisih: ' . formatRupiah(abs($totalDebitSum - $totalCreditSum)) ?>
        </div>
    </div>
</div>

<!-- Tab Navigation Bar -->
<div class="tab-nav-container no-print">
    <a href="index.php?page=reports/journals&tab=journal<?= $startDate ? '&start_date='.$startDate : '' ?><?= $endDate ? '&end_date='.$endDate : '' ?>" class="tab-nav-item <?= $activeTab === 'journal' ? 'active' : '' ?>">
        Daftar Jurnal Umum (General Journal)
        <span style="font-size: 11px; background: #e2e8f0; color: #334155; padding: 2px 7px; border-radius: 9999px;">
            <?= count($journals) ?>
        </span>
    </a>
    <a href="index.php?page=reports/journals&tab=ledger<?= $startDate ? '&start_date='.$startDate : '' ?><?= $endDate ? '&end_date='.$endDate : '' ?>" class="tab-nav-item <?= $activeTab === 'ledger' ? 'active' : '' ?>">
        Buku Besar Akun (General Ledger T-Account)
    </a>
    <a href="index.php?page=reports/journals&tab=trial_balance<?= $startDate ? '&start_date='.$startDate : '' ?><?= $endDate ? '&end_date='.$endDate : '' ?>" class="tab-nav-item <?= $activeTab === 'trial_balance' ? 'active' : '' ?>">
        Neraca Saldo (Trial Balance)
    </a>
</div>

<!-- ============================================================== -->
<!-- TAB 1: DAFTAR JURNAL UMUM (VOUCHERS DOUBLE-ENTRY)             -->
<!-- ============================================================== -->
<?php if ($activeTab === 'journal'): ?>

    <!-- Filter Bar -->
    <div class="card mb-4" style="border-radius: 8px;">
        <div style="padding: 14px 18px;">
            <form action="index.php" method="GET" class="filter-bar" style="margin-bottom:0; display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                <input type="hidden" name="page" value="reports/journals">
                <input type="hidden" name="tab" value="journal">

                <div class="filter-group">
                    <input type="text" name="q" value="<?= e($search) ?>" placeholder="Cari No. Jurnal / Memo / Ref..." style="min-width:200px; font-size:13px;">
                </div>

                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Dari:</label>
                    <input type="date" name="start_date" value="<?= e($startDate) ?>" style="font-size:13px;">
                </div>

                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Sampai:</label>
                    <input type="date" name="end_date" value="<?= e($endDate) ?>" style="font-size:13px;">
                </div>

                <div class="filter-group">
                    <select name="ref_type" style="font-size:13px;">
                        <option value="">-- Semua Siklus / Ref --</option>
                        <?php foreach ($refTypes as $rt): ?>
                            <option value="<?= e($rt) ?>" <?= $refTypeFilter === $rt ? 'selected' : '' ?>>
                                <?= e(strtoupper(str_replace('_', ' ', $rt))) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <select name="status" style="font-size:13px;">
                        <option value="">-- Semua Status --</option>
                        <option value="posted" <?= $statusFilter === 'posted' ? 'selected' : '' ?>>Posted</option>
                        <option value="draft" <?= $statusFilter === 'draft' ? 'selected' : '' ?>>Draft</option>
                        <option value="reversed" <?= $statusFilter === 'reversed' ? 'selected' : '' ?>>Reversed</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-secondary btn-sm" style="font-size:12.5px;">Saring Data</button>

                <?php if ($search !== '' || $refTypeFilter !== '' || $statusFilter !== '' || $startDate !== date('Y-01-01') || $endDate !== date('Y-m-t')): ?>
                    <a href="index.php?page=reports/journals&tab=journal" class="btn btn-secondary btn-sm" style="font-size:12.5px;">Reset</a>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <!-- Journal Vouchers List -->
    <?php if (empty($journals)): ?>
        <div class="card p-4 text-center" style="padding:40px; color:#94a3b8; border-radius: 8px;">
            Belum ada voucher jurnal umum yang tercatat pada rentang filter ini.
        </div>
    <?php else: ?>
        <?php foreach ($journals as $j): ?>
            <?php
            $lines = $journalLinesMap[$j['id']] ?? [];
            $headerBalanced = (abs((float)$j['total_debit'] - (float)$j['total_credit']) <= 0.01);
            ?>
            <div class="card mb-4" style="border-radius: 8px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; background:#f8fafc; padding: 12px 18px;">
                    <div>
                        <span style="font-family:monospace; font-weight:700; font-size:14.5px; color:#0284c7;"><?= e($j['entry_number']) ?></span>
                        <span style="margin-left:10px; font-size:13px; color:#64748b;">Tanggal: <strong><?= formatDate($j['entry_date']) ?></strong></span>
                        <span style="margin-left:10px;" class="badge badge-secondary"><?= e(strtoupper(str_replace('_', ' ', $j['ref_type'] ?: 'Manual'))) ?></span>
                        <?php if ($j['ref_number']): ?>
                            <span style="margin-left:6px; font-family:monospace; font-size:12px; color:#475569;">Ref: <?= e($j['ref_number']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                        <?php
                        $jWf = $manualWfMap[$j['id']] ?? ['state' => 'draft', 'submitted_by' => null];
                        $jWfState = $jWf['state'];
                        $jSubId = $jWf['submitted_by'] ?: (int)$j['created_by'];
                        $jIsSelf = ($jSubId === (int)$user['id']);
                        ?>
                        <?php if ($j['status'] === 'draft' && $jWfState === 'pending'): ?>
                            <span class="badge" style="background:#dbeafe; color:#1d4ed8; font-weight:700;">Menunggu Approval Manager</span>
                        <?php elseif ($j['status'] === 'draft' && $jWfState === 'rejected'): ?>
                            <span class="badge" style="background:#fee2e2; color:#b91c1c; font-weight:700;">Ditolak Manager</span>
                        <?php else: ?>
                            <?= getStatusBadge($j['status']) ?>
                        <?php endif; ?>
                        <a href="index.php?page=reports/journals&detail_id=<?= $j['id'] ?>" class="btn btn-secondary btn-sm" style="font-size:11.5px; padding:3px 8px;">Detail / Cetak</a>
                        <?php if ($isFinanceJournalRole && $j['status'] === 'draft' && $jWfState !== 'pending'): ?>
                            <a href="index.php?page=reports/journals&edit_id=<?= $j['id'] ?>" class="btn btn-secondary btn-sm" style="font-size:11.5px; padding:3px 8px;">Edit Draft</a>
                        <?php endif; ?>
                        <?php if ($isManagerJournalRole && $j['status'] === 'draft' && $jWfState === 'pending' && !$jIsSelf): ?>
                            <form action="index.php?page=reports/journals" method="POST" style="display:inline;">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="approve_manual_journal">
                                <input type="hidden" name="journal_id" value="<?= $j['id'] ?>">
                                <button type="submit" class="btn btn-primary btn-sm" style="background:#15803d; border-color:#15803d; font-size:11.5px; padding:3px 8px;">✓ Setujui</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($j['status'] === 'posted' && ($isFinanceJournalRole || $isManagerJournalRole)): ?>
                            <button type="button" class="btn btn-danger btn-sm" onclick="openModal('modal-rev-jnl-<?= $j['id'] ?>')" style="font-size:11.5px; padding:3px 8px;">
                                ↺ Balik Jurnal
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Description -->
                <div style="padding:10px 18px; font-size:13px; color:#334155; border-bottom:1px solid #f1f5f9; background:#fff;">
                    <strong>Deskripsi / Memo:</strong> <?= e($j['description']) ?>
                    <span style="float:right; font-size:12px; color:#94a3b8;">
                        Dibuat oleh: <?= e($j['creator_name'] ?: 'Sistem') ?> &bull; <?= formatDateTime($j['created_at']) ?>
                    </span>
                </div>

                <!-- Double-entry lines table -->
                <div class="card-body" style="padding:0;">
                    <div class="table-responsive">
                        <table class="table" style="margin-bottom:0; font-size: 13px;">
                            <thead>
                                <tr style="background:#fafafa;">
                                    <th style="width:130px; padding: 10px 14px;">Kode Akun</th>
                                    <th style="width:240px; padding: 10px 14px;">Nama Akun Buku Besar</th>
                                    <th style="padding: 10px 14px;">Keterangan Baris Transaksi</th>
                                    <th style="width:160px; text-align:right; padding: 10px 14px;">Debit (Dr)</th>
                                    <th style="width:160px; text-align:right; padding: 10px 14px;">Kredit (Cr)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($lines as $ln): ?>
                                    <tr>
                                        <td style="font-family:monospace; font-weight:600; color:#1e293b; padding: 10px 14px;">
                                            <?= e($ln['account_code']) ?>
                                        </td>
                                        <td style="padding: 10px 14px;">
                                            <span style="font-weight:<?= (float)$ln['debit'] > 0 ? '600' : 'normal' ?>; padding-left:<?= (float)$ln['credit'] > 0 ? '20px' : '0' ?>;">
                                                <?= e($ln['account_name']) ?>
                                            </span>
                                        </td>
                                        <td style="font-size:12px; color:#64748b; padding: 10px 14px;">
                                            <?= e($ln['description'] ?: '-') ?>
                                        </td>
                                        <td style="text-align:right; font-weight:<?= (float)$ln['debit'] > 0 ? '600' : 'normal' ?>; padding: 10px 14px;">
                                            <?= (float)$ln['debit'] > 0 ? formatRupiah($ln['debit']) : '-' ?>
                                        </td>
                                        <td style="text-align:right; font-weight:<?= (float)$ln['credit'] > 0 ? '600' : 'normal' ?>; padding: 10px 14px;">
                                            <?= (float)$ln['credit'] > 0 ? formatRupiah($ln['credit']) : '-' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr style="background:#f8fafc; font-weight:bold; border-top:2px solid #e2e8f0;">
                                    <td colspan="3" style="text-align:right; padding: 10px 14px;">TOTAL ENTRY:</td>
                                    <td style="text-align:right; color:#1e293b; padding: 10px 14px;"><?= formatRupiah($j['total_debit']) ?></td>
                                    <td style="text-align:right; color:#1e293b; padding: 10px 14px;"><?= formatRupiah($j['total_credit']) ?></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>

        <?php if ($pagination['total_pages'] > 1): ?>
            <div class="card-footer" style="padding:15px 20px;">
                <?php
                $baseUrl = 'index.php?page=reports/journals&tab=journal' .
                    ($startDate ? '&start_date='.$startDate : '') .
                    ($endDate ? '&end_date='.$endDate : '') .
                    ($refTypeFilter ? '&ref_type='.$refTypeFilter : '') .
                    ($statusFilter ? '&status='.$statusFilter : '') .
                    ($search ? '&q='.urlencode($search) : '');
                echo renderPagination($pagination, $baseUrl);
                ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

<!-- ============================================================== -->
<!-- TAB 2: BUKU BESAR AKUN MANUFAKTUR (T-ACCOUNT LEDGER)           -->
<!-- ============================================================== -->
<?php elseif ($activeTab === 'ledger'): ?>

    <!-- Pilihan Akun Buku Besar -->
    <div class="card mb-4" style="border-radius: 8px;">
        <div class="card-header" style="background: #f8fafc; padding: 12px 18px;">
            <span class="card-title" style="font-size: 13.5px; font-weight: 700; color: #1e293b;">
                Pilih Akun Buku Besar (General Ledger Account)
            </span>
        </div>
        <div class="card-body" style="padding: 16px 18px;">
            <form action="index.php" method="GET" style="display:flex; flex-wrap:wrap; gap:12px; align-items:center; margin:0;">
                <input type="hidden" name="page" value="reports/journals">
                <input type="hidden" name="tab" value="ledger">

                <div style="flex:1; min-width:320px;">
                    <select name="account_id" class="form-control" style="font-size: 13.5px; font-weight: 600;" onchange="this.form.submit()">
                        <optgroup label="Akun Manufaktur Kunci (Produksi PT Mayora)">
                            <?php foreach ($allAccounts as $acc): ?>
                                <?php if (in_array($acc['code'], ['1-1310', '1-1320', '1-1330', '5-1000', '5-2000', '5-3000', '5-5300'])): ?>
                                    <option value="<?= $acc['id'] ?>" <?= $selectedAccId == $acc['id'] ? 'selected' : '' ?>>
                                        [<?= e($acc['code']) ?>] <?= e($acc['name']) ?> (<?= strtoupper($acc['type']) ?>)
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </optgroup>
                        <optgroup label="Seluruh Akun Buku Besar Lainnya">
                            <?php foreach ($allAccounts as $acc): ?>
                                <?php if (!in_array($acc['code'], ['1-1310', '1-1320', '1-1330', '5-1000', '5-2000', '5-3000', '5-5300'])): ?>
                                    <option value="<?= $acc['id'] ?>" <?= $selectedAccId == $acc['id'] ? 'selected' : '' ?>>
                                        [<?= e($acc['code']) ?>] <?= e($acc['name']) ?> (<?= strtoupper($acc['type']) ?>)
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </optgroup>
                    </select>
                </div>

                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Dari:</label>
                    <input type="date" name="start_date" value="<?= e($startDate) ?>" style="font-size:13px;">
                </div>

                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Sampai:</label>
                    <input type="date" name="end_date" value="<?= e($endDate) ?>" style="font-size:13px;">
                </div>

                <button type="submit" class="btn btn-secondary btn-sm" style="font-size:13px; font-weight:600;">
                    Tampilkan Mutasi
                </button>
            </form>
        </div>
    </div>

    <?php if ($activeAccount): ?>

        <!-- Kartu Ringkasan Akun Buku Besar -->
        <div class="ledger-summary-grid">
            <div class="ledger-summary-card">
                <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Kode &amp; Nama Akun</div>
                <div style="font-size: 15px; font-weight: 800; color: #0f172a; margin-top: 4px;">
                    <?= e($activeAccount['code']) ?>
                </div>
                <div style="font-size: 12px; color: #475569;"><?= e($activeAccount['name']) ?></div>
            </div>
            <div class="ledger-summary-card">
                <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Total Mutasi Debit</div>
                <div style="font-size: 17px; font-weight: 800; color: #0284c7; margin-top: 4px;">
                    <?= formatRupiah($totalMutasiDebit) ?>
                </div>
                <div style="font-size: 11px; color: #64748b;">Debet periode berjalan</div>
            </div>
            <div class="ledger-summary-card">
                <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Total Mutasi Kredit</div>
                <div style="font-size: 17px; font-weight: 800; color: #d97706; margin-top: 4px;">
                    <?= formatRupiah($totalMutasiCredit) ?>
                </div>
                <div style="font-size: 11px; color: #64748b;">Kredit periode berjalan</div>
            </div>
            <div class="ledger-summary-card" style="border-left: 4px solid #EE2726;">
                <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Saldo Akhir Berjalan</div>
                <div style="font-size: 17px; font-weight: 800; color: #EE2726; margin-top: 4px;">
                    <?= formatRupiah($endingBalance) ?>
                </div>
                <div style="font-size: 11px; color: #15803d; font-weight: 600;">Posisi Normal: <?= strtoupper($activeAccount['type']) ?></div>
            </div>
        </div>

        <!-- Tabel Mutasi T-Account Buku Besar -->
        <div class="card" style="border-radius: 8px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
            <div class="card-header" style="background: #f8fafc; padding: 12px 18px; display: flex; justify-content: space-between; align-items: center;">
                <span class="card-title" style="font-size: 14px; font-weight: 700; color: #1e293b;">
                    Lembar Mutasi Buku Besar: [<?= e($activeAccount['code']) ?>] <?= e($activeAccount['name']) ?>
                </span>
                <span style="font-size: 12px; color: #64748b;">
                    Total: <strong><?= count($ledgerLines) ?></strong> Baris Mutasi
                </span>
            </div>
            <div class="table-responsive">
                <table class="table table-striped" style="font-size: 13px; margin-bottom: 0;">
                    <thead>
                        <tr style="background: #f1f5f9;">
                            <th style="padding: 10px 14px;">Tanggal</th>
                            <th style="padding: 10px 14px;">No. Voucher Jurnal</th>
                            <th style="padding: 10px 14px;">Referensi</th>
                            <th style="padding: 10px 14px;">Keterangan / Memo Transaksi</th>
                            <th class="text-right" style="padding: 10px 14px; width: 140px;">Debit (Dr)</th>
                            <th class="text-right" style="padding: 10px 14px; width: 140px;">Kredit (Cr)</th>
                            <th class="text-right" style="padding: 10px 14px; width: 160px; color: #EE2726;">Saldo Berjalan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($ledgerLines)): ?>
                            <tr>
                                <td colspan="7" class="text-center text-muted" style="padding: 28px;">
                                    Tidak ada mutasi transaksi pada akun ini dalam rentang tanggal yang dipilih.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($ledgerLines as $row): ?>
                                <tr>
                                    <td style="padding: 10px 14px;"><?= formatDate($row['entry_date']) ?></td>
                                    <td style="padding: 10px 14px; font-family: monospace; font-weight: 700; color: #0284c7;">
                                        <?= e($row['entry_number']) ?>
                                    </td>
                                    <td style="padding: 10px 14px; font-size: 12px; color: #475569;">
                                        <span class="badge badge-secondary"><?= e(strtoupper(str_replace('_', ' ', $row['ref_type'] ?: 'Manual'))) ?></span>
                                        <?= e($row['ref_number'] ? ' ' . $row['ref_number'] : '') ?>
                                    </td>
                                    <td style="padding: 10px 14px;">
                                        <strong><?= e($row['description'] ?: $row['header_desc']) ?></strong>
                                    </td>
                                    <td class="text-right" style="padding: 10px 14px; font-weight: <?= (float)$row['debit'] > 0 ? '700' : 'normal' ?>;">
                                        <?= (float)$row['debit'] > 0 ? formatRupiah($row['debit']) : '-' ?>
                                    </td>
                                    <td class="text-right" style="padding: 10px 14px; font-weight: <?= (float)$row['credit'] > 0 ? '700' : 'normal' ?>;">
                                        <?= (float)$row['credit'] > 0 ? formatRupiah($row['credit']) : '-' ?>
                                    </td>
                                    <td class="text-right" style="padding: 10px 14px; font-weight: 800; color: #0f172a;">
                                        <?= formatRupiah($row['running_balance']) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr style="background: #f8fafc; font-weight: bold; border-top: 2px solid #e2e8f0;">
                            <td colspan="4" class="text-right" style="padding: 12px 14px;">TOTAL MUTASI &amp; SALDO AKHIR:</td>
                            <td class="text-right" style="padding: 12px 14px; color: #0284c7;"><?= formatRupiah($totalMutasiDebit) ?></td>
                            <td class="text-right" style="padding: 12px 14px; color: #d97706;"><?= formatRupiah($totalMutasiCredit) ?></td>
                            <td class="text-right" style="padding: 12px 14px; color: #EE2726; font-size: 14px;"><?= formatRupiah($endingBalance) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

    <?php endif; ?>

<?php elseif ($activeTab === 'trial_balance'): ?>
<!-- ============================================================== -->
<!-- TAB 3: NERACA SALDO (TRIAL BALANCE - POSTED ENTRIES ONLY)      -->
<!-- ============================================================== -->
    <div class="card mb-4 no-print" style="border-radius: 8px;">
        <div style="padding: 14px 18px;">
            <form action="index.php" method="GET" class="filter-bar" style="margin-bottom:0; display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                <input type="hidden" name="page" value="reports/journals">
                <input type="hidden" name="tab" value="trial_balance">
                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Dari:</label>
                    <input type="date" name="start_date" value="<?= e($startDate) ?>" style="font-size:13px;">
                </div>
                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Sampai:</label>
                    <input type="date" name="end_date" value="<?= e($endDate) ?>" style="font-size:13px;">
                </div>
                <button type="submit" class="btn btn-secondary btn-sm" style="font-size:13px; font-weight:600;">Tampilkan Neraca Saldo</button>
                <button type="button" class="btn btn-secondary btn-sm" onclick="window.print();" style="font-size:13px; font-weight:600;">Cetak Neraca Saldo (PDF)</button>
            </form>
        </div>
    </div>

    <div class="card" style="border-radius: 8px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
        <div class="card-header" style="background: #f8fafc; padding: 12px 18px; display: flex; justify-content: space-between; align-items: center;">
            <span class="card-title" style="font-size: 14px; font-weight: 700; color: #1e293b;">
                Neraca Saldo (Trial Balance) &mdash; Hanya Jurnal Berstatus POSTED
            </span>
            <span style="font-size: 12px; font-weight: 700; color: <?= abs($tbTotalSaldoDr - $tbTotalSaldoCr) <= 0.01 ? '#15803d' : '#dc2626' ?>;">
                <?= abs($tbTotalSaldoDr - $tbTotalSaldoCr) <= 0.01 ? '✓ SEIMBANG (BALANCED)' : '✗ SELISIH: ' . formatRupiah(abs($tbTotalSaldoDr - $tbTotalSaldoCr)) ?>
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-striped" style="font-size: 13px; margin-bottom: 0;">
                <thead>
                    <tr style="background: #f1f5f9;">
                        <th style="padding: 10px 14px;">Kode Akun</th>
                        <th style="padding: 10px 14px;">Nama Akun COA</th>
                        <th style="padding: 10px 14px;">Tipe</th>
                        <th class="text-right" style="padding: 10px 14px;">Mutasi Debit</th>
                        <th class="text-right" style="padding: 10px 14px;">Mutasi Kredit</th>
                        <th class="text-right" style="padding: 10px 14px;">Saldo Debit</th>
                        <th class="text-right" style="padding: 10px 14px;">Saldo Kredit</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($trialBalanceRows)): ?>
                        <tr><td colspan="7" class="text-center text-muted" style="padding: 28px;">Belum ada mutasi jurnal posted pada periode ini.</td></tr>
                    <?php else: ?>
                        <?php foreach ($trialBalanceRows as $tb): ?>
                            <tr>
                                <td style="font-family: monospace; font-weight: 600; padding: 10px 14px;"><?= e($tb['code']) ?></td>
                                <td style="padding: 10px 14px;"><?= e($tb['name']) ?></td>
                                <td style="padding: 10px 14px;"><span class="badge badge-secondary"><?= e(strtoupper($tb['type'])) ?></span></td>
                                <td class="text-right" style="padding: 10px 14px;"><?= formatRupiah($tb['sum_dr']) ?></td>
                                <td class="text-right" style="padding: 10px 14px;"><?= formatRupiah($tb['sum_cr']) ?></td>
                                <td class="text-right" style="padding: 10px 14px; font-weight: 700;"><?= $tb['saldo_dr'] > 0 ? formatRupiah($tb['saldo_dr']) : '-' ?></td>
                                <td class="text-right" style="padding: 10px 14px; font-weight: 700;"><?= $tb['saldo_cr'] > 0 ? formatRupiah($tb['saldo_cr']) : '-' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr style="background: #f8fafc; font-weight: 800; border-top: 2px solid #e2e8f0;">
                        <td colspan="3" class="text-right" style="padding: 12px 14px;">TOTAL NERACA SALDO:</td>
                        <td class="text-right" style="padding: 12px 14px; color: #0284c7;"><?= formatRupiah($tbTotalMutasiDr) ?></td>
                        <td class="text-right" style="padding: 12px 14px; color: #d97706;"><?= formatRupiah($tbTotalMutasiCr) ?></td>
                        <td class="text-right" style="padding: 12px 14px; color: #15803d;"><?= formatRupiah($tbTotalSaldoDr) ?></td>
                        <td class="text-right" style="padding: 12px 14px; color: #15803d;"><?= formatRupiah($tbTotalSaldoCr) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

<?php endif; ?>

<?php if ($isFinanceJournalRole): ?>
<!-- MODAL TAMBAH JURNAL MANUAL INTERNAL -->
<div id="modalManualJournal" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.55); align-items:center; justify-content:center; padding:16px; overflow-y:auto;">
    <div style="background:#fff; border-radius:10px; max-width:920px; width:100%; overflow:hidden; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2);">
        <div style="background:#f8fafc; padding:14px 20px; border-bottom:1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:center;">
            <div>
                <h5 style="margin:0; font-size:16px; font-weight:800; color:#0f172a;">Tambah Jurnal Umum Manual (Internal)</h5>
                <div style="font-size:12px; color:#64748b;">Disimpan sebagai Draft (belum memengaruhi Buku Besar hingga disetujui Manager)</div>
            </div>
            <button type="button" onclick="closeManualJournalModal();" style="background:none; border:none; font-size:22px; cursor:pointer; color:#64748b;">&times;</button>
        </div>
        <form action="index.php?page=reports/journals&tab=journal" method="POST" id="formCreateManualJournal">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_manual_draft">
            <input type="hidden" name="submission_token" value="<?= e($manualSubmissionToken) ?>">
            <input type="hidden" name="submit_mode" id="manualSubmitMode" value="draft">
            <div style="padding:18px 20px; max-height:75vh; overflow-y:auto;">
                <div style="display:grid; grid-template-columns: repeat(4, 1fr); gap:12px; margin-bottom:16px;">
                    <div>
                        <label class="form-label">Nomor Jurnal (Otomatis)</label>
                        <input type="text" class="form-control" value="<?= e($nextEntryNumberPreview) ?>" readonly style="background:#f1f5f9; font-family:monospace; font-weight:700;">
                    </div>
                    <div>
                        <label class="form-label required">Tanggal Jurnal</label>
                        <input type="date" name="entry_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div>
                        <label class="form-label">No. Referensi</label>
                        <input type="text" name="ref_number" class="form-control" placeholder="Mis. MEMO-001">
                    </div>
                    <div>
                        <label class="form-label required">Keterangan / Memo</label>
                        <input type="text" name="description" class="form-control" placeholder="Keterangan transaksi..." required>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table" style="font-size:13px;" id="manualLinesTable">
                        <thead>
                            <tr style="background:#f8fafc;">
                                <th style="width:34%;">Akun COA Aktif</th>
                                <th style="width:28%;">Keterangan Baris</th>
                                <th style="width:16%;">Debit (Rp)</th>
                                <th style="width:16%;">Kredit (Rp)</th>
                                <th style="width:6%;"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="jnl-row">
                                <td>
                                    <select name="account_id[]" class="form-control" required>
                                        <option value="">-- Pilih Akun COA --</option>
                                        <?php foreach ($allAccounts as $acc): ?>
                                            <option value="<?= $acc['id'] ?>">[<?= e($acc['code']) ?>] <?= e($acc['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td><input type="text" name="line_description[]" class="form-control" placeholder="Memo baris..."></td>
                                <td><input type="number" step="0.01" min="0" name="debit[]" class="form-control text-right jnl-dr" value="0" oninput="onManualAmountInput(this,'dr'); recalcTableTotals('manualLinesTable','manDrTot','manCrTot','manDiff');"></td>
                                <td><input type="number" step="0.01" min="0" name="credit[]" class="form-control text-right jnl-cr" value="0" oninput="onManualAmountInput(this,'cr'); recalcTableTotals('manualLinesTable','manDrTot','manCrTot','manDiff');"></td>
                                <td><button type="button" class="btn btn-danger btn-sm" onclick="removeJnlRow(this,'manualLinesTable','manDrTot','manCrTot','manDiff')">&times;</button></td>
                            </tr>
                            <tr class="jnl-row">
                                <td>
                                    <select name="account_id[]" class="form-control" required>
                                        <option value="">-- Pilih Akun COA --</option>
                                        <?php foreach ($allAccounts as $acc): ?>
                                            <option value="<?= $acc['id'] ?>">[<?= e($acc['code']) ?>] <?= e($acc['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td><input type="text" name="line_description[]" class="form-control" placeholder="Memo baris..."></td>
                                <td><input type="number" step="0.01" min="0" name="debit[]" class="form-control text-right jnl-dr" value="0" oninput="onManualAmountInput(this,'dr'); recalcTableTotals('manualLinesTable','manDrTot','manCrTot','manDiff');"></td>
                                <td><input type="number" step="0.01" min="0" name="credit[]" class="form-control text-right jnl-cr" value="0" oninput="onManualAmountInput(this,'cr'); recalcTableTotals('manualLinesTable','manDrTot','manCrTot','manDiff');"></td>
                                <td><button type="button" class="btn btn-danger btn-sm" onclick="removeJnlRow(this,'manualLinesTable','manDrTot','manCrTot','manDiff')">&times;</button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:10px; padding:12px 14px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px;">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="addJnlRow('manualLinesTable','manDrTot','manCrTot','manDiff')">+ Tambah Baris</button>
                    <div style="display:flex; gap:18px; font-size:13.5px; font-weight:700;">
                        <span>Total Debit: <strong id="manDrTot" style="color:#0284c7;">Rp 0,00</strong></span>
                        <span>Total Kredit: <strong id="manCrTot" style="color:#d97706;">Rp 0,00</strong></span>
                        <span>Selisih: <strong id="manDiff" style="color:#15803d;">Rp 0,00</strong></span>
                    </div>
                </div>
            </div>
            <div style="background:#f8fafc; padding:12px 20px; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn btn-secondary" onclick="closeManualJournalModal();">Batal</button>
                <button type="submit" class="btn btn-secondary" onclick="document.getElementById('manualSubmitMode').value='draft';" style="font-weight:700;">Simpan sebagai Draft</button>
                <button type="submit" class="btn btn-primary" onclick="document.getElementById('manualSubmitMode').value='submit';" style="background:#EE2726; border-color:#EE2726; font-weight:700;">Simpan &amp; Ajukan ke Manager</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
const coaOptionsHtml = `<option value="">-- Pilih Akun COA --</option><?php foreach ($allAccounts as $acc): ?><option value="<?= $acc['id'] ?>">[<?= e($acc['code']) ?>] <?= e(addslashes($acc['name'])) ?></option><?php endforeach; ?>`;

function openManualJournalModal() {
    const el = document.getElementById('modalManualJournal');
    if (el) { el.style.display = 'flex'; recalcTableTotals('manualLinesTable','manDrTot','manCrTot','manDiff'); }
}
function closeManualJournalModal() {
    const el = document.getElementById('modalManualJournal');
    if (el) el.style.display = 'none';
}
function fmtRp(val) {
    return 'Rp ' + Number(val || 0).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function onManualAmountInput(inp, side) {
    const row = inp.closest('tr');
    if (!row) return;
    const val = parseFloat(inp.value || '0');
    if (val > 0) {
        const other = row.querySelector(side === 'dr' ? '.jnl-cr' : '.jnl-dr');
        if (other && parseFloat(other.value || '0') > 0) other.value = '0';
    }
}
function recalcTableTotals(tableId, drElId, crElId, diffElId) {
    const tbl = document.getElementById(tableId);
    if (!tbl) return;
    let sumDr = 0, sumCr = 0;
    tbl.querySelectorAll('tbody tr').forEach(tr => {
        const dr = parseFloat((tr.querySelector('.jnl-dr') || {}).value || '0') || 0;
        const cr = parseFloat((tr.querySelector('.jnl-cr') || {}).value || '0') || 0;
        sumDr += dr;
        sumCr += cr;
    });
    const diff = Math.abs(sumDr - sumCr);
    const elDr = document.getElementById(drElId);
    const elCr = document.getElementById(crElId);
    const elDf = document.getElementById(diffElId);
    if (elDr) elDr.textContent = fmtRp(sumDr);
    if (elCr) elCr.textContent = fmtRp(sumCr);
    if (elDf) {
        elDf.textContent = fmtRp(diff);
        elDf.style.color = (diff <= 0.01 && sumDr > 0) ? '#15803d' : '#dc2626';
    }
}
function addJnlRow(tableId, drElId, crElId, diffElId) {
    const tbl = document.getElementById(tableId);
    if (!tbl) return;
    const tbody = tbl.querySelector('tbody');
    const tr = document.createElement('tr');
    tr.className = 'jnl-row';
    tr.innerHTML = `
        <td><select name="account_id[]" class="form-control" required>${coaOptionsHtml}</select></td>
        <td><input type="text" name="line_description[]" class="form-control" placeholder="Memo baris..."></td>
        <td><input type="number" step="0.01" min="0" name="debit[]" class="form-control text-right jnl-dr" value="0" oninput="onManualAmountInput(this,'dr'); recalcTableTotals('${tableId}','${drElId}','${crElId}','${diffElId}');"></td>
        <td><input type="number" step="0.01" min="0" name="credit[]" class="form-control text-right jnl-cr" value="0" oninput="onManualAmountInput(this,'cr'); recalcTableTotals('${tableId}','${drElId}','${crElId}','${diffElId}');"></td>
        <td><button type="button" class="btn btn-danger btn-sm" onclick="removeJnlRow(this,'${tableId}','${drElId}','${crElId}','${diffElId}')">&times;</button></td>
    `;
    tbody.appendChild(tr);
}
function removeJnlRow(btn, tableId, drElId, crElId, diffElId) {
    const tbl = document.getElementById(tableId);
    if (!tbl) return;
    const rows = tbl.querySelectorAll('tbody tr');
    if (rows.length <= 2) {
        alert('Jurnal manual minimal harus memiliki 2 baris akun.');
        return;
    }
    btn.closest('tr').remove();
    recalcTableTotals(tableId, drElId, crElId, diffElId);
}
</script>

<!-- Modals for Journal Reversal -->
<?php if (!empty($journals)): ?>
    <?php foreach ($journals as $j): ?>
        <?php if ($j['status'] === 'posted' && hasRole(['Administrator', 'admin', 'Finance/Treasury', 'finance', 'Supervisor/Manajer', 'Supervisor / Manajer', 'manajer', 'manager'])): ?>
            <div id="modal-rev-jnl-<?= $j['id'] ?>" class="modal-backdrop">
                <div class="modal-dialog modal-sm">
                    <div class="modal-header" style="background:#fee2e2;">
                        <h3 class="modal-title" style="color:#b91c1c;">↺ Konfirmasi Reversal Voucher</h3>
                        <button type="button" class="modal-close" data-modal-close>&times;</button>
                    </div>
                    <form action="index.php?page=reports/journals&tab=<?= e($activeTab) ?>" method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="reverse">
                        <input type="hidden" name="journal_id" value="<?= $j['id'] ?>">
                        <div class="modal-body">
                            <div style="background:#f8fafc; padding:10px; border-radius:6px; margin-bottom:12px; font-size:12.5px; border:1px solid #e2e8f0;">
                                No. Voucher: <strong><?= e($j['entry_number']) ?></strong><br>
                                Tanggal: <strong><?= formatDate($j['entry_date']) ?></strong><br>
                                Total Nilai: <strong style="color:#0284c7;"><?= formatRupiah((float)$j['total_debit']) ?></strong>
                            </div>
                            <p style="font-size:12px; color:#64748b; margin-bottom:12px;">
                                Jurnal pembalik otomatis akan dibuat di Buku Besar dengan posisi debit dan kredit ditukar untuk menganulir transaksi ini.
                            </p>
                            <div class="form-group mb-0">
                                <label style="font-size:12px;" class="form-label">Alasan Pembalikan / Koreksi *</label>
                                <input type="text" name="reason" class="form-control" placeholder="Contoh: Koreksi pembatalan transaksi" required>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary btn-sm" data-modal-close>Batal</button>
                            <button type="submit" class="btn btn-danger btn-sm">Proses Balik Jurnal</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
