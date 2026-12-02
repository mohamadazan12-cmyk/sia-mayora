<?php
/**
 * Comprehensive Revenue Cycle E2E, RBAC/SoD & DB-Verified Filter Test
 */
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/includes/helpers.php';

$db = getDbConnection();
$baseUrl = 'http://127.0.0.1:8088/index.php';

$passed = 0;
$failed = 0;

function check($label, $cond, $detail = '') {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail ? " => {$detail}" : "") . "\n";
    }
}

function httpLogin($username, $password = 'password') {
    global $baseUrl;
    $cookieFile = tempnam(sys_get_temp_dir(), 'rev_ck_');
    $ch = curl_init($baseUrl . '?page=login');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $loginPage = curl_exec($ch);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $loginPage, $m);
    $csrf = $m[1] ?? '';

    curl_setopt($ch, CURLOPT_URL, $baseUrl . '?page=login');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'csrf_token' => $csrf,
        'username' => $username,
        'password' => $password,
    ]));
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$cookieFile, $code, $res];
}

function httpGet($cookieFile, $query) {
    global $baseUrl;
    $ch = curl_init($baseUrl . '?' . $query);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    return [$code, $body, $url];
}

echo "=== REVENUE CYCLE E2E, RBAC & DB-VERIFIED FILTER TEST ===\n\n";

// 1. Helpers & Config Verification
echo "--- 1. HELPER & KONFIGURASI ---\n";
check('getPpnRate() == 0.11', abs(getPpnRate() - 0.11) < 0.0001);

$lot = generateLotNumber('barang_jadi', '2026-12-02', $db);
check('generateLotNumber tanpa prefix ganda LOT-FG-FG-', strpos($lot, 'LOT-FG-20261202-') === 0 && strpos($lot, 'LOT-FG-FG-') === false, $lot);

$soNum = generateDocNumber('SO', 'sales_orders', 'so_number');
$doNum = generateDocNumber('DO', 'delivery_orders', 'do_number');
$invNum = generateDocNumber('INV', 'sales_invoices', 'invoice_number');
$recNum = generateDocNumber('REC', 'customer_receipts', 'receipt_number');
$retNum = generateDocNumber('RET', 'customer_returns', 'return_number');
$cnNum = generateDocNumber('CN', 'credit_notes', 'cn_number');

check('Format SO-YYYYMM-XXXX', (bool)preg_match('/^SO-\d{6}-\d{4}$/', $soNum), $soNum);
check('Format DO-YYYYMM-XXXX', (bool)preg_match('/^DO-\d{6}-\d{4}$/', $doNum), $doNum);
check('Format INV-YYYYMM-XXXX', (bool)preg_match('/^INV-\d{6}-\d{4}$/', $invNum), $invNum);
check('Format REC-YYYYMM-XXXX', (bool)preg_match('/^REC-\d{6}-\d{4}$/', $recNum), $recNum);
check('Format RET-YYYYMM-XXXX', (bool)preg_match('/^RET-\d{6}-\d{4}$/', $retNum), $retNum);
check('Format CN-YYYYMM-XXXX', (bool)preg_match('/^CN-\d{6}-\d{4}$/', $cnNum), $cnNum);

// 2. RBAC & SoD HTTP Verification
echo "\n--- 2. RBAC & SEGREGATION OF DUTIES (HTTP) ---\n";
[$ckSales, $c1] = httpLogin('penjualan');
check('Login penjualan HTTP 200', $c1 === 200);

foreach (['receiving_sales/delivery_order_create', 'receiving_sales/invoice_create', 'receiving_sales/receipt_create', 'receiving_sales/receipts', 'inventory/adjustments'] as $blocked) {
    [$code, $body] = httpGet($ckSales, 'page=' . $blocked);
    $denied = (strpos($body, 'Akses Ditolak') !== false || strpos($body, 'tidak berwenang') !== false || $code === 403);
    check("Sales ditolak akses {$blocked}", $denied, "HTTP {$code}");
}

[$codeCat, $bodyCat] = httpGet($ckSales, 'page=master_data/items');
check('Sales melihat Katalog Produk Jadi (hanya Barang Jadi, bebas BB-004)', strpos($bodyCat, 'Katalog Produk Jadi') !== false && strpos($bodyCat, 'BB-004') === false);

[$codeRetSales, $bodyRetSales] = httpGet($ckSales, 'page=receiving_sales/returns');
check('Sales tidak melihat tombol Proses & CN di Retur', strpos($bodyRetSales, 'Proses &amp; CN') === false);
@unlink($ckSales);

