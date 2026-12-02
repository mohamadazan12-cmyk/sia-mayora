# Production Execution Revision Report

**Project:** Sistem Informasi Akuntansi (SIA) PT Mayora Indah Tbk  
**Branch:** `fix/production-execution-regression` (based on `origin/main` `6e04800`)  
**Backup Branch:** `backup/main-pre-prod-exec-20261202`  
**Local DB Backup:** `backups/local_projek_sia_backup_pre_prod_exec_20261202.sql`  
**Date:** 2026-12-02 (WIB / `Asia/Jakarta`)

---

## 1. Ringkasan Eksekutif
Seluruh revisi eksekusi produksi, perbaikan UI tombol & filter pencarian global, perbaikan modul pengeluaran/penerimaan, penegakan RBAC Finance vs HR, dan integrasi jurnal HPP aktual telah selesai diimplementasikan, diuji secara lokal (100% lulus), serta diunggah ke server InfinityFree (`http://sia-mayora.infinityfreeapp.com`).

---

## 2. Perubahan Utama & Perbaikan Bug

### A. Simplifikasi Alur Eksekusi Produksi (Tanpa MPS, MRP, & BOM Wajib)
1. **Renama Peran `PPIC` -> `Production Manager`:**
   - Migrasi idempoten `database/migrate_prod_exec_20261202.php` memperbarui `roles.role_name` untuk `role_code = 'ppic'` menjadi `'Production Manager'` (tetap menjaga `role_code = 'ppic'` dan `id = 4` untuk kompatibilitas penuh).
   - Diperbarui di `app/includes/auth.php`, `app/includes/sidebar.php`, `app/modules/dashboard/ppic.php`, `app/modules/reports/notifications.php`, `app/services/notification_service.php`, dan `app/modules/production/orders.php`.
2. **Penghapusan Ketergantungan MPS, MRP, & BOM pada Alur Aktif:**
   - Menu MPS, MRP, dan BOM disembunyikan dari sidebar navigasi aktif (`app/includes/sidebar.php`) dan quick-action dashboard (`app/modules/dashboard/purchasing.php`), sementara tabel & data historis tetap dipertahankan secara utuh (read-only archive).
3. **SPK Tanpa BOM + Kesiapan Mesin + Validasi Tanggal `Asia/Jakarta` (`app/modules/production/order_create.php`):**
   - Menambahkan `date_default_timezone_set('Asia/Jakarta')` di `public/index.php`.
   - SPK baru tidak mensyaratkan BOM (`bom_id = NULL`), mendukung input baris kebutuhan bahan baku langsung per SPK (tersimpan ke `production_materials` sebagai snapshot), memilih mesin/lini (`machine_id`) dengan pemblokiran otomatis mesin berstatus `maintenance`/`offline`, shift, dan instruksi standar.
   - Validasi tanggal: `planned_start >= today (WIB)` untuk SPK baru dan `planned_end >= planned_start`.
4. **Perbaikan Realisasi Output (`app/modules/production/outputs.php`):**
   - Memperbaiki error fatal `SQLSTATE[42S22]: Column not found: 1054 Unknown column 'production_date' in 'INSERT INTO'` dengan menggunakan kolom skema aktual `mfg_date` pada `product_batches` serta `move_date` & `transferred_by` pada `move_tickets`.
   - Hasil produksi kini masuk ke **karantina (`status = 'quarantine'`)** dan `production_outputs.status = 'pending_qc'` dengan antrean `qc_inspections` otomatis (`pending`), serta mencatat jam tenaga kerja (`labor_hours`) & jam mesin (`machine_hours`) ke `production_costs` dan `machine_logs`. Stok barang jadi **tidak** langsung ditambahkan sebelum lolos QC.
5. **Integrasi Quality Control (`app/modules/production/qc_inspections.php`):**
   - Menghapus duplikasi ikon `+ +` pada tombol `Form Inspeksi Mutu Baru` dan menghapus emoji pada tombol `Uji In-Process`.
   - Memperbaiki konflik filter antara `tab` (`pending`/`history`) dan dropdown `result`.
   - Menambahkan fungsi `applyQcDecisionToProduction()`:
     - **`pass`:** Mengubah `production_outputs` -> `passed`, `product_batches` -> `passed`, `move_tickets` -> `received`, memanggil `InventoryService::addStock()` sekali saja (dengan guard idempotensi), memperbarui `production_orders.actual_qty` & status (`completed` jika tercapai), memposting jurnal HPP seimbang (`1340` Persediaan Barang Jadi vs `1330` WIP) via `JournalService::createEntry()`, serta mengirim notifikasi ke `gudang`, `ppic`, dan `finance`.
     - **`fail` / `conditional` (Rework):** Menolak rilis karantina, memperbarui batch/move ticket (`failed`/`rework`/`rejected`), mencatat `scrap_records` jika `fail`, dan mengirim notifikasi ke `ppic` (`Production Manager`).
