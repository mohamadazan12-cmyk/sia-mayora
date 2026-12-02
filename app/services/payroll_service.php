<?php
/**
 * Payroll Engine & Attendance Integration Service
 * Handles configurable payroll policies, attendance/leave integration,
 * manual salary adjustments with audit trail, and single/period recalculation.
 */

if (!function_exists('getAnnualPtkp')) {
    function getAnnualPtkp($ptkpCode) {
        $code = strtoupper(trim((string)$ptkpCode));
        $ptkpTable = [
            'TK/0' => 54000000,
            'TK/1' => 58500000,
            'TK/2' => 63000000,
            'TK/3' => 67500000,
            'K/0'  => 58500000,
            'K/1'  => 63000000,
            'K/2'  => 67500000,
            'K/3'  => 72000000,
        ];
        return $ptkpTable[$code] ?? 54000000;
    }
}

if (!function_exists('calcAnnualPph21')) {
    function calcAnnualPph21($annualPkp) {
        if ($annualPkp <= 0) return 0.0;
        $tax = 0.0;
        $remaining = $annualPkp;
        $l1 = min($remaining, 60000000); $tax += $l1 * 0.05; $remaining -= $l1;
        if ($remaining > 0) { $l2 = min($remaining, 190000000); $tax += $l2 * 0.15; $remaining -= $l2; }
        if ($remaining > 0) { $l3 = min($remaining, 250000000); $tax += $l3 * 0.25; $remaining -= $l3; }
        if ($remaining > 0) { $tax += $remaining * 0.30; }
        return $tax;
    }
}

if (!function_exists('calculateMonthlyPph21')) {
    function calculateMonthlyPph21($grossMonthly, $ptkpCode, $bpjsTkDeduction = 0) {
        $biayaJabatan = min(500000, $grossMonthly * 0.05);
        $nettoMonthly = max(0, $grossMonthly - $biayaJabatan - $bpjsTkDeduction);
        $nettoAnnual = $nettoMonthly * 12;
        $ptkpAnnual = getAnnualPtkp($ptkpCode);
        $pkpAnnual = max(0, $nettoAnnual - $ptkpAnnual);
        return round(calcAnnualPph21($pkpAnnual) / 12, 2);
    }
}

class PayrollService {
    public static function getActivePolicy(PDO $pdo): array {
        try {
            $row = $pdo->query("SELECT * FROM payroll_policies WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $row;
            }
        } catch (Throwable $e) {
            // Fallback if table not migrated
        }
        return [
            'policy_code'             => 'SIMULASI-AKADEMIK',
            'policy_name'             => 'Kebijakan Penggajian Simulasi Akademik (22 Hari Kerja)',
            'working_days_per_month'  => 22,
            'deduct_alpha'            => 1,
            'deduct_unpaid_leave'     => 1,
            'deduct_unpaid_izin'      => 1,
            'deduct_sakit'            => 0,
            'deduct_late'             => 0,
            'late_deduction_per_day'  => 0.0,
            'overtime_hourly_divisor' => 173,
            'overtime_multiplier'     => 1.50,
            'session_timeout_minutes' => 15,
        ];
    }

