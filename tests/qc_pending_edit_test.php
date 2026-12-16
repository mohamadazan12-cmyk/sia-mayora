<?php
// CLI only. Each request uses connection-local temporary fixtures, never real QC records.
if (PHP_SAPI !== 'cli') exit(1);
$edit = ['action'=>'edit_qc', 'parameters'=>'Temperature', 'findings'=>'', 'result'=>'pending', 'notes'=>'draft'];
$note = ['action'=>'submission_note', 'submission_note'=>'Shift correction'];
$cases = [
    'QC draft' => ['qc', $edit, 'draft'],
    'Admin draft' => ['admin', $edit, 'draft'],
    'Final needs findings' => ['qc', ['result'=>'pass'] + $edit, 'deny'],
    'Final missing output rolls back' => ['qc', ['result'=>'pass','findings'=>'tested'] + $edit, 'deny'],
    'PPIC own submission' => ['ppic', $note, 'note'],
    'PPIC other owner' => ['ppic', $note, 'deny', 'pending', 9],
    'PPIC unknown owner' => ['ppic', $note, 'deny', 'pending', null],
    'PPIC forged result' => ['ppic', $note + ['result'=>'pass'], 'deny'],
    'PPIC forged findings' => ['ppic', $note + ['findings'=>'tested'], 'deny'],
    'PPIC draft' => ['ppic', $edit, 'deny'],
    'PPIC final' => ['ppic', ['result'=>'pass','findings'=>'OK'] + $edit, 'deny'],
    'PPIC delete' => ['ppic', ['action'=>'delete_qc'], 'deny'],
    'PPIC create' => ['ppic', ['action'=>'create_qc'], 'deny'],
    'PPIC locked' => ['ppic', $note, 'deny', 'pass'],
    'QC locked' => ['qc', $edit, 'deny', 'conditional'],
    'Admin locked delete' => ['admin', ['action'=>'delete_qc'], 'deny', 'fail'],
    'QC receipt' => ['qc', $edit, 'deny', 'pending', 4, 'goods_receipt'],
    'PPIC receipt' => ['ppic', $note, 'deny', 'pending', 4, 'goods_receipt'],
    'Invalid CSRF' => ['qc', $edit, 'csrf'],
];
if (!isset($argv[1])) {
    foreach (array_keys($cases) as $i => $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$i, $output, $code);
        if ($code || end($output) !== 'PASS') throw new RuntimeException($name.': '.implode(' ', $output));
    }
    echo count($cases)." QC pending POST checks passed.\n";
    exit;
}
[$role, $payload, $expect, $result, $owner, $type] = array_values($cases)[(int)$argv[1]] + [3=>'pending',4=>4,5=>'production'];
require_once __DIR__.'/../app/config/database.php';
require_once __DIR__.'/../app/includes/csrf.php';
$_ENV = ['DB_HOST'=>'127.0.0.1','DB_PORT'=>'3306','DB_USER'=>'root','DB_PASS'=>'','DB_NAME'=>'sia_prod_restore_e438d0c087ea'];
$db = getDbConnection();
foreach (['qc_inspections','production_orders','production_outputs','items','units'] as $table) {
    $db->exec("CREATE TEMPORARY TABLE `$table` AS SELECT * FROM `$table` WHERE 0");
}
$db->exec('ALTER TABLE qc_inspections ADD PRIMARY KEY (id)');
$db->exec("INSERT INTO items (id, name, code) VALUES (1, 'Product', 'X')");
$db->exec("INSERT INTO production_orders (id, po_number, product_item_id) VALUES (1, 'PO', 1)");
$db->prepare("INSERT INTO qc_inspections (id, inspection_number, ref_type, ref_id, inspection_date, inspector_id, parameters, result, findings, notes, created_by) VALUES (1,'QC',?,1,CURDATE(),4,'Original',?,'','Prior notes',?)")->execute([$type,$result,$owner]);
function currentUser() { return ['id'=>$GLOBALS['role']==='ppic' ? 4 : 5]; }
function hasRole($roles) { return in_array($GLOBALS['role'], $roles, true); }
function setFlash($level, $message) { $GLOBALS['flash'] = [$level,$message]; }
function logAudit(...$args) { $GLOBALS['audit'][] = $args; }
function fixture() { return $GLOBALS['db']->query('SELECT * FROM qc_inspections')->fetch(); }
$before = fixture();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['csrf_token'] = 'valid';
$_POST = $payload + ['qc_id'=>'1', 'csrf_token'=>$expect==='csrf' ? 'bad' : 'valid'];
register_shutdown_function(function () use ($db, $before, $expect) {
    $row = fixture();
    $success = in_array($expect, ['draft','note'], true);
    $ok = !$db->inTransaction() && !error_get_last() && count($GLOBALS['audit'] ?? []) === (int)$success;
    $ok = $ok && ($expect==='csrf' ? http_response_code()===403 : ($GLOBALS['flash'][0] ?? '')===($success?'success':'error'));
    if ($success) {
        $before['updated_at'] = $row['updated_at'];
        $before['updated_by'] = currentUser()['id'];
        if ($expect==='draft') {
            $before['parameters'] = 'Temperature';
            $before['notes'] = 'draft';
        } else {
            $before['notes'] .= "\n[PPIC #4] Shift correction";
        }
    }
    echo "\n", ($ok && $row === $before ? 'PASS' : 'FAIL '.json_encode($GLOBALS['flash'] ?? [])), "\n";
});
require __DIR__.'/../app/modules/production/qc_inspections.php';
