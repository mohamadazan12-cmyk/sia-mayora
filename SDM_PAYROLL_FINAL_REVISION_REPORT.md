# Laporan Final Revisi Siklus SDM & Penggajian (HR & Payroll)

**Tanggal:** 2 Desember 2026  
**Branch Pengembangan:** `fix/sdm-payroll-final` (di-merge ke `main`)  
**Backup Tag/Branch:** `backup/main-pre-sdm-final` (`5dd2804`)  
**Target Produksi:** `http://sia-mayora.infinityfreeapp.com`  

---

## 1. Ringkasan Eksekutif

Seluruh revisi final siklus **SDM & Penggajian** beserta peningkatan keamanan sesi, konsistensi antarmuka tombol/modal, dan notifikasi SDM telah diselesaikan, diuji secara menyeluruh (unit, integrasi, E2E HTTP lokal, regresi 14 peran & 4 siklus), di-merge ke `main`, dan berhasil di-deploy ke server produksi InfinityFree tanpa kehilangan data historis.

---

## 2. Daftar Perbaikan & Fitur yang Diimplementasikan

### A. Alur Pengajuan & Persetujuan Cuti / Izin / Lembur
- **Self-Service Karyawan (`app/modules/hr_payroll/my_requests.php`):**
  - Karyawan hanya dapat mengajukan cuti, izin, dan lembur untuk dirinya sendiri.
  - Penambahan opsi status pembayaran (`is_paid`: Berbayar / Tidak Berbayar) pada pengajuan cuti/izin.
  - Karyawan dapat membatalkan pengajuan berstatus `pending` miliknya sendiri (`action_cancel_my_request`).
  - Menampilkan kolom status **Verifikasi HRD** (`hr_verified_at` & catatan verifikasi).
- **Otorisasi Atasan & Pemisahan Tugas HRD (`app/modules/hr_payroll/leave_overtime.php`):**
  - Fitur pengajuan atas nama orang lain oleh HRD/Admin dinonaktifkan agar sesuai prinsip *segregation of duties*.
  - Peran `atasan` hanya dapat melihat dan menyetujui/menolak pengajuan bawahan langsungnya berdasarkan relasi `employees.supervisor_id`, serta diblokir dari *self-approval* (menyetujui pengajuan sendiri).
  - Persetujuan pada periode penggajian yang sudah berstatus `approved`, `transferred`, atau `closed` diblokir.
  - Persetujuan tidak menimpa catatan kehadiran aktual (`status = 'hadir'` dengan `check_in` terisi).
  - Penambahan aksi **Verifikasi Administrasi HRD** (`action_hr_verify_request`) untuk HRD/Admin setelah disetujui atasan.

### B. Kontras Tombol Review & Konsistensi UI Global
- **Perbaikan Global CSS (`css/style.css`, `public/css/style.css`):**
  - Menghapus override `color: #fff` pada `.btn-sm` yang sebelumnya menyebabkan teks putih di atas latar putih pada `.btn.btn-sm.btn-secondary` (tombol **Review**, **Detail**, **Tutup**, **Batal**).
  - Menetapkan warna teks `#1f2937`, border `#cbd5e1`, serta state `:hover` dan `:focus` yang kontras dan aksesibel dengan tetap mempertahankan identitas warna merah-putih Mayora (`#EE2726`).

