<?php
/**
 * Run: C:\xampp\php\php.exe tests\spk_stock_sync_test.php
 * Local MariaDB only. Clones definitions (never data) into a disposable schema.
 * The real GR create/QC and SPK stock/issue handlers run in child PHP processes
 * because their POST actions commit and exit on redirect. No stock is SQL-seeded.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once __DIR__ . '/../app/config/database.php';

function stockTestEnv(string $key, string $default): string {
    $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
    return $value === false ? $default : (string)$value;
}

$root = dirname(__DIR__);
$host = stockTestEnv('DB_HOST', '127.0.0.1');
$port = stockTestEnv('DB_PORT', '3306');
$source = stockTestEnv('DB_NAME', 'projek_sia');
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
    || !ctype_digit($port) || !preg_match('/^[a-zA-Z0-9_]+$/D', $source)) {
    fwrite(STDERR, "Use a local XAMPP/MariaDB database with a valid schema name.\n");
    exit(2);
}

if (($argv[1] ?? '') === '--fixture-worker') {
    $schema = $argv[2] ?? '';
    $routes = [
        'create_gr' => 'expenditure_procurement/gr_create.php',
        'qc_gr' => 'expenditure_procurement/gr_detail.php',
        'spk' => 'production/order_create.php',
        'issue' => 'production/material_issues.php',
        'mr' => 'production/material_requisitions.php',
    ];
    $route = $argv[3] ?? '';
    if (!preg_match('/^sia_spk_stock_test_[0-9a-f]{16}$/D', $schema) || $schema === $source || !isset($routes[$route])) {
        exit(2);
    }
    $_ENV['DB_HOST'] = $host;
    $_ENV['DB_PORT'] = $port;
    $_ENV['DB_NAME'] = $schema;
    $_ENV['SESSION_TIMEOUT_SECONDS'] = 600;
    require_once $root . '/app/includes/auth.php';
    require_once $root . '/app/includes/helpers.php';
    require_once $root . '/app/services/inventory_service.php';
    require_once $root . '/app/services/journal_service.php';
    require_once $root . '/app/services/notification_service.php';

    if (getDbConnection()->query('SELECT DATABASE()')->fetchColumn() !== $schema) {
        throw new RuntimeException('Worker database does not match disposable fixture.');
    }
    $request = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $_GET = $request['get'];
    $_POST = $request['post'];
    $_SERVER['REQUEST_METHOD'] = $_POST ? 'POST' : 'GET';
    $_SESSION = [
        'user_id' => 1, 'username' => 'stock-test', 'full_name' => 'Stock Test',
        'role_id' => 1, 'role_name' => 'Administrator', 'role_code' => 'admin',
    ];
    $_POST['csrf_token'] = getCsrfToken();
    ob_start();
    register_shutdown_function(static function () {
        global $errors, $materialMap;
        $lastError = error_get_last();
        ob_end_clean();
        $result = [
            'success' => $_SESSION['flash_success'] ?? null,
            'error' => $_SESSION['flash_error'] ?? null,
            'errors' => $errors ?? [],
            'materials' => $materialMap ?? [],
            'fatal' => $lastError && ($lastError['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))
                ? $lastError['message'] : null,
        ];
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    });
    require $root . '/app/modules/' . $routes[$route];
    exit;
}

function stockTestRequest(string $schema, string $route, array $get = [], array $post = []): array {
    $process = proc_open([PHP_BINARY, __FILE__, '--fixture-worker', $schema, $route], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException("Unable to run {$route} worker.");
    }
    fwrite($pipes[0], json_encode(['get' => $get, 'post' => $post], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $result = json_decode($stdout, true);
    if ($status !== 0 || !is_array($result) || !empty($result['fatal'])) {
        throw new RuntimeException("{$route} worker failed ({$status}): " . ($result['fatal'] ?? trim($stderr ?: $stdout)));
    }
    return $result;
}

function stockTestValue(PDO $db, string $sql, array $params = []) {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function stockTestCheck(bool $ok, string $label, $detail = ''): void {
    global $passed, $failed;
    $ok ? ++$passed : ++$failed;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($detail === '' ? '' : ' [' . json_encode($detail, JSON_UNESCAPED_UNICODE) . ']') . PHP_EOL;
}

function stockTestSuccess(array $response, string $route): void {
    if (empty($response['success'])) {
        throw new RuntimeException($route . ' did not succeed: ' . json_encode($response, JSON_UNESCAPED_UNICODE));
    }
}

$passed = $failed = 0;
$schema = 'sia_spk_stock_test_' . bin2hex(random_bytes(8));
$created = false;
try {
    $server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", stockTestEnv('DB_USER', 'root'), stockTestEnv('DB_PASS', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $tables = $server->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'");
    $tables->execute([$source]);
    $tableNames = $tables->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('stock_balances', $tableNames, true)) {
        throw new RuntimeException("{$source} does not contain the migrated SIA database.");
    }
    $server->exec("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    $server->exec("USE `{$schema}`");
    $server->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($tableNames as $table) {
        $escaped = str_replace('`', '``', $table);
        $ddl = $server->query("SHOW CREATE TABLE `{$source}`.`{$escaped}`")->fetch(PDO::FETCH_NUM)[1];
        $server->exec($ddl);
    }
    $server->exec('SET FOREIGN_KEY_CHECKS=1');
    $migration = file_get_contents($root . '/database/migrations/20261216_link_material_lots.sql');
    $migration = preg_replace('/^--.*$/m', '', $migration);
    foreach (explode(';', $migration) as $ddl) {
        if (trim($ddl) === '') continue;
        preg_match('/ALTER TABLE (\w+)\s+ADD COLUMN (\w+)/i', $ddl, $names);
        if (!$names || !stockTestValue($server, 'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$names[1], $names[2]])) {
            $server->exec($ddl);
        }
    }
    $server->exec("SET time_zone = '" . APP_MYSQL_TIMEZONE . "'");
    echo "Disposable database: {$schema} (DDL only from {$source})\n";

    $seed = [
        "INSERT INTO roles (id,role_code,role_name) VALUES (1,'admin','Administrator')",
        "INSERT INTO users (id,username,password_hash,full_name,email,role_id) VALUES (1,'stock-test','not-a-login','Stock Test','stock-test@example.invalid',1)",
        "INSERT INTO units (id,code,name) VALUES (1,'KG','kg')",
        "INSERT INTO item_categories (id,code,name,type) VALUES (1,'RAW','Raw','bahan_baku'),(2,'FG','FG','barang_jadi')",
        "INSERT INTO items (id,code,name,category_id,unit_id,cost_price) VALUES (1,'RAW-A','Fixture Raw A',1,1,1000),(2,'FG-A','Fixture Product',2,1,0),(3,'RAW-B','Fixture Raw B',1,1,500)",
        "INSERT INTO warehouses (id,code,name,type) VALUES (1,'WH-A','Material A','bahan_baku'),(2,'WH-B','Material B','bahan_baku'),(3,'WH-FG','Finished','barang_jadi')",
        "INSERT INTO suppliers (id,code,name) VALUES (1,'SUP-A','Fixture Supplier')",
        "INSERT INTO accounts (id,code,name,type) VALUES (1,'1310','Raw Material','asset'),(2,'1330','WIP','asset')",
        "INSERT INTO purchase_orders (id,po_number,supplier_id,po_date,status,created_by) VALUES (1,'PO-DIRECT',1,CURDATE(),'approved',1),(2,'PO-QC',1,CURDATE(),'approved',1),(3,'PO-OTHER',1,CURDATE(),'approved',1)",
        "INSERT INTO purchase_order_items (id,purchase_order_id,item_id,qty_ordered) VALUES (1,1,3,2),(2,2,1,13),(3,3,1,20)",
        "INSERT INTO goods_receipts (id,gr_number,purchase_order_id,supplier_id,warehouse_id,receipt_date,status,created_by) VALUES (1,'GR-QC',2,1,1,CURDATE(),'inspecting',1),(2,'GR-OTHER',3,1,2,CURDATE(),'inspecting',1)",
        "INSERT INTO goods_receipt_items (id,goods_receipt_id,purchase_order_item_id,item_id,batch_number,expiry_date,qty_received) VALUES
            (1,1,2,1,'LATER',DATE_ADD(CURDATE(),INTERVAL 60 DAY),5),
            (2,1,2,1,'EARLIER',DATE_ADD(CURDATE(),INTERVAL 30 DAY),3),
            (3,1,2,1,'REJECTED',DATE_ADD(CURDATE(),INTERVAL 14 DAY),4),
            (4,2,3,1,'OTHER-WH',DATE_ADD(CURDATE(),INTERVAL 7 DAY),20),
            (5,1,2,1,'EXPIRED',DATE_SUB(CURDATE(),INTERVAL 1 DAY),1)",
        "INSERT INTO production_orders (id,po_number,product_item_id,warehouse_material_id,warehouse_output_id,target_qty,planned_start,planned_end,status,created_by) VALUES
            (1,'SPK-DIRECT',2,1,3,1,CURDATE(),CURDATE(),'waiting_material',1),(2,'SPK-MR',2,1,3,1,CURDATE(),CURDATE(),'waiting_material',1)",
        "INSERT INTO production_materials (id,production_order_id,item_id,qty_planned,unit_id) VALUES (1,1,1,4,1),(2,2,1,2,1)",
        "INSERT INTO material_requisitions (id,requisition_number,production_order_id,warehouse_id,request_date,status,requested_by) VALUES (1,'MR-TEST',2,1,CURDATE(),'approved',1)",
        "INSERT INTO material_requisition_items (material_requisition_id,item_id,unit_id,qty_requested) VALUES (1,1,1,2)",
    ];
    foreach ($seed as $sql) {
        $server->exec($sql);
    }

    $request = static fn(string $route, array $get = [], array $post = []): array => stockTestRequest($schema, $route, $get, $post);
    $balance = static fn(int $item, int $wh): float => (float)stockTestValue($server,
        'SELECT qty_available FROM stock_balances WHERE item_id = ? AND warehouse_id = ?', [$item, $wh]);
    $issues = static fn(): int => (int)stockTestValue($server, 'SELECT COUNT(*) FROM material_issues');
    $issue = static fn($qty, string $lot = ''): array => $request('issue', ['pdo_id' => 1], [
        'submit_material_issue' => 1, 'issue_date' => date('Y-m-d'), 'pm_id' => [1], 'item_id' => [1], 'qty_issue' => [$qty], 'lot_batch' => [$lot],
    ]);
    $cancelIssue = static fn(int $id): array => $request('issue', [], ['action_cancel_issue' => 1, 'material_issue_id' => $id, 'cancel_reason' => 'Fixture reversal']);
    $lots = static function (int $id) use ($server): array {
        $stmt = $server->prepare('SELECT lot_batch, qty FROM material_issue_items WHERE material_issue_id = ? ORDER BY id');
        $stmt->execute([$id]);
        return array_map(static fn(array $row): array => [$row['lot_batch'], (float)$row['qty']], $stmt->fetchAll());
    };

    stockTestCheck($balance(1, 1) === 0.0 && $balance(1, 2) === 0.0, 'Pending receipts do not appear in stock');
    stockTestSuccess($request('qc_gr', ['id' => 2], ['action' => 'qc_decision']), 'QC receipt in warehouse B');
    stockTestCheck($balance(1, 1) === 0.0 && $balance(1, 2) === 20.0, 'QC receipt only credits its warehouse');
    $unavailable = $issue(1);
    stockTestCheck(empty($unavailable['success']) && $issues() === 0 && $balance(1, 2) === 20.0, 'SPK cannot issue material from another warehouse');

    stockTestSuccess($request('create_gr', ['po_id' => 1], [
        'submit_gr' => 1, 'warehouse_id' => 1, 'poi_id' => [1], 'item_id' => [3], 'qty_received' => [2],
        'qty_accepted' => [2], 'qty_rejected' => [0], 'batch_number' => ['DIRECT-LOT'], 'expiry_date' => [date('Y-m-d', strtotime('+90 days'))],
    ]), 'Direct receipt');
    stockTestCheck($balance(3, 1) === 2.0 && $balance(1, 1) === 0.0, 'Direct receipt credits only its item and warehouse');
    $directLot = stockTestValue($server, 'SELECT batch_number FROM goods_receipt_items WHERE item_id = 3');
    stockTestCheck($directLot === 'DIRECT-LOT' && stockTestValue($server, 'SELECT expiry_date FROM goods_receipt_items WHERE item_id = 3') === date('Y-m-d', strtotime('+90 days')), 'Direct GR persists lot and expiry for FEFO', $directLot);

    $qcPost = ['action' => 'qc_decision', 'items' => [
        3 => ['qty_accepted' => 0, 'qty_rejected' => 4],
    ]];
    stockTestSuccess($request('qc_gr', ['id' => 1], $qcPost), 'Partial QC receipt in warehouse A');
    // Physical balance includes the accepted expired lot; FEFO must not issue it.
    stockTestCheck($balance(1, 1) === 9.0 && $balance(1, 2) === 20.0, 'Partial QC receipt adds accepted quantity only');
    $receiptMoves = static fn(): int => (int)stockTestValue($server, "SELECT COUNT(*) FROM stock_movements WHERE ref_type='goods_receipt' AND ref_id=1 AND qty_in > 0");
    $beforeReplay = $receiptMoves();
    $request('qc_gr', ['id' => 1], $qcPost);
    stockTestCheck($balance(1, 1) === 9.0 && $beforeReplay > 0 && $receiptMoves() === $beforeReplay, 'Replaying receipt QC does not duplicate stock or movements');
    $view = $request('spk', ['warehouse_material_id' => 1]);
    $material = $view['materials'][1] ?? [];
    stockTestCheck((float)($material['stock_available'] ?? -1) === 8.0 && (float)($material['stock_map'][2] ?? -1) === 20.0, 'SPK loader excludes expired stock and reads live item-by-warehouse balances');

    $tooMuch = $request('issue', ['pdo_id' => 1], [
        'submit_material_issue' => 1, 'issue_date' => date('Y-m-d'), 'pm_id' => [1, 1],
        'item_id' => [1, 1], 'qty_issue' => [5, 5], 'lot_batch' => ['', ''],
    ]);
    stockTestCheck(empty($tooMuch['success']) && $issues() === 0 && $balance(1, 1) === 9.0
        && (float)stockTestValue($server, 'SELECT qty_actual FROM production_materials WHERE id=1') === 0.0
        && (int)stockTestValue($server, "SELECT COUNT(*) FROM stock_movements WHERE ref_type='material_issue'") === 0,
        'Combined shortage leaves balance, movements and SPK usage unchanged', $tooMuch['errors']);

    stockTestSuccess($issue(4), 'Direct material issue');
    $issueId = (int)stockTestValue($server, 'SELECT MAX(id) FROM material_issues WHERE production_order_id=1');
    stockTestCheck($lots($issueId) === [['EARLIER', 3.0], ['LATER', 1.0]], 'Auto-FEFO splits 4 kg across the earliest eligible lots', $lots($issueId));
    stockTestCheck($balance(1, 1) === 5.0 && $balance(1, 2) === 20.0 && $balance(3, 1) === 2.0, 'Issue debits only SPK item/warehouse');
    stockTestCheck((float)stockTestValue($server, 'SELECT qty_actual FROM production_materials WHERE id=1') === 4.0
        && stockTestValue($server, 'SELECT status FROM production_orders WHERE id=1') === 'in_progress', 'Issue updates SPK actual usage and status');
    $moveQty = stockTestValue($server, "SELECT SUM(qty_out) FROM stock_movements WHERE ref_type='material_issue' AND ref_id=? AND item_id=1 AND warehouse_id=1", [$issueId]);
    $lastMove = stockTestValue($server, "SELECT balance_after FROM stock_movements WHERE ref_type='material_issue' AND ref_id=? ORDER BY id DESC LIMIT 1", [$issueId]);
    stockTestCheck((float)$moveQty === 4.0 && (float)$lastMove === 5.0, 'Issue movements reconcile to the ending balance');
    $view = $request('spk', ['warehouse_material_id' => 1]);
    stockTestCheck((float)($view['materials'][1]['stock_available'] ?? -1) === 4.0, 'SPK loader reflects usable post-issue balance, excluding expired stock');

    foreach (['EARLIER' => 'depleted lot', 'REJECTED' => 'rejected lot', 'OTHER-WH' => 'lot from another warehouse', 'EXPIRED' => 'expired lot'] as $lot => $label) {
        $before = $issues();
        $response = $issue(1, $lot);
        stockTestCheck(empty($response['success']) && $issues() === $before && $balance(1, 1) === 5.0, 'Explicit issue rejects ' . $label);
        if ($issues() > $before) {
            $extra = (int)stockTestValue($server, 'SELECT MAX(id) FROM material_issues WHERE production_order_id=1');
            stockTestSuccess($cancelIssue($extra), 'Reversal of unexpected issue');
        }
    }
    $before = $issues();
    $expiredOnlyRemainder = $issue(5);
    stockTestCheck(empty($expiredOnlyRemainder['success']) && $issues() === $before && $balance(1, 1) === 5.0,
        'Auto-FEFO rejects an issue that needs expired stock despite sufficient physical balance');
    if ($issues() > $before) {
        $extra = (int)stockTestValue($server, 'SELECT MAX(id) FROM material_issues WHERE production_order_id=1');
        stockTestSuccess($cancelIssue($extra), 'Reversal of unexpected issue using expired stock');
    }
    stockTestSuccess($cancelIssue($issueId), 'Direct material issue cancellation');
    stockTestCheck($balance(1, 1) === 9.0 && (float)stockTestValue($server, 'SELECT qty_actual FROM production_materials WHERE id=1') === 0.0, 'Cancelling issue restores balance and SPK actual usage');

    stockTestSuccess($request('mr', [], ['action' => 'issue_materials', 'mr_id' => 1]), 'Issue via material requisition');
    $mrIssue = (int)stockTestValue($server, 'SELECT MAX(id) FROM material_issues WHERE production_order_id=2');
    stockTestCheck($balance(1, 1) === 7.0 && $balance(1, 2) === 20.0, 'MR issue debits its own warehouse');
    stockTestCheck($lots($mrIssue) === [['EARLIER', 2.0]], 'MR issue uses the restored earliest eligible lot', $lots($mrIssue));
    stockTestCheck((float)stockTestValue($server, 'SELECT qty_actual FROM production_materials WHERE id=2') === 2.0, 'MR issue updates SPK actual usage');

    // MR reversal checks are separate from the existing FEFO assertions above.
    $mrStatus = static fn(): string => stockTestValue($server, 'SELECT status FROM material_requisitions WHERE id=1');
    $mrQty = static fn(): float => (float)stockTestValue($server, 'SELECT qty_issued FROM material_requisition_items WHERE material_requisition_id=1');
    $mrActual = static fn(): float => (float)stockTestValue($server, 'SELECT qty_actual FROM production_materials WHERE id=2');
    $earlierBalance = static fn(): float => (float)stockTestValue($server, "SELECT pb.current_qty FROM product_batches pb JOIN goods_receipt_items gri ON pb.goods_receipt_item_id = gri.id WHERE gri.batch_number='EARLIER'");
    stockTestCheck((int)stockTestValue($server, 'SELECT material_requisition_id FROM material_issues WHERE id=?', [$mrIssue]) === 1
        && $mrStatus() === 'issued' && $mrQty() === 2.0, 'MR-generated issue links to its issued requisition and quantity');

    stockTestSuccess($request('issue', ['pdo_id' => 2], [
        'submit_material_issue' => 1, 'issue_date' => date('Y-m-d'), 'pm_id' => [2],
        'item_id' => [1], 'qty_issue' => [1], 'lot_batch' => ['LATER'],
    ]), 'Unlinked issue on the same SPK');
    $unlinkedIssue = (int)stockTestValue($server, 'SELECT MAX(id) FROM material_issues WHERE production_order_id=2');
    stockTestSuccess($cancelIssue($unlinkedIssue), 'Unlinked material issue cancellation');
    stockTestCheck($mrStatus() === 'issued' && $mrQty() === 2.0 && $mrActual() === 2.0 && $balance(1, 1) === 7.0,
        'Cancelling an issue without an MR link does not alter MR history');

    $server->exec('UPDATE material_requisition_items SET qty_issued=1 WHERE material_requisition_id=1');
    $mismatchedCancel = $cancelIssue($mrIssue);
    stockTestCheck(empty($mismatchedCancel['success']) && $mrStatus() === 'issued' && $mrQty() === 1.0
        && $mrActual() === 2.0 && $balance(1, 1) === 7.0 && $earlierBalance() === 1.0
        && stockTestValue($server, 'SELECT status FROM material_issues WHERE id=?', [$mrIssue]) === 'issued',
        'MR cancellation rejects changed requisition quantities without altering the issue or stock');
    $server->exec('UPDATE material_requisition_items SET qty_issued=2 WHERE material_requisition_id=1');

    stockTestSuccess($cancelIssue($mrIssue), 'Approved MR issue cancellation');
    stockTestCheck($mrStatus() === 'approved' && $mrQty() === 0.0 && $mrActual() === 0.0
        && $balance(1, 1) === 9.0 && $earlierBalance() === 3.0, 'MR cancellation restores approved state, issued quantity, SPK usage and exact lot');
    $repeatCancel = $cancelIssue($mrIssue);
    stockTestCheck(empty($repeatCancel['success']) && $mrStatus() === 'approved' && $mrQty() === 0.0
        && $balance(1, 1) === 9.0 && $earlierBalance() === 3.0, 'MR cancellation cannot be replayed');

    $server->exec("UPDATE material_requisitions SET status='submitted' WHERE id=1");
    stockTestSuccess($request('mr', [], ['action' => 'issue_materials', 'mr_id' => 1]), 'Reissue from submitted MR');
    $reissue = (int)stockTestValue($server, "SELECT id FROM material_issues WHERE material_requisition_id=1 AND status='issued'");
    $oldCancel = $cancelIssue($mrIssue);
    stockTestCheck($reissue > $mrIssue && empty($oldCancel['success']) && $mrStatus() === 'issued'
        && $mrQty() === 2.0 && $mrActual() === 2.0 && $earlierBalance() === 1.0, 'Reissue allocates the restored lot; the cancelled slip cannot reverse the new issue');
    stockTestSuccess($cancelIssue($reissue), 'Submitted MR issue cancellation');
    stockTestCheck($mrStatus() === 'submitted' && $mrQty() === 0.0 && $mrActual() === 0.0
        && $balance(1, 1) === 9.0 && $earlierBalance() === 3.0, 'Reissue cancellation restores the distinct submitted state');
} catch (Throwable $e) {
    ++$failed;
    fwrite(STDERR, 'ERROR ' . $e->getMessage() . PHP_EOL);
} finally {
    if ($created) {
        try {
            $server->exec("DROP DATABASE `{$schema}`");
            echo "Dropped disposable database: {$schema}\n";
        } catch (Throwable $e) {
            ++$failed;
            fwrite(STDERR, "Could not drop disposable database {$schema}: " . $e->getMessage() . PHP_EOL);
        }
    }
}
echo "SUMMARY {$passed} PASS, {$failed} FAIL\n";
exit($failed ? 1 : 0);
