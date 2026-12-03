<?php
/**
 * Rekonsiliasi Idempoten: Sinkronisasi production_materials untuk SPK historis
 * yang belum memiliki baris di production_materials, berdasarkan referensi transaksi sah:
 * 1) material_issue_items (material_issues.status != 'cancelled')
 * 2) material_requisition_items
 * 3) bom_items (jika SPK memiliki bom_id)
 * Tidak mengarang/memfabrikasi data untuk SPK yang tidak memiliki referensi bahan sama sekali.
 */
require_once __DIR__ . '/../app/config/database.php';

$db = getDbConnection();
$dbName = $db->query("SELECT DATABASE()")->fetchColumn();
echo "Reconciling production_materials on DB: {$dbName}\n";

$orders = $db->query("
    SELECT pdo.id, pdo.po_number, pdo.bom_id, pdo.target_qty
    FROM production_orders pdo
    WHERE NOT EXISTS (
        SELECT 1 FROM production_materials pm WHERE pm.production_order_id = pdo.id
    )
    ORDER BY pdo.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

echo "Found " . count($orders) . " SPK without production_materials.\n";

$reconciledFromMi = 0;
$reconciledFromMr = 0;
$reconciledFromBom = 0;
$skippedNoRef = 0;

$stmtInsPm = $db->prepare("
    INSERT INTO production_materials (production_order_id, item_id, qty_planned, qty_actual, unit_id, notes)
    VALUES (:pdo_id, :item_id, :qty_planned, :qty_actual, :unit_id, :notes)
");

$stmtLinkMii = $db->prepare("
    UPDATE material_issue_items mii
    JOIN material_issues mi ON mii.material_issue_id = mi.id
    SET mii.production_material_id = :pm_id
    WHERE mi.production_order_id = :pdo_id AND mii.item_id = :item_id AND mii.production_material_id IS NULL
");

foreach ($orders as $ord) {
    $pdoId = (int)$ord['id'];

    // 1. Check material_issue_items (non-cancelled) + material_requisition_items
    $miRows = $db->prepare("
        SELECT mii.item_id, i.unit_id, SUM(mii.qty) AS total_issued
        FROM material_issue_items mii
        JOIN material_issues mi ON mii.material_issue_id = mi.id
        JOIN items i ON mii.item_id = i.id
        WHERE mi.production_order_id = :pdo_id AND mi.status != 'cancelled'
        GROUP BY mii.item_id, i.unit_id
        ORDER BY MIN(mii.id) ASC
    ");
    $miRows->execute([':pdo_id' => $pdoId]);
    $issuedItems = $miRows->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($issuedItems)) {
        // Also fetch MR planned qty if available
        $mrMap = [];
        $mrRows = $db->prepare("
            SELECT mri.item_id, SUM(mri.qty_requested) AS total_req
            FROM material_requisition_items mri
            JOIN material_requisitions mr ON mri.material_requisition_id = mr.id
            WHERE mr.production_order_id = :pdo_id
            GROUP BY mri.item_id
        ");
        $mrRows->execute([':pdo_id' => $pdoId]);
        foreach ($mrRows->fetchAll(PDO::FETCH_ASSOC) as $mrRow) {
            $mrMap[(int)$mrRow['item_id']] = (float)$mrRow['total_req'];
        }

        $db->beginTransaction();
        try {
            foreach ($issuedItems as $it) {
                $itemId = (int)$it['item_id'];
                $qtyActual = (float)$it['total_issued'];
                $qtyPlanned = isset($mrMap[$itemId]) && $mrMap[$itemId] > 0 ? $mrMap[$itemId] : $qtyActual;
                $stmtInsPm->execute([
                    ':pdo_id'      => $pdoId,
                    ':item_id'     => $itemId,
                    ':qty_planned' => $qtyPlanned,
                    ':qty_actual'  => $qtyActual,
                    ':unit_id'     => $it['unit_id'] ?: null,
                    ':notes'       => 'Direkonsiliasi dari bukti pengeluaran bahan historis',
                ]);
                $pmId = (int)$db->lastInsertId();
                $stmtLinkMii->execute([
                    ':pm_id'   => $pmId,
                    ':pdo_id'  => $pdoId,
                    ':item_id' => $itemId,
                ]);
            }
            $db->commit();
            $reconciledFromMi++;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            echo "[ERR] SPK {$ord['po_number']}: " . $e->getMessage() . "\n";
        }
        continue;
    }

    // 2. Check material_requisition_items only
    $mrOnlyRows = $db->prepare("
        SELECT mri.item_id, i.unit_id, SUM(mri.qty_requested) AS total_req, SUM(mri.qty_issued) AS total_iss
        FROM material_requisition_items mri
        JOIN material_requisitions mr ON mri.material_requisition_id = mr.id
        JOIN items i ON mri.item_id = i.id
        WHERE mr.production_order_id = :pdo_id
        GROUP BY mri.item_id, i.unit_id
        ORDER BY MIN(mri.id) ASC
    ");
    $mrOnlyRows->execute([':pdo_id' => $pdoId]);
    $mrItems = $mrOnlyRows->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($mrItems)) {
        $db->beginTransaction();
        try {
            foreach ($mrItems as $it) {
                $stmtInsPm->execute([
                    ':pdo_id'      => $pdoId,
                    ':item_id'     => (int)$it['item_id'],
                    ':qty_planned' => (float)$it['total_req'],
                    ':qty_actual'  => (float)$it['total_iss'],
                    ':unit_id'     => $it['unit_id'] ?: null,
                    ':notes'       => 'Direkonsiliasi dari permintaan bahan (MR) historis',
                ]);
            }
            $db->commit();
            $reconciledFromMr++;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            echo "[ERR] SPK {$ord['po_number']}: " . $e->getMessage() . "\n";
        }
        continue;
    }

    // 3. Check bom_items if bom_id is set
    if (!empty($ord['bom_id'])) {
        $bomStmt = $db->prepare("
            SELECT bi.item_id, bi.qty, COALESCE(bi.unit_id, i.unit_id) AS unit_id, COALESCE(b.batch_size, 1) AS batch_size
            FROM bom_items bi
            JOIN boms b ON bi.bom_id = b.id
            JOIN items i ON bi.item_id = i.id
            WHERE bi.bom_id = :bom_id
        ");
        $bomStmt->execute([':bom_id' => (int)$ord['bom_id']]);
        $bomItems = $bomStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($bomItems)) {
            $db->beginTransaction();
            try {
                foreach ($bomItems as $bi) {
                    $batchSize = max(1, (float)$bi['batch_size']);
                    $qtyPlanned = round(((float)$bi['qty'] / $batchSize) * (float)$ord['target_qty'], 4);
                    $stmtInsPm->execute([
                        ':pdo_id'      => $pdoId,
                        ':item_id'     => (int)$bi['item_id'],
                        ':qty_planned' => $qtyPlanned,
                        ':qty_actual'  => 0,
                        ':unit_id'     => $bi['unit_id'] ?: null,
                        ':notes'       => 'Direkonsiliasi dari BOM historis',
                    ]);
                }
                $db->commit();
                $reconciledFromBom++;
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                echo "[ERR] SPK {$ord['po_number']}: " . $e->getMessage() . "\n";
            }
            continue;
        }
    }

    $skippedNoRef++;
}

echo "[DONE] Reconciled: MI={$reconciledFromMi}, MR={$reconciledFromMr}, BOM={$reconciledFromBom}, Skipped(no ref)={$skippedNoRef}\n";
