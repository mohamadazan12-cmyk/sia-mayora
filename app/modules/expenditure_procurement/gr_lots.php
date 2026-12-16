<?php
/** Lot tracking for accepted goods receipt lines. Called inside the receipt transaction. */

function lockGoodsReceiptBalances(PDO $db, int $warehouseId, array $itemIds): void {
    $itemIds = array_unique(array_map('intval', $itemIds));
    sort($itemIds, SORT_NUMERIC);
    foreach ($itemIds as $itemId) {
        InventoryService::getBalanceForUpdate($itemId, $warehouseId, $db);
    }
}

function recordGoodsReceiptLot(PDO $db, array $receipt, array $line, float $acceptedQty, ?int $qcId = null): void {
    $expiryDate = $line['expiry_date'] ?? null;
    if ($acceptedQty <= 0 || trim((string)($line['batch_number'] ?? '')) === '' || !$expiryDate || $expiryDate === '0000-00-00') {
        return;
    }

    // Use the receipt date for the required batch date if manufacture date is unknown.
    // Keep even expired lots in the lot ledger so their physical stock is not treated as untracked.
    $stmt = $db->prepare("
        INSERT INTO product_batches
        (batch_number, item_id, warehouse_id, supplier_id, goods_receipt_id, goods_receipt_item_id,
         mfg_date, expiry_date, initial_qty, current_qty, status, qc_inspection_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? < CURDATE(), 'expired', 'passed'), ?)
    ");
    $stmt->execute([
        'GR-LINE-' . $line['id'], $line['item_id'], $receipt['warehouse_id'], $receipt['supplier_id'],
        $receipt['id'], $line['id'], ($line['mfg_date'] ?? null) ?: $receipt['receipt_date'], $expiryDate,
        $acceptedQty, $acceptedQty, $expiryDate, $qcId,
    ]);
}

function reverseGoodsReceiptLot(PDO $db, int $lineId): void {
    $stmt = $db->prepare("
        SELECT pb.id, pb.current_qty, pb.initial_qty
        FROM goods_receipt_items gri
        JOIN goods_receipts gr ON gr.id = gri.goods_receipt_id
        JOIN product_batches pb ON pb.goods_receipt_item_id = gri.id OR (
            pb.goods_receipt_item_id IS NULL AND pb.goods_receipt_id = gr.id
            AND pb.item_id = gri.item_id AND pb.warehouse_id = gr.warehouse_id
            AND pb.batch_number = gri.batch_number
        )
        WHERE gri.id = ? ORDER BY pb.goods_receipt_item_id IS NULL LIMIT 1 FOR UPDATE
    ");
    $stmt->execute([$lineId]);
    $batch = $stmt->fetch();
    if (!$batch) {
        return;
    }
    if ((float)$batch['current_qty'] < (float)$batch['initial_qty']) {
        throw new RuntimeException('Penerimaan Barang tidak dapat dibatalkan karena sebagian stok lot sudah digunakan.');
    }
    $db->prepare('UPDATE product_batches SET current_qty = 0, updated_at = NOW() WHERE id = ?')->execute([$batch['id']]);
}
