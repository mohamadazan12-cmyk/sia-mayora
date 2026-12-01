-- ============================================================================
-- MIGRATION FASE 1: Peran baru SDM & Penggajian + akun demo
-- Jalankan SEKALI pada database projek_sia.
-- Password semua akun demo: "password" (atau "admin123", sama seperti akun lain)
-- ============================================================================

USE `projek_sia`;

-- 1. Peran baru (HRD = role "hr", Staff Keuangan = "finance", Manajer SDM = "manajer" tetap dipakai)
INSERT IGNORE INTO `roles` (`role_code`, `role_name`, `description`, `is_active`) VALUES
('karyawan',  'Karyawan',        'Layanan mandiri: presensi, pengajuan cuti/lembur, dan slip gaji milik sendiri', 1),
('atasan',    'Atasan Langsung', 'Validasi kehadiran dan lembur bawahan, usulan mutasi, nominasi pelatihan', 1),
('payroll',   'Staff Payroll',   'Perhitungan gaji, penerbitan slip gaji, dan hak akhir', 1),
('akuntansi', 'Staff Akuntansi', 'Jurnal penggajian, buku besar, dan laporan biaya tenaga kerja', 1),
('umum_it',   'Bagian Umum/IT',  'Clearance aset dan akses sistem karyawan yang berhenti atau pensiun', 1);

-- 2. Akun demo (id 13-17)
INSERT IGNORE INTO `users` (`id`, `username`, `password_hash`, `full_name`, `email`, `role_id`, `is_active`, `created_by`, `updated_by`) VALUES
(13, 'karyawan',  '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Rizky Ramadhan',        'rizky.r@mayora.example',  (SELECT id FROM roles WHERE role_code = 'karyawan'),  1, 1, 1),
(14, 'atasan',    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Hendro Wibowo',         'hendro.w@mayora.example', (SELECT id FROM roles WHERE role_code = 'atasan'),    1, 1, 1),
(15, 'payroll',   '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Ratna Sari Dewi',       'ratna.s@mayora.example',  (SELECT id FROM roles WHERE role_code = 'payroll'),   1, 1, 1),
(16, 'akuntansi', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Nurul Hidayah',        'nurul.h@mayora.example',  (SELECT id FROM roles WHERE role_code = 'akuntansi'), 1, 1, 1),
(17, 'umum_it',   '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Yoga Pratama',         'yoga.p@mayora.example',   (SELECT id FROM roles WHERE role_code = 'umum_it'),   1, 1, 1);

-- 3. Data karyawan yang terhubung ke akun (employees.user_id), supaya layanan mandiri berfungsi
INSERT IGNORE INTO `employees` (`id`, `code`, `full_name`, `department_id`, `position_id`, `join_date`, `base_salary`, `bank_account`, `bank_name`, `status`, `user_id`, `created_by`, `updated_by`) VALUES
(9,  'EMP-009', 'Rizky Ramadhan',  2, 4,  '2024-03-01', 5600000.00,  '1230001000009', 'Bank BCA',     'active', 13, 1, 1),
(10, 'EMP-010', 'Hendro Wibowo',   2, 2,  '2019-06-10', 18000000.00, '1230001000010', 'Bank BCA',     'active', 14, 1, 1),
(11, 'EMP-011', 'Ratna Sari Dewi', 8, 11, '2022-02-14', 8200000.00,  '5430001000011', 'Bank Mandiri', 'active', 15, 1, 1),
(12, 'EMP-012', 'Nurul Hidayah',   7, 10, '2021-09-20', 8500000.00,  '5430001000012', 'Bank Mandiri', 'active', 16, 1, 1),
(13, 'EMP-013', 'Yoga Pratama',    8, 11, '2023-01-09', 7500000.00,  '1230001000013', 'Bank BCA',     'active', 17, 1, 1);
