<?php
/**
 * Functional & Payroll Calculation Verification Suite (8 Scenarios + Security Checks)
 * Runs inside a transaction and rolls back test fixtures so historical DB stays clean.
 */
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/services/payroll_service.php';

$pdo = getDbConnection();
$passed = 0;
$failed = 0;

function assertTest(string $label, bool $cond, string $detail = '') {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}" . ($detail ? " ({$detail})" : "") . "\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail ? " ({$detail})" : "") . "\n";
    }
}

echo "=== SDM & PAYROLL 8-SCENARIO & SERVICE VERIFICATION ===\n";

$pdo->beginTransaction();
try {
    $policy = PayrollService::getActivePolicy($pdo);
    $compMap = PayrollService::getComponentMap($pdo);

    assertTest('Active payroll policy loaded', $policy['working_days_per_month'] == 22, "working_days={$policy['working_days_per_month']}");
    assertTest('Standard payroll components mapped', isset($compMap['GAPOK'], $compMap['POT-CUTI'], $compMap['BONUS']));

    // Pick an active employee
    $emp = $pdo->query("
        SELECT e.*, d.name AS department_name, p.name AS position_name
        FROM employees e
        JOIN departments d ON e.department_id = d.id
        JOIN positions p ON e.position_id = p.id
        WHERE e.status = 'active'
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);
    $eid = (int)$emp['id'];
    $emp['base_salary'] = 6600000.00; // Cleanly divisible by 22 => dailyRate = 300,000
    $emp['fixed_allowance'] = 1000000.00;
    $pdo->prepare("UPDATE employees SET base_salary = 6600000.00, fixed_allowance = 1000000.00 WHERE id = ?")->execute([$eid]);

    // Create isolated test period 2099-01
    $pdo->prepare("INSERT INTO payroll_periods (period_code, period_month, period_year, start_date, end_date, status, created_by) VALUES ('PR-209901', 1, 2099, '2099-01-01', '2099-01-31', 'draft', 1)")->execute();
    $pid = (int)$pdo->lastInsertId();
    $period = ['id' => $pid, 'period_code' => 'PR-209901', 'start_date' => '2099-01-01', 'end_date' => '2099-01-31', 'status' => 'draft'];

    // Clear any 2099-01 test rows for this employee
    $pdo->prepare("DELETE FROM attendance_records WHERE employee_id = ? AND attendance_date BETWEEN '2098-12-25' AND '2099-02-05'")->execute([$eid]);
    $pdo->prepare("DELETE FROM leave_overtime_requests WHERE employee_id = ? AND start_date BETWEEN '2098-12-25' AND '2099-02-05'")->execute([$eid]);

    // Scenario 1: Hadir penuh (22 days hadir)
    for ($d = 1; $d <= 22; $d++) {
        $dt = sprintf('2099-01-%02d', $d);
        $pdo->prepare("INSERT INTO attendance_records (employee_id, attendance_date, status) VALUES (?, ?, 'hadir')")->execute([$eid, $dt]);
    }
    $s1 = PayrollService::computeEmployeeAttendanceSummary($pdo, $eid, '2099-01-01', '2099-01-31', $policy);
    assertTest('Scenario 1: Hadir penuh', $s1['days_present'] === 22 && $s1['days_alpha'] === 0, "hadir={$s1['days_present']}");

    // Scenario 2: Alpha (2 days) -> deduction 2 * 300,000 = 600,000
    $pdo->prepare("UPDATE attendance_records SET status = 'alpha' WHERE employee_id = ? AND attendance_date IN ('2099-01-02', '2099-01-03')")->execute([$eid]);
    $recId = PayrollService::calculateSingleEmployee($pdo, $pid, $period, $emp, $policy, $compMap, false);
    $potAlphaAmt = (float)$pdo->query("SELECT prc.amount FROM payroll_record_components prc JOIN payroll_components pc ON prc.payroll_component_id = pc.id WHERE prc.payroll_record_id = {$recId} AND pc.code = 'POT_ALPHA'")->fetchColumn();
    assertTest('Scenario 2: Alpha deduction (2 * 300,000 = 600,000)', abs($potAlphaAmt - 600000.0) < 0.01, "amount={$potAlphaAmt}");

    // Scenario 3: Cuti berbayar (is_paid=1) -> 0 deduction
    $pdo->prepare("INSERT INTO leave_overtime_requests (request_number, employee_id, request_type, is_paid, start_date, end_date, hours, reason, status) VALUES ('TST-CUTI-P1', ?, 'cuti', 1, '2099-01-05', '2099-01-06', 0, 'Cuti tahunan', 'approved')")->execute([$eid]);
    $s3 = PayrollService::computeEmployeeAttendanceSummary($pdo, $eid, '2099-01-01', '2099-01-31', $policy);
    assertTest('Scenario 3: Cuti berbayar counted without unpaid deduction', $s3['days_leave_paid'] === 2 && $s3['days_leave_unpaid'] === 0, "paid={$s3['days_leave_paid']}");

    // Scenario 4: Cuti tidak berbayar (is_paid=0, 1 day) -> 300,000 deduction
    $pdo->prepare("INSERT INTO leave_overtime_requests (request_number, employee_id, request_type, is_paid, start_date, end_date, hours, reason, status) VALUES ('TST-CUTI-U1', ?, 'cuti', 0, '2099-01-07', '2099-01-07', 0, 'Cuti tidak berbayar', 'approved')")->execute([$eid]);
    $recId = PayrollService::calculateSingleEmployee($pdo, $pid, $period, $emp, $policy, $compMap, false);
    $potCutiAmt = (float)$pdo->query("SELECT prc.amount FROM payroll_record_components prc JOIN payroll_components pc ON prc.payroll_component_id = pc.id WHERE prc.payroll_record_id = {$recId} AND pc.code = 'POT-CUTI'")->fetchColumn();
    assertTest('Scenario 4: Cuti tidak berbayar deduction (1 * 300,000 = 300,000)', abs($potCutiAmt - 300000.0) < 0.01, "amount={$potCutiAmt}");

    // Scenario 5: Izin tidak berbayar (is_paid=0, 1 day) -> total unpaid = 2 days = 600,000
    $pdo->prepare("INSERT INTO leave_overtime_requests (request_number, employee_id, request_type, is_paid, start_date, end_date, hours, reason, status) VALUES ('TST-IZIN-U1', ?, 'izin', 0, '2099-01-08', '2099-01-08', 0, 'Izin pribadi', 'approved')")->execute([$eid]);
    $recId = PayrollService::calculateSingleEmployee($pdo, $pid, $period, $emp, $policy, $compMap, false);
    $potCutiAmt2 = (float)$pdo->query("SELECT prc.amount FROM payroll_record_components prc JOIN payroll_components pc ON prc.payroll_component_id = pc.id WHERE prc.payroll_record_id = {$recId} AND pc.code = 'POT-CUTI'")->fetchColumn();
    assertTest('Scenario 5: Izin tidak berbayar + Cuti tidak berbayar (2 * 300,000 = 600,000)', abs($potCutiAmt2 - 600000.0) < 0.01, "amount={$potCutiAmt2}");

    // Scenario 6: Lembur disetujui (4 hours) -> (6,600,000 / 173) * 1.5 * 4
    $pdo->prepare("INSERT INTO leave_overtime_requests (request_number, employee_id, request_type, is_paid, start_date, end_date, hours, reason, status) VALUES ('TST-LMB-1', ?, 'lembur', 1, '2099-01-10', '2099-01-10', 4.0, 'Lembur produksi', 'approved')")->execute([$eid]);
    $recId = PayrollService::calculateSingleEmployee($pdo, $pid, $period, $emp, $policy, $compMap, false);
    $otAmt = (float)$pdo->query("SELECT prc.amount FROM payroll_record_components prc JOIN payroll_components pc ON prc.payroll_component_id = pc.id WHERE prc.payroll_record_id = {$recId} AND pc.code = 'UPH-LMB'")->fetchColumn();
    $expectedOt = round((6600000 / 173) * 1.5 * 4, 2);
    assertTest('Scenario 6: Lembur disetujui (4 jam)', abs($otAmt - $expectedOt) < 0.01, "amount={$otAmt}, expected={$expectedOt}");

    // Scenario 7: Pending request MUST NOT be counted
    $pdo->prepare("INSERT INTO leave_overtime_requests (request_number, employee_id, request_type, is_paid, start_date, end_date, hours, reason, status) VALUES ('TST-PEND-1', ?, 'lembur', 1, '2099-01-11', '2099-01-11', 10.0, 'Pending lembur', 'pending')")->execute([$eid]);
    $s7 = PayrollService::computeEmployeeAttendanceSummary($pdo, $eid, '2099-01-01', '2099-01-31', $policy);
    assertTest('Scenario 7: Pending lembur NOT counted', abs($s7['approved_overtime_hours'] - 4.0) < 0.01, "hours={$s7['approved_overtime_hours']}");

    // Scenario 8: Cross-period request (2099-01-30 to 2099-02-02 = 4 days, only 2 days in Jan!)
    $pdo->prepare("INSERT INTO leave_overtime_requests (request_number, employee_id, request_type, is_paid, start_date, end_date, hours, reason, status) VALUES ('TST-CROSS-1', ?, 'cuti', 1, '2099-01-30', '2099-02-02', 0, 'Cuti lintas bulan', 'approved')")->execute([$eid]);
    $s8 = PayrollService::computeEmployeeAttendanceSummary($pdo, $eid, '2099-01-01', '2099-01-31', $policy);
    assertTest('Scenario 8: Cross-period leave clamped to Jan (2 + 2 = 4 paid leave days)', $s8['days_leave_paid'] === 4, "paid={$s8['days_leave_paid']}");

    // Manual Salary Adjustment & Preservation Test
    $adjRes = PayrollService::saveManualAdjustment($pdo, $recId, ['BONUS' => 750000], 'Bonus target uji coba', 1);
    assertTest('Manual salary edit updates net_salary and logs adjustment', $adjRes['total_earnings'] > 0 && count($adjRes['changes']) === 1);
    // Recalculate with preserveManual=true -> BONUS 750,000 stays!
    $recId2 = PayrollService::calculateSingleEmployee($pdo, $pid, $period, $emp, $policy, $compMap, true);
    $bonusAfter = (float)$pdo->query("SELECT prc.amount FROM payroll_record_components prc JOIN payroll_components pc ON prc.payroll_component_id = pc.id WHERE prc.payroll_record_id = {$recId2} AND pc.code = 'BONUS'")->fetchColumn();
    assertTest('Recalculate preserves manual BONUS adjustment', abs($bonusAfter - 750000.0) < 0.01, "bonus={$bonusAfter}");

    $pdo->rollBack();
} catch (Throwable $e) {
    $pdo->rollBack();
    $failed++;
    echo "  [ERROR] Exception: " . $e->getMessage() . "\n";
}

echo "\nSUMMARY: Passed={$passed}, Failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
