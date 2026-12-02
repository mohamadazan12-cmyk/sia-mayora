<?php
/**
 * Real HTTP Integration Test against http://127.0.0.1:8088
 * - Tests real login + session + RBAC for all 14 roles
 * - Tests all pages & filters (Point 2)
 */
$baseUrl = 'http://127.0.0.1:8088';
$passed = 0;
$failed = 0;

function htest($name, $cond, $msg = '') {
    global $passed, $failed;
    if ($cond) {
        echo "  [PASS] {$name}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$name}" . ($msg ? " - {$msg}" : "") . "\n";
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
    $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    return ['code' => $code, 'body' => $body ?: '', 'url' => $finalUrl];
}

function hasPhpError($body) {
    return preg_match('/Fatal error:|Parse error:|SQLSTATE\[|Uncaught PDOException|Undefined variable|Warning:\s/i', $body) === 1;
}

function loginAs($baseUrl, $username, $password = 'password') {
    $cookieFile = tempnam(sys_get_temp_dir(), 'sia_ck_');
    $loginPage = httpReq("{$baseUrl}/index.php?page=login", 'GET', null, $cookieFile);
    $csrf = '';
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $loginPage['body'], $m)) {
        $csrf = $m[1];
    }
    $res = httpReq("{$baseUrl}/index.php?page=login", 'POST', [
        'csrf_token' => $csrf,
        'username'   => $username,
        'password'   => $password,
    ], $cookieFile);
    return ['cookie' => $cookieFile, 'res' => $res];
}

echo "=== HTTP 14-ROLE & FILTER VERIFICATION ===\n\n";
echo "--- 1. UJI LOGIN & RBAC 14 ROLE ---\n";

$rolesToTest = [
    ['user' => 'admin',      'allow' => 'production/orders',        'deny' => null],
    ['user' => 'gudang',     'allow' => 'inventory/stock',          'deny' => 'hr_payroll/employees'],
    ['user' => 'purchasing', 'allow' => 'expenditure_procurement/po','deny' => 'hr_payroll/employees'],
    ['user' => 'ppic',       'allow' => 'production/orders',        'deny' => 'hr_payroll/employees'],
    ['user' => 'qc',         'allow' => 'production/qc_inspections','deny' => 'hr_payroll/employees'],
    ['user' => 'penjualan',  'allow' => 'receiving_sales/receivables','deny' => 'hr_payroll/employees'],
    ['user' => 'finance',    'allow' => 'hr_payroll/approvals',     'deny' => 'hr_payroll/employees'],
    ['user' => 'hr',         'allow' => 'hr_payroll/employees',     'deny' => 'production/orders'],
    ['user' => 'manager',    'allow' => 'production/hpp_summary',   'deny' => null],
    ['user' => 'karyawan',   'allow' => 'hr_payroll/my_payslip',    'deny' => 'hr_payroll/employees'],
    ['user' => 'atasan',     'allow' => 'hr_payroll/my_requests',   'deny' => 'production/orders'],
    ['user' => 'payroll',    'allow' => 'hr_payroll/payroll',       'deny' => 'production/orders'],
    ['user' => 'akuntansi',  'allow' => 'reports/journals',         'deny' => 'hr_payroll/employees'],
    ['user' => 'umum_it',    'allow' => 'hr_payroll/my_attendance', 'deny' => 'production/orders'],
];

foreach ($rolesToTest as $rt) {
    $login = loginAs($baseUrl, $rt['user']);
    $loggedIn = strpos($login['res']['url'], 'page=login') === false && $login['res']['code'] === 200;
    htest("Login role '{$rt['user']}' berhasil masuk dashboard", $loggedIn && !hasPhpError($login['res']['body']), "URL: {$login['res']['url']}");

    if ($rt['allow']) {
        $rAllow = httpReq("{$baseUrl}/index.php?page={$rt['allow']}", 'GET', null, $login['cookie']);
        $okAllow = $rAllow['code'] === 200 && strpos($rAllow['body'], 'Akses Ditolak') === false && !hasPhpError($rAllow['body']);
        htest("  [{$rt['user']}] Boleh akses {$rt['allow']}", $okAllow, "Code: {$rAllow['code']}");
    }
    if ($rt['deny']) {
        $rDeny = httpReq("{$baseUrl}/index.php?page={$rt['deny']}", 'GET', null, $login['cookie']);
        $okDeny = strpos($rDeny['body'], 'Akses Ditolak') !== false || $rDeny['code'] === 403 || strpos($rDeny['url'], 'dashboard') !== false;
        htest("  [{$rt['user']}] Ditolak akses {$rt['deny']}", $okDeny);
    }
    @unlink($login['cookie']);
}

echo "\n--- 2. UJI HALAMAN & FILTER SEBAGAI ADMIN ---\n";
$admin = loginAs($baseUrl, 'admin');
$filterUrls = [
    'SPK Status=completed'            => '/index.php?page=production/orders&status=completed',
    'SPK Status=in_progress'          => '/index.php?page=production/orders&status=in_progress',
    'SPK Search q=PO-'                => '/index.php?page=production/orders&q=PO-',
    'Master Barang type=barang_jadi'  => '/index.php?page=master_data/items&type=barang_jadi',
    'Master Barang status=active'     => '/index.php?page=master_data/items&status=active',
    'Saldo & Mutasi q=Gula'           => '/index.php?page=inventory/stock&q=Gula',
    'Saldo & Mutasi low_stock=1'      => '/index.php?page=inventory/stock&low_stock=1',
    'Bukti Pengeluaran Bahan status=issued' => '/index.php?page=production/material_issues&tab=history&status=issued',
    'Piutang Menunggu Penagihan aging=overdue' => '/index.php?page=receiving_sales/receivables&aging=overdue',
    'Penerimaan Kas Pelanggan method=transfer' => '/index.php?page=receiving_sales/receipts&method=transfer',
    'Monitoring Batch FEFO status=passed'      => '/index.php?page=inventory/batches&status=passed',
    'Goods Receipt status=completed'           => '/index.php?page=expenditure_procurement/gr&status=completed',
    'Penyesuaian Stok'                         => '/index.php?page=inventory/adjustments&q=ADJ',
    'Quality Control tab=history&result=pass'  => '/index.php?page=production/qc_inspections&tab=history&result=pass',
    'Material Requisition'                     => '/index.php?page=production/material_requisitions',
    'HPP Summary'                              => '/index.php?page=production/hpp_summary',
    'Order Create (BOM-free)'                  => '/index.php?page=production/order_create',
];

foreach ($filterUrls as $label => $path) {
    $resp = httpReq($baseUrl . $path, 'GET', null, $admin['cookie']);
    $ok = $resp['code'] === 200 && !hasPhpError($resp['body']);
    htest("Filter/Halaman: {$label}", $ok, "HTTP {$resp['code']}");
}
@unlink($admin['cookie']);

echo "\nSummary: Passed={$passed}, Failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
