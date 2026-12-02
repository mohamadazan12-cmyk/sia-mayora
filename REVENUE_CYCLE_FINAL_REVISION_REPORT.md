# Laporan Revisi Final Siklus Penerimaan & Penjualan (Revenue Cycle)

**Tanggal:** 2 Desember 2026  
**Branch:** `fix/revenue-cycle-final` -> `main`  
**Status:** Selesai & Terverifikasi (Lokal & Produksi)  

---

## 1. Ringkasan Eksekutif
Seluruh temuan pada Siklus Penjualan, Pengiriman (DO), Faktur & Pajak PPN 11%, Piutang Usaha (AR), Penerimaan Kas Pelanggan, Retur & Nota Kredit (CN), Master Pelanggan, Katalog Produk Jadi, Stok & Penyesuaian, serta Batch/Lot Traceability telah diperbaiki secara menyeluruh tanpa mengubah atau menghapus data historis yang sudah terjurnal.

---

## 2. Backup & Keamanan Data Historis
- **Git Safety Branch:** `backup/main-pre-revenue-20261202`
- **Backup Database Lokal:** `backups/local_projek_sia_backup_pre_revenue_20261202.sql` (~3.51 MB)
- **Audit Data Historis (Read-Only):** Didokumentasikan lengkap di `REVENUE_HISTORICAL_DATA_AUDIT.md` (132 DO/Invoice historis 0 item ditandai badge *Anomali Historis*, 8 penerimaan kas bertanggal masa depan, 132 transfer tanpa `bank_ref`, 4 selisih `credit_used`, 4 ketidaksesuaian kategori gudang, dan 132 batch `LOT-FG-FG-...` historis dipertahankan utuh).

---

## 3. Daftar Perbaikan Utama

### A. RBAC & Segregation of Duties (SoD)
- **`app/includes/auth.php` & `app/includes/sidebar.php`:**
  - Role `penjualan` (Sales) diblokir dari `delivery_order_create`, `invoice_create`, `receipt_create`, `receipts`, `receipt_detail`, dan `inventory/adjustments`.
  - Role `penjualan` tidak dapat menyetujui override kredit SO, tidak dapat menyetujui retur/menerbitkan Nota Kredit, dan tidak dapat mengubah `credit_limit` maupun `credit_status` pelanggan.
  - Mencegah *self-approval* (pembuat SO/Retur tidak dapat menyetujui dokumennya sendiri kecuali Administrator).
  - Role `gudang` mendapat akses `sales_orders`, `sales_order_detail`, `delivery_orders*`, dan `returns`; role `qc` mendapat akses inspeksi `returns`; role `finance` mendapat akses penuh `invoices*`, `receivables`, `receipts*`, dan persetujuan `returns`.

### B. Helper & Konfigurasi Terpusat (`app/includes/helpers.php`)
- **`getPpnRate()`:** Sentralisasi tarif PPN 11% (`0.11` / `TAX_PPN_RATE`).
- **`generateDocNumber()`:** Pengurutan nomor urut numerik aman (`CAST(SUBSTRING_INDEX(..., '-', -1) AS UNSIGNED) DESC`) untuk format standar `SO-YYYYMM-XXXX`, `DO-YYYYMM-XXXX`, `INV-YYYYMM-XXXX`, `REC-YYYYMM-XXXX`, `RET-YYYYMM-XXXX`, `CN-YYYYMM-XXXX`.
- **`getCustomerCreditUsed()` & `syncCustomerCreditUsed()`:** Menghitung kredit terpakai secara dinamis (`Saldo Piutang Aktif + Komitmen SO Aktif Belum Ditagihkan`) untuk mencegah *double counting* antara SO dan Faktur.
- **`generateLotNumber()`:** Generator nomor batch standar `LOT-FG-YYYYMMDD-XXXX` / `LOT-RM-YYYYMMDD-XXXX` tanpa duplikasi prefix (`LOT-FG-FG-`).

### C. Sales Order, Delivery Order, Faktur, Piutang, Kas & Retur
1. **Sales Order (`sales_orders.php`, `sales_order_create.php`, `sales_order_detail.php`):**
   - Penambahan filter `overdue=1` ("Hanya Terlambat") dan badge keterlambatan hari (`Terlambat X hari`).
   - Validasi tanggal SO (`<= hari ini`), target pengiriman (`>= tanggal SO`), pelanggan aktif, produk Barang Jadi aktif, dan cek limit kredit dinamis.
   - Tombol `Cetak` langsung (`?print=1`) dan pembatasan tombol `Edit` sesuai status & otorisasi.