### C. Edit Komponen Gaji oleh HRD/Payroll & Audit Trail
- **Layanan & UI Payroll (`app/services/payroll_service.php`, `app/modules/hr_payroll/payroll.php`):**
  - Penambahan modal **Edit Gaji** untuk peran `Administrator`, `HR / Payroll` (`hr`, `payroll`, `admin`) khusus pada periode berstatus `draft` atau `review`.
  - Mendukung pengeditan komponen penghasilan (`GAPOK`, `TUNJ-JAB`, `TUNJ-TRN`, `TUNJ-TETAP`, `UPH-LMB`, `INS-KIN`, `BONUS`, `PENG-LAIN`) dan potongan (`POT-BPJS-TK`, `POT-BPJS-KES`, `POT-PPH21`, `POT-KOP`, `POT_KASBON`, `POT_ALPHA`, `POT-CUTI`, `POT-LAIN`).
  - Penandaan komponen **Manual** vs **Otomatis**, alasan penyesuaian wajib diisi, serta pencatatan ke tabel `payroll_adjustment_logs` dan `audit_logs` dalam transaksi database (`FOR UPDATE`).
  - Tombol **Hitung Ulang** mempertahankan komponen manual (`is_manual = 1`) secara default agar koreksi HRD tidak tertimpa.
  - Penambahan modal **Riwayat Perubahan** untuk menelusuri nilai lama, nilai baru, pengubah, waktu, dan alasan.
  - Akses `POST action_edit_salary` oleh peran tidak berwenang (misalnya `karyawan`) ditolak dengan HTTP `403`.

### D. Integrasi Penuh Absensi, Cuti/Izin, Lembur & Kebijakan Payroll
- **Payroll Engine (`app/services/payroll_service.php`):**
  - Resolusi komponen gaji secara dinamis menggunakan `code` (memperbaiki ketidaksesuaian ID statis sebelumnya pada `payroll.php` dan `reports.php`).
  - Penambahan tabel `payroll_policies` (default `SIMULASI-AKADEMIK`, 22 hari kerja efektif/bulan, pembagi lembur 173, pengali lembur 1.5x, kebijakan potongan alpha/cuti/izin tidak berbayar).
  - Perhitungan otomatis ringkasan kehadiran per karyawan per periode: `working_days_effective`, `days_present`, `days_late`, `days_sick`, `days_izin_paid`, `days_izin_unpaid`, `days_leave_paid`, `days_leave_unpaid`, `days_alpha`, `days_holiday`, dan `approved_overtime_hours`.
  - Pengajuan berstatus `pending`/`rejected`/`cancelled` tidak dihitung; pengajuan lintas bulan dipotong (*clamped*) sesuai rentang tanggal periode; tidak ada *double-counting* antara `attendance_records` dan `leave_overtime_requests`.
  - Modal **Detail Gaji** di `payroll.php` dan tampilan slip di `my_payslip.php` menampilkan rincian kehadiran serta potongan terkait secara konsisten.

### E. Auto Logout Otomatis (15 Menit Idle Timeout)
- **Backend & Frontend (`app/includes/auth.php`, `public/index.php`, `app/includes/footer.php`, `app/modules/auth/login.php`):**
  - Penegakan timeout sesi berbasis `last_activity` di sisi server PHP (default 15 menit / `payroll_policies.session_timeout_minutes`, dapat di-override via `SESSION_TIMEOUT_SECONDS` untuk pengujian).
  - Pencatatan audit `logout_timeout` ke `audit_logs` saat sesi berakhir otomatis.
  - Modal peringatan di frontend muncul 1 menit sebelum sesi berakhir dengan tombol **Lanjutkan Sesi** (`POST ?page=session_ping`) dan **Logout Sekarang**.
  - Sinkronisasi antar-tab melalui `localStorage` dan pengecualian endpoint polling latar (`session_status`, `notifications_poll`) agar tidak memperpanjang masa idle sesi.

### F. Notifikasi SDM & Konsistensi Laporan
- **Notifikasi (`app/services/notification_service.php`, `app/modules/hr_payroll/approvals.php`, `leave_overtime.php`, `my_requests.php`):**
  - Normalisasi 5 peran baru (`karyawan`, `atasan`, `payroll`, `akuntansi`, `umum_it`), perbaikan label `izin`, penargetan notifikasi pengajuan cuti/izin/lembur ke atasan langsung (`supervisor_id`), notifikasi hasil approval/verifikasi ke karyawan & HRD, serta notifikasi persetujuan/revisi/penerbitan slip gaji ke HRD, Payroll, Finance, dan karyawan terkait.