6. **HPP Aktual & Perbaikan Penomoran Jurnal (`order_detail.php`, `hpp_summary.php`, `journal_service.php`):**
   - Menghapus angka hardcoded `50000`, `34850`, dan rasio tetap `65%/20%/15%`; menggantinya dengan akumulasi aktual dari `material_issues` (BBL) dan `production_costs` (BTKL & BOP), dengan fallback `items.cost_price` hanya jika data historis kosong.
   - Memperbaiki `JournalService::createEntry()` agar mengurutkan nomor jurnal terakhir berdasarkan `CAST(SUBSTRING_INDEX(entry_number, '-', -1) AS UNSIGNED) DESC` sehingga bebas bentrok `Duplicate entry` pada `entry_number`.

### B. Perbaikan Global Smart Search, Filter, Pagination, & UI Tombol
1. **CSS & JS Global (`public/css/style.css`, `css/style.css`, `public/js/app.js`, `js/app.js`):**
   - Menambahkan definisi lengkap `.btn-warning`, `.btn-outline-primary`, `.btn-outline-secondary`, `.btn-outline-success`, `.btn-outline-warning`, `.btn-outline-danger`, `.btn-outline-info`, `.form-label.required::after` (tanda bintang merah `*`), dan `.sia-filter-bar` responsif.
   - Menambahkan helper debounce (`450ms`) pada `app.js` untuk form pencarian GET.
2. **Perbaikan Filter, `COUNT(*)`, ENUM, & Pagination:**
   - Memperbaiki `$pagination['page']` -> `$pagination['current_page']` di `hr_payroll/employees.php`, `receiving_sales/delivery_orders.php`, `receiving_sales/invoices.php`, dan `receiving_sales/receipts.php`.
   - Menambahkan filter `<select name="status">` dan parameter `&status=` pada pagination di `inventory/batches.php`, serta menyelaraskan JOIN antara `COUNT(*)` dan query data di `inventory/batches.php`, `inventory/adjustments.php`, `expenditure_procurement/gr.php`, dan `receiving_sales/delivery_orders.php`.
   - Menambahkan opsi ENUM `rework` di `production/orders.php` dan `cancelled` di `expenditure_procurement/invoices.php`, serta memperbaiki binding `:q1..:qN` di `production/orders.php`, `production/material_requisitions.php`, dan `production/qc_inspections.php`.

### C. Perbaikan Pengeluaran, Penerimaan, & RBAC
- `expenditure_procurement/returns.php`: Mengubah `step="1000"` menjadi `step="any"` pada input nominal nota debit agar nominal berakhiran `0` (seperti `50000`, `1500000`) valid.
- `app/includes/helpers.php` (`parseDecimal`) & `expenditure_procurement/payment_create.php`: Memperbaiki parsing desimal bertitik (`150000.50` vs `1.500.000`) dan mempertahankan nilai input `$_POST['amount']` saat validasi gagal.
- `receiving_sales/receivables.php`: Memperbaiki variabel modal reminder dari `$receivables` (undefined) menjadi `$unpaidInvoices`.
- `app/includes/auth.php`: Memastikan pemisahan RBAC antara `finance` (hanya verifikasi gaji, approvals, terminations, reports, & self-service) dan `hr` (administrasi SDM & payroll).

---

## 3. Hasil Pengujian (Lokal)
- **PHP Syntax Lint (`app/`, `public/`, `database/`):** 0 error sintaksis pada seluruh 102+ berkas PHP.
- **`tests/smoke_test.php`:** **PASSED** (Koneksi DB, 28 tabel, `InventoryService`, `JournalService`, `logAudit`, 58 rute modul, 102 file PHP).
- **`tests/full_system_regression_test.php`:** **25/25 PASSED** (Seluruh 5 siklus + integritas double-entry balance).
- **`tests/prod_exec_e2e_test.php`:** **14/14 PASSED** (Role `Production Manager`, `parseDecimal`, skema migrasi, SPK tanpa BOM -> karantina `mfg_date` -> rilis QC Pass -> stok & jurnal seimbang).

---

## 4. Status Deployment
- **InfinityFree (`http://sia-mayora.infinityfreeapp.com`):** Seluruh **136 berkas** berhasil diunggah via `tools/deploy_infinityfree.php` (0 gagal, HTTP 200).
- **Catatan Pasca-Deploy:** Jalankan `database/migrate_prod_exec_20261202.php` pada database produksi InfinityFree apabila belum dijalankan di environment hosting.
