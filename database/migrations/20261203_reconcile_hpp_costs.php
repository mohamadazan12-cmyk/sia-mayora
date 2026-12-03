<?php
/**
 * Migrasi Idempoten: Audit Anomali Biaya Produksi (HPP) & Sinkronisasi Output SPK
 * - Mencatat audit trail anomali historis item mesin/aset (MSN-%, PRT-%) pada material_issue_items
 *   tanpa menghapus data historis.
 * - Menyinkronkan actual_qty dan scrap_qty pada production_orders terhadap production_outputs.
 */

if (PHP_SAPI !== 'cli' && !defined('ALLOW_MIGRATION_RUN')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../../app/config/database.php';

$db = getDbConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$report = [
    'anomalous_spks_audited' => 0,
    'outputs_synced'         => 0,
    'spk_0159'               => null,
];

$stmtCheckAudit = $db->prepare("
    SELECT COUNT(*) FROM audit_logs
    WHERE action = 'audit_historical_hpp_anomaly' AND entity_type = 'production_orders' AND entity_id = :eid
");
$stmtInsertAudit = $db->prepare("
    INSERT INTO audit_logs (user_id, action, entity_type, entity_id, old_values, new_values, ip_address, created_at)
    VALUES (1, :action, 'production_orders', :eid, :oldv, :newv, '127.0.0.1', NOW())
");

$db->beginTransaction();
try {
    // 1. Audit historical non-material items (MSN-%, PRT-%) in material_issue_items
    $anomalies = $db->query("
        SELECT pdo.id, pdo.po_number,
               COALESCE(SUM(mii.qty * COALESCE(i.cost_price, 0)), 0) AS excluded_asset_value,
               GROUP_CONCAT(DISTINCT i.code ORDER BY i.code SEPARATOR ',') AS asset_codes
        FROM production_orders pdo
        JOIN material_issues mi ON mi.production_order_id = pdo.id AND mi.status != 'cancelled'
        JOIN material_issue_items mii ON mii.material_issue_id = mi.id
        JOIN items i ON mii.item_id = i.id
        WHERE i.code LIKE 'MSN-%' OR i.code LIKE 'PRT-%'
        GROUP BY pdo.id, pdo.po_number
        ORDER BY pdo.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($anomalies as $an) {
        $eid = (int)$an['id'];
        $stmtCheckAudit->execute([':eid' => $eid]);
        if ((int)$stmtCheckAudit->fetchColumn() === 0) {
            $stmtInsertAudit->execute([
                ':action' => 'audit_historical_hpp_anomaly',
                ':eid'    => $eid,
                ':oldv'   => json_encode([
                    'po_number'            => $an['po_number'],
                    'asset_codes'          => $an['asset_codes'],
                    'excluded_asset_value' => round((float)$an['excluded_asset_value'], 2),
                ]),
                ':newv'   => json_encode([
                    'resolution' => 'Dikecualikan dari kalkulasi BBL HPP; data historis dipertahankan',
                ]),
            ]);
            $report['anomalous_spks_audited']++;
        }
    }

    // 2. Sync production_orders.actual_qty & scrap_qty from production_outputs where outputs exist
    $outRows = $db->query("
        SELECT pdo.id, pdo.po_number, pdo.actual_qty, pdo.scrap_qty,
               COALESCE(SUM(po.qty_good), 0) AS sum_good,
               COALESCE(SUM(po.qty_scrap), 0) AS sum_scrap
        FROM production_orders pdo
        JOIN production_outputs po ON po.production_order_id = pdo.id AND po.status != 'cancelled'
        GROUP BY pdo.id, pdo.po_number, pdo.actual_qty, pdo.scrap_qty
    ")->fetchAll(PDO::FETCH_ASSOC);

    $stmtUpdOut = $db->prepare("
        UPDATE production_orders
        SET actual_qty = :good, scrap_qty = :scrap, updated_at = NOW()
        WHERE id = :id
    ");

    foreach ($outRows as $or) {
        $oldGood = round((float)$or['actual_qty'], 2);
        $oldScrap = round((float)$or['scrap_qty'], 2);
        $newGood = round((float)$or['sum_good'], 2);
        $newScrap = round((float)$or['sum_scrap'], 2);

        if (abs($oldGood - $newGood) > 0.01 || abs($oldScrap - $newScrap) > 0.01) {
            $stmtUpdOut->execute([
                ':good'  => $newGood,
                ':scrap' => $newScrap,
                ':id'    => (int)$or['id'],
            ]);
            $stmtInsertAudit->execute([
                ':action' => 'sync_production_output',
                ':eid'    => (int)$or['id'],
                ':oldv'   => json_encode(['actual_qty' => $oldGood, 'scrap_qty' => $oldScrap]),
                ':newv'   => json_encode(['actual_qty' => $newGood, 'scrap_qty' => $newScrap]),
            ]);
            $report['outputs_synced']++;
        }
    }

    $spk159 = $db->query("SELECT id, po_number, target_qty, actual_qty, scrap_qty, status FROM production_orders WHERE po_number = 'SPK-2611-0159'")->fetch(PDO::FETCH_ASSOC);
    $report['spk_0159'] = $spk159 ?: null;

    $db->commit();
} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "ERROR: " . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
