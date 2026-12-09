<?php
/**
 * Comprehensive Global Timezone (WIB / Asia/Jakarta) Verification Test
 * Covers Section 5 (19 mandatory checks + 23:59:59 / 00:00:00 boundary tests)
 */

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/includes/helpers.php';
require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/services/journal_service.php';

$passed = 0;
$failed = 0;

function assertCheck(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        echo "  [PASS] {$name}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$name}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
        $failed++;
    }
}

echo "=== GLOBAL TIMEZONE WIB VERIFICATION TEST ===\n";

// 1. PHP Timezone
assertCheck(
    '1. PHP default timezone adalah Asia/Jakarta',
    date_default_timezone_get() === 'Asia/Jakarta',
    'Actual: ' . date_default_timezone_get()
);

// 2. MySQL Session Timezone & Sync with PHP
$pdo = getDbConnection();
$dbInfo = $pdo->query("SELECT @@session.time_zone AS stz, NOW() AS db_now, CURDATE() AS db_curdate, UTC_TIMESTAMP() AS db_utc")->fetch(PDO::FETCH_ASSOC);
assertCheck(
    '2a. MySQL session time_zone adalah +07:00',
    $dbInfo['stz'] === '+07:00',
    'Actual: ' . $dbInfo['stz']
);

$phpNow = date('Y-m-d H:i:s');
$diffSec = abs(strtotime($phpNow) - strtotime($dbInfo['db_now']));
assertCheck(
    '2b. MySQL NOW() sinkron dengan PHP WIB (selisih <= 2 detik)',
    $diffSec <= 2,
    "PHP={$phpNow}, MySQL={$dbInfo['db_now']}, diff={$diffSec}s"
);
assertCheck(
    '2c. MySQL CURDATE() sama dengan PHP date(Y-m-d) WIB',
    $dbInfo['db_curdate'] === date('Y-m-d'),
    "PHP=" . date('Y-m-d') . ", MySQL={$dbInfo['db_curdate']}"
);

// 3. Standardized Formatters
assertCheck('3a. formatDate(2026-12-09) === 09/12/2026', formatDate('2026-12-09') === '09/12/2026', formatDate('2026-12-09'));
assertCheck('3b. formatDateLong(2026-12-09) === 9 Desember 2026', formatDateLong('2026-12-09') === '9 Desember 2026', formatDateLong('2026-12-09'));
assertCheck('3c. formatTime(20:55:00) === 20:55:00', formatTime('20:55:00') === '20:55:00', formatTime('20:55:00'));
assertCheck('3d. formatDateTime(2026-12-09 20:55:00) === 09/12/2026 20:55:00 WIB', formatDateTime('2026-12-09 20:55:00') === '09/12/2026 20:55:00 WIB', formatDateTime('2026-12-09 20:55:00'));

// 4. Business dates without time must NOT shift
$bizDates = ['2026-01-01', '2026-12-31', '1995-08-17', '2027-02-28'];
foreach ($bizDates as $bd) {
    $expected = date('d/m/Y', strtotime($bd));
    assertCheck("4. Tanggal bisnis {$bd} tidak bergeser -> {$expected}", formatDate($bd) === $expected, formatDate($bd));
}

// 5. Midnight, Month-end, Year-end Boundaries (23:59:59 WIB & 00:00:00 WIB)
assertCheck(
    '5a. Batas 23:59:59 WIB (09/12/2026 23:59:59 WIB)',
    formatDateTime('2026-12-09 23:59:59') === '09/12/2026 23:59:59 WIB',
    formatDateTime('2026-12-09 23:59:59')
);
assertCheck(
    '5b. Batas 00:00:00 WIB (10/12/2026 00:00:00 WIB)',
    formatDateTime('2026-12-10 00:00:00') === '10/12/2026 00:00:00 WIB',
    formatDateTime('2026-12-10 00:00:00')
);
assertCheck(
    '5c. Batas akhir tahun 2026-12-31 23:59:59 WIB',
    formatDate('2026-12-31 23:59:59') === '31/12/2026' && formatDateTime('2026-12-31 23:59:59') === '31/12/2026 23:59:59 WIB',
    formatDateTime('2026-12-31 23:59:59')
);
assertCheck(
    '5d. Batas awal tahun 2027-01-01 00:00:00 WIB',
    formatDate('2027-01-01 00:00:00') === '01/01/2027' && formatDateTime('2027-01-01 00:00:00') === '01/01/2027 00:00:00 WIB',
    formatDateTime('2027-01-01 00:00:00')
);

// 6. Document numbering date prefix at boundary
$jvDec = JournalService::previewNextEntryNumber('2026-12-31', $pdo);
$jvJan = JournalService::previewNextEntryNumber('2027-01-01', $pdo);
assertCheck('6a. Penomoran JV akhir tahun 202612', strpos($jvDec, 'JV-202612-') === 0, $jvDec);
assertCheck('6b. Penomoran JV awal tahun 202701', strpos($jvJan, 'JV-202701-') === 0, $jvJan);

// 7. Live DB write/read in WIB (rollback via transaction so DB stays clean)
$pdo->beginTransaction();
$pdo->exec("INSERT INTO audit_logs (user_id, action, entity_type, entity_id, new_values, ip_address, created_at) VALUES (1, 'tz_test', 'system', 0, '{\"test\":true}', '127.0.0.1', NOW())");
$insertedId = (int)$pdo->lastInsertId();
$insertedAt = $pdo->query("SELECT created_at FROM audit_logs WHERE id = {$insertedId}")->fetchColumn();
$pdo->rollBack();
$insertDiff = abs(strtotime($phpNow) - strtotime($insertedAt));
assertCheck(
    '7. Insert audit_logs dengan NOW() tersimpan dalam WIB',
    $insertDiff <= 3,
    "PHP={$phpNow}, inserted={$insertedAt}, diff={$insertDiff}s"
);

// 8. Session timeout config intact
$timeoutSec = getSessionTimeoutSeconds();
assertCheck('8. Durasi session timeout valid (> 0 detik)', $timeoutSec > 0, "timeout={$timeoutSec}s");

// 9. Historical data intact
$histMin = $pdo->query("SELECT MIN(created_at) FROM audit_logs")->fetchColumn();
assertCheck('9. Data historis audit_logs tidak terhapus', !empty($histMin), "min={$histMin}");

echo "\nSUMMARY: {$passed} PASS, {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
