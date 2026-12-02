-- ============================================================================
-- MIGRATION FASE 1: Peran baru SDM & Penggajian + akun demo + ENUM izin
-- Idempotent & aman untuk database lokal (projek_sia) maupun InfinityFree.
-- Password semua akun demo: "password" (atau "admin123", sama seperti akun lain)
-- ============================================================================

-- 0. Pastikan kolom request_type pada leave_overtime_requests mendukung 'izin'
ALTER TABLE `leave_overtime_requests`
    MODIFY COLUMN `request_type` ENUM('cuti','izin','lembur') NOT NULL;

-- 1. Peran baru (HRD = role "hr", Staff Keuangan = "finance", Manajer SDM = "manajer" tetap dipakai)
INSERT IGNORE INTO `roles` (`role_code`, `role_name`, `description`, `is_active`) VALUES
('karyawan',  'Karyawan',        'Layanan mandiri: presensi, pengajuan cuti/lembur, dan slip gaji milik sendiri', 1),
('atasan',    'Atasan Langsung', 'Validasi kehadiran dan lembur bawahan, usulan mutasi, nominasi pelatihan', 1),
('payroll',   'Staff Payroll',   'Perhitungan gaji, penerbitan slip gaji, dan hak akhir', 1),
('akuntansi', 'Staff Akuntansi', 'Jurnal penggajian, buku besar, dan laporan biaya tenaga kerja', 1),
('umum_it',   'Bagian Umum/IT',  'Clearance aset dan akses sistem karyawan yang berhenti atau pensiun', 1);

-- 2. Akun demo (tanpa hardcode ID agar tidak bentrok dengan data existing)
INSERT INTO `users` (`username`, `password_hash`, `full_name`, `email`, `role_id`, `is_active`, `created_by`, `updated_by`)
SELECT 'karyawan', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Rizky Ramadhan', 'rizky.r@mayora.example', (SELECT id FROM roles WHERE role_code = 'karyawan' LIMIT 1), 1, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `users` WHERE `username` = 'karyawan');

INSERT INTO `users` (`username`, `password_hash`, `full_name`, `email`, `role_id`, `is_active`, `created_by`, `updated_by`)
SELECT 'atasan', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Hendro Wibowo', 'hendro.w@mayora.example', (SELECT id FROM roles WHERE role_code = 'atasan' LIMIT 1), 1, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `users` WHERE `username` = 'atasan');

INSERT INTO `users` (`username`, `password_hash`, `full_name`, `email`, `role_id`, `is_active`, `created_by`, `updated_by`)
SELECT 'payroll', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Ratna Sari Dewi', 'ratna.s@mayora.example', (SELECT id FROM roles WHERE role_code = 'payroll' LIMIT 1), 1, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `users` WHERE `username` = 'payroll');

INSERT INTO `users` (`username`, `password_hash`, `full_name`, `email`, `role_id`, `is_active`, `created_by`, `updated_by`)
SELECT 'akuntansi', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Nurul Hidayah', 'nurul.h@mayora.example', (SELECT id FROM roles WHERE role_code = 'akuntansi' LIMIT 1), 1, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `users` WHERE `username` = 'akuntansi');

INSERT INTO `users` (`username`, `password_hash`, `full_name`, `email`, `role_id`, `is_active`, `created_by`, `updated_by`)
SELECT 'umum_it', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Yoga Pratama', 'yoga.p@mayora.example', (SELECT id FROM roles WHERE role_code = 'umum_it' LIMIT 1), 1, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `users` WHERE `username` = 'umum_it');

-- 3. Data karyawan yang terhubung ke akun (employees.user_id), supaya layanan mandiri berfungsi
-- Menggunakan kode EMP-SDM-01..05 agar tidak bentrok dengan EMP-001..EMP-999 yang dibuat pengguna
INSERT INTO `employees` (`code`, `full_name`, `department_id`, `position_id`, `join_date`, `base_salary`, `bank_account`, `bank_name`, `status`, `user_id`, `created_by`, `updated_by`)
SELECT 'EMP-SDM-01', 'Rizky Ramadhan', 2, 4, '2024-03-01', 5600000.00, '1230001000086', 'Bank BCA', 'active', (SELECT id FROM users WHERE username = 'karyawan' LIMIT 1), 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `employees` WHERE `user_id` = (SELECT id FROM users WHERE username = 'karyawan' LIMIT 1))
  AND NOT EXISTS (SELECT 1 FROM `employees` WHERE `code` = 'EMP-SDM-01');

INSERT INTO `employees` (`code`, `full_name`, `department_id`, `position_id`, `join_date`, `base_salary`, `bank_account`, `bank_name`, `status`, `user_id`, `created_by`, `updated_by`)
SELECT 'EMP-SDM-02', 'Hendro Wibowo', 2, 2, '2019-06-10', 18000000.00, '1230001000087', 'Bank BCA', 'active', (SELECT id FROM users WHERE username = 'atasan' LIMIT 1), 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `employees` WHERE `user_id` = (SELECT id FROM users WHERE username = 'atasan' LIMIT 1))
  AND NOT EXISTS (SELECT 1 FROM `employees` WHERE `code` = 'EMP-SDM-02');

INSERT INTO `employees` (`code`, `full_name`, `department_id`, `position_id`, `join_date`, `base_salary`, `bank_account`, `bank_name`, `status`, `user_id`, `created_by`, `updated_by`)
SELECT 'EMP-SDM-03', 'Ratna Sari Dewi', 8, 11, '2022-02-14', 8200000.00, '5430001000088', 'Bank Mandiri', 'active', (SELECT id FROM users WHERE username = 'payroll' LIMIT 1), 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `employees` WHERE `user_id` = (SELECT id FROM users WHERE username = 'payroll' LIMIT 1))
  AND NOT EXISTS (SELECT 1 FROM `employees` WHERE `code` = 'EMP-SDM-03');

INSERT INTO `employees` (`code`, `full_name`, `department_id`, `position_id`, `join_date`, `base_salary`, `bank_account`, `bank_name`, `status`, `user_id`, `created_by`, `updated_by`)
SELECT 'EMP-SDM-04', 'Nurul Hidayah', 5, 10, '2021-09-20', 8500000.00, '5430001000089', 'Bank Mandiri', 'active', (SELECT id FROM users WHERE username = 'akuntansi' LIMIT 1), 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `employees` WHERE `user_id` = (SELECT id FROM users WHERE username = 'akuntansi' LIMIT 1))
  AND NOT EXISTS (SELECT 1 FROM `employees` WHERE `code` = 'EMP-SDM-04');

INSERT INTO `employees` (`code`, `full_name`, `department_id`, `position_id`, `join_date`, `base_salary`, `bank_account`, `bank_name`, `status`, `user_id`, `created_by`, `updated_by`)
SELECT 'EMP-SDM-05', 'Yoga Pratama', 8, 11, '2023-01-09', 7500000.00, '1230001000090', 'Bank BCA', 'active', (SELECT id FROM users WHERE username = 'umum_it' LIMIT 1), 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `employees` WHERE `user_id` = (SELECT id FROM users WHERE username = 'umum_it' LIMIT 1))
  AND NOT EXISTS (SELECT 1 FROM `employees` WHERE `code` = 'EMP-SDM-05');
