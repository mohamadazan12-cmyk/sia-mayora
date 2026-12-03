<?php
/**
 * Comprehensive E2E HTTP Test for 8 Debit Memo / Supplier Return Bugs
 * Tests real sessions & roles: purchasing, manager, finance, gudang, qc, admin
 */
require_once __DIR__ . '/../app/config/database.php';

$baseUrl = 'http://127.0.0.1:8088';
$db = getDbConnection();
$passed = 0;
$failed = 0;

function tcheck($name, $cond, $detail = '') {
    global $passed, $failed;
    if ($cond) {
        echo "  [PASS] {$name}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$name}" . ($detail ? " -> {$detail}" : "") . "\n";
        $failed++;
    }
}

function httpReq($url, $method = 'GET', $postData = null, $cookieFile = null) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    if ($cookieFile) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData ?? []));
    }
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body ?: ''];
}

function loginAs($baseUrl, $username, $password = 'password') {
    $ck = tempnam(sys_get_temp_dir(), 'dm_ck_');
    $p = httpReq("{$baseUrl}/index.php?page=login", 'GET', null, $ck);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $p['body'], $m);
    httpReq("{$baseUrl}/index.php?page=login", 'POST', [
        'csrf_token' => $m[1] ?? '',
        'username'   => $username,
        'password'   => $password,
    ], $ck);
    return $ck;
}

function getTokens($baseUrl, $ck) {
    $res = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'GET', null, $ck);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $res['body'], $mc);
    preg_match('/name="form_token"\s+value="([^"]+)"/', $res['body'], $mf);
    return ['csrf' => $mc[1] ?? '', 'form' => $mf[1] ?? '', 'body' => $res['body'], 'code' => $res['code']];
}

echo "=== E2E TEST: 8 BUGS RETUR PEMASOK & NOTA DEBIT ===\n\n";

$ckPurch = loginAs($baseUrl, 'purchasing');
$ckMgr   = loginAs($baseUrl, 'manager');
$ckFin   = loginAs($baseUrl, 'finance');
$ckGud   = loginAs($baseUrl, 'gudang');
$ckAdmin = loginAs($baseUrl, 'admin');

// 1. Page load & no PHP errors + Bug 7 CSS modal/dropdown checks
$tPurch = getTokens($baseUrl, $ckPurch);
tcheck('1.1 Purchasing can open returns page (HTTP 200)', $tPurch['code'] === 200);
tcheck('1.2 No PHP errors on returns page', !preg_match('/Fatal error:|Parse error:|SQLSTATE\[|Uncaught/i', $tPurch['body']));
tcheck('7.1 Modal has overflow-y auto & max-height 90vh (Bug 7)', strpos($tPurch['body'], 'max-height: 90vh') !== false && strpos($tPurch['body'], 'overflow-y: auto') !== false);
tcheck('7.2 Dropdowns have max-width 100% & box-sizing border-box (Bug 7)', strpos($tPurch['body'], 'max-width: 100%') !== false && strpos($tPurch['body'], 'box-sizing: border-box') !== false);
tcheck('1.3 Invoice options carry data-supplier-id for vendor filter (Bug 1)', strpos($tPurch['body'], 'data-supplier-id="10"') !== false);

// 2. Bug 1: Cross-vendor claim rejected by backend
$resCross = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tPurch['csrf'],
    'form_token' => $tPurch['form'],
    'action'     => 'create_debit_memo',
    'supplier_id' => 1, // PT Bogasari
    'supplier_invoice_id' => 128, // VINV-202611-0001 belongs to supplier 13
    'memo_date'  => date('Y-m-d'),
    'amount'     => 100000,
    'reason'     => 'Uji klaim lintas vendor harus ditolak backend',
], $ckPurch);
tcheck('1.4 Cross-vendor claim rejected at backend (Bug 1)', stripos($resCross['body'], 'lintas vendor') !== false);