    public static function getComponentMap(PDO $pdo): array {
        $defaults = [
            ['GAPOK',        'Gaji Pokok',                          'penghasilan', 'fixed',      0.00,       1],
            ['TUNJ-JAB',     'Tunjangan Jabatan',                   'penghasilan', 'fixed',      1500000.00, 10],
            ['TUNJ-TRN',     'Tunjangan Transportasi & Uang Makan', 'penghasilan', 'fixed',      800000.00,  20],
            ['TUNJ-TETAP',   'Tunjangan Tetap',                     'penghasilan', 'fixed',      0.00,       25],
            ['UPH-LMB',      'Upah Lembur',                         'penghasilan', 'formula',    0.00,       30],
            ['INS-KIN',      'Insentif Kinerja & Kehadiran',        'penghasilan', 'fixed',      500000.00,  40],
            ['BONUS',        'Bonus',                               'penghasilan', 'fixed',      0.00,       45],
            ['PENG-LAIN',    'Penghasilan Lainnya',                 'penghasilan', 'fixed',      0.00,       48],
            ['POT-BPJS-TK',  'Iuran BPJS Ketenagakerjaan (3%)',     'potongan',    'percentage', 3.00,       50],
            ['POT-BPJS-KES', 'Iuran BPJS Kesehatan (1%)',           'potongan',    'percentage', 1.00,       60],
            ['POT-PPH21',    'Potongan PPh 21 Estimasi',            'potongan',    'formula',    0.00,       70],
            ['POT-KOP',      'Simpanan Wajib Koperasi Karyawan',    'potongan',    'fixed',      100000.00,  80],
            ['POT_KASBON',   'Potongan Kasbon / Pinjaman Pegawai',  'potongan',    'fixed',      0.00,       85],
            ['POT_ALPHA',    'Potongan Ketidakhadiran / Mangkir',   'potongan',    'formula',    0.00,       90],
            ['POT-CUTI',     'Potongan Cuti Tidak Berbayar',        'potongan',    'formula',    0.00,       95],
            ['POT-LAIN',     'Potongan Lainnya',                    'potongan',    'fixed',      0.00,       98],
        ];
        $ins = $pdo->prepare("INSERT IGNORE INTO payroll_components (code, name, type, calculation_type, default_value, is_active, sort_order) VALUES (?, ?, ?, ?, ?, 1, ?)");
        foreach ($defaults as $d) {
            $ins->execute($d);
        }
        $rows = $pdo->query("SELECT * FROM payroll_components ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) {
            $map[$r['code']] = $r;
        }
        return $map;
    }

