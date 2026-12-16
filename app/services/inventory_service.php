<?php
/**
 * Inventory Service
 * Manages stock balances, movements, atomic operations, and prevents negative stock.
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

require_once __DIR__ . '/../config/database.php';

class InventoryService {

    /**
     * Get or initialize stock balance record with row lock
     */
    public static function getBalanceForUpdate($itemId, $warehouseId, $pdo) {
        $stmt = $pdo->prepare('
            SELECT * FROM stock_balances 
            WHERE item_id = :item_id AND warehouse_id = :warehouse_id 
            FOR UPDATE
        ');
        $stmt->execute([
            ':item_id'      => $itemId,
            ':warehouse_id' => $warehouseId,
        ]);
        $balance = $stmt->fetch();

        if (!$balance) {
            // Insert initial record
            $insert = $pdo->prepare('
                INSERT INTO stock_balances (item_id, warehouse_id, qty_available, qty_reserved, qty_on_hold, updated_at)
                VALUES (:item_id, :warehouse_id, 0, 0, 0, NOW())
            ');
            $insert->execute([
                ':item_id'      => $itemId,
                ':warehouse_id' => $warehouseId,
            ]);

            $stmt->execute([
                ':item_id'      => $itemId,
                ':warehouse_id' => $warehouseId,
            ]);
            $balance = $stmt->fetch();
        }

        return $balance;
    }

    /**
     * Get stock balance without lock (read only)
     */
    public static function getBalance($itemId, $warehouseId, $pdo = null) {
        if ($pdo === null) {
            $pdo = getDbConnection();
        }
        $stmt = $pdo->prepare('
            SELECT sb.*, i.name AS item_name, i.code AS item_code, u.name AS unit_name, w.name AS warehouse_name
            FROM stock_balances sb
            JOIN items i ON sb.item_id = i.id
            LEFT JOIN units u ON i.unit_id = u.id
            JOIN warehouses w ON sb.warehouse_id = w.id
            WHERE sb.item_id = :item_id AND sb.warehouse_id = :warehouse_id
        ');
        $stmt->execute([
            ':item_id'      => $itemId,
            ':warehouse_id' => $warehouseId,
        ]);
        return $stmt->fetch() ?: [
            'qty_available' => 0,
            'qty_reserved'  => 0,
            'qty_on_hold'   => 0,
        ];
    }

    public static function validMaterialQuantity(float $qty): bool {
        return is_finite($qty) && $qty >= 0.01 && abs($qty - round($qty, 2)) < 1e-9;
    }

    public static function requireMaterialWarehouse(PDO $db, int $warehouseId): void {
        $stmt = $db->prepare("SELECT id FROM warehouses WHERE id = ? AND type = 'bahan_baku' AND is_active = 1 LOCK IN SHARE MODE");
        $stmt->execute([$warehouseId]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Gudang SPK bukan gudang bahan baku aktif. Koreksi gudang SPK sebelum memproses bahan.');
        }
    }

    // Legacy receipts sometimes recorded gross initial quantity, including rejects.
    // Match only a unique receipt line. Subtract the original excess even after partial issues.
    private const MATERIAL_LOT_JOIN = "
        JOIN goods_receipts gr ON gr.id = pb.goods_receipt_id
        LEFT JOIN goods_receipt_items gri ON gri.id = COALESCE(pb.goods_receipt_item_id, (
            SELECT IF(COUNT(*) = 1, MIN(old.id), NULL) FROM goods_receipt_items old
            WHERE old.goods_receipt_id = pb.goods_receipt_id AND old.item_id = pb.item_id
              AND old.batch_number = pb.batch_number AND old.expiry_date = pb.expiry_date
        ))";
    private const MATERIAL_LOT_QTY = "GREATEST(0, pb.current_qty - GREATEST(0, pb.initial_qty - COALESCE(gri.qty_accepted, pb.initial_qty)))";
    private const MATERIAL_LOT_OK = "pb.status = 'passed' AND pb.expiry_date >= ?
        AND gr.status IN ('accepted','partially_accepted') AND gr.warehouse_id = pb.warehouse_id
        AND gri.goods_receipt_id = gr.id AND gri.item_id = pb.item_id AND gri.expiry_date = pb.expiry_date";

    /** Read usable stock by item and material warehouse, using the same rules as FEFO. */
    public static function materialAvailability(PDO $db, array $warehouseIds, string $date): array {
        $warehouseIds = array_values(array_unique(array_map('intval', $warehouseIds)));
        if (!$warehouseIds) return [];
        $placeholders = implode(',', array_fill(0, count($warehouseIds), '?'));
        $stmt = $db->prepare("
            SELECT sb.item_id, sb.warehouse_id,
                   GREATEST(0, sb.qty_available - COALESCE(l.unusable, 0)) AS usable
            FROM stock_balances sb
            JOIN warehouses w ON w.id = sb.warehouse_id AND w.type = 'bahan_baku' AND w.is_active = 1
            LEFT JOIN (
                SELECT pb.item_id, pb.warehouse_id,
                       SUM(CASE WHEN " . self::MATERIAL_LOT_OK . " THEN 0 ELSE " . self::MATERIAL_LOT_QTY . " END) AS unusable
                FROM product_batches pb " . self::MATERIAL_LOT_JOIN . "
                WHERE pb.current_qty > 0 AND pb.warehouse_id IN ({$placeholders})
                GROUP BY pb.item_id, pb.warehouse_id
            ) l ON l.item_id = sb.item_id AND l.warehouse_id = sb.warehouse_id
            WHERE sb.warehouse_id IN ({$placeholders})
        ");
        $stmt->execute(array_merge([max($date, date('Y-m-d'))], $warehouseIds, $warehouseIds));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Caller must keep the issue, stock movements and lot changes in one transaction. */
    public static function planMaterialIssue(PDO $db, int $itemId, int $warehouseId, float $qty, string $date, string $lot = ''): array {
        if (!$db->inTransaction()) throw new LogicException('Alokasi lot memerlukan transaksi.');
        if (!self::validMaterialQuantity($qty)) {
            throw new InvalidArgumentException('Kuantitas pengeluaran harus positif dan maksimal dua angka desimal.');
        }
        $date = max($date, date('Y-m-d'));
        self::requireMaterialWarehouse($db, $warehouseId);
        $balance = self::getBalanceForUpdate($itemId, $warehouseId, $db);
        $stmt = $db->prepare("
            SELECT pb.id, " . self::MATERIAL_LOT_QTY . " AS current_qty,
                   (" . self::MATERIAL_LOT_OK . ") AS eligible,
                   COALESCE(NULLIF(gri.batch_number, ''), pb.batch_number) AS lot_batch
            FROM product_batches pb " . self::MATERIAL_LOT_JOIN . "
            WHERE pb.item_id = ? AND pb.warehouse_id = ? AND pb.current_qty > 0
            ORDER BY pb.expiry_date, pb.id FOR UPDATE
        ");
        $stmt->execute([$date, $itemId, $warehouseId]);
        $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $remaining = (int)round($qty * 100);
        $physical = (int)round($balance['qty_available'] * 100);
        $tracked = 0;
        $unusable = 0;
        $eligible = [];
        foreach ($batches as $batch) {
            $units = (int)round($batch['current_qty'] * 100);
            if ($units <= 0) continue;
            $tracked += $units;
            if (!$batch['eligible']) {
                $unusable += $units;
            } elseif ($lot === '' || strcasecmp($batch['lot_batch'], $lot) === 0) {
                $batch['units'] = $units;
                $eligible[] = $batch;
            }
        }
        $usable = max(0, $physical - $unusable);
        if ($remaining > $usable) {
            throw new RuntimeException('Stok layak pakai tidak mencukupi untuk item ' . $itemId . ' di gudang SPK. Tersedia: ' . ($usable / 100) . '.');
        }
        $allocation = [];
        foreach ($eligible as $batch) {
            $take = min($remaining, $batch['units']);
            $allocation[] = ['batch_id' => (int)$batch['id'], 'lot_batch' => $batch['lot_batch'], 'qty' => $take / 100];
            $remaining -= $take;
            if ($remaining === 0) return $allocation;
        }
        // Existing unlotted stock remains available only when no specific lot was requested.
        if ($lot === '' && $remaining <= max(0, $physical - $tracked)) {
            $allocation[] = ['batch_id' => null, 'lot_batch' => null, 'qty' => $remaining / 100];
            return $allocation;
        }
        throw new RuntimeException('Lot tidak tersedia, kedaluwarsa, belum lolos QC, berbeda gudang, atau kuantitasnya tidak mencukupi.');
    }

    public static function applyMaterialLot(PDO $db, ?int $batchId, float $delta): void {
        if ($batchId === null) return;
        if (!$db->inTransaction()) throw new LogicException('Pembaruan lot memerlukan transaksi.');
        $stmt = $db->prepare('UPDATE product_batches SET current_qty = current_qty + ? WHERE id = ? AND current_qty + ? BETWEEN 0 AND initial_qty');
        $stmt->execute([$delta, $batchId, $delta]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Kuantitas lot tidak dapat diperbarui.');
    }

    /**
     * Add stock (Penerimaan barang dari supplier, hasil produksi lolos QC, retur barang)
     */
    public static function addStock($itemId, $warehouseId, $qty, $refType, $refId, $refNumber, $notes, $userId, $pdo = null) {
        if ($qty <= 0) {
            throw new InvalidArgumentException('Kuantitas penambahan stok harus lebih besar dari 0.');
        }

        $localTransaction = false;
        if ($pdo === null) {
            $pdo = getDbConnection();
            $pdo->beginTransaction();
            $localTransaction = true;
        }

        try {
            $balance = self::getBalanceForUpdate($itemId, $warehouseId, $pdo);
            $newAvailable = (float)$balance['qty_available'] + (float)$qty;

            // Update balance
            $upd = $pdo->prepare('
                UPDATE stock_balances 
                SET qty_available = :qty_available, updated_at = NOW() 
                WHERE id = :id
            ');
            $upd->execute([
                ':qty_available' => $newAvailable,
                ':id'            => $balance['id'],
            ]);

            // Record movement
            $mov = $pdo->prepare('
                INSERT INTO stock_movements 
                (item_id, warehouse_id, movement_type, qty_in, qty_out, balance_after, ref_type, ref_id, ref_number, notes, user_id, created_at)
                VALUES 
                (:item_id, :warehouse_id, "in", :qty_in, 0, :balance_after, :ref_type, :ref_id, :ref_number, :notes, :user_id, NOW())
            ');
            $mov->execute([
                ':item_id'       => $itemId,
                ':warehouse_id'  => $warehouseId,
                ':qty_in'        => $qty,
                ':balance_after' => $newAvailable,
                ':ref_type'      => $refType,
                ':ref_id'        => $refId,
                ':ref_number'    => $refNumber,
                ':notes'         => $notes,
                ':user_id'       => $userId,
            ]);

            if ($localTransaction) {
                $pdo->commit();
            }

            return $newAvailable;
        } catch (Exception $e) {
            if ($localTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Reduce stock (Pengeluaran bahan produksi, pengiriman penjualan DO)
     * Throws exception if stock is insufficient to prevent negative balance.
     */
    public static function reduceStock($itemId, $warehouseId, $qty, $refType, $refId, $refNumber, $notes, $userId, $pdo = null) {
        if ($qty <= 0) {
            throw new InvalidArgumentException('Kuantitas pengurangan stok harus lebih besar dari 0.');
        }

        $localTransaction = false;
        if ($pdo === null) {
            $pdo = getDbConnection();
            $pdo->beginTransaction();
            $localTransaction = true;
        }

        try {
            $balance = self::getBalanceForUpdate($itemId, $warehouseId, $pdo);
            $currentAvailable = (float)$balance['qty_available'];

            if ($currentAvailable < (float)$qty) {
                // Get item name for clear error message
                $stmtItem = $pdo->prepare('SELECT name, code FROM items WHERE id = :id');
                $stmtItem->execute([':id' => $itemId]);
                $item = $stmtItem->fetch();
                $itemName = $item ? "{$item['name']} ({$item['code']})" : "ID {$itemId}";

                throw new Exception("Stok tidak mencukupi untuk item {$itemName}. Tersedia: {$currentAvailable}, dibutuhkan: {$qty}.");
            }

            $newAvailable = $currentAvailable - (float)$qty;

            // Update balance
            $upd = $pdo->prepare('
                UPDATE stock_balances 
                SET qty_available = :qty_available, updated_at = NOW() 
                WHERE id = :id
            ');
            $upd->execute([
                ':qty_available' => $newAvailable,
                ':id'            => $balance['id'],
            ]);

            // Record movement
            $mov = $pdo->prepare('
                INSERT INTO stock_movements 
                (item_id, warehouse_id, movement_type, qty_in, qty_out, balance_after, ref_type, ref_id, ref_number, notes, user_id, created_at)
                VALUES 
                (:item_id, :warehouse_id, "out", 0, :qty_out, :balance_after, :ref_type, :ref_id, :ref_number, :notes, :user_id, NOW())
            ');
            $mov->execute([
                ':item_id'       => $itemId,
                ':warehouse_id'  => $warehouseId,
                ':qty_out'       => $qty,
                ':balance_after' => $newAvailable,
                ':ref_type'      => $refType,
                ':ref_id'        => $refId,
                ':ref_number'    => $refNumber,
                ':notes'         => $notes,
                ':user_id'       => $userId,
            ]);

            if ($localTransaction) {
                $pdo->commit();
            }

            return $newAvailable;
        } catch (Exception $e) {
            if ($localTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Stock adjustment (Penyesuaian stok opname / koreksi)
     */
    public static function adjustStock($itemId, $warehouseId, $newQty, $reason, $refNumber, $userId, $pdo = null) {
        if ($newQty < 0) {
            throw new InvalidArgumentException('Kuantitas penyesuaian stok tidak boleh negatif.');
        }

        $localTransaction = false;
        if ($pdo === null) {
            $pdo = getDbConnection();
            $pdo->beginTransaction();
            $localTransaction = true;
        }

        try {
            $balance = self::getBalanceForUpdate($itemId, $warehouseId, $pdo);
            $currentQty = (float)$balance['qty_available'];
            $diff = $newQty - $currentQty;

            $qtyIn = $diff > 0 ? $diff : 0;
            $qtyOut = $diff < 0 ? abs($diff) : 0;

            // Update balance
            $upd = $pdo->prepare('
                UPDATE stock_balances 
                SET qty_available = :qty_available, updated_at = NOW() 
                WHERE id = :id
            ');
            $upd->execute([
                ':qty_available' => $newQty,
                ':id'            => $balance['id'],
            ]);

            // Record movement
            $mov = $pdo->prepare('
                INSERT INTO stock_movements 
                (item_id, warehouse_id, movement_type, qty_in, qty_out, balance_after, ref_type, ref_id, ref_number, notes, user_id, created_at)
                VALUES 
                (:item_id, :warehouse_id, "adjustment", :qty_in, :qty_out, :balance_after, "stock_adjustment", 0, :ref_number, :notes, :user_id, NOW())
            ');
            $mov->execute([
                ':item_id'       => $itemId,
                ':warehouse_id'  => $warehouseId,
                ':qty_in'        => $qtyIn,
                ':qty_out'       => $qtyOut,
                ':balance_after' => $newQty,
                ':ref_number'    => $refNumber,
                ':notes'         => 'Penyesuaian stok: ' . $reason,
                ':user_id'       => $userId,
            ]);

            if ($localTransaction) {
                $pdo->commit();
            }

            return $newQty;
        } catch (Exception $e) {
            if ($localTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
