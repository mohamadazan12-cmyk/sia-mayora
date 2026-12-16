<?php
/**
 * Regression Test: Core Features
 * - Stock tracking (SPK → Batch → Issue)
 * - Journal entries (double-entry validation)
 * - HPP calculation
 * - RBAC permission checks
 */

require_once __DIR__ . '/../app/config/database.php';

$conn = getDbConnection();

$pass = 0;
$fail = 0;

function test($name, $condition, $context = '') {
    global $pass, $fail;
    if ($condition) {
        echo "PASS  $name";
        if ($context) echo "  [$context]";
        echo "\n";
        $pass++;
    } else {
        echo "FAIL  $name";
        if ($context) echo "  [$context]";
        echo "\n";
        $fail++;
    }
}

// === STOCK TRACKING ===
echo "=== STOCK TRACKING ===\n";

// Test 1: SPK → Goods Receipt → Product Batch linking
$sql = "SELECT pb.*, gr.work_order_code 
        FROM product_batches pb
        JOIN goods_receipt_items gri ON pb.goods_receipt_item_id = gri.id
        JOIN goods_receipts gr ON gri.goods_receipt_id = gr.id
        WHERE gr.work_order_code IS NOT NULL
        LIMIT 1";
$stmt = $conn->query($sql);
$batch = $stmt->fetch(PDO::FETCH_ASSOC);
test("SPK → Goods Receipt → Batch linking exists", $batch !== false, 
     $batch ? "wo={$batch['work_order_code']},batch={$batch['batch_number']}" : "");

// Test 2: Product batch memiliki stock quantity > 0
$sql = "SELECT COUNT(*) as count FROM product_batches WHERE quantity_remaining > 0";
$stmt = $conn->query($sql);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
test("Product batches dengan stock > 0", $result['count'] > 0, "count={$result['count']}");

// Test 3: Material issue terhubung ke requisition
$sql = "SELECT mi.*, mr.requisition_number 
        FROM material_issues mi
        JOIN material_requisitions mr ON mi.material_requisition_id = mr.id
        LIMIT 1";
$stmt = $conn->query($sql);
$issue = $stmt->fetch(PDO::FETCH_ASSOC);
test("Material issue → requisition linking exists", $issue !== false,
     $issue ? "req={$issue['requisition_number']}" : "");

// Test 4: Material issue items allocated ke batch
$sql = "SELECT mii.*, pb.batch_number 
        FROM material_issue_items mii
        JOIN product_batches pb ON mii.product_batch_id = pb.id
        WHERE mii.product_batch_id IS NOT NULL
        LIMIT 1";
$stmt = $conn->query($sql);
$allocation = $stmt->fetch(PDO::FETCH_ASSOC);
test("Material issue items → batch allocation exists", $allocation !== false,
     $allocation ? "batch={$allocation['batch_number']}" : "");

// === JOURNAL ENTRIES ===
echo "\n=== JOURNAL ENTRIES ===\n";

// Test 5: Double-entry balance validation (random 10 journals)
$sql = "SELECT journal_id, 
               SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END) as total_debit,
               SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as total_credit
        FROM journal_entries
        GROUP BY journal_id
        ORDER BY RAND()
        LIMIT 10";
$stmt = $conn->query($sql);
$unbalanced = 0;
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    if (abs($row['total_debit'] - $row['total_credit']) > 0.01) {
        $unbalanced++;
    }
}
test("Double-entry balance (10 random journals)", $unbalanced === 0, 
     "unbalanced=$unbalanced");

// Test 6: Journal entries exist untuk goods receipts
$sql = "SELECT COUNT(*) as count 
        FROM journal_entries je
        JOIN journals j ON je.journal_id = j.id
        WHERE j.transaction_type = 'goods_receipt'";
$stmt = $conn->query($sql);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
test("Journal entries untuk goods receipts exist", $result['count'] > 0,
     "entries={$result['count']}");

// Test 7: Journal entries exist untuk material issues
$sql = "SELECT COUNT(*) as count 
        FROM journal_entries je
        JOIN journals j ON je.journal_id = j.id
        WHERE j.transaction_type = 'material_issue'";
$stmt = $conn->query($sql);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
test("Journal entries untuk material issues exist", $result['count'] > 0,
     "entries={$result['count']}");

// === HPP CALCULATION ===
echo "\n=== HPP CALCULATION ===\n";

// Test 8: Product batches memiliki unit cost
$sql = "SELECT COUNT(*) as count FROM product_batches WHERE unit_cost > 0";
$stmt = $conn->query($sql);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
test("Product batches dengan unit_cost > 0", $result['count'] > 0,
     "count={$result['count']}");

// Test 9: HPP consistency check (batch unit_cost vs journal entries)
$sql = "SELECT pb.batch_number, pb.unit_cost, pb.quantity_original,
               je.amount / pb.quantity_original as journal_unit_cost
        FROM product_batches pb
        JOIN goods_receipt_items gri ON pb.goods_receipt_item_id = gri.id
        JOIN goods_receipts gr ON gri.goods_receipt_id = gr.id
        JOIN journals j ON j.reference_id = gr.id AND j.transaction_type = 'goods_receipt'
        JOIN journal_entries je ON je.journal_id = j.id AND je.type = 'debit'
        JOIN accounts a ON je.account_id = a.id AND a.account_code LIKE '14%'
        WHERE pb.unit_cost > 0 AND pb.quantity_original > 0
        LIMIT 5";
$stmt = $conn->query($sql);
$hpp_mismatch = 0;
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    if (abs($row['unit_cost'] - $row['journal_unit_cost']) > 0.01) {
        $hpp_mismatch++;
    }
}
test("HPP consistency (batch vs journal)", $hpp_mismatch === 0,
     "mismatches=$hpp_mismatch");

// === RBAC ===
echo "\n=== RBAC ===\n";

// Test 10: Role permissions exist
$sql = "SELECT COUNT(*) as count FROM role_permissions";
$stmt = $conn->query($sql);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
test("Role permissions configured", $result['count'] > 0,
     "count={$result['count']}");

// Test 11: Critical permissions untuk PPIC role
$sql = "SELECT COUNT(*) as count 
        FROM role_permissions rp
        JOIN roles r ON rp.role_id = r.id
        WHERE r.role_name = 'PPIC' 
        AND rp.permission_name IN ('create_work_order', 'view_work_order')";
$stmt = $conn->query($sql);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
test("PPIC role memiliki SPK permissions", $result['count'] >= 2,
     "count={$result['count']}");

// Test 12: Critical permissions untuk Gudang role
$sql = "SELECT COUNT(*) as count 
        FROM role_permissions rp
        JOIN roles r ON rp.role_id = r.id
        WHERE r.role_name = 'Gudang' 
        AND rp.permission_name IN ('create_goods_receipt', 'create_material_issue')";
$stmt = $conn->query($sql);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
test("Gudang role memiliki GR/MI permissions", $result['count'] >= 2,
     "count={$result['count']}");

// Test 13: Critical permissions untuk Finance role
$sql = "SELECT COUNT(*) as count 
        FROM role_permissions rp
        JOIN roles r ON rp.role_id = r.id
        WHERE r.role_name = 'Finance' 
        AND rp.permission_name IN ('view_journal', 'approve_journal')";
$stmt = $conn->query($sql);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
test("Finance role memiliki journal permissions", $result['count'] >= 2,
     "count={$result['count']}");

// === SUMMARY ===
echo "\n=== SUMMARY ===\n";
echo "PASS: $pass  FAIL: $fail\n";

exit($fail > 0 ? 1 : 0);