// 3. Bug 2: Over-limit invoice & over-limit GR rejected
$tPurch = getTokens($baseUrl, $ckPurch);
$resOverInv = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tPurch['csrf'],
    'form_token' => $tPurch['form'],
    'action'     => 'create_debit_memo',
    'supplier_id' => 10,
    'supplier_invoice_id' => 129, // balance 1,886,000
    'memo_date'  => date('Y-m-d'),
    'amount'     => 9999999,
    'reason'     => 'Uji nominal melebihi sisa utang faktur',
], $ckPurch);
tcheck('2.1 Amount exceeding invoice balance rejected (Bug 2)', stripos($resOverInv['body'], 'melebihi sisa utang') !== false);

$tPurch = getTokens($baseUrl, $ckPurch);
$resOverGr = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tPurch['csrf'],
    'form_token' => $tPurch['form'],
    'action'     => 'create_debit_memo',
    'supplier_id' => 1,
    'goods_receipt_item_id' => 136, // GR-202611-0005, max 936,000
    'memo_date'  => date('Y-m-d'),
    'amount'     => 2000000,
    'reason'     => 'Uji nominal melebihi nilai barang ditolak QC',
], $ckPurch);
tcheck('2.2 Amount exceeding rejected QC value rejected (Bug 2)', stripos($resOverGr['body'], 'melebihi nilai barang ditolak') !== false);

// 4. Bug 4: Short reason & invalid amount rejected
$tPurch = getTokens($baseUrl, $ckPurch);
$resShort = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tPurch['csrf'],
    'form_token' => $tPurch['form'],
    'action'     => 'create_debit_memo',
    'supplier_id' => 10,
    'supplier_invoice_id' => 129,
    'memo_date'  => date('Y-m-d'),
    'amount'     => 10000,
    'reason'     => 'test',
], $ckPurch);
tcheck('4.1 Short reason (<10 chars) rejected (Bug 4)', stripos($resShort['body'], 'minimal 10 karakter') !== false);

// 5. Bug 8: Mismatched invoice vs GR/PO relation rejected
$tPurch = getTokens($baseUrl, $ckPurch);
$resRel = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tPurch['csrf'],
    'form_token' => $tPurch['form'],
    'action'     => 'create_debit_memo',
    'supplier_id' => 13,
    'supplier_invoice_id' => 128, // supplier 13, GR 131
    'goods_receipt_item_id' => 136, // supplier 1, GR 134
    'memo_date'  => date('Y-m-d'),
    'amount'     => 100000,
    'reason'     => 'Uji validasi relasi silang pemasok GR dan faktur',
], $ckPurch);
tcheck('8.1 Mismatched supplier/GR/Invoice relation rejected (Bug 8)', stripos($resRel['body'], 'lintas vendor') !== false || stripos($resRel['body'], 'Relasi tidak cocok') !== false);

// 6. RBAC: Gudang cannot create debit memo
$tGud = getTokens($baseUrl, $ckGud);
$countBeforeGud = (int)$db->query("SELECT COUNT(*) FROM debit_memos")->fetchColumn();
$resGud = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tGud['csrf'] ?: $tPurch['csrf'],
    'form_token' => $tGud['form'],
    'action'     => 'create_debit_memo',
    'supplier_id' => 10,
    'supplier_invoice_id' => 129,
    'memo_date'  => date('Y-m-d'),
    'amount'     => 50000,
    'reason'     => 'Gudang tidak boleh mengajukan nota debit',
], $ckGud);
$countAfterGud = (int)$db->query("SELECT COUNT(*) FROM debit_memos")->fetchColumn();
tcheck('4.2 Gudang blocked from creating Debit Memo (RBAC)', $countAfterGud === $countBeforeGud);

// 7. Full Workflow: Purchasing Create -> Double Submit Blocked -> Self-Approval Blocked -> Manager Approve -> Finance Post -> Print -> Void
$tPurch = getTokens($baseUrl, $ckPurch);
$savedFormToken = $tPurch['form'];
$resCreate = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tPurch['csrf'],
    'form_token' => $savedFormToken,
    'action'     => 'create_debit_memo',
    'supplier_id' => 10,
    'supplier_invoice_id' => 129,
    'memo_date'  => date('Y-m-d'),
    'amount'     => 500000,
    'reason'     => 'Klaim selisih harga faktur VINV-202611-0002 uji E2E',
], $ckPurch);

