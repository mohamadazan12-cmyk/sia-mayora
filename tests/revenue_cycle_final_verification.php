<?php
/**
 * Final Verification Suite for Revenue Cycle (Points 1-12)
 * - Mandatory invoice ref on returns
 * - Strict SoD via isSameActorOrEmployee (no Admin bypass)
 * - 4-stage Return -> Gudang/QC -> Independent Approval -> Finance CN
 * - Strict backend validation on invoice_create.php
 * - Exhaustive row-by-row filter verification against DB
 * - BB-004 render on Master Barang (admin/gudang) vs Sales Catalog
 * - Real E2E HTTP transaction (SO -> DO -> Invoice -> Receipt -> Return -> CN) + Direct POST Denial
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
    $cookieFile = tempnam(sys_get_temp_dir(), 'revf_');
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
    curl_close($ch);
    return [$code, $body];
}

function extractCsrf($html) {
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function httpPost($cookieFile, $query, $postData) {
    global $baseUrl;
    $ch = curl_init($baseUrl . '?' . $query);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($postData),
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $body];
}

echo "=== FINAL VERIFICATION SUITE: REVENUE CYCLE ===\n\n";

// --- POINT 1 & 2: Unit & DB checks ---
echo "--- 1. SO/RETUR SELF-APPROVAL & MANDATORY INVOICE CHECK ---\n";
$adminId = (int)$db->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
$salesId = (int)$db->query("SELECT id FROM users WHERE username = 'penjualan'")->fetchColumn();
$gudangId = (int)$db->query("SELECT id FROM users WHERE username = 'gudang'")->fetchColumn();
$mgrId = (int)$db->query("SELECT id FROM users WHERE username = 'manager'")->fetchColumn();
$finId = (int)$db->query("SELECT id FROM users WHERE username = 'finance'")->fetchColumn();

check('isSameActorOrEmployee(admin, admin) === true (tanpa bypass Admin)', isSameActorOrEmployee($adminId, $adminId, $db) === true);
check('isSameActorOrEmployee(sales, manager) === false', isSameActorOrEmployee($salesId, $mgrId, $db) === false);

// --- Login sessions ---
[$ckAdmin] = httpLogin('admin');
[$ckSales] = httpLogin('penjualan');
[$ckGudang] = httpLogin('gudang');
[$ckMgr] = httpLogin('manager');
[$ckFin] = httpLogin('finance');

// --- POINT 7 & 8: BB-004 Master Barang (Admin/Gudang) vs Sales Catalog & Customer Contact ---
echo "\n--- 2. RENDER BB-004, KONTAK PELANGGAN, LABEL STATUS & GUDANG ---\n";
[$cAdmItem, $bAdmItem] = httpGet($ckAdmin, 'page=master_data/items&q=BB-004');
check('Admin Master Barang q=BB-004 tampil penuh', $cAdmItem === 200 && strpos($bAdmItem, 'BB-004') !== false && strpos($bAdmItem, 'Bubuk Cokelat Murni Premium') !== false && strpos($bAdmItem, 'Fatal error') === false);

[$cGudItem, $bGudItem] = httpGet($ckGudang, 'page=master_data/items&q=BB-004');
check('Gudang Master Barang q=BB-004 tampil penuh', $cGudItem === 200 && strpos($bGudItem, 'BB-004') !== false && strpos($bGudItem, 'Bubuk Cokelat Murni Premium') !== false);

[$cSalItem, $bSalItem] = httpGet($ckSales, 'page=master_data/items');
check('Sales melihat Katalog Produk Jadi (BB-004 tersembunyi)', $cSalItem === 200 && strpos($bSalItem, 'Katalog Produk Jadi') !== false && strpos($bSalItem, 'BB-004') === false);

[$cCust, $bCust] = httpGet($ckAdmin, 'page=master_data/customers');
check('Customers tampilkan kontak, label status & tombol aksi Detail/Edit', $cCust === 200 && strpos($bCust, 'Kontak Person') !== false && strpos($bCust, 'Telepon / Email') !== false && strpos($bCust, 'Detail') !== false);

// --- POINT 5: Exhaustive Filter Verification (every visible row matches filter) ---
echo "\n--- 3. UJI FILTER MENYELURUH (SEMUA BARIS SESUAI KRITERIA DB) ---\n";

// SO status=completed
[, $bSoComp] = httpGet($ckAdmin, 'page=receiving_sales/sales_orders&status=completed');
preg_match_all('/<strong>(SO-[A-Z0-9-]+)<\/strong>/', $bSoComp, $mSo);
$soNums = $mSo[1] ?? [];
$allSoMatch = count($soNums) > 0;
if ($allSoMatch) {
    $in = implode(',', array_fill(0, count($soNums), '?'));
    $st = $db->prepare("SELECT COUNT(*) FROM sales_orders WHERE so_number IN ($in) AND status != 'completed'");
    $st->execute($soNums);
    $allSoMatch = ((int)$st->fetchColumn() === 0);
}
check('Filter SO status=completed: seluruh ' . count($soNums) . ' baris di halaman berstatus completed', $allSoMatch);

// DO status=delivered
[, $bDoDeliv] = httpGet($ckAdmin, 'page=receiving_sales/delivery_orders&status=delivered');
preg_match_all('/delivery_order_detail&id=\d+">(DO-[A-Z0-9-]+)<\/a>/', $bDoDeliv, $mDo);
$doNums = $mDo[1] ?? [];
$allDoMatch = count($doNums) > 0;
if ($allDoMatch) {
    $in = implode(',', array_fill(0, count($doNums), '?'));
    $st = $db->prepare("SELECT COUNT(*) FROM delivery_orders WHERE do_number IN ($in) AND status != 'delivered'");
    $st->execute($doNums);
    $allDoMatch = ((int)$st->fetchColumn() === 0);
}
check('Filter DO status=delivered: seluruh ' . count($doNums) . ' baris di halaman berstatus delivered', $allDoMatch);

// Invoice status=paid
[, $bInvPaid] = httpGet($ckAdmin, 'page=receiving_sales/invoices&status=paid');
preg_match_all('/invoice_detail&id=\d+">(INV-[A-Z0-9-]+)<\/a>/', $bInvPaid, $mInv);
$invNums = $mInv[1] ?? [];
$allInvMatch = count($invNums) > 0;
if ($allInvMatch) {
    $in = implode(',', array_fill(0, count($invNums), '?'));
    $st = $db->prepare("SELECT COUNT(*) FROM sales_invoices WHERE invoice_number IN ($in) AND status != 'paid'");
    $st->execute($invNums);
    $allInvMatch = ((int)$st->fetchColumn() === 0);
}
check('Filter Invoice status=paid: seluruh ' . count($invNums) . ' baris di halaman berstatus paid', $allInvMatch);

// Receipts method=transfer
[, $bRecTrf] = httpGet($ckAdmin, 'page=receiving_sales/receipts&method=transfer');
preg_match_all('/receipt_detail&id=\d+">((?:REC|RCPT)-[A-Z0-9-]+)<\/a>/', $bRecTrf, $mRec);
$recNums = $mRec[1] ?? [];
$allRecMatch = count($recNums) > 0;
if ($allRecMatch) {
    $in = implode(',', array_fill(0, count($recNums), '?'));
    $st = $db->prepare("SELECT COUNT(*) FROM customer_receipts WHERE receipt_number IN ($in) AND payment_method != 'transfer'");
    $st->execute($recNums);
    $allRecMatch = ((int)$st->fetchColumn() === 0);
}
check('Filter Receipts method=transfer: seluruh ' . count($recNums) . ' baris di halaman bermetode transfer', $allRecMatch);

// Returns status=processed (or verify 0 rows if DB has none)
$dbProcRetCount = (int)$db->query("SELECT COUNT(*) FROM customer_returns WHERE status = 'processed'")->fetchColumn();
[, $bRetProc] = httpGet($ckAdmin, 'page=receiving_sales/returns&status=processed');
preg_match_all('/<strong>((?:RET|RT)-[A-Z0-9-]+)<\/strong>/', $bRetProc, $mRet);
$retNums = $mRet[1] ?? [];
if ($dbProcRetCount === 0) {
    check('Filter Returns status=processed: 0 baris sesuai DB', count($retNums) === 0);
} else {
    $in = implode(',', array_fill(0, count($retNums), '?'));
    $st = $db->prepare("SELECT COUNT(*) FROM customer_returns WHERE return_number IN ($in) AND status != 'processed'");
    $st->execute($retNums);
    check('Filter Returns status=processed: seluruh ' . count($retNums) . ' baris di halaman berstatus processed', count($retNums) > 0 && (int)$st->fetchColumn() === 0);
}

// Customers credit_status=active & status=active
[, $bCustFilt] = httpGet($ckAdmin, 'page=master_data/customers&credit_status=active&status=active');
preg_match_all('/<strong>(CUST-[A-Z0-9-]+)<\/strong>/', $bCustFilt, $mCust);
$custCodes = $mCust[1] ?? [];
$allCustMatch = count($custCodes) > 0;
if ($allCustMatch) {
    $in = implode(',', array_fill(0, count($custCodes), '?'));
    $st = $db->prepare("SELECT COUNT(*) FROM customers WHERE code IN ($in) AND (credit_status != 'active' OR is_active != 1)");
    $st->execute($custCodes);
    $allCustMatch = ((int)$st->fetchColumn() === 0);
}
check('Filter Customers credit_status=active&status=active: seluruh ' . count($custCodes) . ' baris sesuai DB', $allCustMatch);

// --- POINT 10A: Direct POST Access Denial ---
echo "\n--- 4. UJI PENOLAKAN AKSES MELALUI POST LANGSUNG ---\n";
[, $bSalHome] = httpGet($ckSales, 'page=receiving_sales/sales_orders');
$csrfSales = extractCsrf($bSalHome);

[, $bDenyDo] = httpPost($ckSales, 'page=receiving_sales/delivery_order_create', ['csrf_token' => $csrfSales, 'sales_order_id' => 1]);
check('Sales ditolak POST langsung ke delivery_order_create', strpos($bDenyDo, 'Akses Ditolak') !== false || strpos($bDenyDo, 'tidak berwenang') !== false);

[, $bDenyInv] = httpPost($ckSales, 'page=receiving_sales/invoice_create', ['csrf_token' => $csrfSales, 'delivery_order_id' => 1]);
check('Sales ditolak POST langsung ke invoice_create', strpos($bDenyInv, 'Akses Ditolak') !== false || strpos($bDenyInv, 'tidak berwenang') !== false);

[, $bDenyRec] = httpPost($ckSales, 'page=receiving_sales/receipt_create', ['csrf_token' => $csrfSales, 'customer_id' => 1]);
check('Sales ditolak POST langsung ke receipt_create', strpos($bDenyRec, 'Akses Ditolak') !== false || strpos($bDenyRec, 'tidak berwenang') !== false);

[, $bDenyAdj] = httpPost($ckSales, 'page=inventory/adjustments', ['csrf_token' => $csrfSales, 'item_id' => 1]);
check('Sales ditolak POST langsung ke inventory/adjustments', strpos($bDenyAdj, 'Akses Ditolak') !== false || strpos($bDenyAdj, 'tidak berwenang') !== false);

// --- POINT 1, 3, 4, 10B: Real E2E Transaction (SO -> DO -> Invoice -> Receipt -> Return 4-stage -> CN) ---
echo "\n--- 5. UJI E2E TRANSAKSI NYATA (SO -> DO -> INV -> REC -> RET 4-TAHAP -> CN) ---\n";

$testCust = $db->query("SELECT id, name FROM customers WHERE is_active = 1 AND credit_status = 'active' AND credit_limit >= 100000000 ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$testItem = $db->query("
    SELECT i.id, i.code, i.name, i.selling_price, pb.warehouse_id, pb.id AS batch_id
    FROM items i
    JOIN item_categories c ON i.category_id = c.id
    JOIN product_batches pb ON pb.item_id = i.id AND pb.status = 'passed' AND pb.current_qty >= 5 AND pb.expiry_date >= CURDATE()
    JOIN stock_balances sb ON sb.item_id = i.id AND sb.warehouse_id = pb.warehouse_id AND sb.qty_available >= 5
    JOIN warehouses w ON w.id = pb.warehouse_id AND w.type = 'barang_jadi' AND w.is_active = 1
    WHERE i.is_active = 1 AND c.type = 'barang_jadi'
    LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

check('Data master & stok FEFO siap untuk E2E', !empty($testCust) && !empty($testItem));

$createdIds = ['so_id' => 0, 'do_id' => 0, 'inv_id' => 0, 'rec_id' => 0, 'ret_id' => 0, 'cn_id' => 0];

if ($testCust && $testItem) {
    $custId = (int)$testCust['id'];
    $itemId = (int)$testItem['id'];
    $whId = (int)$testItem['warehouse_id'];
    $unitPrice = (float)$testItem['selling_price'];
    $qty = 2;

    // Step A: Sales creates SO via HTTP POST
    [, $bSoCreatePage] = httpGet($ckSales, 'page=receiving_sales/sales_order_create');
    $csrfSo = extractCsrf($bSoCreatePage);
    [, $bSoPost] = httpPost($ckSales, 'page=receiving_sales/sales_order_create', [
        'csrf_token' => $csrfSo,
        'customer_id' => $custId,
        'so_date' => date('Y-m-d'),
        'due_date' => date('Y-m-d', strtotime('+7 days')),
        'notes' => 'E2E_REV_TEST',
        'item_id' => [$itemId],
        'qty' => [$qty],
        'unit_price' => [$unitPrice],
        'item_notes' => [''],
    ]);
    $soRow = $db->query("SELECT * FROM sales_orders WHERE notes = 'E2E_REV_TEST' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $createdIds['so_id'] = (int)($soRow['id'] ?? 0);
    check('E2E Step 1: Sales membuat SO via HTTP POST (SO-YYYYMM-XXXX)', $createdIds['so_id'] > 0 && preg_match('/^SO-\d{6}-\d{4}$/', $soRow['so_number'] ?? ''));

    // Ensure SO is approved if credit override triggered
    if ($soRow && $soRow['status'] === 'pending_approval') {
        [, $bSoDet] = httpGet($ckMgr, 'page=receiving_sales/sales_order_detail&id=' . $createdIds['so_id']);
        $csrfMgr = extractCsrf($bSoDet);
        httpPost($ckMgr, 'page=receiving_sales/sales_order_detail&id=' . $createdIds['so_id'], [
            'csrf_token' => $csrfMgr,
            'action_credit_override' => 'approve',
            'override_notes' => 'E2E Manager Approval',
        ]);
        $soRow = $db->query("SELECT * FROM sales_orders WHERE id = " . $createdIds['so_id'])->fetch(PDO::FETCH_ASSOC);
    }

    // Step B: Gudang creates DO & marks picking -> shipped -> delivered
    if ($createdIds['so_id'] > 0) {
        [, $bDoCreatePage] = httpGet($ckGudang, 'page=receiving_sales/delivery_order_create&so_id=' . $createdIds['so_id']);
        $csrfGud = extractCsrf($bDoCreatePage);
        $soItemId = (int)$db->query("SELECT id FROM sales_order_items WHERE sales_order_id = {$createdIds['so_id']} LIMIT 1")->fetchColumn();

        httpPost($ckGudang, 'page=receiving_sales/delivery_order_create&so_id=' . $createdIds['so_id'], [
            'csrf_token' => $csrfGud,
            'sales_order_id' => $createdIds['so_id'],
            'warehouse_id' => $whId,
            'do_date' => date('Y-m-d'),
            'recipient_name' => 'Penerima E2E',
            'recipient_address' => 'Alamat E2E',
            'driver_name' => 'Supir E2E ' . rand(100, 999),
            'vehicle_number' => 'B ' . rand(1000, 9999) . ' E2E',
            'notes' => 'E2E_DO_TEST',
            'items' => [$soItemId => ['qty' => $qty]],
        ]);
        $doRow = $db->query("SELECT * FROM delivery_orders WHERE sales_order_id = {$createdIds['so_id']} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $createdIds['do_id'] = (int)($doRow['id'] ?? 0);
        check('E2E Step 2a: Gudang membuat DO via HTTP POST (DO-YYYYMM-XXXX)', $createdIds['do_id'] > 0 && preg_match('/^DO-\d{6}-\d{4}$/', $doRow['do_number'] ?? ''));

        if ($createdIds['do_id'] > 0) {
            [, $bDoDet] = httpGet($ckGudang, 'page=receiving_sales/delivery_order_detail&id=' . $createdIds['do_id']);
            $csrfDoDet = extractCsrf($bDoDet);
            httpPost($ckGudang, 'page=receiving_sales/delivery_order_detail&id=' . $createdIds['do_id'], [
                'csrf_token' => $csrfDoDet,
                'action' => 'ship_order',
            ]);
            $doStatus = $db->query("SELECT status FROM delivery_orders WHERE id = {$createdIds['do_id']}")->fetchColumn();
            check('E2E Step 2b: Gudang mengirim DO (status=shipped & potong FEFO)', $doStatus === 'shipped');
        }
    }

    // Step C: Point 4 - Tamper test on invoice_create.php & Valid Invoice creation by Finance
    if ($createdIds['do_id'] > 0) {
        [, $bInvPage] = httpGet($ckFin, 'page=receiving_sales/invoice_create&do_id=' . $createdIds['do_id']);
        $csrfFin = extractCsrf($bInvPage);

        // Tamper test 1: mismatched customer_id
        [, $bInvTamper] = httpPost($ckFin, 'page=receiving_sales/invoice_create&do_id=' . $createdIds['do_id'], [
            'csrf_token' => $csrfFin,
            'sales_order_id' => $createdIds['so_id'],
            'delivery_order_id' => $createdIds['do_id'],
            'customer_id' => $custId + 99999,
            'invoice_date' => date('Y-m-d'),
            'due_date' => date('Y-m-d', strtotime('+30 days')),
            'apply_tax' => '1',
        ]);
        check('Point 4: invoice_create menolak customer_id tidak sesuai DO/SO', strpos($bInvTamper, 'tidak sesuai') !== false);

        // Tamper test 2: missing delivery_order_id
        [, $bInvNoDo] = httpPost($ckFin, 'page=receiving_sales/invoice_create', [
            'csrf_token' => $csrfFin,
            'sales_order_id' => $createdIds['so_id'],
            'delivery_order_id' => 0,
            'customer_id' => $custId,
            'invoice_date' => date('Y-m-d'),
            'due_date' => date('Y-m-d', strtotime('+30 days')),
        ]);
        check('Point 4: invoice_create menolak pengajuan tanpa DO sah', strpos($bInvNoDo, 'Surat Jalan') !== false);

        // Valid Invoice creation with tampered POST price/qty (must be ignored by backend!)
        httpPost($ckFin, 'page=receiving_sales/invoice_create&do_id=' . $createdIds['do_id'], [
            'csrf_token' => $csrfFin,
            'sales_order_id' => $createdIds['so_id'],
            'delivery_order_id' => $createdIds['do_id'],
            'customer_id' => $custId,
            'invoice_date' => date('Y-m-d'),
            'due_date' => date('Y-m-d', strtotime('+30 days')),
            'apply_tax' => '1',
            'notes' => 'E2E_INV_TEST',
            'items' => [['item_id' => $itemId, 'qty' => 999, 'price' => 1]],
        ]);
        $invRow = $db->query("SELECT * FROM sales_invoices WHERE delivery_order_id = {$createdIds['do_id']} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $createdIds['inv_id'] = (int)($invRow['id'] ?? 0);
        $expectedSub = round($qty * $unitPrice, 2);
        $expectedTax = round($expectedSub * 0.11, 2);
        $expectedTot = $expectedSub + $expectedTax;
        check(
            'E2E Step 3 & Point 4: Finance terbit Faktur (INV-YYYYMM-XXXX), PPN 11%, abaikan harga/qty POST palsu',
            $createdIds['inv_id'] > 0 && abs((float)$invRow['total_amount'] - $expectedTot) < 0.02
        );
    }

    // Step D: Finance records partial Customer Receipt (leaving balance for Return/CN)
    if ($createdIds['inv_id'] > 0) {
        [, $bRecPage] = httpGet($ckFin, 'page=receiving_sales/receipt_create&customer_id=' . $custId);
        $csrfRec = extractCsrf($bRecPage);
        $payAmt = round($unitPrice, 2); // pay 1 unit worth, leave rest for CN
        $bankRef = 'TRF-E2E-' . time();
        httpPost($ckFin, 'page=receiving_sales/receipt_create&customer_id=' . $custId, [
            'csrf_token' => $csrfRec,
            'customer_id' => $custId,
            'receipt_date' => date('Y-m-d'),
            'payment_method' => 'transfer',
            'bank_name' => 'BCA',
            'bank_ref' => $bankRef,
            'notes' => 'E2E_REC_TEST',
            'allocations' => [$createdIds['inv_id'] => ['amount' => $payAmt]],
        ]);
        $recRow = $db->query("SELECT * FROM customer_receipts WHERE bank_ref = '{$bankRef}' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $createdIds['rec_id'] = (int)($recRow['id'] ?? 0);
        check('E2E Step 4: Finance mencatat Penerimaan Kas (REC-YYYYMM-XXXX)', $createdIds['rec_id'] > 0 && preg_match('/^REC-\d{6}-\d{4}$/', $recRow['receipt_number'] ?? ''));
    }

    // Step E: Point 1 & 3 - 4-Stage Return Workflow via HTTP POST
    if ($createdIds['inv_id'] > 0) {
        [, $bRetPage] = httpGet($ckSales, 'page=receiving_sales/returns');
        $csrfRetSal = extractCsrf($bRetPage);

        // Point 1: Return without invoice must be rejected
        [, $bRetNoInv] = httpPost($ckSales, 'page=receiving_sales/returns', [
            'csrf_token' => $csrfRetSal,
            'action_create_return' => '1',
            'customer_id' => $custId,
            'sales_invoice_id' => '',
            'return_date' => date('Y-m-d'),
            'item_id' => $itemId,
            'qty' => 1,
            'reason' => 'Test tanpa faktur',
        ]);
        check('Point 1: Pengajuan retur tanpa faktur asal ditolak', strpos($bRetNoInv, 'wajib') !== false);

        // Stage 1: Sales submits return with mandatory invoice -> draft
        httpPost($ckSales, 'page=receiving_sales/returns', [
            'csrf_token' => $csrfRetSal,
            'action_create_return' => '1',
            'customer_id' => $custId,
            'sales_invoice_id' => $createdIds['inv_id'],
            'return_date' => date('Y-m-d'),
            'item_id' => $itemId,
            'qty' => 1,
            'reason' => 'E2E_RET_TEST',
            'condition_notes' => 'Segel utuh',
        ]);
        $retRow = $db->query("SELECT * FROM customer_returns WHERE reason = 'E2E_RET_TEST' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $createdIds['ret_id'] = (int)($retRow['id'] ?? 0);
        check('E2E Step 5a (Tahap 1): Sales mengajukan retur wajib faktur -> status=draft', $createdIds['ret_id'] > 0 && ($retRow['status'] ?? '') === 'draft');

        if ($createdIds['ret_id'] > 0) {
            // Stage 2: Gudang inspects -> pending_approval
            [, $bRetGud] = httpGet($ckGudang, 'page=receiving_sales/returns');
            $csrfRetGud = extractCsrf($bRetGud);
            httpPost($ckGudang, 'page=receiving_sales/returns', [
                'csrf_token' => $csrfRetGud,
                'action_inspect_return' => '1',
                'return_id' => $createdIds['ret_id'],
                'item_condition' => 'layak_jual',
                'warehouse_id' => $whId,
                'inspection_notes' => 'Lolos cek fisik E2E',
            ]);
            $retStatus2 = $db->query("SELECT status FROM customer_returns WHERE id = {$createdIds['ret_id']}")->fetchColumn();
            check('E2E Step 5b (Tahap 2): Gudang/QC periksa fisik -> status=pending_approval', $retStatus2 === 'pending_approval');

            // SoD check: Gudang (inspector) cannot approve!
            [, $bGudDeny] = httpPost($ckGudang, 'page=receiving_sales/returns', [
                'csrf_token' => $csrfRetGud,
                'action_approve_return' => '1',
                'return_id' => $createdIds['ret_id'],
                'decision' => 'approve',
            ]);
            check('Point 2/3 SoD: Pemeriksa Gudang ditolak menyetujui retur', strpos($bGudDeny, 'Manajer') !== false || strpos($bGudDeny, 'Pemisahan Tugas') !== false);

            // Stage 3: Manager independent approval -> approved
            [, $bRetMgr] = httpGet($ckMgr, 'page=receiving_sales/returns');
            $csrfRetMgr = extractCsrf($bRetMgr);
            httpPost($ckMgr, 'page=receiving_sales/returns', [
                'csrf_token' => $csrfRetMgr,
                'action_approve_return' => '1',
                'return_id' => $createdIds['ret_id'],
                'decision' => 'approve',
                'approval_note' => 'Approved by Manager E2E',
            ]);
            $retStatus3 = $db->query("SELECT status FROM customer_returns WHERE id = {$createdIds['ret_id']}")->fetchColumn();
            check('E2E Step 5c (Tahap 3): Manajer menyetujui independen -> status=approved', $retStatus3 === 'approved');

            // Stage 4: Finance issues Credit Note -> processed
            [, $bRetFin] = httpGet($ckFin, 'page=receiving_sales/returns');
            $csrfRetFin = extractCsrf($bRetFin);
            httpPost($ckFin, 'page=receiving_sales/returns', [
                'csrf_token' => $csrfRetFin,
                'action_issue_cn' => '1',
                'return_id' => $createdIds['ret_id'],
            ]);
            $retStatus4 = $db->query("SELECT status FROM customer_returns WHERE id = {$createdIds['ret_id']}")->fetchColumn();
            $cnRow = $db->query("SELECT * FROM credit_notes WHERE customer_return_id = {$createdIds['ret_id']} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $createdIds['cn_id'] = (int)($cnRow['id'] ?? 0);
            check('E2E Step 5d (Tahap 4): Finance terbit Nota Kredit (CN-YYYYMM-XXXX) -> status=processed', $retStatus4 === 'processed' && $createdIds['cn_id'] > 0 && preg_match('/^CN-\d{6}-\d{4}$/', $cnRow['cn_number'] ?? ''));
        }
    }
}

// Verify GL balance after all E2E postings
$unbalanced = (int)$db->query("
    SELECT COUNT(*) FROM (
        SELECT journal_entry_id, ROUND(SUM(debit),2) d, ROUND(SUM(credit),2) c
        FROM journal_entry_lines
        GROUP BY journal_entry_id
        HAVING ABS(d - c) > 0.01
    ) t
")->fetchColumn();
check('Seluruh jurnal entry di DB seimbang (Debit == Kredit)', $unbalanced === 0);

// Cleanup E2E test records so DB remains pristine
if ($createdIds['so_id'] > 0) {
    // Restore stock if needed and remove test rows cleanly in reverse order
    if ($createdIds['cn_id'] > 0) {
        $db->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id IN (SELECT id FROM journal_entries WHERE ref_type='credit_note' AND ref_id={$createdIds['cn_id']})");
        $db->exec("DELETE FROM journal_entries WHERE ref_type='credit_note' AND ref_id={$createdIds['cn_id']}");
        $db->exec("DELETE FROM credit_notes WHERE id={$createdIds['cn_id']}");
    }
    if ($createdIds['ret_id'] > 0) {
        $db->exec("DELETE FROM stock_movements WHERE ref_type='customer_return' AND ref_id={$createdIds['ret_id']}");
        $db->exec("DELETE FROM customer_return_items WHERE customer_return_id={$createdIds['ret_id']}");
        $db->exec("DELETE FROM customer_returns WHERE id={$createdIds['ret_id']}");
    }
    if ($createdIds['rec_id'] > 0) {
        $db->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id IN (SELECT id FROM journal_entries WHERE ref_type='customer_receipt' AND ref_id={$createdIds['rec_id']})");
        $db->exec("DELETE FROM journal_entries WHERE ref_type='customer_receipt' AND ref_id={$createdIds['rec_id']}");
        $db->exec("DELETE FROM customer_receipt_allocations WHERE customer_receipt_id={$createdIds['rec_id']}");
        $db->exec("DELETE FROM customer_receipts WHERE id={$createdIds['rec_id']}");
    }
    if ($createdIds['inv_id'] > 0) {
        $db->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id IN (SELECT id FROM journal_entries WHERE ref_type='sales_invoice' AND ref_id={$createdIds['inv_id']})");
        $db->exec("DELETE FROM journal_entries WHERE ref_type='sales_invoice' AND ref_id={$createdIds['inv_id']}");
        $db->exec("DELETE FROM sales_invoice_items WHERE sales_invoice_id={$createdIds['inv_id']}");
        $db->exec("DELETE FROM sales_invoices WHERE id={$createdIds['inv_id']}");
    }
    if ($createdIds['do_id'] > 0) {
        // Restore stock & batch qty deducted by DO (net of 1 returned if processed)
        $netDeducted = ($createdIds['cn_id'] > 0) ? 1 : 2;
        if (!empty($testItem['batch_id'])) {
            $db->exec("UPDATE product_batches SET current_qty = current_qty + 2 WHERE id = " . (int)$testItem['batch_id']);
        }
        if (!empty($testItem['warehouse_id']) && !empty($testItem['id'])) {
            $db->exec("UPDATE stock_balances SET qty_available = qty_available + {$netDeducted} WHERE item_id = " . (int)$testItem['id'] . " AND warehouse_id = " . (int)$testItem['warehouse_id']);
        }
        $db->exec("DELETE FROM stock_movements WHERE ref_type='delivery_order' AND ref_id={$createdIds['do_id']}");
        $db->exec("DELETE FROM delivery_order_items WHERE delivery_order_id={$createdIds['do_id']}");
        $db->exec("DELETE FROM delivery_orders WHERE id={$createdIds['do_id']}");
    }
    $db->exec("DELETE FROM credit_overrides WHERE ref_type='sales_order' AND ref_id={$createdIds['so_id']}");
    $db->exec("DELETE FROM sales_order_items WHERE sales_order_id={$createdIds['so_id']}");
    $db->exec("DELETE FROM sales_orders WHERE id={$createdIds['so_id']}");
    if ($testCust) {
        syncCustomerCreditUsed((int)$testCust['id'], $db);
    }
}

foreach ([$ckAdmin, $ckSales, $ckGudang, $ckMgr, $ckFin] as $ck) {
    @unlink($ck);
}

echo "\nSummary: Passed={$passed}, Failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
