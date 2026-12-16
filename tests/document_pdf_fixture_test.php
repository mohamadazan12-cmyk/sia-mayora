<?php
/**
 * Isolated fixture tests for credit-note and payslip printing.
 * Run with the local DB credentials from .env; creates/destroys a unique schema.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$env = [];
$envFile = dirname(__DIR__) . '/.env';
if (is_file($envFile)) foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (strpos(trim($line), '=') !== false && strpos(trim($line), '#') !== 0) {
        [$key, $value] = explode('=', trim($line), 2);
        $env[$key] = trim($value, " \t\n\r\0\x0B\"'");
    }
}
$host = $env['DB_HOST'] ?? '127.0.0.1';
$port = (int)($env['DB_PORT'] ?? 3306);
$user = $env['DB_USER'] ?? 'root';
$pass = $env['DB_PASS'] ?? '';
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true) || preg_match('/^[a-zA-Z0-9_]+$/', (string)($env['DB_NAME'] ?? '')) !== 1) {
    fwrite(STDERR, "Refusing to create fixtures: only a local database target is allowed.\n");
    exit(2);
}
$schema = 'sia_pdf_fixture_' . bin2hex(random_bytes(4));
$server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$testDb = null;
$passed = 0;
$failed = 0;
function fixtureCheck(bool $ok, string $label): void {
    global $passed, $failed;
    if ($ok) { ++$passed; echo "PASS {$label}\n"; }
    else { ++$failed; echo "FAIL {$label}\n"; }
}
function fixtureHttp(string $url, $client, ?array $form = null): array {
    curl_setopt_array($client, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false]);
    if ($form === null) {
        curl_setopt($client, CURLOPT_HTTPGET, true);
    } else {
        curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    $body = curl_exec($client);
    return [(int)curl_getinfo($client, CURLINFO_HTTP_CODE), (string)$body];
}

$created = false;
$process = null;
$router = null;
try {
    $server->exec("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    $testDb = new PDO("mysql:host={$host};port={$port};dbname={$schema};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $ddl = [
        "CREATE TABLE customers (id INT PRIMARY KEY, code VARCHAR(30), name VARCHAR(100), address TEXT, npwp VARCHAR(40))",
        "CREATE TABLE users (id INT PRIMARY KEY, full_name VARCHAR(100), username VARCHAR(50), role_id INT, email VARCHAR(100), password_hash VARCHAR(255), is_active INT DEFAULT 1, last_login DATETIME)",
        "CREATE TABLE audit_logs (user_id INT, action VARCHAR(50), entity_type VARCHAR(50), entity_id INT, old_values TEXT, new_values TEXT, ip_address VARCHAR(45), created_at DATETIME)",
        "CREATE TABLE roles (id INT PRIMARY KEY, role_name VARCHAR(80), role_code VARCHAR(40))",
        "CREATE TABLE sales_invoices (id INT PRIMARY KEY, invoice_number VARCHAR(50))",
        "CREATE TABLE credit_notes (id INT PRIMARY KEY, cn_number VARCHAR(50), customer_return_id INT, customer_id INT, sales_invoice_id INT, cn_date DATE, amount DECIMAL(15,2), reason TEXT, status VARCHAR(32), created_at DATETIME, created_by INT)",
        "CREATE TABLE employees (id INT PRIMARY KEY, user_id INT, code VARCHAR(30), full_name VARCHAR(100), bank_name VARCHAR(60), bank_account VARCHAR(60), department_id INT, position_id INT, status VARCHAR(20) DEFAULT 'active', supervisor_id INT)",
        "CREATE TABLE leave_overtime_requests (id INT PRIMARY KEY, employee_id INT)",
        "CREATE TABLE departments (id INT PRIMARY KEY, name VARCHAR(100))",
        "CREATE TABLE positions (id INT PRIMARY KEY, name VARCHAR(100))",
        "CREATE TABLE payroll_periods (id INT PRIMARY KEY, period_code VARCHAR(30), period_month INT, period_year INT, start_date DATE, end_date DATE, status VARCHAR(32))",
        "CREATE TABLE payroll_records (id INT PRIMARY KEY, employee_id INT, payroll_period_id INT, base_salary DECIMAL(15,2), total_earnings DECIMAL(15,2), total_deductions DECIMAL(15,2), net_salary DECIMAL(15,2), days_present INT, days_alpha INT, approved_overtime_hours DECIMAL(8,2))",
        "CREATE TABLE payslips (id INT PRIMARY KEY, slip_number VARCHAR(50), employee_id INT, payroll_record_id INT, payroll_period_id INT, created_by INT, generated_at DATETIME)",
        "CREATE TABLE payroll_components (id INT PRIMARY KEY, name VARCHAR(100), sort_order INT)",
        "CREATE TABLE payroll_record_components (payroll_record_id INT, payroll_component_id INT, component_type VARCHAR(30), amount DECIMAL(15,2))",
        "CREATE TABLE approvals (id INT AUTO_INCREMENT PRIMARY KEY, entity_type VARCHAR(50), entity_id INT, decision VARCHAR(20), approved_by INT)",
        "CREATE TABLE payroll_approvals (id INT AUTO_INCREMENT PRIMARY KEY, payroll_period_id INT, approval_type VARCHAR(50), status VARCHAR(20), decided_by INT)",
    ];
    foreach ($ddl as $sql) $testDb->exec($sql);
    $seed = [
        "INSERT INTO customers VALUES (1,'C001','Fixture Customer','Alamat Uji','NPWP-1')",
        "INSERT INTO approvals VALUES (1,'customer_return',1,'approved',3)",
        "INSERT INTO users (id,full_name,username,role_id) VALUES (1,'HR Fixture','hrfixture',1),(2,'Employee Fixture','empfixture',2),(3,'Payroll Approver','approver',1),(4,'Other Employee','otherfixture',2)",
        "INSERT INTO roles VALUES (1,'HR / Payroll','hr'),(2,'Karyawan','karyawan'),(3,'Finance','finance'),(4,'Staff Payroll','payroll'),(5,'Akuntansi','akuntansi')",
        "INSERT INTO users (id,full_name,username,role_id) VALUES (5,'Finance Fixture','financefixture',3),(6,'Payroll Fixture','payrollfixture',4),(7,'Akuntansi Fixture','accountingfixture',5)",
        "INSERT INTO sales_invoices VALUES (1,'INV-FIX-001')",
        "INSERT INTO credit_notes VALUES (1,'CN-FIX-001',NULL,1,1,'2026-12-01',125000,'Retur fixture','draft',NOW(),1)",
        "INSERT INTO departments VALUES (1,'Keuangan')",
        "INSERT INTO positions VALUES (1,'Staff')",
        "INSERT INTO employees (id,user_id,code,full_name,bank_name,bank_account,department_id,position_id) VALUES (1,2,'E001','Employee Fixture','Bank Uji','123456',1,1),(2,4,'E002','Other Employee','Bank Uji','654321',1,1)",
        "INSERT INTO payroll_periods VALUES (1,'PAY-FIX-202612',12,2026,'2026-12-01','2026-12-31','draft')",
        "INSERT INTO payroll_approvals VALUES (1,1,'finance_approval','approved',1)",
        "INSERT INTO payroll_records VALUES (1,1,1,5000000,5500000,500000,5000000,20,0,2),(2,2,1,4000000,4200000,200000,4000000,20,0,0)",
        "INSERT INTO payslips VALUES (1,'SLIP-FIX-001',1,1,1,1,NOW()),(2,'SLIP-FIX-002',2,2,1,1,NOW())",
        "INSERT INTO payroll_components VALUES (1,'Tunjangan Uji',1),(2,'Potongan Uji',2)",
        "INSERT INTO payroll_record_components VALUES (1,1,'penghasilan',500000),(1,2,'potongan',500000)",
    ];
    foreach ($seed as $sql) $testDb->exec($sql);

    require_once dirname(__DIR__) . '/app/config/timezone.php';
    require_once dirname(__DIR__) . '/app/includes/helpers.php';
    require_once dirname(__DIR__) . '/app/includes/document_pdf.php';
    fixtureCheck(!docPdfCanAccess('payslip', ['id'=>2,'role_code'=>'karyawan'], $testDb, 1), 'Own draft slip cannot be accessed');
    foreach (['credit_note' => 1, 'payslip' => 1] as $type => $id) {
        $doc = docPdfBuild($testDb, $type, $id);
        fixtureCheck((bool)$doc, "Fixture {$type} rendered");
        if (!$doc) continue;
        $html = docPdfRender($doc);
        fixtureCheck(strpos($html, '@page { size: A4') !== false, "{$type} A4 stylesheet");
        fixtureCheck(strpos($html, (string)$doc['number']) !== false, "{$type} document number");
        fixtureCheck(strpos($html, 'SIMULASI VISUAL') === false, "{$type} draft tidak menampilkan simulasi");
        fixtureCheck(strpos($html, 'Tanda Tangan Demo') === false, "{$type} tidak ada string lama");
        fixtureCheck(strpos($html, 'DRAF') !== false, "{$type} draft watermark");
        fixtureCheck(count($doc['rows']) > 0, "{$type} detail rows");
    }
    $testDb->exec("UPDATE payroll_periods SET status='approved' WHERE id=1");
    $testDb->exec("UPDATE payroll_approvals SET decided_by=3 WHERE id=1");
    $approvedSlip = docPdfBuild($testDb, 'payslip', 1);
    $approvedHtml = docPdfRender($approvedSlip);
    fixtureCheck(strpos($approvedHtml, 'SIMULASI VISUAL') !== false, 'Approved payslip shows simulation label');
    fixtureCheck(strpos($approvedHtml, 'Tanda Tangan Demo') === false, 'Approved payslip no old demo string');
    fixtureCheck(strpos($approvedHtml, 'DRAF') === false, 'Approved payslip has no draft watermark');
    $testDb->exec("UPDATE credit_notes SET status='draft' WHERE id=1");
    $draftCredit = docPdfRender(docPdfBuild($testDb, 'credit_note', 1));
    fixtureCheck(strpos($draftCredit, 'DRAF') !== false, 'Draft credit note has watermark');
    foreach (['finance', 'hr', 'payroll', 'akuntansi'] as $role) {
        fixtureCheck(docPdfCanAccess('payroll_record', ['id'=>1,'role_code'=>$role], $testDb, 1), "{$role} can access payroll record");
        fixtureCheck(docPdfCanAccess('payslip', ['id'=>1,'role_code'=>$role], $testDb, 1), "{$role} can access payslip");
    }
    $employee = ['id'=>2,'role_code'=>'karyawan'];
    fixtureCheck(docPdfCanAccess('payslip',$employee,$testDb,1), 'Employee can access own payslip');
    fixtureCheck(!docPdfCanAccess('payslip',$employee,$testDb,2), 'Employee cannot access another employee payslip');
    fixtureCheck(!docPdfCanAccess('payroll_record',$employee,$testDb,1), 'Employee cannot access payroll record endpoint');
    fixtureCheck(!docPdfCanAccess('payroll_record',$employee,$testDb,2), 'Employee cannot access another payroll record');
    $testDb->exec('INSERT INTO leave_overtime_requests VALUES (1,1),(2,2)');
    $testDb->exec('UPDATE employees SET supervisor_id=2 WHERE id=1');
    $supervisor = ['id'=>4,'role_code'=>'atasan'];
    fixtureCheck(docPdfCanAccess('leave_overtime',$employee,$testDb,1) && !docPdfCanAccess('leave_overtime',$employee,$testDb,2), 'Leave print preserves employee ownership');
    fixtureCheck(docPdfCanAccess('leave_overtime',$supervisor,$testDb,1) && !docPdfCanAccess('leave_overtime',$supervisor,$testDb,2), 'Leave print preserves direct-report scope');
    $password = bin2hex(random_bytes(16));
    $testDb->prepare('UPDATE users SET password_hash = ?')->execute([password_hash($password, PASSWORD_DEFAULT)]);
    $testDb->exec("INSERT INTO payslips VALUES (3,'SLIP-FIX-MISMATCH',1,2,1,1,NOW())");
    $root = dirname(__DIR__);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if (!$socket) throw new RuntimeException('Cannot allocate fixture HTTP port');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $router = tempnam(sys_get_temp_dir(), 'sia_pdf_');
    if ($router === false) throw new RuntimeException('Cannot create fixture router');
    // Load configuration first, then pin and verify the connection before every request.
    $routerCode = '<?php require_once ' . var_export($root . '/app/config/database.php', true)
        . '; foreach (["HOST", "PORT", "USER", "PASS", "NAME"] as $key) { $_ENV["DB_" . $key] = getenv("SIA_PDF_FIXTURE_" . $key); }'
        . ' if (getDbConnection()->query("SELECT DATABASE()")->fetchColumn() !== ' . var_export($schema, true)
        . ') { http_response_code(500); exit; } require ' . var_export($root . '/public/index.php', true) . ';';
    if (file_put_contents($router, $routerCode) === false) throw new RuntimeException('Cannot write fixture router');
    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $childEnv = ['SIA_PDF_FIXTURE_HOST'=>$host, 'SIA_PDF_FIXTURE_PORT'=>(string)$port,
        'SIA_PDF_FIXTURE_USER'=>$user, 'SIA_PDF_FIXTURE_PASS'=>$pass, 'SIA_PDF_FIXTURE_NAME'=>$schema] + getenv();
    $process = proc_open([PHP_BINARY, '-S', $address, '-t', $root . '/public', $router],
        [0=>['file',$nullDevice,'r'], 1=>['file',$nullDevice,'a'], 2=>['file',$nullDevice,'a']], $pipes, $root, $childEnv);
    if (!is_resource($process)) throw new RuntimeException('Cannot start fixture HTTP server');
    $base = 'http://' . $address . '/index.php?page=';
    $guest = curl_init();
    for ($i = 0; $i < 30; $i++) {
        [$code] = fixtureHttp($base . 'login', $guest);
        if ($code === 200) break;
        usleep(50000);
    }
    $url = $base . 'documents/pdf&type=payslip&id=';
    [$code, $body] = fixtureHttp($url . '1', $guest);
    fixtureCheck($code === 302 && !str_contains($body, 'SLIP-FIX-001'), 'HTTP guest redirected without slip contents');
    curl_close($guest);
    foreach (['empfixture'=>1, 'otherfixture'=>2] as $username => $own) {
        $client = curl_init();
        curl_setopt($client, CURLOPT_COOKIEFILE, '');
        [$code, $body] = fixtureHttp($base . 'login', $client);
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $body, $match);
        [$login] = fixtureHttp($base . 'login', $client, ['username'=>$username, 'password'=>$password, 'csrf_token'=>$match[1] ?? '']);
        fixtureCheck($code === 200 && !empty($match[1]) && $login === 302, "HTTP login {$username}");
        [$code, $body] = fixtureHttp($url . $own, $client);
        fixtureCheck($code === 200 && str_contains($body, 'SLIP-FIX-00' . $own) && str_contains($body, '@page { size: A4'), "HTTP {$username} prints own slip");
        foreach ([3 - $own, 3, 999] as $denied) {
            [$code, $body] = fixtureHttp($url . $denied, $client);
            fixtureCheck($code === 404 && !str_contains($body, 'SLIP-FIX-'), "HTTP {$username} cannot print slip {$denied}");
        }
        [$code] = fixtureHttp($base . 'documents/pdf&type=payroll_record&id=' . $own, $client);
        fixtureCheck($code === 403, "HTTP {$username} denied payroll record");
        $testDb->exec("UPDATE payroll_periods SET status='draft' WHERE id=1");
        [$code] = fixtureHttp($url . $own, $client);
        fixtureCheck($code === 404, "HTTP {$username} denied own draft slip");
        $testDb->exec("UPDATE payroll_periods SET status='approved' WHERE id=1");
        curl_close($client);
    }
    foreach (['financefixture', 'hrfixture', 'payrollfixture', 'accountingfixture'] as $username) {
        $client = curl_init();
        curl_setopt($client, CURLOPT_COOKIEFILE, '');
        [$code, $body] = fixtureHttp($base . 'login', $client);
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $body, $match);
        [$login] = fixtureHttp($base . 'login', $client, ['username'=>$username, 'password'=>$password, 'csrf_token'=>$match[1] ?? '']);
        fixtureCheck($code === 200 && !empty($match[1]) && $login === 302, "HTTP login {$username}");
        foreach (['payslip', 'payroll_record'] as $type) {
            [$code, $body] = fixtureHttp($base . "documents/pdf&type={$type}&id=1", $client);
            fixtureCheck($code === 200 && str_contains($body, 'SLIP-FIX-001') && str_contains($body, '@page { size: A4'), "HTTP {$username} prints {$type}");
        }
        curl_close($client);
    }
    echo "SUMMARY {$passed} PASS, {$failed} FAIL\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if (is_string($router)) unlink($router);
    $testDb = null;
    if ($created) $server->exec("DROP DATABASE `{$schema}`");
}
exit($failed ? 1 : 0);
