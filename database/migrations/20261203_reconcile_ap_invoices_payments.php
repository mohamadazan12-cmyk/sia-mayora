<?php
/**
 * Migrasi Idempoten: Audit & Rekonsiliasi Utang Pemasok (AP) & Pembayaran Pemasok
 * - Menghitung ulang paid_amount, balance (tanpa clamp 0 agar over-credit terlihat), dan status pada supplier_invoices
 * - Mencatat audit trail untuk anomali historis (SP tanpa bank_ref, SP cash dengan label Bank, over-credit)
 * - Aman dijalankan berulang kali (idempoten) tanpa menggandakan koreksi atau jurnal
 */

if (PHP_SAPI !== 'cli' && !defined('ALLOW_MIGRATION_RUN')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../../app/config/database.php';

$db = getDbConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$report = [
    'invoices_checked'    => 0,
    'invoices_reconciled' => 0,
    'over_credit_count'   => 0,
    'payments_audited'    => 0,
    'details'             => [],
];

// 1. Reconcile supplier_invoices
$invoices = $db->query("
    SELECT si.id, si.invoice_number, si.total_amount, si.paid_amount, si.balance, si.status,
           COALESCE((
               SELECT SUM(spa.allocated_amount)
               FROM supplier_payment_allocations spa
               JOIN supplier_payments sp ON spa.supplier_payment_id = sp.id
               WHERE spa.supplier_invoice_id = si.id AND sp.status <> 'cancelled'
           ), 0) AS real_paid,
           COALESCE((
               SELECT SUM(dm.amount)
               FROM debit_memos dm
               WHERE dm.supplier_invoice_id = si.id AND dm.status = 'applied'
           ), 0) AS real_dm
    FROM supplier_invoices si
    ORDER BY si.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$stmtUpdateInv = $db->prepare("
    UPDATE supplier_invoices
    SET paid_amount = :paid, balance = :bal, status = :status, updated_at = NOW()
    WHERE id = :id
");

$stmtCheckAudit = $db->prepare("
    SELECT COUNT(*) FROM audit_logs
    WHERE action = :action AND entity_type = :etype AND entity_id = :eid
");
$stmtInsertAudit = $db->prepare("
    INSERT INTO audit_logs (user_id, action, entity_type, entity_id, old_values, new_values, ip_address, created_at)
    VALUES (1, :action, :etype, :eid, :oldv, :newv, '127.0.0.1', NOW())
");

$db->beginTransaction();
try {
    foreach ($invoices as $inv) {
        $report['invoices_checked']++;
        $id = (int)$inv['id'];

        if ($inv['status'] === 'cancelled') {
            continue;
        }

        $total = round((float)$inv['total_amount'], 2);
        $realPaid = round((float)$inv['real_paid'], 2);
        $realDm = round((float)$inv['real_dm'], 2);
        $newBalance = round($total - $realPaid - $realDm, 2); // Tidak di-clamp ke 0

        if ($newBalance < -0.01) {
            $report['over_credit_count']++;
        }

        $newStatus = $inv['status'];
        if (!in_array($inv['status'], ['draft', 'disputed'], true)) {
            if ($newBalance <= 0.01) {
                $newStatus = 'paid';
            } elseif ($realPaid > 0.01 || $realDm > 0.01) {
                $newStatus = 'partially_paid';
            } else {
                $newStatus = ($inv['status'] === 'verified') ? 'verified' : 'matched';
            }
        }

        $oldPaid = round((float)$inv['paid_amount'], 2);
        $oldBal  = round((float)$inv['balance'], 2);

        $diffPaid = abs($oldPaid - $realPaid) > 0.01;
        $diffBal  = abs($oldBal - $newBalance) > 0.01;
        $diffStat = ($inv['status'] !== $newStatus);

        if ($diffPaid || $diffBal || $diffStat) {
            $stmtUpdateInv->execute([
                ':paid'   => $realPaid,
                ':bal'    => $newBalance,
                ':status' => $newStatus,
                ':id'     => $id,
            ]);

            $stmtInsertAudit->execute([
                ':action' => 'reconcile_ap',
                ':etype'  => 'supplier_invoices',
                ':eid'    => $id,
                ':oldv'   => json_encode(['paid_amount' => $oldPaid, 'balance' => $oldBal, 'status' => $inv['status']]),
                ':newv'   => json_encode(['paid_amount' => $realPaid, 'debit_memo' => $realDm, 'balance' => $newBalance, 'status' => $newStatus]),
            ]);

            $report['invoices_reconciled']++;
            $report['details'][] = "{$inv['invoice_number']}: bal {$oldBal} -> {$newBalance}, paid {$oldPaid} -> {$realPaid}, status {$inv['status']} -> {$newStatus}";
        }
    }

    // 2. Audit historical supplier_payments anomalies (idempotent via audit_logs check)
    $anomalyPayments = $db->query("
        SELECT id, payment_number, payment_method, bank_name, bank_ref, status
        FROM supplier_payments
        WHERE (payment_method = 'cash' AND bank_name LIKE '%Bank%')
           OR (payment_method <> 'cash' AND (bank_ref IS NULL OR TRIM(bank_ref) = ''))
        ORDER BY id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($anomalyPayments as $ap) {
        $pid = (int)$ap['id'];
        $stmtCheckAudit->execute([
            ':action' => 'audit_historical_payment',
            ':etype'  => 'supplier_payments',
            ':eid'    => $pid,
        ]);
        if ((int)$stmtCheckAudit->fetchColumn() === 0) {
            $note = [];
            if ($ap['payment_method'] === 'cash' && stripos((string)$ap['bank_name'], 'Bank') !== false) {
                $note[] = 'Metode cash menggunakan label akun Bank';
            }
            if ($ap['payment_method'] !== 'cash' && trim((string)($ap['bank_ref'] ?? '')) === '') {
                $note[] = 'Metode non-cash tanpa nomor referensi bank';
            }
            $stmtInsertAudit->execute([
                ':action' => 'audit_historical_payment',
                ':etype'  => 'supplier_payments',
                ':eid'    => $pid,
                ':oldv'   => json_encode([
                    'payment_number' => $ap['payment_number'],
                    'payment_method' => $ap['payment_method'],
                    'bank_name'      => $ap['bank_name'],
                    'bank_ref'       => $ap['bank_ref'],
                    'status'         => $ap['status'],
                ]),
                ':newv'   => json_encode(['audit_note' => implode('; ', $note), 'preserved_without_fabrication' => true]),
            ]);
            $report['payments_audited']++;
        }
    }

    $db->commit();
} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "ERROR: " . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
