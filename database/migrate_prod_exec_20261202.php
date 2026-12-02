<?php
/**
 * Idempotent Non-Destructive Migration: Production Execution Revision
 * - Rename role_code 'ppic' display name to 'Production Manager'
 * - Add nullable machine_id, shift, instructions to production_orders
 * - Add labor_hours, machine_hours, machine_id to production_outputs
 */
require_once __DIR__ . '/../app/config/database.php';

$db = getDbConnection();
$dbName = $db->query("SELECT DATABASE()")->fetchColumn();

function colExists(PDO $db, string $dbName, string $table, string $col): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$dbName, $table, $col]);
    return (int)$stmt->fetchColumn() > 0;
}

// 1. Update role_name for ppic -> Production Manager (keep id=4 and role_code='ppic')
$stmtRole = $db->prepare("UPDATE roles SET role_name = 'Production Manager', description = 'Membuat SPK, memantau kesiapan mesin, menjalankan produksi, dan mencatat realisasi produksi' WHERE role_code = 'ppic'");
$stmtRole->execute();
echo "[OK] Role 'ppic' updated to 'Production Manager'\n";

// 2. production_orders columns
if (!colExists($db, $dbName, 'production_orders', 'machine_id')) {
    $db->exec("ALTER TABLE production_orders ADD COLUMN machine_id INT(11) NULL AFTER bom_id");
    echo "[OK] Added production_orders.machine_id\n";
}
if (!colExists($db, $dbName, 'production_orders', 'shift')) {
    $db->exec("ALTER TABLE production_orders ADD COLUMN shift VARCHAR(60) NULL AFTER planned_end");
    echo "[OK] Added production_orders.shift\n";
}
if (!colExists($db, $dbName, 'production_orders', 'instructions')) {
    $db->exec("ALTER TABLE production_orders ADD COLUMN instructions TEXT NULL AFTER notes");
    echo "[OK] Added production_orders.instructions\n";
}

// 3. production_outputs columns
if (!colExists($db, $dbName, 'production_outputs', 'machine_id')) {
    $db->exec("ALTER TABLE production_outputs ADD COLUMN machine_id INT(11) NULL AFTER warehouse_id");
    echo "[OK] Added production_outputs.machine_id\n";
}
if (!colExists($db, $dbName, 'production_outputs', 'labor_hours')) {
    $db->exec("ALTER TABLE production_outputs ADD COLUMN labor_hours DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER qty_scrap");
    echo "[OK] Added production_outputs.labor_hours\n";
}
if (!colExists($db, $dbName, 'production_outputs', 'machine_hours')) {
    $db->exec("ALTER TABLE production_outputs ADD COLUMN machine_hours DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER labor_hours");
    echo "[OK] Added production_outputs.machine_hours\n";
}

echo "[DONE] Migration completed safely.\n";