- **Laporan Payroll (`app/modules/hr_payroll/reports.php`):**
  - Memperbaiki join komponen lembur, PPh 21, BPJS TK, dan BPJS Kesehatan agar menggunakan `code` (`UPH-LMB`, `POT-PPH21`, `POT-BPJS-TK`, `POT-BPJS-KES`) alih-alih ID hardcoded.

---

## 3. Migrasi Database (`database/run_migration_sdm_final.php`)

Migrasi idempoten telah dijalankan pada database **lokal (`projek_sia`)** dan **produksi InfinityFree** setelah backup penuh:
- Backup lokal: `backups/local_projek_sia_backup_pre_sdm_final_20261202_123538.sql`
- Backup produksi: `backups/infinityfree_pre_sdm_final_20261202.json`
- Perubahan skema:
  1. Kolom `employees.supervisor_id` (dan pemetaan 89 karyawan ke `supervisor_id = 105`).
  2. Kolom `leave_overtime_requests.is_paid`, `hr_verified_by`, `hr_verified_at`, `hr_notes`.
  3. Tabel `payroll_policies` dengan kebijakan aktif `SIMULASI-AKADEMIK` (22 hari kerja, timeout 15 menit).
  4. Kolom ringkasan kehadiran & `has_manual_adjustment` pada `payroll_records`.
  5. Kolom `is_manual`, `updated_by`, `updated_at` pada `payroll_record_components`.
  6. Tabel `payroll_adjustment_logs` untuk jejak audit perubahan manual komponen gaji.
  7. Penambahan komponen standar `GAPOK`, `TUNJ-TETAP`, `BONUS`, `PENG-LAIN`, `POT-CUTI`, `POT-LAIN` ke `payroll_components`.

---

## 4. Hasil Pengujian & Verifikasi

| Jenis Pengujian | Hasil | Keterangan |
|---|---|---|
| PHP Syntax Lint (`app/`, `public/`, `database/`) | **PASS (0 error)** | Seluruh 102+ file PHP bebas syntax error |
| Smoke Test (`tests/smoke_test.php`) | **PASS (EXIT 0)** | Koneksi DB, 28 tabel, `InventoryService`, `JournalService`, `logAudit`, 58 rute modul |
| Full System Regression (`tests/full_system_regression_test.php`) | **PASS (EXIT 0)** | 4 Siklus Akuntansi (Penjualan, Penggajian, Produksi, Pembelian) |
| Fix Verification Suite (`tests/test_fix_verification.php`) | **PASS (EXIT 0)** | CSS modal/kontras, pagination, RBAC, pencarian penerimaan barang |
| 8 Skenario Absensi & Payroll (`tests/sdm_payroll_final_verification.php`) | **PASS (12/12)** | Hadir penuh, Alpha 2 hr, Cuti berbayar, Cuti tdk berbayar, Izin tdk berbayar, Lembur disetujui, Pending diabaikan, Lintas periode di-clamp, Edit manual & proteksi recalculate |
| HTTP E2E Lokal (14 Peran + Auto Logout + RBAC 403) | **PASS** | Seluruh 14 peran login & dashboard OK, `SESSION_TIMEOUT_SECONDS=2` timeout & redirect OK, `karyawan` edit gaji HTTP 403, tombol Review & CSS kontras terverifikasi |
| Live Deployment InfinityFree (`http://sia-mayora.infinityfreeapp.com`) | **PASS** | Seluruh 14 peran + halaman `hr_payroll/payroll`, `approvals`, `leave_overtime`, `my_requests`, `my_payslip`, `my_attendance` merespons HTTP 200 tanpa error |

---

## 5. Status Git & Kebersihan Repositori

- Branch `fix/sdm-payroll-final` telah di-merge (`--no-ff`) ke `main` dan di-push ke `origin/main` tanpa force-push.
- File sementara deployment/verifikasi (`_sdm_final_mig.php` di server dan script probe lokal) telah dibersihkan.
- Kredensial `.deploy_config.json` dan dump database `backups/` tetap terlindungi (tidak di-commit ke Git).
