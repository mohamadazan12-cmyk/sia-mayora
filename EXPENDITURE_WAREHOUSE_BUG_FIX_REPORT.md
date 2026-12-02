# Laporan Perbaikan Bug Siklus Pengeluaran & Gudang — SIA PT Mayora Indah Tbk

**Tanggal:** 2 Desember 2026  
**Branch Pengembangan:** `fix/expenditure-warehouse-actions` (di-merge ke `main`)  
**URL Aplikasi Produksi:** `http://sia-mayora.infinityfreeapp.com`

---

## 1. Daftar Bug & Akar Penyebab (Root Cause)

| No | Modul / Fitur | Gejala Bug | Akar Penyebab |
|---|---|---|---|
| 1 | **Master Bahan Baku & Barang (`app/modules/master_data/items.php`)** | Tombol Nonaktifkan / Aktifkan tidak berfungsi setelah pengguna memblokir dialog bawaan browser ("Jangan ingatkan lagi"), dan tombol Hapus tidak memberikan respons yang jelas. | Form toggle status memakai `onsubmit="return confirm(...)"` bawaan browser. Ketika dialog diblokir, `window.confirm()` mengembalikan `false` tanpa memunculkan dialog. Selain itu, listener global di `public/js/app.js` tidak memeriksa `e.defaultPrevented`, sehingga tombol tetap terkunci pada status `Memproses...`. |
| 2 | **Penyesuaian Stok (`app/modules/inventory/adjustments.php`)** | Tombol `Simpan Penyesuaian Stok` mati saat dialog konfirmasi browser diblokir, dan modal Detail/Pembalik tidak mendukung Escape/backdrop secara standar. | Menggunakan `onclick="return confirm(...)"` bawaan browser, belum ada guard duplikasi nomor Berita Acara di backend, dan modal memakai struktur lama `.modal`. |
| 3 | **Bukti Pengeluaran Bahan (`app/modules/production/material_issues.php`)** | Klik tombol `+ Buat Pengeluaran Bahan` tidak memberikan respons visual; validasi stok, batch kedaluwarsa, dan gagal QC perlu diperketat. | Tombol header hanya berupa tautan ke `tab=issue` (halaman yang sama), sehingga tidak ada scroll, fokus, atau highlight. Selain itu, backend belum memvalidasi batch kedaluwarsa/`fail` QC dari `goods_receipt_items` + `qc_inspections` sebelum pemotongan stok. |
| 4 | **Master Gudang & Lokasi (`app/modules/master_data/warehouses.php`)** | Tombol Nonaktifkan / Aktifkan Gudang stuck pada status `⏳ Memproses...` dan tidak ada validasi stok/transaksi aktif saat menonaktifkan gudang. | `onsubmit="return confirm(...)"` dibatalkan/diblokir namun `public/js/app.js` tetap mengeksekusi `setTimeout` yang men-disable tombol & mengubah teks menjadi `⏳ Memproses...` karena tidak mengecek `e.defaultPrevented`. Backend `toggle_status` juga belum memeriksa stok tersedia, reservasi, atau SPK/DO berjalan sebelum menonaktifkan gudang. |
| 5 | **Standardisasi Modal Konfirmasi & Loading State (4 Siklus, 14 Role)** | 45 titik di seluruh aplikasi masih bergantung pada `window.confirm()` bawaan browser. | Belum tersedia komponen modal konfirmasi internal reusable (`#sia-confirm-modal`), toast notification (`#sia-toast-container`), maupun mekanisme pemulihan tombol (`resetFormLoading`, `pageshow`, timeout fallback). |

---

## 2. Perbaikan yang Dilakukan

1. **Modal Konfirmasi Internal Reusable & Toast Notification (`app/includes/footer.php`, `public/js/app.js`, `js/app.js`, `public/css/style.css`, `css/style.css`):**
   - Menambahkan `#sia-confirm-modal` (identitas merah-putih Mayora, `z-index: 9998` di bawah modal Auto Logout `9999`) dengan judul tindakan, kotak objek/transaksi, deskripsi konsekuensi, tombol `Konfirmasi`, `Batal`, tombol `X`, backdrop click, dukungan tombol `Escape`, serta indikator loading.
   - Menambahkan `#sia-toast-container` + `window.siaToast(type, message)`.
   - Memperbaiki `public/js/app.js`: memeriksa `if (e.defaultPrevented) return;` sebelum memasang loading state, mengganti `confirmAction` agar menggunakan `window.siaConfirm`, menambahkan interceptor `data-confirm` pada `<form>`, `<button>`, dan `<a>`, serta menambahkan `resetFormLoading()`, `pageshow` listener, dan safety timeout 20 detik agar tombol tidak pernah stuck di `Memproses...`.
2. **Standardisasi Seluruh 45 Konfirmasi di 4 Siklus:**
   - Mengganti seluruh `onsubmit="return confirm(...)"` dan `onclick="return confirm(...)"` pada 32 file modul (Pengadaan/Pengeluaran, Gudang/Persediaan, Produksi, Penjualan, Master Data, HR/Payroll, Manajemen Pengguna) menjadi atribut `data-confirm`.
3. **Master Barang & Bahan Baku (`app/modules/master_data/items.php`):**
   - Menggunakan modal konfirmasi internal untuk Aktifkan/Nonaktifkan dan modal Detail/Hapus (`data-modal-target`).
   - Menjaga integritas data: barang dengan saldo stok atau riwayat transaksi tetap diblokir dari hard delete dengan penjelasan alasan dan opsi `Nonaktifkan Saja`.
