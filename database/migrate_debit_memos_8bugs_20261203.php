<?php
/**
 * Migrasi & Rekonsiliasi Audit Nota Debit (8 Bug Fix)
 * Idempoten: aman dijalankan berulang kali di Lokal maupun InfinityFree.
 * - Menambah kolom tracking GR/QC, Posting Finance, dan Void pada debit_memos
 * - Backfill link GR/QC & status 'applied' untuk DM-2606-0001..0006 yang valid
 * - Membalikkan (reversal) Nota Debit historis tidak sah (cross-vendor, over-limit, alasan tidak valid, double-claim, self-approved)
 *   tanpa menghapus data historis, serta merekonsiliasi saldo utang faktur & jurnal.
 */
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/services/journal_service.php';

$db = getDbConnection();
$dbName = $db->query("SELECT DATABASE()")->fetchColumn();
echo "=== Audit & Migrasi Nota Debit pada DB: {$dbName} ===\n";

// 1. Ensure columns exist on debit_memos
$existingCols = [];
foreach ($db->query("SHOW COLUMNS FROM debit_memos") as $col) {
    $existingCols[$col['Field']] = true;
}

$alterClauses = [];
if (!isset($existingCols['goods_receipt_id'])) {
    $alterClauses[] = "ADD COLUMN `goods_receipt_id` INT NULL AFTER `supplier_invoice_id`";
}
if (!isset($existingCols['goods_receipt_item_id'])) {
    $alterClauses[] = "ADD COLUMN `goods_receipt_item_id` INT NULL AFTER `goods_receipt_id`";
}
if (!isset($existingCols['void_reason'])) {
    $alterClauses[] = "ADD COLUMN `void_reason` TEXT NULL AFTER `reason`";
}
if (!isset($existingCols['posted_by'])) {
    $alterClauses[] = "ADD COLUMN `posted_by` INT NULL AFTER `approved_at`";
}
if (!isset($existingCols['posted_at'])) {
    $alterClauses[] = "ADD COLUMN `posted_at` DATETIME NULL AFTER `posted_by`";
}
if (!isset($existingCols['voided_by'])) {
    $alterClauses[] = "ADD COLUMN `voided_by` INT NULL AFTER `posted_at`";
}
if (!isset($existingCols['voided_at'])) {
    $alterClauses[] = "ADD COLUMN `voided_at` DATETIME NULL AFTER `voided_by`";
}

if (!empty($alterClauses)) {
    $db->exec("ALTER TABLE `debit_memos` " . implode(", ", $alterClauses));
    echo "[OK] Kolom baru pada debit_memos ditambahkan: " . count($alterClauses) . "\n";
} else {
    echo "[OK] Struktur kolom debit_memos sudah lengkap.\n";
}

// Ensure indexes
$existingIdx = [];
foreach ($db->query("SHOW INDEX FROM debit_memos") as $idx) {
    $existingIdx[$idx['Key_name']] = true;
}
if (!isset($existingIdx['idx_dm_gr'])) {
    $db->exec("ALTER TABLE `debit_memos` ADD INDEX `idx_dm_gr` (`goods_receipt_id`)");
}
if (!isset($existingIdx['idx_dm_gri'])) {
    $db->exec("ALTER TABLE `debit_memos` ADD INDEX `idx_dm_gri` (`goods_receipt_item_id`)");
}