$dmRow = $db->query("SELECT * FROM debit_memos ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$dmId = (int)$dmRow['id'];
$dmNum = $dmRow['memo_number'];
tcheck('6.1 New document number uses DN-YYYYMM-XXXX format (Bug 6)', preg_match('/^DN-\d{6}-\d{4}$/', $dmNum) === 1, $dmNum);
tcheck('4.3 Created status is draft (awaiting Manager)', $dmRow['status'] === 'draft');

// Double submit with same form_token
$resDoubleSub = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tPurch['csrf'],
    'form_token' => $savedFormToken,
    'action'     => 'create_debit_memo',
    'supplier_id' => 10,
    'supplier_invoice_id' => 129,
    'memo_date'  => date('Y-m-d'),
    'amount'     => 500000,
    'reason'     => 'Double submit test dengan token sama',
], $ckPurch);
tcheck('4.4 Double submit with reused token rejected', stripos($resDoubleSub['body'], 'double submit') !== false);

// Purchasing cannot approve
$tPurch = getTokens($baseUrl, $ckPurch);
$resPurchApp = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tPurch['csrf'],
    'action'     => 'approve_debit_memo',
    'memo_id'    => $dmId,
], $ckPurch);
tcheck('4.5 Purchasing blocked from approving (RBAC)', stripos($resPurchApp['body'], 'Hanya Manager') !== false);

// Self-approval test: Admin creates a draft and tries to approve own draft
$tAdmin = getTokens($baseUrl, $ckAdmin);
httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tAdmin['csrf'],
    'form_token' => $tAdmin['form'],
    'action'     => 'create_debit_memo',
    'supplier_id' => 10,
    'supplier_invoice_id' => 129,
    'memo_date'  => date('Y-m-d'),
    'amount'     => 100000,
    'reason'     => 'Uji larangan self approval oleh pembuat dokumen',
], $ckAdmin);
$selfDm = $db->query("SELECT * FROM debit_memos ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$tAdmin = getTokens($baseUrl, $ckAdmin);
$resSelfApp = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tAdmin['csrf'],
    'action'     => 'approve_debit_memo',
    'memo_id'    => (int)$selfDm['id'],
], $ckAdmin);
tcheck('4.6 Self-approval explicitly blocked (Bug 4)', stripos($resSelfApp['body'], 'Self-approval dilarang') !== false);
// Void the selfDm draft cleanly as Finance
$tFin = getTokens($baseUrl, $ckFin);
httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tFin['csrf'],
    'action'     => 'void_debit_memo',
    'memo_id'    => (int)$selfDm['id'],
    'void_reason'=> 'Cleanup test self-approval draft E2E',
], $ckFin);

// Manager approves $dmId
$tMgr = getTokens($baseUrl, $ckMgr);
$resApp = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tMgr['csrf'],
    'action'     => 'approve_debit_memo',
    'memo_id'    => $dmId,
], $ckMgr);
$dmAfterApp = $db->query("SELECT status FROM debit_memos WHERE id = {$dmId}")->fetchColumn();
tcheck('4.7 Manager approves Debit Memo -> status approved', $dmAfterApp === 'approved');

// Manager cannot post journal
$tMgr = getTokens($baseUrl, $ckMgr);
$resMgrPost = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tMgr['csrf'],
    'action'     => 'post_debit_memo',
    'memo_id'    => $dmId,
], $ckMgr);
$dmStatusAfterMgrPost = $db->query("SELECT status FROM debit_memos WHERE id = {$dmId}")->fetchColumn();
tcheck('4.8 Manager blocked from posting journal (RBAC)', $dmStatusAfterMgrPost === 'approved');

