<?php
/**
 * FULL SYSTEM REGRESSION TEST - SIA MAYORA INDAH
 * Menguji seluruh siklus transaksi, modul, laporan, notifikasi, dan konsistensi data
 */
$_SERVER['DOCUMENT_ROOT'] = 'C:/xampp/htdocs';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/includes/helpers.php';
require_once __DIR__ . '/../app/includes/csrf.php';
require_once __DIR__ . '/../app/services/journal_service.php';
require_once __DIR__ . '/../app/services/approval_service.php';
require_once __DIR__ . '/../app/services/notification_service.php';

$pdo = getDbConnection();
$adminUser = $pdo->query("SELECT * FROM users WHERE username = 'admin'")->fetch();
$_SESSION['user'] = $adminUser;

echo "=================================================================\n";
echo "       SIA MAYORA INDAH - COMPREHENSIVE REGRESSION TEST          \n";
echo "=================================================================\n\n";

$testsPassed = 0;
$testsFailed = 0;

function assertCondition($name, $condition, $details = '') {
    global $testsPassed, $testsFailed;
    if ($condition) {
        $testsPassed++;
        echo "  [PASS] {$name}\n";
    } else {
        $testsFailed++;
        echo "  [FAIL] {$name} - {$details}\n";
    }
}

// -------------------------------------------------------------
// SIKLUS 1: PENJUALAN & PIUTANG (SALES & AR)
// -------------------------------------------------------------
echo "--- SIKLUS 1: PENJUALAN & PIUTANG (SALES & AR) ---\n";

// 1.1 Akun Piutang Usaha (1200)
$accPiutangId = JournalService::requireAccountIdByCode('1200', $pdo);
$accPiutang = $pdo->query("SELECT * FROM accounts WHERE id = {$accPiutangId}")->fetch();
assertCondition(
    "Akun Piutang 1200 Terdaftar Valid",
    $accPiutang && $accPiutang['code'] === '1200' && stripos($accPiutang['name'], 'Piutang') !== false,
    "Akun 1200 tidak ditemukan atau bukan akun piutang"
);

// 1.2 Verifikasi invoice_create.php menggunakan dynamic requireAccountIdByCode
$fileInvoice = file_get_contents(__DIR__ . '/../app/modules/receiving_sales/invoice_create.php');
assertCondition(
    "Invoice Create Menggunakan Resolusi Dinamis Akun 1200",
    strpos($fileInvoice, "JournalService::requireAccountIdByCode('1200', \$db)") !== false,
    "invoice_create.php masih menggunakan kode lama / hardcoded ID"
);

// 1.3 Verifikasi receipt_create.php menggunakan dynamic requireAccountIdByCode
$fileReceipt = file_get_contents(__DIR__ . '/../app/modules/receiving_sales/receipt_create.php');
assertCondition(
    "Receipt Create Menggunakan Resolusi Dinamis Akun 1200",
    strpos($fileReceipt, "JournalService::requireAccountIdByCode('1200', \$db)") !== false,
    "receipt_create.php masih menggunakan kode lama / hardcoded ID"
);

// 1.4 Verifikasi returns.php menggunakan dynamic requireAccountIdByCode
$fileReturns = file_get_contents(__DIR__ . '/../app/modules/receiving_sales/returns.php');
assertCondition(
    "Sales Returns Menggunakan Resolusi Dinamis Akun 1200 & 4200",
    strpos($fileReturns, "JournalService::requireAccountIdByCode('1200', \$db)") !== false,
    "returns.php belum menggunakan requireAccountIdByCode"
);