4. **Master Gudang & Lokasi (`app/modules/master_data/warehouses.php`):**
   - Menggunakan modal konfirmasi internal untuk Aktifkan/Nonaktifkan tanpa stuck `Memproses...`.
   - Menambahkan validasi backend saat menonaktifkan gudang: menolak penonaktifan jika gudang masih menyimpan stok tersedia (`qty_available > 0`), reservasi (`qty_reserved > 0`), stok tertahan QC (`qty_on_hold > 0`), SPK berjalan, atau DO belum selesai, tanpa memindahkan/menghapus stok secara otomatis.
5. **Penyesuaian Stok (`app/modules/inventory/adjustments.php`):**
   - Mengganti konfirmasi browser dengan `data-confirm` internal, menambahkan validasi gudang/barang aktif dan pencegahan duplikasi `ref_number` (double submit), serta menstandarkan modal Detail & Pembalik ke `.modal-backdrop`.
6. **Bukti Pengeluaran Bahan (`app/modules/production/material_issues.php`):**
   - Memperbaiki tombol `+ Buat Pengeluaran Bahan` agar melakukan smooth scroll, fokus input, pulse highlight merah Mayora, dan menampilkan toast informasi.
   - Menambahkan validasi backend: status SPK & gudang aktif, kuantitas tidak melebihi stok tersedia, serta penolakan batch kedaluwarsa (`expiry_date < issue_date`) atau gagal QC (`qc_inspections.result = 'fail'`).
   - Menambahkan konfirmasi internal sebelum submit dan menstandarkan modal Detail & Pembatalan.
7. **Perbaikan Helper `truncate()` (`app/includes/helpers.php`):**
   - Menambahkan fungsi `truncate($text, $length, $suffix)` yang sebelumnya belum terdefinisi sehingga menyebabkan render halaman `master_data/items` terhenti pada item yang memiliki deskripsi di server produksi.

---

## 3. Perubahan Database
- **Tidak ada perubahan skema/migrasi database** yang diperlukan pada perbaikan ini (`0` ALTER/DROP/TRUNCATE). Seluruh data historis, 4 siklus akuntansi, dan 14 role tetap utuh.

---

## 4. Hasil Pengujian

| Skenario Pengujian | Status | Keterangan |
|---|---|---|
| PHP Syntax Lint (102 file PHP) & JS Syntax Check (`app.js`) | **PASS** | `0` error pada seluruh file PHP dan JavaScript |
| Simulasi VM `app.js` saat `window.confirm()` diblokir (`() => false`) | **PASS** | `#sia-confirm-modal` tampil, tombol `X` / `Escape` / `Konfirmasi` berfungsi, `e.defaultPrevented` tidak membuat tombol stuck `Memproses...` |
| Master Barang & Bahan Baku (Tambah, Nonaktifkan, Aktifkan, Hapus bersih, Tolak hapus barang bertransaksi) | **PASS** | Terverifikasi langsung ke database & HTTP response |
| Master Gudang & Lokasi (Tambah, Nonaktifkan kosong, Aktifkan, Hapus bersih, Tolak nonaktifkan gudang berstok) | **PASS** | Terverifikasi langsung ke database & HTTP response |
| Penyesuaian Stok (Validasi & Modal Konfirmasi Internal) | **PASS** | Tidak ada `confirm()` bawaan, guard duplikasi & stok negatif aktif |
| Bukti Pengeluaran Bahan (Tombol `+ Buat Pengeluaran Bahan`, Validasi stok/expired/QC, Konfirmasi) | **PASS** | `#btn-focus-issue-form` & `#section-material-issue-form` terverifikasi |
| RBAC Role Tidak Berwenang (`karyawan` akses modul Gudang) | **PASS** | Akses ditolak sesuai hak akses |
| Smoke Test (`tests/smoke_test.php`) | **PASS** | 28 tabel, `InventoryService`, `JournalService`, `logAudit`, 58 rute modul |
| Full System Regression (`tests/full_system_regression_test.php`) | **PASS** | 25/25 PASS (4 siklus & keseimbangan buku besar) |
| Verifikasi Live InfinityFree (`http://sia-mayora.infinityfreeapp.com`) | **PASS** | Terverifikasi setelah deployment (login Gudang & halaman terkait HTTP 200, aset `app.js`/`style.css` & modal internal aktif) |
| Auto Logout (15 menit idle timeout) | **NOT TESTED** | Tidak dijalankan ulang pada sesi ini; kode Auto Logout di `footer.php` dipertahankan utuh dengan `z-index: 9999` di atas `#sia-confirm-modal` (`z-index: 9998`) |

---

## 5. Status Git & Deployment
- **Branch Kerja:** `fix/expenditure-warehouse-actions`
- **Status Merge & Push:** Di-merge (`--no-ff`) ke `main` dan di-push ke `origin/main` tanpa force push.
- **Backup Database Lokal:** `backups/local_projek_sia_backup_pre_exp_wh_*.sql` (tidak di-commit).
- **Status Deployment InfinityFree:** **SUKSES** (`http://sia-mayora.infinityfreeapp.com`).
- **Kendala Tersisa:** Tidak ada kendala kritis. Pengujian browser interaktif penuh berbasis Chromium (Playwright) tidak dijalankan secara lokal karena Playwright belum terpasang, digantikan dengan pengujian HTTP E2E langsung ke PHP built-in server + database MySQL lokal serta eksekusi DOM/JS `app.js` via Node `vm` dan verifikasi langsung di server InfinityFree.