// Finance posts $dmId
$invBalBefore = (float)$db->query("SELECT balance FROM supplier_invoices WHERE id = 129")->fetchColumn();
$tFin = getTokens($baseUrl, $ckFin);
$resPost = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tFin['csrf'],
    'action'     => 'post_debit_memo',
    'memo_id'    => $dmId,
], $ckFin);
$dmAfterPost = $db->query("SELECT status FROM debit_memos WHERE id = {$dmId}")->fetchColumn();
$invBalAfter = (float)$db->query("SELECT balance FROM supplier_invoices WHERE id = 129")->fetchColumn();
$jePosted = $db->query("SELECT id, total_debit, total_credit, status FROM journal_entries WHERE ref_type='debit_memo' AND ref_id={$dmId}")->fetch(PDO::FETCH_ASSOC);

tcheck('4.9 Finance posts Debit Memo -> status applied', $dmAfterPost === 'applied');
tcheck('4.10 Invoice balance reduced by 500,000', abs(($invBalBefore - 500000) - $invBalAfter) < 0.01, "Before={$invBalBefore}, After={$invBalAfter}");
tcheck('4.11 Balanced journal entry created', $jePosted && $jePosted['status'] === 'posted' && abs((float)$jePosted['total_debit'] - 500000) < 0.01);

// Detail & Print View (Bug 5)
$resPrint = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns&print_id={$dmId}", 'GET', null, $ckFin);
tcheck('5.1 Print view renders HTTP 200 with memo number (Bug 5)', $resPrint['code'] === 200 && strpos($resPrint['body'], $dmNum) !== false);

// Purchasing cannot Void (RBAC)
$tPurch = getTokens($baseUrl, $ckPurch);
$resPurchVoid = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tPurch['csrf'],
    'action'     => 'void_debit_memo',
    'memo_id'    => $dmId,
    'void_reason'=> 'Purchasing tidak berhak melakukan void',
], $ckPurch);
tcheck('5.2 Purchasing blocked from Void (RBAC)', stripos($resPurchVoid['body'], 'Hanya Finance') !== false);

// Finance Voids $dmId (Bug 5)
$tFin = getTokens($baseUrl, $ckFin);
$resVoid = httpReq("{$baseUrl}/index.php?page=expenditure_procurement/returns", 'POST', [
    'csrf_token' => $tFin['csrf'],
    'action'     => 'void_debit_memo',
    'memo_id'    => $dmId,
    'void_reason'=> 'Uji void E2E membalikkan jurnal dan memulihkan utang',
], $ckFin);
$dmAfterVoid = $db->query("SELECT status FROM debit_memos WHERE id = {$dmId}")->fetchColumn();
$invBalRestored = (float)$db->query("SELECT balance FROM supplier_invoices WHERE id = 129")->fetchColumn();
$jeOrigAfter = $db->query("SELECT status FROM journal_entries WHERE id = " . (int)$jePosted['id'])->fetchColumn();
$jeRev = $db->query("SELECT id, total_debit, status FROM journal_entries WHERE ref_type='reversal' AND ref_id=" . (int)$jePosted['id'])->fetch(PDO::FETCH_ASSOC);

tcheck('5.3 Finance voids Debit Memo -> status cancelled (Bug 5)', $dmAfterVoid === 'cancelled');
tcheck('5.4 Original journal marked reversed & reversal journal posted (Bug 5)', $jeOrigAfter === 'reversed' && $jeRev && $jeRev['status'] === 'posted');
tcheck('5.5 Invoice balance restored to original (Bug 5)', abs($invBalBefore - $invBalRestored) < 0.01, "Expected={$invBalBefore}, Got={$invBalRestored}");

// Clean up cookie files
foreach ([$ckPurch, $ckMgr, $ckFin, $ckGud, $ckAdmin] as $ck) { @unlink($ck); }

echo "\n=== HASIL: {$passed} PASS, {$failed} FAIL ===\n";
exit($failed > 0 ? 1 : 0);
