# Audit Data Historis & Dummy Data — Siklus Penerimaan/Penjualan

**Tanggal Audit:** 2026-12-02 (WIB / `Asia/Jakarta`)  
**Metode:** Read-only SQL audit (`tests/audit_revenue_historical_data.php`) terhadap database `projek_sia` sebelum perubahan kode/skema.  
**Prinsip:** Data historis yang sudah dijurnal tidak diubah/dihapus langsung. Anomali dipisahkan antara **Bug Source Code**, **Data Dummy/Seeder**, **Inkonsistensi Transaksi Historis**, dan **Kesalahan yang Membutuhkan Koreksi Resmi**.

---

## Ringkasan Temuan (Poin 1 – 13)

| No | Kriteria Audit | Jumlah Terdampak | Kategori | Bukti & Keterangan |
|----|----------------|-----------------:|----------|--------------------|
| **1** | DO tanpa detail item (`delivery_order_items`) | **132** | Data Dummy / Seeder | `DO-2606-0001` s.d. `DO-2611-0133` berstatus `delivered` hasil seeder historis dibuat tanpa mengisi tabel `delivery_order_items`. Wajib ditandai sebagai anomali historis di UI (tidak membuat detail fiktif), dan DO baru wajib menolak approval/pengiriman/faktur jika kosong. |
| **2** | DO dengan pelanggan berbeda dari SO | **0** (lokal) | — | Di lokal: `0` mismatch. Investigasi khusus `SO-2611-0128` (`id=128`, `CV Berkah Pangan Makmur Solo`, `pending_approval`) vs `DO` `id=128` (`DO-2611-0129`, `SO-2611-0129`, `PT Midi Utama Indonesia Tbk`). Kode `delivery_order_create.php` wajib mengunci `customer_id` dari SO asal yang berstatus sah. |
| **3** | DO dari SO yang belum disetujui/ditolak | **0** | — | Tidak ada DO di database lokal yang merujuk SO berstatus `draft`, `pending_approval`, `pending_credit_override`, `cancelled`, atau `rejected`. |
| **4** | Transaksi aktual bertanggal masa depan (`> 2026-12-02`) | **8** | Data Dummy / Seeder | `sales_orders`: 0, `delivery_orders`: 0, `sales_invoices`: 0, `customer_returns`: 0, **`customer_receipts`: 8** (`RCPT-2611-0125` s.d. `0130` bertanggal `2026-12-05` dan `2026-12-12`). Validasi backend wajib menolak tanggal aktual masa depan untuk transaksi baru. |
| **5** | Faktur dari DO kosong | **132** | Data Dummy / Seeder | Faktur historis (`INV-SLS-2606-0001`, dst.) merujuk pada 132 DO seeder yang tidak memiliki baris `delivery_order_items`. `invoice_create.php` wajib memblokir penerbitan faktur dari DO tanpa item. |
| **6** | Faktur dibayar sebelum tanggal terbit | **0** | — | Seluruh `customer_receipt_allocations` memiliki `receipt_date >= invoice_date`. |
| **7** | Penerimaan kas transfer tanpa referensi bank | **132** | Data Dummy / Seeder | 132 record `customer_receipts` metode `transfer` memiliki `bank_name` (mis. `Bank BCA`) namun `bank_ref` kosong (`''`). Validasi backend baru wajib mewajibkan `bank_name` & `bank_ref` (unik) khusus metode `transfer`. |
| **8** | Retur tanpa faktur asal | **0** | — | Seluruh `customer_returns` memiliki `sales_invoice_id` valid. |
| **9** | Harga retur tidak sesuai satuan / Beng-Beng Rp60.000 | **0** (lokal) | Bug Source Code (potensi) | Tidak ada record historis Beng-Beng Rp60.000 tersisa di lokal, namun mekanisme `returns.php` perlu diaudit agar harga retur selalu mengacu pada harga jual faktur asal & satuan transaksi asli (bukan harga manual/pcs). |
| **10** | Kredit pelanggan tidak sesuai piutang & komitmen | **4** pelanggan | Inkonsistensi Data & Bug Kode | `CUST-001` (`credit_used` DB = 45jt, aktual = 0), `CUST-002` (DB = 120jt, aktual = 49.345jt), `CUST-004` (DB = 29.5jt, aktual = 0), `CUST-005` (DB = 15jt, aktual = 0). Perlu perhitungan dinamis dari `sales_invoices.balance` + SO aktif belum ditagihkan, dan sinkronisasi kolom `credit_used`. |
| **11** | Barang jadi di gudang bahan baku (atau sebaliknya) | **4** item-gudang | Inkonsistensi Data Historis (Perlu Koreksi Resmi) | `BJ-003` (2.000 unit `barang_jadi`) berada di `GUD-BB` (`bahan_baku`); `MSN-001` (16), `MSN-002` (24), `PRT-001` (50) berada di `GUD-BJ`. Perlu validasi kategori gudang pada modul stok/DO, dan koreksi lokasi historis hanya melalui prosedur transfer/penyesuaian resmi. |
| **12** | Lot dengan prefix ganda/salah kategori | **132** batch | Bug Generator Kode & Data Historis | Ditemukan 132 batch dengan prefix ganda `LOT-FG-FG-RM-...` (mis. `LOT-FG-FG-RM-001-260608-005`). Lot historis dipertahankan (tidak diubah sembarangan), sedangkan generator lot baru diperbaiki ke format `LOT-{FG|RM}-YYYYMMDD-XXXX`. |
| **13** | Jurnal tidak seimbang / transaksi tanpa jurnal | **0** tak seimbang; **8** receipt tanpa jurnal | Inkonsistensi Seeder | `0` jurnal tidak seimbang; `0` faktur tanpa jurnal; `8` `customer_receipts` seeder belum memiliki jurnal di `journal_entries`. |

---

## Rekomendasi Tindak Lanjut
1. **Perbaikan Source Code (Langsung pada branch `fix/revenue-cycle-final`):**
   - Penegakan RBAC & Segregation of Duties (Sales tidak bisa approve SO/retur sendiri, tidak bisa catat kas, tidak bisa terbitkan CN, tidak bisa ubah credit limit).
   - Standardisasi format nomor dokumen `YYYYMM-XXXX` untuk transaksi baru.
   - Validasi DO, Faktur, Penerimaan Kas, Retur & Nota Kredit, Gudang Barang Jadi, FEFO, PPN 11% dari konfigurasi, dan Kredit Terpakai dinamis.
   - Perbaikan generator lot agar bebas prefix ganda `LOT-FG-FG-`.
   - Penanganan anomali DO historis kosong di UI (menampilkan badge `Anomali Historis: 0 Item` tanpa membuat detail fiktif).
2. **Data Historis:** Tidak melakukan `DELETE` atau `UPDATE` langsung pada transaksi/jurnal yang sudah dibukukan.