[$ckFin] = httpLogin('finance');
[$codeFinInv, $bodyFinInv] = httpGet($ckFin, 'page=receiving_sales/invoice_create');
check('Finance boleh akses invoice_create', $codeFinInv === 200 && strpos($bodyFinInv, 'Akses Ditolak') === false);
[$codeFinRec, $bodyFinRec] = httpGet($ckFin, 'page=receiving_sales/receipt_create');
check('Finance boleh akses receipt_create', $codeFinRec === 200 && strpos($bodyFinRec, 'Akses Ditolak') === false);
@unlink($ckFin);

[$ckGudang] = httpLogin('gudang');
[$codeGudDo, $bodyGudDo] = httpGet($ckGudang, 'page=receiving_sales/delivery_order_create');
check('Gudang boleh akses delivery_order_create', $codeGudDo === 200 && strpos($bodyGudDo, 'Akses Ditolak') === false);
@unlink($ckGudang);

// 3. DB-Verified Filter Checks as Admin
echo "\n--- 3. UJI FILTER TERVERIFIKASI DB (ADMIN) ---\n";
[$ckAdmin] = httpLogin('admin');

// Check SO status=completed vs DB
$dbCompletedSo = $db->query("SELECT so_number FROM sales_orders WHERE status = 'completed' ORDER BY id DESC LIMIT 1")->fetchColumn();
if ($dbCompletedSo) {
    [$c, $b] = httpGet($ckAdmin, 'page=receiving_sales/sales_orders&status=completed');
    check("Filter SO status=completed menampilkan {$dbCompletedSo}", $c === 200 && strpos($b, $dbCompletedSo) !== false);
}

// Check DO status=delivered vs DB
$dbDelivDo = $db->query("SELECT do_number FROM delivery_orders WHERE status = 'delivered' ORDER BY id DESC LIMIT 1")->fetchColumn();
if ($dbDelivDo) {
    [$c, $b] = httpGet($ckAdmin, 'page=receiving_sales/delivery_orders&status=delivered');
    check("Filter DO status=delivered menampilkan {$dbDelivDo}", $c === 200 && strpos($b, $dbDelivDo) !== false);
}

// Check Invoice status=paid vs DB
$dbPaidInv = $db->query("SELECT invoice_number FROM sales_invoices WHERE status = 'paid' ORDER BY id DESC LIMIT 1")->fetchColumn();
if ($dbPaidInv) {
    [$c, $b] = httpGet($ckAdmin, 'page=receiving_sales/invoices&status=paid');
    check("Filter Invoice status=paid menampilkan {$dbPaidInv}", $c === 200 && strpos($b, $dbPaidInv) !== false);
}

// Check Receipts method=transfer vs DB
$dbTrfRec = $db->query("SELECT receipt_number FROM customer_receipts WHERE payment_method = 'transfer' ORDER BY id DESC LIMIT 1")->fetchColumn();
if ($dbTrfRec) {
    [$c, $b] = httpGet($ckAdmin, 'page=receiving_sales/receipts&method=transfer');
    check("Filter Receipts method=transfer menampilkan {$dbTrfRec}", $c === 200 && strpos($b, $dbTrfRec) !== false);
}

// Check Master Items BB-004 renders cleanly for admin
[$cBb, $bBb] = httpGet($ckAdmin, 'page=master_data/items&q=BB-004');
check('Master Items q=BB-004 tampil penuh tanpa error', $cBb === 200 && strpos($bBb, 'Bubuk Cokelat Murni Premium') !== false && strpos($bBb, 'Fatal error') === false);

// Check Customers filter against actual DB record
$dbActiveCust = $db->query("SELECT code FROM customers WHERE credit_status = 'active' AND is_active = 1 ORDER BY name ASC LIMIT 1")->fetchColumn();
if ($dbActiveCust) {
    [$cCust, $bCust] = httpGet($ckAdmin, 'page=master_data/customers&credit_status=active&status=active');
    check("Filter Customers credit_status=active & status=active menampilkan {$dbActiveCust}", $cCust === 200 && strpos($bCust, $dbActiveCust) !== false);
}

// Check Batches filter
[$cBat, $bBat] = httpGet($ckAdmin, 'page=inventory/batches&type=finished&status=passed');
check('Filter Batches type=finished & status=passed tampil', $cBat === 200 && strpos($bBat, 'Fatal error') === false);

@unlink($ckAdmin);

// 4. General Ledger Integrity Check
echo "\n--- 4. INTEGRITAS BUKU BESAR ---\n";
$unbalanced = (int)$db->query("
    SELECT COUNT(*) FROM (
        SELECT journal_entry_id, ROUND(SUM(debit),2) d, ROUND(SUM(credit),2) c
        FROM journal_entry_lines
        GROUP BY journal_entry_id
        HAVING ABS(d - c) > 0.01
    ) t
")->fetchColumn();
check('Seluruh jurnal entry di DB seimbang (Debit == Kredit)', $unbalanced === 0, "Unbalanced: {$unbalanced}");

echo "\nSummary: Passed={$passed}, Failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