2. **Delivery Order (`delivery_orders.php`, `delivery_order_create.php`, `delivery_order_detail.php`):**
   - Pembatasan gudang pengeluaran hanya dari Gudang Barang Jadi (`type = 'barang_jadi'`).
   - Validasi bentrok jadwal supir/armada pada tanggal yang sama.
   - Validasi stok fisik & pemotongan batch FEFO lolos QC (`status = 'passed'`, belum kedaluwarsa).
   - Penolakan proses/pengiriman DO kosong (0 item), serta penandaan `Anomali Historis (0 Item)` untuk data seeder lama.
3. **Faktur Penjualan & Piutang (`invoices.php`, `invoice_create.php`, `invoice_detail.php`, `receivables.php`):**
   - Pencegahan faktur ganda atas DO yang sama, validasi tanggal faktur/jatuh tempo, PPN 11% terpusat, dan sinkronisasi `credit_used`.
   - Filter `overdue` pada daftar faktur & aging schedule piutang, serta tombol `Cetak` (`?print=1`).
4. **Penerimaan Kas (`receipts.php`, `receipt_create.php`, `receipt_detail.php`):**
   - Validasi tanggal penerimaan kas (`<= hari ini`).
   - Metode `transfer` wajib mengisi Nama Bank dan Nomor Referensi Bank yang unik (tidak duplikat pada kwitansi aktif); metode `cash` mengosongkan kolom bank secara aman.
   - Nomor dokumen baru menggunakan format standar `REC-YYYYMM-XXXX`.
5. **Retur Penjualan & Nota Kredit (`returns.php`):**
   - Validasi barang retur harus Barang Jadi aktif, validasi kuantitas & harga satuan langsung dari `sales_invoice_items` bila terikat faktur, dan batas akumulasi retur tidak melebihi qty faktur.
   - Filter pencarian (`q`) & status (`status`) pada daftar retur.
   - Pemeriksaan kondisi barang (`layak_jual` vs `rusak_karantina`) agar hanya barang layak jual yang di-*restock* ke Gudang Barang Jadi.
   - Pemisahan tugas persetujuan retur & penerbitan `CN-YYYYMM-XXXX` khusus Finance/Manager/Admin (bukan Sales atau pengaju).

### D. Master Pelanggan, Katalog Produk, Stok & Batch
- **`customers.php`:** Perhitungan dinamis `Kredit Terpakai` dan `Sisa Kredit` di tabel & modal detail; proteksi `credit_limit` & `credit_status` agar tidak dapat diubah oleh role `penjualan`.
- **`items.php`:** Role `penjualan` diarahkan ke tampilan *read-only* **Katalog Produk Jadi** (`type = 'barang_jadi'`) tanpa akses ubah/hapus dan tanpa menampilkan bahan baku (`BB-004`).
- **`stock.php` & `adjustments.php`:** Tombol penyesuaian stok disembunyikan untuk role yang tidak berwenang; validasi kesesuaian tipe barang dan tipe gudang (mencegah Barang Jadi masuk ke Gudang Bahan Baku atau sebaliknya).
- **`order_detail.php`:** Penggantian generator batch produksi ke `generateLotNumber('barang_jadi', ...)` agar bebas prefix ganda `LOT-FG-FG-`.
- **`public/css/style.css` & `css/style.css`:** Perbaikan global tinggi/padding `<select>` (`min-height: 38px`, custom chevron, `line-height: 1.45`), `.filter-bar`, dan `.btn-group` agar teks dropdown dan tombol aksi tidak terpotong.

---

## 4. Hasil Pengujian Terotomasi
| Suite Pengujian | Cakupan | Hasil |
| :--- | :--- | :--- |
| PHP Syntax Lint (`php -l`) | 22 file terdampak | **22/22 PASS** |
| `tests/smoke_test.php` | DB, 28 tabel, `InventoryService`, `JournalService`, `logAudit`, 58 rute, 102 file PHP | **PASS** |
| `tests/full_system_regression_test.php` | 4 Siklus + Jurnal Seimbang + PTKP + HPP + Notifikasi | **25/25 PASS** |
| `tests/prod_exec_e2e_test.php` | E2E Produksi, Karantina, QC Pass, FEFO, Jurnal HPP | **14/14 PASS** |
| `tests/final_verification_test.php` | 14 Role RBAC, QC & HPP Workflow, Integritas Jurnal | **13/13 PASS** |
| `tests/http_14_roles_and_filters_test.php` | Uji HTTP Login, RBAC 14 Role & Filter Halaman | **57/57 PASS** |
| `tests/revenue_cycle_e2e_test.php` | E2E Revenue Cycle, RBAC/SoD Sales/Finance/Gudang, Filter Terverifikasi DB, Format Nomor & Lot | **27/27 PASS** |
