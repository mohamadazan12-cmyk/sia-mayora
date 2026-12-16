<?php
/**
 * Quick Verification: Critical Tables & Connectivity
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

echo "=== QUICK VERIFICATION ===\n";

// Test critical tables exist and have data
$tables = [
    'product_batches' => 'goods_receipt_item_id',
    'material_issues' => 'material_requisition_id', 
    'material_issue_items' => 'product_batch_id',
    'journals' => 'id',
    'journal_entries' => 'journal_id',
    'role_permissions' => 'role_id'
];

foreach ($tables as $table => $key_column) {
    try {
        $sql = "SELECT COUNT(*) as cnt FROM `$table`";
        $stmt = $conn->query($sql);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        test("Table $table accessible", true, "rows={$result['cnt']}");
        
        // Verify new column exists for hotfix tables
        if (in_array($table, ['product_batches', 'material_issues', 'material_issue_items'])) {
            $sql = "SELECT `$key_column` FROM `$table` LIMIT 1";
            $stmt = $conn->query($sql);
            test("Column $table.$key_column exists", true);
        }
    } catch (PDOException $e) {
        test("Table $table accessible", false, $e->getMessage());
    }
}

// Verify double-entry balance (sample)
try {
    $sql = "SELECT journal_id, 
                   SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END) as debit,
                   SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as credit
            FROM journal_entries 
            GROUP BY journal_id 
            HAVING ABS(debit - credit) > 0.01
            LIMIT 1";
    $stmt = $conn->query($sql);
    $unbalanced = $stmt->fetch(PDO::FETCH_ASSOC);
    test("Double-entry balance check", $unbalanced === false, 
         $unbalanced ? "journal_id={$unbalanced['journal_id']} unbalanced" : "all balanced");
} catch (PDOException $e) {
    test("Double-entry balance check", false, $e->getMessage());
}

echo "\n=== SUMMARY ===\n";
echo "PASS: $pass  FAIL: $fail\n";

exit($fail > 0 ? 1 : 0);
