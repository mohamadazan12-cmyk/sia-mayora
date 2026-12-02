<?php
/**
 * Non-Destructive Migration: SDM Detail, Smart Search & Cancelled Status ENUM
 * - Adds 'cancelled' to leave_overtime_requests.status ENUM safely
 * - Repairs only verified historical rows with empty status ('') that were cancelled
 */

function runSdmDetailSearchMigration(PDO $pdo): array {
    $log = [];

    // 1. Check ENUM definition on leave_overtime_requests.status
    $col = $pdo->query("SHOW COLUMNS FROM leave_overtime_requests LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
    $typeStr = strtolower((string)($col['Type'] ?? ''));
    if (strpos($typeStr, "'cancelled'") === false) {
        $pdo->exec("
            ALTER TABLE leave_overtime_requests
            MODIFY COLUMN status ENUM('draft', 'pending', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'draft'
        ");
        $log[] = "Added 'cancelled' to leave_overtime_requests.status ENUM";
    } else {
        $log[] = "'cancelled' already exists in leave_overtime_requests.status ENUM";
    }

    // 2. Audit & repair ONLY verified cancelled rows with empty status ('')
    $stmtEmpty = $pdo->query("
        SELECT lot.id, lot.request_number, lot.status, lot.decision_notes,
               (SELECT COUNT(*) FROM audit_logs al
                WHERE al.entity_type = 'leave_overtime_requests'
                  AND al.entity_id = lot.id
                  AND al.action IN ('cancel_leave_overtime_request', 'cancel_my_leave_overtime_request')) AS has_cancel_audit
        FROM leave_overtime_requests lot
        WHERE lot.status = '' OR lot.status IS NULL
    ");
    $repaired = 0;
    $upd = $pdo->prepare("UPDATE leave_overtime_requests SET status = 'cancelled' WHERE id = :id");
    foreach ($stmtEmpty->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $notes = (string)($row['decision_notes'] ?? '');
        $isVerifiedCancelled = ((int)$row['has_cancel_audit'] > 0) || (stripos($notes, 'Dibatalkan') !== false);
        if ($isVerifiedCancelled) {
            $upd->execute([':id' => (int)$row['id']]);
            $repaired++;
            $log[] = "Repaired historical cancelled status for {$row['request_number']} (id={$row['id']})";
        }
    }
    if ($repaired === 0) {
        $log[] = "No unlabelled historical cancelled rows found";
    }

    return $log;
}

if (php_sapi_name() === 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    require_once __DIR__ . '/../app/config/database.php';
    $pdo = getDbConnection();
    $res = runSdmDetailSearchMigration($pdo);
    foreach ($res as $line) {
        echo "[MIG] $line\n";
    }
}
