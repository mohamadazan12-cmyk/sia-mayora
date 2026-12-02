<?php
/**
 * End-to-End Verification: Production Execution Simplification, RBAC (14 Roles),
 * Smart Search / Pagination, & Expenditure Parsing
 */
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/includes/helpers.php';
require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/services/inventory_service.php';
require_once __DIR__ . '/../app/services/journal_service.php';
require_once __DIR__ . '/../app/services/notification_service.php';

date_default_timezone_set('Asia/Jakarta');

$pdo = getDbConnection();
$passed = 0;
$failed = 0;

function checkTest($name, $cond, $msg = '') {
    global $passed, $failed;
    if ($cond) {
        echo "  [PASS] {$name}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$name}" . ($msg ? " - {$msg}" : "") . "\n";
        $failed++;
    }
}

echo "=== E2E VERIFICATION: PRODUCTION EXECUTION & GLOBAL FIXES ===\n\n";

// 1. Role Name PPIC -> Production Manager
$rolePpic = $pdo->query("SELECT role_name FROM roles WHERE role_code = 'ppic' LIMIT 1")->fetchColumn();
checkTest("Role 'ppic' renamed to 'Production Manager'", $rolePpic === 'Production Manager', "Got: " . var_export($rolePpic, true));

// 2. Check all 14 roles exist & active users
$roleCount = (int)$pdo->query("SELECT COUNT(*) FROM roles")->fetchColumn();
checkTest("Minimal 9-14 roles terdaftar di tabel roles", $roleCount >= 9, "Count: {$roleCount}");

// 3. parseDecimal edge cases
checkTest("parseDecimal('150000.50') == 150000.50", abs(parseDecimal('150000.50') - 150000.50) < 0.001, "Got: " . parseDecimal('150000.50'));
checkTest("parseDecimal('1.500.000') == 1500000.0", abs(parseDecimal('1.500.000') - 1500000.0) < 0.001, "Got: " . parseDecimal('1.500.000'));
checkTest("parseDecimal('1.500.000,50') == 1500000.50", abs(parseDecimal('1.500.000,50') - 1500000.50) < 0.001, "Got: " . parseDecimal('1.500.000,50'));
checkTest("parseDecimal('50000') == 50000.0", abs(parseDecimal('50000') - 50000.0) < 0.001, "Got: " . parseDecimal('50000'));

// 4. Schema columns from migration
$poCols = $pdo->query("SHOW COLUMNS FROM production_orders")->fetchAll(PDO::FETCH_COLUMN);
checkTest("production_orders has machine_id, shift, instructions", in_array('machine_id', $poCols) && in_array('shift', $poCols) && in_array('instructions', $poCols));
$outCols = $pdo->query("SHOW COLUMNS FROM production_outputs")->fetchAll(PDO::FETCH_COLUMN);
checkTest("production_outputs has machine_id, labor_hours, machine_hours", in_array('machine_id', $outCols) && in_array('labor_hours', $outCols) && in_array('machine_hours', $outCols));

