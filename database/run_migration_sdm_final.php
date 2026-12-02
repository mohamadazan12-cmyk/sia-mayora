<?php
/**
 * Non-destructive, idempotent migration for SDM & Payroll Final Revision.
 * Compatible with local MariaDB/MySQL and InfinityFree MySQL (no hardcoded DB name).
 */
require_once __DIR__ . '/../app/config/database.php';

function runSdmPayrollFinalMigration(PDO $pdo): array {
    $log = [];

    $colExists = function(string $table, string $col) use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c");
        $stmt->execute([':t' => $table, ':c' => $col]);
        return (int)$stmt->fetchColumn() > 0;
    };

    $tblExists = function(string $table) use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t");
        $stmt->execute([':t' => $table]);
        return (int)$stmt->fetchColumn() > 0;
    };

    // 1. employees.supervisor_id
    if (!$colExists('employees', 'supervisor_id')) {
        $pdo->exec("ALTER TABLE `employees` ADD COLUMN `supervisor_id` INT NULL AFTER `user_id`, ADD INDEX `idx_emp_supervisor` (`supervisor_id`)");
        $log[] = 'Added employees.supervisor_id';
    }

    // 2. leave_overtime_requests: request_type ENUM + is_paid + HRD verification fields
    $pdo->exec("ALTER TABLE `leave_overtime_requests` MODIFY COLUMN `request_type` ENUM('cuti','izin','lembur') NOT NULL");
    if (!$colExists('leave_overtime_requests', 'is_paid')) {
        $pdo->exec("ALTER TABLE `leave_overtime_requests` ADD COLUMN `is_paid` TINYINT(1) NOT NULL DEFAULT 1 AFTER `request_type`");
        $log[] = 'Added leave_overtime_requests.is_paid';
    }
    if (!$colExists('leave_overtime_requests', 'hr_verified_by')) {
        $pdo->exec("ALTER TABLE `leave_overtime_requests` ADD COLUMN `hr_verified_by` INT NULL AFTER `decision_notes`, ADD COLUMN `hr_verified_at` DATETIME NULL AFTER `hr_verified_by`, ADD COLUMN `hr_verification_notes` VARCHAR(255) NULL AFTER `hr_verified_at`");
        $log[] = 'Added leave_overtime_requests HR verification columns';
    }

    // 3. payroll_policies table
    if (!$tblExists('payroll_policies')) {
        $pdo->exec("
            CREATE TABLE `payroll_policies` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `policy_code` VARCHAR(50) NOT NULL UNIQUE,
                `policy_name` VARCHAR(120) NOT NULL,
                `working_days_per_month` INT NOT NULL DEFAULT 22,
                `deduct_alpha` TINYINT(1) NOT NULL DEFAULT 1,
                `deduct_unpaid_leave` TINYINT(1) NOT NULL DEFAULT 1,
                `deduct_unpaid_izin` TINYINT(1) NOT NULL DEFAULT 1,
                `deduct_sakit` TINYINT(1) NOT NULL DEFAULT 0,
                `deduct_late` TINYINT(1) NOT NULL DEFAULT 0,
                `late_deduction_per_day` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                `overtime_hourly_divisor` INT NOT NULL DEFAULT 173,
                `overtime_multiplier` DECIMAL(5,2) NOT NULL DEFAULT 1.50,
                `session_timeout_minutes` INT NOT NULL DEFAULT 15,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `updated_by` INT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $log[] = 'Created payroll_policies';
    }
    $pdo->exec("
        INSERT IGNORE INTO `payroll_policies`
        (`policy_code`, `policy_name`, `working_days_per_month`, `deduct_alpha`, `deduct_unpaid_leave`, `deduct_unpaid_izin`, `deduct_sakit`, `deduct_late`, `late_deduction_per_day`, `overtime_hourly_divisor`, `overtime_multiplier`, `session_timeout_minutes`, `is_active`)
        VALUES
        ('SIMULASI-AKADEMIK', 'Kebijakan Penggajian Simulasi Akademik (22 Hari Kerja)', 22, 1, 1, 1, 0, 0, 0.00, 173, 1.50, 15, 1)
    ");

    // 4. payroll_records attendance summary columns
    $prCols = [
        'working_days_effective' => "INT NOT NULL DEFAULT 22",
        'days_present'           => "INT NOT NULL DEFAULT 0",
        'days_late'              => "INT NOT NULL DEFAULT 0",
        'days_sick'              => "INT NOT NULL DEFAULT 0",
        'days_izin_paid'         => "INT NOT NULL DEFAULT 0",
        'days_izin_unpaid'       => "INT NOT NULL DEFAULT 0",
        'days_leave_paid'        => "INT NOT NULL DEFAULT 0",
        'days_leave_unpaid'      => "INT NOT NULL DEFAULT 0",
        'days_alpha'             => "INT NOT NULL DEFAULT 0",
        'days_holiday'           => "INT NOT NULL DEFAULT 0",
        'approved_overtime_hours'=> "DECIMAL(6,2) NOT NULL DEFAULT 0.00",
        'has_manual_adjustment'  => "TINYINT(1) NOT NULL DEFAULT 0",
    ];
    foreach ($prCols as $c => $def) {
        if (!$colExists('payroll_records', $c)) {
            $pdo->exec("ALTER TABLE `payroll_records` ADD COLUMN `$c` $def");
            $log[] = "Added payroll_records.$c";
        }
    }

    // 5. payroll_record_components manual tracking
    if (!$colExists('payroll_record_components', 'is_manual')) {
        $pdo->exec("ALTER TABLE `payroll_record_components` ADD COLUMN `is_manual` TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN `updated_by` INT NULL, ADD COLUMN `updated_at` DATETIME NULL");
        $log[] = 'Added payroll_record_components manual columns';
    }

    // 6. payroll_adjustment_logs table
    if (!$tblExists('payroll_adjustment_logs')) {
        $pdo->exec("
            CREATE TABLE `payroll_adjustment_logs` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `payroll_record_id` INT NOT NULL,
                `payroll_period_id` INT NOT NULL,
                `employee_id` INT NOT NULL,
                `payroll_component_id` INT NULL,
                `component_code` VARCHAR(50) NOT NULL,
                `component_name` VARCHAR(120) NOT NULL,
                `old_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                `new_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                `reason` VARCHAR(255) NOT NULL,
                `changed_by` INT NULL,
                `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_pal_rec` (`payroll_record_id`),
                INDEX `idx_pal_per` (`payroll_period_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $log[] = 'Created payroll_adjustment_logs';
    }

    // 7. Ensure all standard payroll_components exist
    $components = [
        ['TUNJ-JAB',     'Tunjangan Jabatan',                   'penghasilan', 'fixed',      1500000.00, 10],
        ['TUNJ-TRN',     'Tunjangan Transportasi & Uang Makan', 'penghasilan', 'fixed',      800000.00,  20],
        ['TUNJ-TETAP',   'Tunjangan Tetap',                     'penghasilan', 'fixed',      0.00,       25],
        ['UPH-LMB',      'Upah Lembur',                         'penghasilan', 'formula',    0.00,       30],
        ['INS-KIN',      'Insentif Kinerja & Kehadiran',        'penghasilan', 'fixed',      500000.00,  40],
        ['BONUS',        'Bonus',                               'penghasilan', 'fixed',      0.00,       45],
        ['PENG-LAIN',    'Penghasilan Lainnya',                 'penghasilan', 'fixed',      0.00,       48],
        ['POT-BPJS-TK',  'Iuran BPJS Ketenagakerjaan (2%)',     'potongan',    'percentage', 2.00,       50],
        ['POT-BPJS-KES', 'Iuran BPJS Kesehatan (1%)',           'potongan',    'percentage', 1.00,       60],
        ['POT-PPH21',    'Potongan PPh 21 Estimasi',            'potongan',    'formula',    0.00,       70],
        ['POT-KOP',      'Simpanan Wajib Koperasi Karyawan',    'potongan',    'fixed',      100000.00,  80],
        ['POT_KASBON',   'Potongan Kasbon / Pinjaman Pegawai',  'potongan',    'fixed',      0.00,       85],
        ['POT_ALPHA',    'Potongan Ketidakhadiran / Mangkir',   'potongan',    'formula',    0.00,       90],
        ['POT-CUTI',     'Potongan Cuti Tidak Berbayar',        'potongan',    'formula',    0.00,       95],
        ['POT-LAIN',     'Potongan Lainnya',                    'potongan',    'fixed',      0.00,       98],
    ];
    $insComp = $pdo->prepare("
        INSERT IGNORE INTO `payroll_components` (`code`, `name`, `type`, `calculation_type`, `default_value`, `is_active`, `sort_order`)
        VALUES (?, ?, ?, ?, ?, 1, ?)
    ");
    foreach ($components as $c) {
        $insComp->execute($c);
    }

    // 8. Map default supervisor (atasan = Hendro Wibowo) for employees without supervisor_id (excluding atasan himself & manager)
    $atasanEmpId = $pdo->query("SELECT e.id FROM employees e JOIN users u ON e.user_id = u.id WHERE u.username = 'atasan' LIMIT 1")->fetchColumn();
    if ($atasanEmpId) {
        $stmtSup = $pdo->prepare("
            UPDATE employees e
            LEFT JOIN users u ON e.user_id = u.id
            LEFT JOIN roles r ON u.role_id = r.id
            SET e.supervisor_id = :sup_id
            WHERE e.supervisor_id IS NULL
              AND e.id != :sup_id2
              AND (r.role_code IS NULL OR r.role_code NOT IN ('manager', 'manajer', 'admin', 'atasan'))
        ");
        $stmtSup->execute([':sup_id' => (int)$atasanEmpId, ':sup_id2' => (int)$atasanEmpId]);
        if ($stmtSup->rowCount() > 0) {
            $log[] = "Mapped {$stmtSup->rowCount()} employees to supervisor ID $atasanEmpId";
        }
    }

    return $log;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $pdo = getDbConnection();
    $res = runSdmPayrollFinalMigration($pdo);
    echo "Migration completed. Changes:\n";
    foreach ($res as $line) {
        echo " - $line\n";
    }
    if (empty($res)) {
        echo " - (Already up to date)\n";
    }
}