// 1.5 Audit Jurnal Historis Piutang
$badEntries = $pdo->query("
    SELECT COUNT(*) FROM journal_entry_lines jel
    JOIN journal_entries je ON jel.journal_entry_id = je.id
    WHERE je.ref_type IN ('sales_invoice', 'sales_receipt', 'sales_return')
      AND jel.account_id IN (8, 6)
")->fetchColumn();
assertCondition(
    "Audit Jurnal Historis: Bebas Kontaminasi Akun 8/6",
    $badEntries == 0,
    "Ditemukan {$badEntries} baris kontaminasi pada jurnal historis piutang"
);

// -------------------------------------------------------------
// SIKLUS 2: PENGGAJIAN & SDM (HR & PAYROLL)
// -------------------------------------------------------------
echo "\n--- SIKLUS 2: PENGGAJIAN & SDM (HR & PAYROLL) ---\n";

// 2.1 Akun Pencairan Payroll (1130)
$accPayrollBankId = JournalService::requireAccountIdByCode('1130', $pdo);
$accPayrollBank = $pdo->query("SELECT * FROM accounts WHERE id = {$accPayrollBankId}")->fetch();
assertCondition(
    "Akun Kas/Bank Payroll 1130 Terdaftar Valid",
    $accPayrollBank && $accPayrollBank['code'] === '1130',
    "Akun 1130 tidak ditemukan"
);

// 2.2 Verifikasi approvals.php menggunakan dynamic requireAccountIdByCode
$fileApprovals = file_get_contents(__DIR__ . '/../app/modules/hr_payroll/approvals.php');
assertCondition(
    "Payroll Approval Menggunakan Resolusi Dinamis Akun 1130",
    strpos($fileApprovals, "JournalService::requireAccountIdByCode") !== false && strpos($fileApprovals, '1130') !== false,
    "approvals.php masih menggunakan ID hardcoded untuk payroll bank"
);

// 2.3 Kalkulasi PTKP & PPh 21
ob_start();
require_once __DIR__ . '/../app/modules/hr_payroll/payroll.php';
ob_end_clean();
$ptkpTK0 = getAnnualPtkp('TK/0');
$ptkpK1  = getAnnualPtkp('K/1');
$ptkpK2  = getAnnualPtkp('K/2');
$ptkpK3  = getAnnualPtkp('K/3');
assertCondition(
    "Tarif PTKP Sesuai PMK 101/2016 (TK/0: 54jt, K/1: 63jt, K/2: 67.5jt, K/3: 72jt)",
    $ptkpTK0 == 54000000 && $ptkpK1 == 63000000 && $ptkpK2 == 67500000 && $ptkpK3 == 72000000,
    "Tarif PTKP tidak presisi"
);

$pphProg_TK0 = calculateMonthlyPph21(10000000, 'TK/0', 300000);
$pphProg_K3  = calculateMonthlyPph21(10000000, 'K/3', 300000);
assertCondition(
    "Kalkulasi PPh 21 Progresif: Beban Pajak Tanggungan K/3 Lebih Rendah Dari TK/0",
    $pphProg_TK0 > $pphProg_K3 && $pphProg_K3 >= 0,
    "Tarif PPh 21 tidak progresif terhadap PTKP (TK/0: {$pphProg_TK0}, K/3: {$pphProg_K3})"
);

// -------------------------------------------------------------
// SIKLUS 3: PRODUKSI & MANUFAKTUR (PRODUCTION)
// -------------------------------------------------------------
echo "\n--- SIKLUS 3: PRODUKSI & MANUFAKTUR (PRODUCTION) ---\n";

// 3.1 Dinamisasi HPP SPK di order_detail.php
$fileOrderDetail = file_get_contents(__DIR__ . '/../app/modules/production/order_detail.php');
assertCondition(
    "HPP SPK Bebas Angka Hardcoded (52500/12000/10500)",
    strpos($fileOrderDetail, '52500') === false && strpos($fileOrderDetail, '12000') === false,
    "Masih ada angka hardcoded HPP di order_detail.php"
);
assertCondition(
    "HPP SPK Menggunakan Biaya Aktual Material, Tenaga Kerja, & BOP (Bebas Hardcode 50000 / 65%-20%-15%)",
    strpos($fileOrderDetail, 'material_issues') !== false && strpos($fileOrderDetail, 'production_costs') !== false && strpos($fileOrderDetail, '50000') === false,
    "HPP SPK belum menggunakan biaya aktual atau masih ada fallback 50000"
);
assertCondition(
    "Pencatatan Jurnal Produksi Menggunakan Akun 1340 & 1330/5200 Dinamis",
    strpos($fileOrderDetail, "JournalService::requireAccountIdByCode('1340', \$db)") !== false &&
    strpos($fileOrderDetail, "JournalService::requireAccountIdByCode(['1330', '5200', '5100'], \$db)") !== false,
    "Jurnal produksi belum menggunakan akun 1340 & 1330/5200 dinamis"
);

// 3.2 MRP Auto-PR Workflow Status
$fileMrp = file_get_contents(__DIR__ . '/../app/modules/production/mrp.php');
assertCondition(
    "Auto-PR MRP Menerbitkan Status 'pending_approval' & Registrasi ApprovalService",
    strpos($fileMrp, "'pending_approval'") !== false && strpos($fileMrp, 'ApprovalService::submit') !== false,
    "Auto-PR MRP belum menerapkan workflow pending_approval"
);

// 3.3 Preventive Maintenance Mesin (BUG-09)
$tblMaintExists = $pdo->query("SHOW TABLES LIKE 'machine_maintenance_schedules'")->fetchColumn();
assertCondition(
    "Tabel machine_maintenance_schedules Terbentuk",
    !empty($tblMaintExists),
    "Tabel machine_maintenance_schedules tidak ditemukan"
);

$maintSchedulesCount = $pdo->query("SELECT COUNT(*) FROM machine_maintenance_schedules")->fetchColumn();
assertCondition(
    "Data Jadwal Preventive Maintenance Tersedia & Terkelola",
    $maintSchedulesCount > 0,
    "Tidak ada catatan jadwal maintenance di database"
);

// -------------------------------------------------------------
// SIKLUS 4: NOTIFIKASI TERPADU & REKONSILIASI
// -------------------------------------------------------------
echo "\n--- SIKLUS 4: NOTIFIKASI TERPADU & REKONSILIASI ---\n";

// 4.1 Tabel notification_reads
$tblReadsExists = $pdo->query("SHOW TABLES LIKE 'notification_reads'")->fetchColumn();
assertCondition(
    "Tabel notification_reads Terbentuk",
    !empty($tblReadsExists),
    "Tabel notification_reads tidak ditemukan"
);

// 4.2 Layanan Notifikasi Terpadu
$unreadCount = NotificationService::getUnreadCount($adminUser['id']);
assertCondition(
    "NotificationService::getUnreadCount Berfungsi Tanpa Error",
    is_numeric($unreadCount),
    "getUnreadCount mengembalikan non-numeric"
);

// 4.3 Rekonsiliasi Otomatis Transaksi Pending
$reconciledCount = NotificationService::reconcilePendingTransactions();
assertCondition(
    "Rekonsiliasi Transaksi Pending Berhasil Berjalan",
    is_numeric($reconciledCount),
    "reconcilePendingTransactions gagal dieksekusi"
);

// 4.4 Parameter PDO notifications.php
$fileNotifModule = file_get_contents(__DIR__ . '/../app/modules/reports/notifications.php');
assertCondition(
    "Halaman Notifikasi Bebas Duplikasi Parameter PDO",
    strpos($fileNotifModule, 'LIMIT $limit OFFSET $offset') !== false,
    "Parameter LIMIT/OFFSET pada notifications.php belum dinormalisasi"
);

// -------------------------------------------------------------
// SIKLUS 5: LAPORAN 4 SIKLUS & CSV EXPORT
// -------------------------------------------------------------
echo "\n--- SIKLUS 5: LAPORAN 4 SIKLUS & CSV EXPORT ---\n";

$reportTabs = ['penjualan', 'pengadaan', 'produksi', 'payroll', 'persediaan'];
foreach ($reportTabs as $tab) {
    $_GET['tab'] = $tab;
    unset($_GET['export']);
    ob_start();
    include __DIR__ . '/../app/modules/reports/index.php';
    $html = ob_get_clean();
    assertCondition(
        "Laporan Siklus '{$tab}' Render HTTP 200 Bebas Error 500",
        strlen($html) > 1000 && stripos($html, 'Fatal error') === false && stripos($html, 'Parse error') === false,
        "Laporan {$tab} mengalami fatal error"
    );
}

// -------------------------------------------------------------
// INTEGRITAS BUKU BESAR & BALANCING DOUBLE ENTRY
// -------------------------------------------------------------
echo "\n--- INTEGRITAS BUKU BESAR & BALANCING DOUBLE ENTRY ---\n";

$unbalancedJournals = $pdo->query("
    SELECT je.id, je.entry_number, SUM(jel.debit) AS total_debit, SUM(jel.credit) AS total_credit
    FROM journal_entries je
    JOIN journal_entry_lines jel ON je.id = jel.journal_entry_id
    GROUP BY je.id, je.entry_number
    HAVING ABS(total_debit - total_credit) > 0.01
")->fetchAll();
assertCondition(
    "Seluruh Jurnal Akuntansi Seimbang (Balance Debit = Credit)",
    count($unbalancedJournals) == 0,
    "Ditemukan " . count($unbalancedJournals) . " jurnal tidak seimbang"
);

echo "\n=================================================================\n";
echo "REGRESSION TEST SUMMARY:\n";
echo "  Total Tests Executed: " . ($testsPassed + $testsFailed) . "\n";
echo "  Passed: {$testsPassed}\n";
echo "  Failed: {$testsFailed}\n";
if ($testsFailed === 0) {
    echo "  STATUS: ALL SYSTEM TESTS PASSED SUCCESSFULLY! (READY FOR PRODUCTION)\n";
} else {
    echo "  STATUS: SOME TESTS FAILED! (REVIEW REQUIRED)\n";
}
echo "=================================================================\n";