    /**
     * Hitung ringkasan kehadiran & cuti/lembur karyawan pada rentang tanggal periode payroll.
     * Menjamin:
     * - Pengajuan pending/rejected/cancelled tidak dihitung.
     * - Pengajuan lintas periode dipotong (clamp) ke tanggal periode.
     * - Tidak ada double-count antara attendance_records dan leave_overtime_requests di hari yang sama.
     * - Hari libur tidak dihitung sebagai ketidakhadiran.
     * - Tanggal kosong tanpa record tidak dianggap alpha.
     */
    public static function computeEmployeeAttendanceSummary(PDO $pdo, int $empId, string $startDate, string $endDate, array $policy): array {
        $summary = [
            'working_days_effective'  => max(1, (int)($policy['working_days_per_month'] ?? 22)),
            'days_present'            => 0,
            'days_late'               => 0,
            'days_sick'               => 0,
            'days_izin_paid'          => 0,
            'days_izin_unpaid'        => 0,
            'days_leave_paid'         => 0,
            'days_leave_unpaid'       => 0,
            'days_alpha'              => 0,
            'days_holiday'            => 0,
            'approved_overtime_hours' => 0.0,
        ];

        // 1. Attendance records in period
        $stmtAtt = $pdo->prepare("
            SELECT attendance_date, status, check_in, overtime_hours, notes
            FROM attendance_records
            WHERE employee_id = :eid AND attendance_date BETWEEN :s AND :e
        ");
        $stmtAtt->execute([':eid' => $empId, ':s' => $startDate, ':e' => $endDate]);
        $attByDate = [];
        foreach ($stmtAtt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $attByDate[$row['attendance_date']] = $row;
        }

        // 2. Approved leave/izin/lembur requests overlapping period
        $stmtReq = $pdo->prepare("
            SELECT request_number, request_type, COALESCE(is_paid, 1) AS is_paid, start_date, end_date, hours
            FROM leave_overtime_requests
            WHERE employee_id = :eid
              AND status = 'approved'
              AND start_date <= :e
              AND end_date >= :s
        ");
        $stmtReq->execute([':eid' => $empId, ':s' => $startDate, ':e' => $endDate]);
        $approvedReqs = $stmtReq->fetchAll(PDO::FETCH_ASSOC);

        // Map approved cuti/izin per day (clamped to period)
        $reqDayMap = [];
        $reqOvertimeNotesSeen = [];
        $pStartTs = strtotime($startDate);
        $pEndTs   = strtotime($endDate);

        foreach ($approvedReqs as $req) {
            if ($req['request_type'] === 'lembur') {
                // Only add if start_date is within period and not already counted in attendance_records
                if ($req['start_date'] >= $startDate && $req['start_date'] <= $endDate) {
                    $attDay = $attByDate[$req['start_date']] ?? null;
                    $alreadySynced = $attDay && strpos((string)($attDay['notes'] ?? ''), $req['request_number']) !== false;
                    if (!$alreadySynced) {
                        $summary['approved_overtime_hours'] += (float)$req['hours'];
                    }
                }
                continue;
            }
            $rStartTs = max($pStartTs, strtotime($req['start_date']));
            $rEndTs   = min($pEndTs, strtotime($req['end_date']));
            for ($t = $rStartTs; $t <= $rEndTs; $t = strtotime('+1 day', $t)) {
                $dStr = date('Y-m-d', $t);
                $reqDayMap[$dStr] = [
                    'type'    => $req['request_type'],
                    'is_paid' => (int)$req['is_paid'],
                ];
            }
        }

        // Merge attendance_records + approved reqDayMap without double-counting the same day
        $allDates = array_unique(array_merge(array_keys($attByDate), array_keys($reqDayMap)));
        foreach ($allDates as $dStr) {
            $att = $attByDate[$dStr] ?? null;
            $req = $reqDayMap[$dStr] ?? null;

            if ($att) {
                $summary['approved_overtime_hours'] += (float)($att['overtime_hours'] ?? 0);
                $st = strtolower((string)$att['status']);
                if ($st === 'libur') {
                    $summary['days_holiday']++;
                    continue;
                }
                if ($st === 'hadir') {
                    if ($req && empty($att['check_in'])) {
                        if ($req['type'] === 'cuti') {
                            $req['is_paid'] ? $summary['days_leave_paid']++ : $summary['days_leave_unpaid']++;
                        } else {
                            $req['is_paid'] ? $summary['days_izin_paid']++ : $summary['days_izin_unpaid']++;
                        }
                    } else {
                        $summary['days_present']++;
                    }
                } elseif ($st === 'terlambat') {
                    $summary['days_late']++;
                    $summary['days_present']++;
                } elseif ($st === 'sakit') {
                    $summary['days_sick']++;
                } elseif ($st === 'alpha') {
                    // If an approved leave/izin covers this day, approved request wins over alpha
                    if ($req) {
                        if ($req['type'] === 'cuti') {
                            $req['is_paid'] ? $summary['days_leave_paid']++ : $summary['days_leave_unpaid']++;
                        } else {
                            $req['is_paid'] ? $summary['days_izin_paid']++ : $summary['days_izin_unpaid']++;
                        }
                    } else {
                        $summary['days_alpha']++;
                    }
                } elseif ($st === 'cuti') {
                    if ($req && !$req['is_paid']) {
                        $summary['days_leave_unpaid']++;
                    } else {
                        $summary['days_leave_paid']++;
                    }
                } elseif ($st === 'izin') {
                    if ($req && !$req['is_paid']) {
                        $summary['days_izin_unpaid']++;
                    } else {
                        $summary['days_izin_paid']++;
                    }
                }
            } elseif ($req) {
                if ($req['type'] === 'cuti') {
                    $req['is_paid'] ? $summary['days_leave_paid']++ : $summary['days_leave_unpaid']++;
                } else {
                    $req['is_paid'] ? $summary['days_izin_paid']++ : $summary['days_izin_unpaid']++;
                }
            }
        }

        $summary['approved_overtime_hours'] = round($summary['approved_overtime_hours'], 2);
        return $summary;
    }

    /**
     * Hitung komponen gaji & simpan untuk seluruh karyawan atau satu karyawan.
     */
    public static function calculateSingleEmployee(PDO $pdo, int $periodId, array $period, array $emp, array $policy, array $compMap, bool $preserveManual = true): int {
        $summary = self::computeEmployeeAttendanceSummary($pdo, (int)$emp['id'], $period['start_date'], $period['end_date'], $policy);
        $baseSalary = (float)$emp['base_salary'];
        $workingDays = max(1, (int)$summary['working_days_effective']);
        $dailyRate = $baseSalary / $workingDays;

        // Check existing record & manual components if preserving
        $stmtExist = $pdo->prepare("SELECT id, has_manual_adjustment FROM payroll_records WHERE payroll_period_id = :pid AND employee_id = :eid LIMIT 1");
        $stmtExist->execute([':pid' => $periodId, ':eid' => $emp['id']]);
        $existingRec = $stmtExist->fetch(PDO::FETCH_ASSOC);

        $manualByCode = [];
        if ($existingRec && $preserveManual) {
            $stmtMan = $pdo->prepare("
                SELECT pc.code, prc.amount, prc.notes, prc.updated_by, prc.updated_at
                FROM payroll_record_components prc
                JOIN payroll_components pc ON prc.payroll_component_id = pc.id
                WHERE prc.payroll_record_id = :rid AND prc.is_manual = 1
            ");
            $stmtMan->execute([':rid' => $existingRec['id']]);
            foreach ($stmtMan->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                $manualByCode[$mr['code']] = $mr;
            }
            $pdo->prepare("DELETE FROM payroll_record_components WHERE payroll_record_id = :rid")->execute([':rid' => $existingRec['id']]);
        } elseif ($existingRec) {
            $pdo->prepare("DELETE FROM payroll_records WHERE id = :rid")->execute([':rid' => $existingRec['id']]);
            $existingRec = null;
        }

        $fixedAllowance = (float)($emp['fixed_allowance'] ?? 0);
        if ($fixedAllowance > 0) {
            $tunjJabatan   = round($fixedAllowance * 0.60, 2);
            $tunjTransport = round($fixedAllowance * 0.40, 2);
        } else {
            $tunjJabatan   = (stripos($emp['position_name'], 'Manager') !== false || stripos($emp['position_name'], 'Kepala') !== false || stripos($emp['position_name'], 'Supervisor') !== false) ? 1500000.00 : 500000.00;
            $tunjTransport = 800000.00;
        }

        $otDivisor   = max(1, (int)($policy['overtime_hourly_divisor'] ?? 173));
        $otMult      = (float)($policy['overtime_multiplier'] ?? 1.5);
        $overtimePay = round(($baseSalary / $otDivisor) * $otMult * $summary['approved_overtime_hours'], 2);
        $bonusProd   = (stripos($emp['department_name'], 'Produksi') !== false || stripos($emp['department_name'], 'Pabrik') !== false) ? 500000.00 : 0.00;

        $potAlpha       = !empty($policy['deduct_alpha']) ? round($dailyRate * $summary['days_alpha'], 2) : 0.00;
        $unpaidLeaveDays = (!empty($policy['deduct_unpaid_leave']) ? $summary['days_leave_unpaid'] : 0)
                         + (!empty($policy['deduct_unpaid_izin']) ? $summary['days_izin_unpaid'] : 0);
        $potUnpaidCuti  = round($dailyRate * $unpaidLeaveDays, 2);
        $potOtherAuto   = (!empty($policy['deduct_sakit']) ? round($dailyRate * $summary['days_sick'], 2) : 0.00)
                        + (!empty($policy['deduct_late']) ? round((float)$policy['late_deduction_per_day'] * $summary['days_late'], 2) : 0.00);

        $bpjsTk  = round($baseSalary * 0.03, 2);
        $bpjsKes = round($baseSalary * 0.01, 2);

        $autoAmounts = [
            'GAPOK'        => [$baseSalary, 'Gaji Pokok'],
            'TUNJ-JAB'     => [$tunjJabatan, 'Tunjangan Struktural / Jabatan'],
            'TUNJ-TRN'     => [$tunjTransport, 'Uang Makan & Transportasi'],
            'UPH-LMB'      => [$overtimePay, "Upah Lembur ({$summary['approved_overtime_hours']} jam)"],
            'INS-KIN'      => [$bonusProd, 'Insentif Kinerja & Produktivitas'],
            'POT-BPJS-TK'  => [$bpjsTk, 'BPJS Ketenagakerjaan (3%)'],
            'POT-BPJS-KES' => [$bpjsKes, 'BPJS Kesehatan (1%)'],
            'POT_ALPHA'    => [$potAlpha, "Potongan Alpha ({$summary['days_alpha']} hari)"],
            'POT-CUTI'     => [$potUnpaidCuti, "Potongan Cuti/Izin Tidak Berbayar ({$unpaidLeaveDays} hari)"],
            'POT-LAIN'     => [$potOtherAuto, 'Potongan Lainnya (Kebijakan Kehadiran)'],
        ];

        // Apply manual overrides if preserved
        foreach ($manualByCode as $code => $mRow) {
            $autoAmounts[$code] = [(float)$mRow['amount'], $mRow['notes'] ?: ($autoAmounts[$code][1] ?? 'Penyesuaian Manual'), 1, $mRow['updated_by'], $mRow['updated_at']];
        }

        // Compute gross before PPh21
        $totalEarnings = 0.0;
        foreach ($autoAmounts as $code => $info) {
            if (($compMap[$code]['type'] ?? '') === 'penghasilan') {
                $totalEarnings += (float)$info[0];
            }
        }

        $ptkpCode = !empty($emp['ptkp_code']) ? $emp['ptkp_code'] : 'TK/0';
        $effectiveBpjsTk = (float)($autoAmounts['POT-BPJS-TK'][0] ?? $bpjsTk);
        $pph21 = isset($manualByCode['POT-PPH21'])
            ? (float)$manualByCode['POT-PPH21'][0]
            : calculateMonthlyPph21($totalEarnings, $ptkpCode, $effectiveBpjsTk);
        if (!isset($autoAmounts['POT-PPH21'])) {
            $autoAmounts['POT-PPH21'] = [$pph21, "Estimasi PPh Pasal 21 ({$ptkpCode})"];
        }

        $totalDeductions = 0.0;
        foreach ($autoAmounts as $code => $info) {
            if (($compMap[$code]['type'] ?? '') === 'potongan') {
                $totalDeductions += (float)$info[0];
            }
        }

        $effectiveBase = (float)($autoAmounts['GAPOK'][0] ?? $baseSalary);
        $netSalary = $totalEarnings - $totalDeductions;
        $hasManual = !empty($manualByCode) ? 1 : 0;

        if ($existingRec) {
            $recordId = (int)$existingRec['id'];
            $pdo->prepare("
                UPDATE payroll_records
                SET base_salary = :base, total_earnings = :earn, total_deductions = :ded, net_salary = :net,
                    working_days_effective = :wde, days_present = :dp, days_late = :dl, days_sick = :ds,
                    days_izin_paid = :dip, days_izin_unpaid = :diu, days_leave_paid = :dlp, days_leave_unpaid = :dlu,
                    days_alpha = :da, days_holiday = :dh, approved_overtime_hours = :ot,
                    has_manual_adjustment = :hm, updated_at = NOW()
                WHERE id = :id
            ")->execute([
                ':base' => $effectiveBase, ':earn' => $totalEarnings, ':ded' => $totalDeductions, ':net' => $netSalary,
                ':wde'  => $summary['working_days_effective'], ':dp' => $summary['days_present'], ':dl' => $summary['days_late'], ':ds' => $summary['days_sick'],
                ':dip'  => $summary['days_izin_paid'], ':diu' => $summary['days_izin_unpaid'], ':dlp' => $summary['days_leave_paid'], ':dlu' => $summary['days_leave_unpaid'],
                ':da'   => $summary['days_alpha'], ':dh' => $summary['days_holiday'], ':ot' => $summary['approved_overtime_hours'],
                ':hm'   => $hasManual, ':id' => $recordId,
            ]);
        } else {
            $pdo->prepare("
                INSERT INTO payroll_records
                (payroll_period_id, employee_id, base_salary, total_earnings, total_deductions, net_salary, status,
                 working_days_effective, days_present, days_late, days_sick, days_izin_paid, days_izin_unpaid,
                 days_leave_paid, days_leave_unpaid, days_alpha, days_holiday, approved_overtime_hours, has_manual_adjustment, created_at)
                VALUES
                (:p_id, :e_id, :base, :earn, :ded, :net, 'calculated',
                 :wde, :dp, :dl, :ds, :dip, :diu, :dlp, :dlu, :da, :dh, :ot, :hm, NOW())
            ")->execute([
                ':p_id' => $periodId, ':e_id' => $emp['id'], ':base' => $effectiveBase, ':earn' => $totalEarnings, ':ded' => $totalDeductions, ':net' => $netSalary,
                ':wde'  => $summary['working_days_effective'], ':dp' => $summary['days_present'], ':dl' => $summary['days_late'], ':ds' => $summary['days_sick'],
                ':dip'  => $summary['days_izin_paid'], ':diu' => $summary['days_izin_unpaid'], ':dlp' => $summary['days_leave_paid'], ':dlu' => $summary['days_leave_unpaid'],
                ':da'   => $summary['days_alpha'], ':dh' => $summary['days_holiday'], ':ot' => $summary['approved_overtime_hours'], ':hm' => $hasManual,
            ]);
            $recordId = (int)$pdo->lastInsertId();
        }

        $stmtComp = $pdo->prepare("
            INSERT INTO payroll_record_components (payroll_record_id, payroll_component_id, component_type, amount, notes, is_manual, updated_by, updated_at)
            VALUES (:r_id, :c_id, :c_type, :amount, :notes, :is_manual, :uby, :uat)
        ");

        foreach ($autoAmounts as $code => $info) {
            if (!isset($compMap[$code])) continue;
            $amt = round((float)$info[0], 2);
            $isMan = (int)($info[2] ?? 0);
            if ($amt <= 0 && $isMan === 0 && !in_array($code, ['GAPOK', 'TUNJ-JAB', 'TUNJ-TRN', 'POT-BPJS-TK', 'POT-BPJS-KES'], true)) {
                continue;
            }
            $stmtComp->execute([
                ':r_id'      => $recordId,
                ':c_id'      => $compMap[$code]['id'],
                ':c_type'    => $compMap[$code]['type'],
                ':amount'    => $amt,
                ':notes'     => $info[1],
                ':is_manual' => $isMan,
                ':uby'       => $info[3] ?? null,
                ':uat'       => $info[4] ?? null,
            ]);
        }

        return $recordId;
    }

    /**
     * Simpan penyesuaian manual komponen gaji pada periode Draft/Review.
     */
    public static function saveManualAdjustment(PDO $pdo, int $recordId, array $inputAmounts, string $reason, int $userId): array {
        $reason = trim($reason);
        if ($reason === '') {
            throw new Exception('Alasan penyesuaian manual wajib diisi.');
        }

        $stmtRec = $pdo->prepare("
            SELECT pr.*, pp.status AS period_status, pp.period_code, e.full_name AS emp_name
            FROM payroll_records pr
            JOIN payroll_periods pp ON pr.payroll_period_id = pp.id
            JOIN employees e ON pr.employee_id = e.id
            WHERE pr.id = :id
            FOR UPDATE
        ");
        $stmtRec->execute([':id' => $recordId]);
        $rec = $stmtRec->fetch(PDO::FETCH_ASSOC);
        if (!$rec) {
            throw new Exception('Data payroll karyawan tidak ditemukan.');
        }
        if (!in_array($rec['period_status'], ['draft', 'review'], true)) {
            throw new Exception("Edit gaji hanya diperbolehkan pada periode berstatus Draft atau Review (status saat ini: {$rec['period_status']}).");
        }

        $compMap = self::getComponentMap($pdo);
        $stmtCurr = $pdo->prepare("
            SELECT prc.*, pc.code, pc.name, pc.type
            FROM payroll_record_components prc
            JOIN payroll_components pc ON prc.payroll_component_id = pc.id
            WHERE prc.payroll_record_id = :rid
        ");
        $stmtCurr->execute([':rid' => $recordId]);
        $existingByCode = [];
        foreach ($stmtCurr->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $existingByCode[$c['code']] = $c;
        }

        $changes = [];
        foreach ($inputAmounts as $code => $rawVal) {
            if (!isset($compMap[$code])) continue;
            if (!is_numeric($rawVal)) {
                throw new Exception("Nominal untuk {$compMap[$code]['name']} harus berupa angka.");
            }
            $newAmt = round((float)$rawVal, 2);
            if ($newAmt < 0) {
                throw new Exception("Nominal untuk {$compMap[$code]['name']} tidak boleh negatif.");
            }
            $oldAmt = isset($existingByCode[$code]) ? round((float)$existingByCode[$code]['amount'], 2) : 0.00;
            if (abs($newAmt - $oldAmt) < 0.01) {
                continue;
            }
            $comp = $compMap[$code];
            if (isset($existingByCode[$code])) {
                $pdo->prepare("
                    UPDATE payroll_record_components
                    SET amount = :amt, is_manual = 1, notes = :notes, updated_by = :uid, updated_at = NOW()
                    WHERE id = :id
                ")->execute([
                    ':amt'   => $newAmt,
                    ':notes' => "Penyesuaian manual: {$reason}",
                    ':uid'   => $userId,
                    ':id'    => $existingByCode[$code]['id'],
                ]);
            } elseif ($newAmt > 0) {
                $pdo->prepare("
                    INSERT INTO payroll_record_components (payroll_record_id, payroll_component_id, component_type, amount, notes, is_manual, updated_by, updated_at)
                    VALUES (:rid, :cid, :ctype, :amt, :notes, 1, :uid, NOW())
                ")->execute([
                    ':rid'   => $recordId,
                    ':cid'   => $comp['id'],
                    ':ctype' => $comp['type'],
                    ':amt'   => $newAmt,
                    ':notes' => "Penyesuaian manual: {$reason}",
                    ':uid'   => $userId,
                ]);
            }

            $pdo->prepare("
                INSERT INTO payroll_adjustment_logs
                (payroll_record_id, payroll_period_id, employee_id, payroll_component_id, component_code, component_name, old_amount, new_amount, reason, changed_by, changed_at)
                VALUES (:rid, :pid, :eid, :cid, :ccode, :cname, :old_a, :new_a, :rsn, :uid, NOW())
            ")->execute([
                ':rid'   => $recordId,
                ':pid'   => $rec['payroll_period_id'],
                ':eid'   => $rec['employee_id'],
                ':cid'   => $comp['id'],
                ':ccode' => $code,
                ':cname' => $comp['name'],
                ':old_a' => $oldAmt,
                ':new_a' => $newAmt,
                ':rsn'   => $reason,
                ':uid'   => $userId,
            ]);

            $changes[] = [
                'code' => $code,
                'name' => $comp['name'],
                'old'  => $oldAmt,
                'new'  => $newAmt,
            ];
        }

        // Recalculate totals from payroll_record_components
        $stmtAll = $pdo->prepare("
            SELECT prc.component_type, prc.amount, pc.code
            FROM payroll_record_components prc
            JOIN payroll_components pc ON prc.payroll_component_id = pc.id
            WHERE prc.payroll_record_id = :rid
        ");
        $stmtAll->execute([':rid' => $recordId]);
        $totalEarn = 0.0;
        $totalDed = 0.0;
        $baseSal = (float)$rec['base_salary'];
        foreach ($stmtAll->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['code'] === 'GAPOK') {
                $baseSal = (float)$row['amount'];
            }
            if ($row['component_type'] === 'penghasilan') {
                $totalEarn += (float)$row['amount'];
            } else {
                $totalDed += (float)$row['amount'];
            }
        }
        $netSal = $totalEarn - $totalDed;

        $pdo->prepare("
            UPDATE payroll_records
            SET base_salary = :base, total_earnings = :earn, total_deductions = :ded, net_salary = :net,
                has_manual_adjustment = 1, updated_at = NOW()
            WHERE id = :rid
        ")->execute([
            ':base' => $baseSal,
            ':earn' => $totalEarn,
            ':ded'  => $totalDed,
            ':net'  => $netSal,
            ':rid'  => $recordId,
        ]);

        logAudit($userId, 'manual_adjust_payroll', 'payroll_records', $recordId, [
            'total_earnings' => $rec['total_earnings'],
            'total_deductions' => $rec['total_deductions'],
            'net_salary' => $rec['net_salary'],
        ], [
            'total_earnings' => $totalEarn,
            'total_deductions' => $totalDed,
            'net_salary' => $netSal,
            'reason' => $reason,
            'changes' => $changes,
        ]);

        return [
            'changes' => $changes,
            'total_earnings' => $totalEarn,
            'total_deductions' => $totalDed,
            'net_salary' => $netSal,
            'emp_name' => $rec['emp_name'],
            'period_code' => $rec['period_code'],
        ];
    }
}