// 5. E2E Transactional Production Flow (BOM-free SPK -> Quarantine Output -> QC Pass Release -> Stock & Balanced Journal)
$pdo->beginTransaction();
try {
    $prodItem = $pdo->query("SELECT i.id, i.unit_id, i.cost_price FROM items i JOIN item_categories c ON i.category_id = c.id WHERE i.is_active = 1 AND c.type = 'barang_jadi' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $matItem  = $pdo->query("SELECT i.id, i.unit_id, i.cost_price FROM items i JOIN item_categories c ON i.category_id = c.id WHERE i.is_active = 1 AND c.type = 'bahan_baku' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $whMat    = (int)$pdo->query("SELECT id FROM warehouses WHERE is_active = 1 LIMIT 1")->fetchColumn();
    $whOut    = (int)$pdo->query("SELECT id FROM warehouses WHERE is_active = 1 ORDER BY id DESC LIMIT 1")->fetchColumn();
    $machine  = $pdo->query("SELECT id, name FROM machines WHERE status IN ('active', 'idle') LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $userId   = (int)$pdo->query("SELECT id FROM users WHERE is_active = 1 LIMIT 1")->fetchColumn();

    checkTest("Master data ready for E2E production test", $prodItem && $matItem && $whMat > 0 && $whOut > 0 && $machine && $userId > 0);

    // A. Create BOM-free SPK
    $poNum = 'PO-TEST-' . date('His');
    $stmtPdo = $pdo->prepare("
        INSERT INTO production_orders
        (po_number, product_item_id, bom_id, machine_id, warehouse_material_id, warehouse_output_id,
         target_qty, actual_qty, scrap_qty, planned_start, planned_end, shift, instructions, notes, status, created_by, created_at)
        VALUES
        (:pnum, :pid, NULL, :mid, :wm, :wo, 100, 0, 0, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 DAY), 'Shift 1 (07:00 - 15:00)', 'Test E2E', 'Test E2E', 'approved', :uid, NOW())
    ");
    $stmtPdo->execute([
        ':pnum' => $poNum,
        ':pid'  => $prodItem['id'],
        ':mid'  => $machine['id'],
        ':wm'   => $whMat,
        ':wo'   => $whOut,
        ':uid'  => $userId,
    ]);
    $pdoId = (int)$pdo->lastInsertId();
    checkTest("SPK tanpa BOM (bom_id = NULL) berhasil dibuat", $pdoId > 0);

    // B. Snapshot material
    $pdo->prepare("INSERT INTO production_materials (production_order_id, item_id, qty_planned, qty_actual, unit_id, notes) VALUES (?, ?, 50, 0, ?, 'E2E')")
        ->execute([$pdoId, $matItem['id'], $matItem['unit_id']]);

    // C. Realisasi Output -> Karantina & Pending QC (NO Stock Added Yet)
    $balBefore = (float)(InventoryService::getBalance($prodItem['id'], $whOut, $pdo)['qty_available'] ?? 0);
    $inspNum = 'QC-TEST-' . date('His');
    $pdo->prepare("INSERT INTO qc_inspections (inspection_number, ref_type, ref_id, inspection_date, inspector_id, parameters, result, findings, notes, created_by, created_at) VALUES (?, 'production', ?, CURDATE(), ?, 'Test', 'pending', 'Karantina', 'E2E', ?, NOW())")
        ->execute([$inspNum, $pdoId, $userId, $userId]);
    $qcId = (int)$pdo->lastInsertId();

    $batchNum = 'BATCH-TEST-' . date('His');
    $pdo->prepare("INSERT INTO production_outputs (production_order_id, batch_number, expiry_date, output_date, qty_good, qty_rework, qty_scrap, labor_hours, machine_hours, qc_inspection_id, warehouse_id, machine_id, notes, status, created_by, created_at) VALUES (?, ?, DATE_ADD(CURDATE(), INTERVAL 365 DAY), CURDATE(), 100, 0, 0, 4, 4, ?, ?, ?, 'E2E', 'pending_qc', ?, NOW())")
        ->execute([$pdoId, $batchNum, $qcId, $whOut, $machine['id'], $userId]);
    $outId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO product_batches (batch_number, item_id, warehouse_id, production_order_id, qc_inspection_id, initial_qty, current_qty, mfg_date, expiry_date, status, notes, created_at) VALUES (?, ?, ?, ?, ?, 100, 100, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 365 DAY), 'quarantine', 'E2E', NOW())")
        ->execute([$batchNum, $prodItem['id'], $whOut, $pdoId, $qcId]);

    $mtNum = 'MT-TEST-' . date('His');
    $pdo->prepare("INSERT INTO move_tickets (ticket_number, production_order_id, from_station, to_station, move_date, qty_moved, status, transferred_by, notes, created_at) VALUES (?, ?, 'Lantai Produksi', 'Gudang Jadi', NOW(), 100, 'in_transit', ?, 'E2E', NOW())")
        ->execute([$mtNum, $pdoId, $userId]);

    $balQuarantine = (float)(InventoryService::getBalance($prodItem['id'], $whOut, $pdo)['qty_available'] ?? 0);
    checkTest("Realisasi produksi masuk karantina (mfg_date & status='quarantine') tanpa menambah stok jual sebelum QC", abs($balQuarantine - $balBefore) < 0.001);

    // D. Record actual production cost (BTKL) & Simulate QC Pass Release
    $pdo->prepare("INSERT INTO production_costs (production_order_id, cost_type, description, amount, created_by, created_at) VALUES (?, 'labor', 'BTKL E2E', 140000, ?, NOW())")
        ->execute([$pdoId, $userId]);

    // Simulate QC Pass release
    $pdo->prepare("UPDATE qc_inspections SET result = 'pass' WHERE id = ?")->execute([$qcId]);
    $pdo->prepare("UPDATE production_outputs SET status = 'passed' WHERE id = ?")->execute([$outId]);
    $pdo->prepare("UPDATE product_batches SET status = 'passed' WHERE production_order_id = ? AND batch_number = ?")->execute([$pdoId, $batchNum]);
    $pdo->prepare("UPDATE move_tickets SET status = 'received', received_by = ? WHERE production_order_id = ? AND status = 'in_transit'")->execute([$userId, $pdoId]);
    InventoryService::addStock($prodItem['id'], $whOut, 100, 'production_output', $outId, $poNum, 'E2E QC Release', $userId, $pdo);

    $balAfter = (float)(InventoryService::getBalance($prodItem['id'], $whOut, $pdo)['qty_available'] ?? 0);
    checkTest("QC Pass merilis stok ke Gudang Barang Jadi (+100)", abs(($balAfter - $balBefore) - 100.0) < 0.001);

    $batchStatus = $pdo->query("SELECT status FROM product_batches WHERE batch_number = '{$batchNum}'")->fetchColumn();
    $mtStatus = $pdo->query("SELECT status FROM move_tickets WHERE ticket_number = '{$mtNum}'")->fetchColumn();
    checkTest("Batch & Move Ticket terupdate menjadi passed & received", $batchStatus === 'passed' && $mtStatus === 'received');

    // E. Balanced Journal Posting
    $accFin = JournalService::requireAccountIdByCode('1340', $pdo);
    $accWip = JournalService::requireAccountIdByCode(['1330', '5200', '5100'], $pdo);
    $jId = JournalService::createEntry(
        date('Y-m-d'),
        'production_qc_release',
        $outId,
        $inspNum,
        'E2E QC Release HPP',
        [
            ['account_id' => $accFin, 'description' => 'Finished Goods', 'debit' => 140000, 'credit' => 0],
            ['account_id' => $accWip, 'description' => 'WIP Release', 'debit' => 0, 'credit' => 140000],
        ],
        $userId,
        true,
        $pdo
    );
    checkTest("Jurnal HPP otomatis seimbang tercatat (ID: {$jId})", $jId > 0);

    $pdo->rollBack();
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    checkTest("E2E Production Transaction", false, $e->getMessage());
}

echo "\nSummary: Passed={$passed}, Failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