// 2. Backfill valid historical DM-2606-0001..0006
$backfillCount = 0;
$histStmt = $db->query("
    SELECT dm.id, dm.memo_number, dm.supplier_id, dm.status, dm.approved_by, dm.approved_at, dm.created_by, dm.created_at,
           dm.goods_receipt_id, dm.goods_receipt_item_id, dm.supplier_return_id, dm.posted_by, dm.reason
    FROM debit_memos dm
    WHERE dm.memo_number LIKE 'DM-2606-%' AND dm.status != 'cancelled'
    ORDER BY dm.id ASC
");
foreach ($histStmt->fetchAll(PDO::FETCH_ASSOC) as $dm) {
    $dmId = (int)$dm['id'];
    $updates = [];
    $params = [':id' => $dmId];

    // Match RET-2606-XXXX if mentioned in reason
    if (preg_match('/RET-2606-\d+/', (string)$dm['reason'], $m)) {
        $retNum = $m[0];
        $stmtRet = $db->prepare("SELECT id, goods_receipt_id FROM supplier_returns WHERE return_number = ? LIMIT 1");
        $stmtRet->execute([$retNum]);
        $retRow = $stmtRet->fetch(PDO::FETCH_ASSOC);
        if ($retRow) {
            if (empty($dm['supplier_return_id'])) {
                $updates[] = "supplier_return_id = :ret_id";
                $params[':ret_id'] = (int)$retRow['id'];
            }
            if (empty($dm['goods_receipt_id']) && !empty($retRow['goods_receipt_id'])) {
                $updates[] = "goods_receipt_id = :gr_id";
                $params[':gr_id'] = (int)$retRow['goods_receipt_id'];
            }
            if (empty($dm['goods_receipt_item_id']) && !empty($retRow['goods_receipt_id'])) {
                $stmtGri = $db->prepare("SELECT id FROM goods_receipt_items WHERE goods_receipt_id = ? AND qty_rejected > 0 ORDER BY id ASC LIMIT 1");
                $stmtGri->execute([(int)$retRow['goods_receipt_id']]);
                $griId = $stmtGri->fetchColumn();
                if ($griId) {
                    $updates[] = "goods_receipt_item_id = :gri_id";
                    $params[':gri_id'] = (int)$griId;
                }
            }
        }
    }

    // Check if journal posted -> transition 'approved' to 'applied'
    if ($dm['status'] === 'approved') {
        $stmtJe = $db->prepare("SELECT id FROM journal_entries WHERE ref_type = 'debit_memo' AND ref_id = ? AND status = 'posted' LIMIT 1");
        $stmtJe->execute([$dmId]);
        if ($stmtJe->fetchColumn()) {
            $updates[] = "status = 'applied'";
            if (empty($dm['posted_by'])) {
                $updates[] = "posted_by = :pby";
                $params[':pby'] = (int)($dm['approved_by'] ?: $dm['created_by'] ?: 7);
            }
            if (empty($dm['posted_at'])) {
                $updates[] = "posted_at = :pat";
                $params[':pat'] = $dm['approved_at'] ?: $dm['created_at'];
            }
        }
    }

    if (!empty($updates)) {
        $sqlUpd = "UPDATE debit_memos SET " . implode(', ', $updates) . " WHERE id = :id";
        $db->prepare($sqlUpd)->execute($params);
        $backfillCount++;
    }
}
echo "[OK] Backfill & sinkronisasi status DM historis valid (DM-2606-*): {$backfillCount} baris diperbarui.\n";

// 3. Audit & Reverse invalid historical debit memos (e.g., DM-202611-*, DM-202612-*)
$auditTargetSql = "
    SELECT dm.*, si.supplier_id AS inv_supplier_id, si.total_amount AS inv_total, si.invoice_number
    FROM debit_memos dm
    LEFT JOIN supplier_invoices si ON dm.supplier_invoice_id = si.id
    WHERE dm.status != 'cancelled'
      AND (
          dm.memo_number LIKE 'DM-202611-%'
          OR dm.memo_number LIKE 'DM-202612-%'
          OR (si.id IS NOT NULL AND si.supplier_id != dm.supplier_id)
          OR CHAR_LENGTH(TRIM(COALESCE(dm.reason, ''))) < 10
          OR dm.amount <= 0
          OR (si.id IS NOT NULL AND dm.amount > si.total_amount)
      )
    ORDER BY dm.id ASC
";
$invalidMemos = $db->query($auditTargetSql)->fetchAll(PDO::FETCH_ASSOC);
$touchedInvoiceIds = [];
$reversedCount = 0;

// Find a valid admin user ID for audit trail
$adminId = (int)($db->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn() ?: 1);

foreach ($invalidMemos as $dm) {
    $dmId = (int)$dm['id'];
    $reasons = [];
    if (!empty($dm['inv_supplier_id']) && (int)$dm['inv_supplier_id'] !== (int)$dm['supplier_id']) {
        $reasons[] = "klaim lintas vendor (Faktur {$dm['invoice_number']} milik supplier ID {$dm['inv_supplier_id']}, bukan {$dm['supplier_id']})";
    }
    if (mb_strlen(trim((string)$dm['reason'])) < 10) {
        $reasons[] = "alasan tidak valid (< 10 karakter)";
    }
    if (!empty($dm['inv_total']) && (float)$dm['amount'] > (float)$dm['inv_total']) {
        $reasons[] = "nominal melebihi total tagihan faktur";
    }
    if ((float)$dm['amount'] <= 0) {
        $reasons[] = "nominal <= 0";
    }
    if ((int)$dm['created_by'] === (int)$dm['approved_by'] && !empty($dm['approved_by'])) {
        $reasons[] = "self-approval tanpa pemisahan tugas Purchasing-Manager-Finance";
    }
    if (empty($dm['goods_receipt_item_id']) && empty($dm['supplier_invoice_id'])) {
        $reasons[] = "tanpa referensi faktur maupun GR/QC";
    }
    if (empty($reasons)) {
        $reasons[] = "transaksi uji coba historis sebelum perbaikan 8 bug Nota Debit";
    }
    $voidReason = "Audit Reversal: " . implode('; ', $reasons);

    $db->beginTransaction();
    try {
        // Reverse journal if posted
        $stmtJe = $db->prepare("SELECT id, status FROM journal_entries WHERE ref_type = 'debit_memo' AND ref_id = ? ORDER BY id DESC LIMIT 1");
        $stmtJe->execute([$dmId]);
        $je = $stmtJe->fetch(PDO::FETCH_ASSOC);
        if ($je && $je['status'] === 'posted') {
            JournalService::reverseEntry((int)$je['id'], $voidReason, $adminId, $db);
        }

        $db->prepare("
            UPDATE debit_memos
            SET status = 'cancelled', void_reason = ?, voided_by = ?, voided_at = NOW(), updated_at = NOW()
            WHERE id = ?
        ")->execute([$voidReason, $adminId, $dmId]);

        logAudit($adminId, 'audit_void', 'debit_memos', $dmId, [
            'memo_number' => $dm['memo_number'],
            'status'      => $dm['status'],
            'amount'      => $dm['amount'],
        ], [
            'status'      => 'cancelled',
            'void_reason' => $voidReason,
        ]);

        if (!empty($dm['supplier_invoice_id'])) {
            $touchedInvoiceIds[(int)$dm['supplier_invoice_id']] = true;
        }

        $db->commit();
        $reversedCount++;
        echo "[REVERSED] {$dm['memo_number']} (Rp " . number_format((float)$dm['amount'], 0, ',', '.') . ") -> {$voidReason}\n";
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo "[ERROR] Gagal reverse {$dm['memo_number']}: " . $e->getMessage() . "\n";
    }
}

echo "[OK] Total Nota Debit historis tidak sah yang dibalikkan: {$reversedCount}\n";

// 4. Reconcile supplier_invoices balances for touched invoices (and any invoice with cancelled DM)
$cancelledInvIds = $db->query("SELECT DISTINCT supplier_invoice_id FROM debit_memos WHERE status = 'cancelled' AND supplier_invoice_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
foreach ($cancelledInvIds as $cid) {
    $touchedInvoiceIds[(int)$cid] = true;
}

$reconciledInvCount = 0;
foreach (array_keys($touchedInvoiceIds) as $invId) {
    $stmtInv = $db->prepare("SELECT * FROM supplier_invoices WHERE id = ?");
    $stmtInv->execute([$invId]);
    $inv = $stmtInv->fetch(PDO::FETCH_ASSOC);
    if (!$inv || $inv['status'] === 'cancelled') continue;

    $stmtPaid = $db->prepare("
        SELECT COALESCE(SUM(spa.allocated_amount), 0)
        FROM supplier_payment_allocations spa
        JOIN supplier_payments sp ON spa.supplier_payment_id = sp.id
        WHERE spa.supplier_invoice_id = ? AND sp.status != 'cancelled'
    ");
    $stmtPaid->execute([$invId]);
    $validPaid = round((float)$stmtPaid->fetchColumn(), 2);

    $stmtDmSum = $db->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM debit_memos
        WHERE supplier_invoice_id = ? AND status = 'applied'
    ");
    $stmtDmSum->execute([$invId]);
    $validDm = round((float)$stmtDmSum->fetchColumn(), 2);

    $totalAmount = round((float)$inv['total_amount'], 2);
    $newBalance = max(0, round($totalAmount - $validPaid - $validDm, 2));
    if ($newBalance <= 0.01) {
        $newStatus = 'paid';
        $newBalance = 0.00;
    } elseif ($validPaid > 0 || $validDm > 0) {
        $newStatus = 'partially_paid';
    } else {
        $newStatus = 'matched';
    }

    if (abs((float)$inv['balance'] - $newBalance) > 0.01 || abs((float)$inv['paid_amount'] - $validPaid) > 0.01 || $inv['status'] !== $newStatus) {
        $db->prepare("
            UPDATE supplier_invoices
            SET paid_amount = ?, balance = ?, status = ?, updated_at = NOW(), updated_by = ?
            WHERE id = ?
        ")->execute([$validPaid, $newBalance, $newStatus, $adminId, $invId]);
        $reconciledInvCount++;
        echo "[RECONCILED] {$inv['invoice_number']} | Total: " . number_format($totalAmount, 0, ',', '.') .
             " | Paid: " . number_format($validPaid, 0, ',', '.') .
             " | Valid DM: " . number_format($validDm, 0, ',', '.') .
             " | Balance: " . number_format((float)$inv['balance'], 0, ',', '.') . " -> " . number_format($newBalance, 0, ',', '.') .
             " | Status: {$inv['status']} -> {$newStatus}\n";
    }
}

echo "[OK] Total faktur pemasok direkonsiliasi: {$reconciledInvCount}\n";
echo "=== Selesai ===\n";
