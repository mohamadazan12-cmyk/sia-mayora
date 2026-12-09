<?php
/**
 * Left Navigation Sidebar (Multi-Role RBAC)
 * PT Mayora Indah Tbk. - Corporate ERP Design System
 * 
 * Single Source of Truth for Navigation across the Entire Application
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/helpers.php';

$page = $_GET['page'] ?? 'dashboard';
$user = currentUser();
$rawRoleCode = strtolower(trim($user['role_code'] ?? 'admin'));

// Normalisasi canonical role
$roleMap = [
    'pembelian'  => 'purchasing',
    'purchasing' => 'purchasing',
    'produksi'   => 'ppic',
    'ppic'       => 'ppic',
    'manajer'    => 'manager',
    'manager'    => 'manager',
    'penjualan'  => 'penjualan',
    'gudang'     => 'gudang',
    'qc'         => 'qc',
    'finance'    => 'finance',
    'hr'         => 'hr',
    'admin'      => 'admin',
    'karyawan'   => 'karyawan',
    'atasan'     => 'atasan',
    'payroll'    => 'payroll',
    'akuntansi'  => 'akuntansi',
    'umum_it'    => 'umum_it',
];
$roleCode = $roleMap[$rawRoleCode] ?? $rawRoleCode;
$roleDashboardMap = [
    'atasan'    => 'karyawan',
    'payroll'   => 'karyawan',
    'akuntansi' => 'karyawan',
    'umum_it'   => 'karyawan',
];
$roleDashboardCode = $roleDashboardMap[$roleCode] ?? $roleCode;

$validDashboards = ['admin', 'purchasing', 'ppic', 'penjualan', 'gudang', 'qc', 'finance', 'hr', 'manager', 'karyawan'];
$dashboardHref = in_array($roleDashboardCode, $validDashboards, true)
    ? 'index.php?page=dashboard/' . urlencode($roleDashboardCode)
    : 'index.php?page=dashboard';

// Helper to determine if a menu link is active
if (!function_exists('isNavActive')) {
    function isNavActive($currentPage, $targetPage) {
        $currentPage = trim($currentPage, '/');
        $targetPage = trim($targetPage, '/');

        // Dashboard matching
        if ($targetPage === 'dashboard' || strpos($targetPage, 'dashboard/') === 0) {
            return ($currentPage === 'dashboard' || strpos($currentPage, 'dashboard/') === 0 || $currentPage === $targetPage);
        }

        // Exact match
        if ($currentPage === $targetPage) {
            return true;
        }

        // Direct sub-route match (e.g. expenditure_procurement/po matches expenditure_procurement/po_detail)
        if (strpos($currentPage, $targetPage . '_') === 0 || strpos($currentPage, $targetPage . '/') === 0) {
            return true;
        }

        // Parent mapping for irregular singular/plural and detail/create page routes
        $parentMap = [
            'production/order_create'                        => 'production/orders',
            'production/order_detail'                        => 'production/orders',
            'production/order_edit'                          => 'production/orders',
            'production/material_issue_create'               => 'production/material_issues',
            'production/material_issue_detail'               => 'production/material_issues',
            'production/output_create'                       => 'production/outputs',
            'production/output_detail'                       => 'production/outputs',
            'production/qc_inspection_create'                => 'production/qc_inspections',
            'production/qc_inspection_detail'                => 'production/qc_inspections',
            'production/qc_detail'                           => 'production/qc_inspections',
            'receiving_sales/sales_order_create'             => 'receiving_sales/sales_orders',
            'receiving_sales/sales_order_detail'             => 'receiving_sales/sales_orders',
            'receiving_sales/delivery_order_create'          => 'receiving_sales/delivery_orders',
            'receiving_sales/delivery_order_detail'          => 'receiving_sales/delivery_orders',
            'receiving_sales/invoice_create'                 => 'receiving_sales/invoices',
            'receiving_sales/invoice_detail'                 => 'receiving_sales/invoices',
            'receiving_sales/receipt_create'                 => 'receiving_sales/receipts',
            'receiving_sales/receipt_detail'                 => 'receiving_sales/receipts',
            'receiving_sales/return_create'                  => 'receiving_sales/returns',
            'receiving_sales/return_detail'                  => 'receiving_sales/returns',
            'expenditure_procurement/po_create'              => 'expenditure_procurement/po',
            'expenditure_procurement/po_detail'              => 'expenditure_procurement/po',
            'expenditure_procurement/pr_create'              => 'expenditure_procurement/pr',
            'expenditure_procurement/pr_detail'              => 'expenditure_procurement/pr',
            'expenditure_procurement/gr_create'              => 'expenditure_procurement/gr',
            'expenditure_procurement/gr_detail'              => 'expenditure_procurement/gr',
            'expenditure_procurement/return_create'          => 'expenditure_procurement/returns',
            'expenditure_procurement/return_detail'          => 'expenditure_procurement/returns',
            'expenditure_procurement/payment_request_create' => 'expenditure_procurement/payment_requests',
            'expenditure_procurement/payment_request_detail' => 'expenditure_procurement/payment_requests',
            'expenditure_procurement/payment_create'         => 'expenditure_procurement/payments',
            'expenditure_procurement/payment_detail'         => 'expenditure_procurement/payments',
            'expenditure_procurement/invoice_create'         => 'expenditure_procurement/invoices',
            'expenditure_procurement/invoice_detail'         => 'expenditure_procurement/invoices',
            'hr_payroll/employee_create'                     => 'hr_payroll/employees',
            'hr_payroll/employee_detail'                     => 'hr_payroll/employees',
            'hr_payroll/employee_edit'                       => 'hr_payroll/employees',
            'hr_payroll/mutation_create'                     => 'hr_payroll/mutations',
            'hr_payroll/mutation_detail'                     => 'hr_payroll/mutations',
            'hr_payroll/training_create'                     => 'hr_payroll/trainings',
            'hr_payroll/training_detail'                     => 'hr_payroll/trainings',
            'hr_payroll/termination_create'                  => 'hr_payroll/terminations',
            'hr_payroll/termination_detail'                  => 'hr_payroll/terminations',
            'hr_payroll/salary_verification_detail'          => 'hr_payroll/salary_verification',
            'hr_payroll/approval_detail'                     => 'hr_payroll/approvals',
            'master_data/bom_create'                         => 'master_data/boms',
            'master_data/bom_detail'                         => 'master_data/boms',
            'master_data/bom_edit'                           => 'master_data/boms',
            'master_data/item_create'                        => 'master_data/items',
            'master_data/item_detail'                        => 'master_data/items',
            'master_data/item_edit'                          => 'master_data/items',
            'master_data/supplier_create'                    => 'master_data/suppliers',
            'master_data/supplier_edit'                      => 'master_data/suppliers',
            'master_data/customer_create'                    => 'master_data/customers',
            'master_data/customer_edit'                      => 'master_data/customers',
            'master_data/warehouse_create'                   => 'master_data/warehouses',
            'master_data/warehouse_edit'                     => 'master_data/warehouses',
            'master_data/department_create'                  => 'master_data/departments',
            'master_data/department_edit'                    => 'master_data/departments',
            'master_data/position_create'                    => 'master_data/positions',
            'master_data/position_edit'                      => 'master_data/positions',
            'master_data/account_create'                     => 'master_data/accounts',
            'master_data/account_edit'                       => 'master_data/accounts',
            'inventory/batch_detail'                         => 'inventory/batches',
            'inventory/stock_mutation'                       => 'inventory/stock',
            'inventory/stock_detail'                         => 'inventory/stock',
            'reports/journal_detail'                         => 'reports/journals',
        ];

        if (isset($parentMap[$currentPage]) && $parentMap[$currentPage] === $targetPage) {
            return true;
        }

        // Fallback: strip trailing plural 's'
        $targetSingular = rtrim($targetPage, 's');
        if ($targetSingular !== $targetPage && (strpos($currentPage, $targetSingular . '_') === 0 || strpos($currentPage, $targetSingular . '/') === 0)) {
            return true;
        }

        return false;
    }
}
?>
<aside class="side sidebar" id="sia-sidebar">
    <div style="padding: 4px 6px 12px; border-bottom: 1px solid #f1f2f6; margin-bottom: 6px;">
        <img src="assets/logo.png" class="slogo" alt="MAYORA" onerror="this.onerror=null; this.src='img/logo.png';">
        <div class="stitle">
            <?= in_array($roleCode, ['hr', 'karyawan', 'atasan', 'payroll', 'akuntansi', 'umum_it'], true) ? 'Sistem Informasi SDM &amp; Penggajian' : 'Sistem Informasi Akuntansi' ?>
        </div>
        <div class="ssub">PT Mayora Indah Tbk.</div>
    </div>

    <nav class="sidebar-nav" style="display:flex; flex-direction:column; gap:2px;">
        <!-- 1. Menu Dashboard (Selalu menjadi menu pertama) -->
        <a href="<?= e($dashboardHref) ?>" class="nav-item <?= isNavActive($page, 'dashboard') ? 'active on' : '' ?>">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:2px;"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
            Dashboard
        </a>

        <!-- ============================================================== -->
        <!-- SIDEBAR ROLE: ADMINISTRATOR SISTEM -->
        <!-- ============================================================== -->
        <?php if ($roleCode === 'admin'): ?>
            <div class="smenu nav-section-title">1. PENERIMAAN</div>
            <a href="index.php?page=receiving_sales/sales_orders" class="nav-subitem <?= isNavActive($page, 'receiving_sales/sales_orders') ? 'active on' : '' ?>">
                &bull; Pesanan &amp; Sales Order
            </a>
            <a href="index.php?page=receiving_sales/delivery_orders" class="nav-subitem <?= isNavActive($page, 'receiving_sales/delivery_orders') ? 'active on' : '' ?>">
                &bull; Pengiriman &amp; Surat Jalan
            </a>
            <a href="index.php?page=receiving_sales/invoices" class="nav-subitem <?= isNavActive($page, 'receiving_sales/invoices') ? 'active on' : '' ?>">
                &bull; Faktur Penjualan
            </a>
            <a href="index.php?page=receiving_sales/receivables" class="nav-subitem <?= isNavActive($page, 'receiving_sales/receivables') ? 'active on' : '' ?>">
                &bull; Piutang &amp; Penagihan
            </a>
            <a href="index.php?page=receiving_sales/receipts" class="nav-subitem <?= isNavActive($page, 'receiving_sales/receipts') ? 'active on' : '' ?>">
                &bull; Penerimaan Kas Pelanggan
            </a>
            <a href="index.php?page=receiving_sales/returns" class="nav-subitem <?= isNavActive($page, 'receiving_sales/returns') ? 'active on' : '' ?>">
                &bull; Retur &amp; Nota Kredit
            </a>

            <div class="smenu nav-section-title">2. EKSEKUSI PRODUKSI</div>
            <a href="index.php?page=production/orders" class="nav-subitem <?= isNavActive($page, 'production/orders') ? 'active on' : '' ?>">
                &bull; Perintah Kerja Produksi (SPK)
            </a>
            <a href="index.php?page=production/material_requisitions" class="nav-subitem <?= isNavActive($page, 'production/material_requisitions') ? 'active on' : '' ?>">
                &bull; Permintaan Bahan (MR)
            </a>
            <a href="index.php?page=production/material_issues" class="nav-subitem <?= isNavActive($page, 'production/material_issues') ? 'active on' : '' ?>">
                &bull; Pemakaian Bahan Baku
            </a>
            <a href="index.php?page=production/machine_logs" class="nav-subitem <?= isNavActive($page, 'production/machine_logs') ? 'active on' : '' ?>">
                &bull; Aktivitas Mesin
            </a>
            <a href="index.php?page=production/qc_inspections" class="nav-subitem <?= isNavActive($page, 'production/qc_inspections') ? 'active on' : '' ?>">
                &bull; Pemeriksaan QC
            </a>
            <a href="index.php?page=production/outputs" class="nav-subitem <?= isNavActive($page, 'production/outputs') ? 'active on' : '' ?>">
                &bull; Hasil Produksi &amp; Scrap
            </a>
            <a href="index.php?page=production/hpp_summary" class="nav-subitem <?= isNavActive($page, 'production/hpp_summary') ? 'active on' : '' ?>">
                &bull; Laporan Produksi &amp; HPP
            </a>

            <div class="smenu nav-section-title">3. PENGADAAN & KELUAR</div>
            <a href="index.php?page=expenditure_procurement/pr" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/pr') ? 'active on' : '' ?>">
                &bull; Permintaan Pembelian (PR)
            </a>
            <a href="index.php?page=expenditure_procurement/po" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/po') ? 'active on' : '' ?>">
                &bull; Purchase Order (PO)
            </a>
            <a href="index.php?page=expenditure_procurement/gr" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/gr') ? 'active on' : '' ?>">
                &bull; Penerimaan Barang (GR)
            </a>
            <a href="index.php?page=expenditure_procurement/returns" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/returns') ? 'active on' : '' ?>">
                &bull; Retur &amp; Nota Debit
            </a>
            <a href="index.php?page=expenditure_procurement/invoices" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/invoices') ? 'active on' : '' ?>">
                &bull; Faktur Pemasok &amp; Utang
            </a>
            <a href="index.php?page=expenditure_procurement/payment_requests" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/payment_requests') ? 'active on' : '' ?>">
                &bull; Permintaan Pembayaran
            </a>
            <a href="index.php?page=expenditure_procurement/payments" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/payments') ? 'active on' : '' ?>">
                &bull; Pelunasan / Bayar Pemasok
            </a>

            <div class="smenu nav-section-title">4. SDM & PENGGAJIAN</div>
            <a href="index.php?page=hr_payroll/employees" class="nav-subitem <?= isNavActive($page, 'hr_payroll/employees') ? 'active on' : '' ?>">
                &bull; Data Karyawan
            </a>
            <a href="index.php?page=hr_payroll/attendance" class="nav-subitem <?= isNavActive($page, 'hr_payroll/attendance') ? 'active on' : '' ?>">
                &bull; Absensi &amp; Aktivitas
            </a>
            <a href="index.php?page=hr_payroll/leave_overtime" class="nav-subitem <?= isNavActive($page, 'hr_payroll/leave_overtime') ? 'active on' : '' ?>">
                &bull; Pengajuan Cuti / Lembur
            </a>
            <a href="index.php?page=hr_payroll/mutations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/mutations') ? 'active on' : '' ?>">
                &bull; Mutasi &amp; Promosi
            </a>
            <a href="index.php?page=hr_payroll/trainings" class="nav-subitem <?= isNavActive($page, 'hr_payroll/trainings') ? 'active on' : '' ?>">
                &bull; Pelatihan Karyawan
            </a>
            <a href="index.php?page=hr_payroll/payroll" class="nav-subitem <?= isNavActive($page, 'hr_payroll/payroll') ? 'active on' : '' ?>">
                &bull; Proses Payroll
            </a>
            <a href="index.php?page=hr_payroll/salary_verification" class="nav-subitem <?= isNavActive($page, 'hr_payroll/salary_verification') ? 'active on' : '' ?>">
                &bull; Verifikasi Gaji
            </a>
            <a href="index.php?page=hr_payroll/approvals" class="nav-subitem <?= isNavActive($page, 'hr_payroll/approvals') ? 'active on' : '' ?>">
                &bull; Otorisasi Gaji &amp; Jurnal
            </a>
            <a href="index.php?page=hr_payroll/payslips" class="nav-subitem <?= isNavActive($page, 'hr_payroll/payslips') ? 'active on' : '' ?>">
                &bull; Slip Gaji
            </a>
            <a href="index.php?page=hr_payroll/terminations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/terminations') ? 'active on' : '' ?>">
                &bull; Hak Akhir / Pemberhentian
            </a>
            <a href="index.php?page=hr_payroll/reports" class="nav-subitem <?= isNavActive($page, 'hr_payroll/reports') ? 'active on' : '' ?>">
                &bull; Laporan SDM &amp; Gaji
            </a>

            <div class="smenu nav-section-title">DATA MASTER & AUDIT</div>
            <a href="index.php?page=master_data/items" class="nav-subitem <?= isNavActive($page, 'master_data/items') ? 'active on' : '' ?>">
                &bull; Barang &amp; Bahan
            </a>
            <a href="index.php?page=master_data/units" class="nav-subitem <?= isNavActive($page, 'master_data/units') ? 'active on' : '' ?>">
                &bull; Satuan Ukuran
            </a>
            <a href="index.php?page=master_data/customers" class="nav-subitem <?= isNavActive($page, 'master_data/customers') ? 'active on' : '' ?>">
                &bull; Pelanggan / Distributor
            </a>
            <a href="index.php?page=master_data/suppliers" class="nav-subitem <?= isNavActive($page, 'master_data/suppliers') ? 'active on' : '' ?>">
                &bull; Pemasok / Vendor
            </a>
            <a href="index.php?page=master_data/warehouses" class="nav-subitem <?= isNavActive($page, 'master_data/warehouses') ? 'active on' : '' ?>">
                &bull; Gudang &amp; Lokasi
            </a>
            <a href="index.php?page=master_data/departments" class="nav-subitem <?= isNavActive($page, 'master_data/departments') ? 'active on' : '' ?>">
                &bull; Departemen Kerja
            </a>
            <a href="index.php?page=master_data/positions" class="nav-subitem <?= isNavActive($page, 'master_data/positions') ? 'active on' : '' ?>">
                &bull; Jabatan Organisasi
            </a>
            <a href="index.php?page=master_data/accounts" class="nav-subitem <?= isNavActive($page, 'master_data/accounts') ? 'active on' : '' ?>">
                &bull; Akun Buku Besar
            </a>
            <a href="index.php?page=inventory/stock" class="nav-subitem <?= isNavActive($page, 'inventory/stock') ? 'active on' : '' ?>">
                &bull; Saldo &amp; Mutasi Stok
            </a>
            <a href="index.php?page=inventory/batches" class="nav-subitem <?= isNavActive($page, 'inventory/batches') ? 'active on' : '' ?>">
                &bull; Monitoring Batch &amp; FEFO
            </a>
            <a href="index.php?page=inventory/traceability" class="nav-subitem <?= isNavActive($page, 'inventory/traceability') ? 'active on' : '' ?>">
                &bull; Silsilah Produk (Traceability)
            </a>
            <a href="index.php?page=reports/journals" class="nav-subitem <?= isNavActive($page, 'reports/journals') ? 'active on' : '' ?>">
                &bull; Jurnal Umum Internal
            </a>
            <a href="index.php?page=reports/audit" class="nav-subitem <?= isNavActive($page, 'reports/audit') ? 'active on' : '' ?>">
                &bull; Jejak Audit (Audit Trail)
            </a>
            <a href="index.php?page=reports/notifications" class="nav-subitem <?= isNavActive($page, 'reports/notifications') ? 'active on' : '' ?>">
                &bull; Pusat Notifikasi
            </a>
            <a href="index.php?page=users/index" class="nav-subitem <?= isNavActive($page, 'users/index') ? 'active on' : '' ?>">
                &bull; Pengguna &amp; Hak Akses
            </a>

        <!-- ============================================================== -->
        <!-- SIDEBAR ROLE: PURCHASING / PETUGAS PENGADAAN -->
        <!-- ============================================================== -->
        <?php elseif ($roleCode === 'purchasing'): ?>
            <div class="smenu nav-section-title">PENGADAAN</div>
            <a href="index.php?page=expenditure_procurement/pr" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/pr') ? 'active on' : '' ?>">
                &bull; PR Disetujui
            </a>
            <a href="index.php?page=expenditure_procurement/po" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/po') ? 'active on' : '' ?>">
                &bull; Pesanan Pembelian (PO)
            </a>
            <a href="index.php?page=expenditure_procurement/gr" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/gr') ? 'active on' : '' ?>">
                &bull; Penerimaan Barang (GR)
            </a>
            <a href="index.php?page=expenditure_procurement/returns" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/returns') ? 'active on' : '' ?>">
                &bull; Retur &amp; Nota Debit
            </a>
            <a href="index.php?page=expenditure_procurement/invoices" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/invoices') ? 'active on' : '' ?>">
                &bull; Faktur Pemasok &amp; Utang
            </a>
            <a href="index.php?page=expenditure_procurement/payment_requests" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/payment_requests') ? 'active on' : '' ?>">
                &bull; Permintaan Pembayaran
            </a>
            <a href="index.php?page=expenditure_procurement/payments" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/payments') ? 'active on' : '' ?>">
                &bull; Pelunasan Pemasok
            </a>

            <div class="smenu nav-section-title">DATA MASTER</div>
            <a href="index.php?page=master_data/suppliers" class="nav-subitem <?= isNavActive($page, 'master_data/suppliers') ? 'active on' : '' ?>">
                &bull; Master Vendor
            </a>
            <a href="index.php?page=master_data/items" class="nav-subitem <?= isNavActive($page, 'master_data/items') ? 'active on' : '' ?>">
                &bull; Master Bahan Baku
            </a>
            <a href="index.php?page=inventory/batches" class="nav-subitem <?= isNavActive($page, 'inventory/batches') ? 'active on' : '' ?>">
                &bull; Monitoring Batch &amp; FEFO
            </a>
            <a href="index.php?page=inventory/stock" class="nav-subitem <?= isNavActive($page, 'inventory/stock') ? 'active on' : '' ?>">
                &bull; Saldo &amp; Mutasi Stok
            </a>

        <!-- ============================================================== -->
        <!-- SIDEBAR ROLE: PRODUCTION MANAGER -->
        <!-- ============================================================== -->
        <?php elseif ($roleCode === 'ppic'): ?>
            <div class="smenu nav-section-title">EKSEKUSI PRODUKSI</div>
            <a href="index.php?page=production/orders" class="nav-subitem <?= isNavActive($page, 'production/orders') ? 'active on' : '' ?>">
                &bull; Perintah Kerja Produksi (SPK)
            </a>
            <a href="index.php?page=production/material_requisitions" class="nav-subitem <?= isNavActive($page, 'production/material_requisitions') ? 'active on' : '' ?>">
                &bull; Permintaan Bahan (MR)
            </a>
            <a href="index.php?page=production/material_issues" class="nav-subitem <?= isNavActive($page, 'production/material_issues') ? 'active on' : '' ?>">
                &bull; Pemakaian Bahan Baku
            </a>
            <a href="index.php?page=production/machine_logs" class="nav-subitem <?= isNavActive($page, 'production/machine_logs') ? 'active on' : '' ?>">
                &bull; Aktivitas Mesin
            </a>
            <a href="index.php?page=production/outputs" class="nav-subitem <?= isNavActive($page, 'production/outputs') ? 'active on' : '' ?>">
                &bull; Hasil Produksi &amp; Scrap
            </a>
            <a href="index.php?page=production/qc_inspections" class="nav-subitem <?= isNavActive($page, 'production/qc_inspections') ? 'active on' : '' ?>">
                &bull; Pemeriksaan QC
            </a>
            <a href="index.php?page=production/hpp_summary" class="nav-subitem <?= isNavActive($page, 'production/hpp_summary') ? 'active on' : '' ?>">
                &bull; Laporan Produksi &amp; HPP
            </a>

            <div class="smenu nav-section-title">DATA MASTER & STOK</div>
            <a href="index.php?page=master_data/items" class="nav-subitem <?= isNavActive($page, 'master_data/items') ? 'active on' : '' ?>">
                &bull; Data Barang &amp; Bahan
            </a>
            <a href="index.php?page=inventory/stock" class="nav-subitem <?= isNavActive($page, 'inventory/stock') ? 'active on' : '' ?>">
                &bull; Saldo &amp; Mutasi Stok
            </a>
            <a href="index.php?page=inventory/batches" class="nav-subitem <?= isNavActive($page, 'inventory/batches') ? 'active on' : '' ?>">
                &bull; Monitoring Batch &amp; FEFO
            </a>
            <a href="index.php?page=inventory/traceability" class="nav-subitem <?= isNavActive($page, 'inventory/traceability') ? 'active on' : '' ?>">
                &bull; Silsilah Produk (Traceability)
            </a>

        <!-- ============================================================== -->
        <!-- SIDEBAR ROLE: PENJUALAN / PETUGAS PENJUALAN -->
        <!-- ============================================================== -->
        <?php elseif ($roleCode === 'penjualan'): ?>
            <div class="smenu nav-section-title">PENERIMAAN & PENJUALAN</div>
            <a href="index.php?page=receiving_sales/sales_orders" class="nav-subitem <?= isNavActive($page, 'receiving_sales/sales_orders') ? 'active on' : '' ?>">
                &bull; Pesanan &amp; Sales Order
            </a>
            <a href="index.php?page=receiving_sales/delivery_orders" class="nav-subitem <?= isNavActive($page, 'receiving_sales/delivery_orders') ? 'active on' : '' ?>">
                &bull; Pengiriman &amp; DO
            </a>
            <a href="index.php?page=receiving_sales/invoices" class="nav-subitem <?= isNavActive($page, 'receiving_sales/invoices') ? 'active on' : '' ?>">
                &bull; Faktur Penjualan
            </a>
            <a href="index.php?page=receiving_sales/receivables" class="nav-subitem <?= isNavActive($page, 'receiving_sales/receivables') ? 'active on' : '' ?>">
                &bull; Piutang &amp; Penagihan
            </a>
            <a href="index.php?page=receiving_sales/returns" class="nav-subitem <?= isNavActive($page, 'receiving_sales/returns') ? 'active on' : '' ?>">
                &bull; Pengajuan Retur Penjualan
            </a>

            <div class="smenu nav-section-title">DATA MASTER</div>
            <a href="index.php?page=master_data/customers" class="nav-subitem <?= isNavActive($page, 'master_data/customers') ? 'active on' : '' ?>">
                &bull; Master Pelanggan
            </a>
            <a href="index.php?page=master_data/items" class="nav-subitem <?= isNavActive($page, 'master_data/items') ? 'active on' : '' ?>">
                &bull; Katalog Produk Jadi
            </a>
            <a href="index.php?page=inventory/stock" class="nav-subitem <?= isNavActive($page, 'inventory/stock') ? 'active on' : '' ?>">
                &bull; Saldo &amp; Mutasi Stok
            </a>
            <a href="index.php?page=inventory/batches" class="nav-subitem <?= isNavActive($page, 'inventory/batches') ? 'active on' : '' ?>">
                &bull; Monitoring Batch &amp; FEFO
            </a>
            <a href="index.php?page=inventory/traceability" class="nav-subitem <?= isNavActive($page, 'inventory/traceability') ? 'active on' : '' ?>">
                &bull; Silsilah Produk (Traceability)
            </a>

        <!-- ============================================================== -->
        <!-- SIDEBAR ROLE: GUDANG / PETUGAS GUDANG -->
        <!-- ============================================================== -->
        <?php elseif ($roleCode === 'gudang'): ?>
            <div class="smenu nav-section-title">GUDANG & PERSEDIAAN</div>
            <a href="index.php?page=inventory/stock" class="nav-subitem <?= isNavActive($page, 'inventory/stock') ? 'active on' : '' ?>">
                &bull; Saldo &amp; Mutasi Stok
            </a>
            <a href="index.php?page=inventory/batches" class="nav-subitem <?= isNavActive($page, 'inventory/batches') ? 'active on' : '' ?>">
                &bull; Monitoring Batch &amp; FEFO
            </a>
            <a href="index.php?page=inventory/traceability" class="nav-subitem <?= isNavActive($page, 'inventory/traceability') ? 'active on' : '' ?>">
                &bull; Silsilah Produk (Traceability)
            </a>
            <a href="index.php?page=inventory/adjustments" class="nav-subitem <?= isNavActive($page, 'inventory/adjustments') ? 'active on' : '' ?>">
                &bull; Penyesuaian Stok (Opname)
            </a>

            <div class="smenu nav-section-title">LOGISTIK FISIK</div>
            <a href="index.php?page=expenditure_procurement/gr" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/gr') ? 'active on' : '' ?>">
                &bull; Penerimaan Barang (GR)
            </a>
            <a href="index.php?page=expenditure_procurement/pr" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/pr') ? 'active on' : '' ?>">
                &bull; Permintaan Pembelian (PR)
            </a>
            <a href="index.php?page=production/material_requisitions" class="nav-subitem <?= isNavActive($page, 'production/material_requisitions') ? 'active on' : '' ?>">
                &bull; Pengeluaran Bahan (MR)
            </a>
            <a href="index.php?page=production/material_issues" class="nav-subitem <?= isNavActive($page, 'production/material_issues') ? 'active on' : '' ?>">
                &bull; Bukti Pengeluaran Bahan
            </a>
            <a href="index.php?page=expenditure_procurement/returns" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/returns') ? 'active on' : '' ?>">
                &bull; Retur Barang Pemasok
            </a>
            <a href="index.php?page=receiving_sales/delivery_orders" class="nav-subitem <?= isNavActive($page, 'receiving_sales/delivery_orders') ? 'active on' : '' ?>">
                &bull; Pengiriman Barang (DO)
            </a>
            <a href="index.php?page=receiving_sales/returns" class="nav-subitem <?= isNavActive($page, 'receiving_sales/returns') ? 'active on' : '' ?>">
                &bull; Penerimaan Retur Penjualan
            </a>

            <div class="smenu nav-section-title">DATA MASTER</div>
            <a href="index.php?page=master_data/warehouses" class="nav-subitem <?= isNavActive($page, 'master_data/warehouses') ? 'active on' : '' ?>">
                &bull; Master Gudang &amp; Lokasi
            </a>
            <a href="index.php?page=master_data/items" class="nav-subitem <?= isNavActive($page, 'master_data/items') ? 'active on' : '' ?>">
                &bull; Master Barang &amp; Bahan
            </a>

        <!-- ============================================================== -->
        <!-- SIDEBAR ROLE: QC / PETUGAS QUALITY CONTROL -->
        <!-- ============================================================== -->
        <?php elseif ($roleCode === 'qc'): ?>
            <div class="smenu nav-section-title">PENGENDALIAN MUTU (QC)</div>
            <a href="index.php?page=production/qc_inspections" class="nav-subitem <?= isNavActive($page, 'production/qc_inspections') ? 'active on' : '' ?>">
                &bull; Pemeriksaan Mutu QC
            </a>
            <a href="index.php?page=production/outputs" class="nav-subitem <?= isNavActive($page, 'production/outputs') ? 'active on' : '' ?>">
                &bull; Hasil Produksi &amp; Scrap
            </a>
            <a href="index.php?page=expenditure_procurement/gr" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/gr') ? 'active on' : '' ?>">
                &bull; Inspeksi Bahan Datang (GR)
            </a>
            <a href="index.php?page=receiving_sales/returns" class="nav-subitem <?= isNavActive($page, 'receiving_sales/returns') ? 'active on' : '' ?>">
                &bull; Inspeksi Retur Penjualan
            </a>
            <a href="index.php?page=inventory/batches" class="nav-subitem <?= isNavActive($page, 'inventory/batches') ? 'active on' : '' ?>">
                &bull; Karantina &amp; Batch FEFO
            </a>
            <a href="index.php?page=inventory/traceability" class="nav-subitem <?= isNavActive($page, 'inventory/traceability') ? 'active on' : '' ?>">
                &bull; Silsilah Produk (Traceability)
            </a>

            <div class="smenu nav-section-title">DATA REFERENSI</div>
            <a href="index.php?page=master_data/items" class="nav-subitem <?= isNavActive($page, 'master_data/items') ? 'active on' : '' ?>">
                &bull; Spesifikasi Item
            </a>

        <!-- ============================================================== -->
        <!-- SIDEBAR ROLE: FINANCE / KEUANGAN & AKUNTANSI -->
        <!-- ============================================================== -->
        <?php elseif ($roleCode === 'finance'): ?>
            <div class="smenu nav-section-title">KEUANGAN & AKUNTANSI</div>
            <a href="index.php?page=receiving_sales/invoices" class="nav-subitem <?= isNavActive($page, 'receiving_sales/invoices') ? 'active on' : '' ?>">
                &bull; Faktur Penjualan
            </a>
            <a href="index.php?page=receiving_sales/receivables" class="nav-subitem <?= isNavActive($page, 'receiving_sales/receivables') ? 'active on' : '' ?>">
                &bull; Piutang &amp; Penagihan
            </a>
            <a href="index.php?page=receiving_sales/receipts" class="nav-subitem <?= isNavActive($page, 'receiving_sales/receipts') ? 'active on' : '' ?>">
                &bull; Penerimaan Kas Pelanggan
            </a>
            <a href="index.php?page=receiving_sales/returns" class="nav-subitem <?= isNavActive($page, 'receiving_sales/returns') ? 'active on' : '' ?>">
                &bull; Retur &amp; Nota Kredit
            </a>
            <a href="index.php?page=expenditure_procurement/invoices" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/invoices') ? 'active on' : '' ?>">
                &bull; Faktur Pemasok &amp; Utang
            </a>
            <a href="index.php?page=expenditure_procurement/returns" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/returns') ? 'active on' : '' ?>">
                &bull; Nota Debit (Debit Memo)
            </a>
            <a href="index.php?page=expenditure_procurement/payment_requests" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/payment_requests') ? 'active on' : '' ?>">
                &bull; Permintaan Pembayaran
            </a>
            <a href="index.php?page=expenditure_procurement/payments" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/payments') ? 'active on' : '' ?>">
                &bull; Pelunasan Pemasok
            </a>
            <a href="index.php?page=production/hpp_summary" class="nav-subitem <?= isNavActive($page, 'production/hpp_summary') ? 'active on' : '' ?>">
                &bull; Biaya Produksi &amp; HPP
            </a>

            <div class="smenu nav-section-title">SDM & PAYROLL</div>
            <a href="index.php?page=hr_payroll/salary_verification" class="nav-subitem <?= isNavActive($page, 'hr_payroll/salary_verification') ? 'active on' : '' ?>">
                &bull; Verifikasi Gaji
            </a>
            <a href="index.php?page=hr_payroll/approvals" class="nav-subitem <?= isNavActive($page, 'hr_payroll/approvals') ? 'active on' : '' ?>">
                &bull; Otorisasi Gaji &amp; Jurnal
            </a>
            <a href="index.php?page=hr_payroll/terminations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/terminations') ? 'active on' : '' ?>">
                &bull; Hak Akhir Karyawan
            </a>
            <a href="index.php?page=hr_payroll/reports" class="nav-subitem <?= isNavActive($page, 'hr_payroll/reports') ? 'active on' : '' ?>">
                &bull; Laporan SDM, Pajak &amp; BPJS
            </a>

            <div class="smenu nav-section-title">BUKU BESAR & LAPORAN</div>
            <a href="index.php?page=master_data/accounts" class="nav-subitem <?= isNavActive($page, 'master_data/accounts') ? 'active on' : '' ?>">
                &bull; Akun Buku Besar
            </a>
            <a href="index.php?page=reports/journals" class="nav-subitem <?= isNavActive($page, 'reports/journals') ? 'active on' : '' ?>">
                &bull; Jurnal Umum Internal
            </a>
            <a href="index.php?page=reports/index" class="nav-subitem <?= isNavActive($page, 'reports/index') ? 'active on' : '' ?>">
                &bull; Laporan Keuangan
            </a>

        <!-- ============================================================== -->
        <!-- SIDEBAR ROLE: HR / PAYROLL -->
        <!-- ============================================================== -->
        <?php elseif ($roleCode === 'hr'): ?>
            <div class="smenu nav-section-title">SDM & PENGGAJIAN</div>
            <a href="index.php?page=hr_payroll/employees" class="nav-subitem <?= isNavActive($page, 'hr_payroll/employees') ? 'active on' : '' ?>">
                &bull; Data Karyawan
            </a>
            <a href="index.php?page=hr_payroll/attendance" class="nav-subitem <?= isNavActive($page, 'hr_payroll/attendance') ? 'active on' : '' ?>">
                &bull; Absensi &amp; Aktivitas
            </a>
            <a href="index.php?page=hr_payroll/leave_overtime" class="nav-subitem <?= isNavActive($page, 'hr_payroll/leave_overtime') ? 'active on' : '' ?>">
                &bull; Pengajuan Cuti / Lembur
            </a>
            <a href="index.php?page=hr_payroll/mutations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/mutations') ? 'active on' : '' ?>">
                &bull; Usulan Mutasi &amp; Promosi
            </a>
            <a href="index.php?page=hr_payroll/trainings" class="nav-subitem <?= isNavActive($page, 'hr_payroll/trainings') ? 'active on' : '' ?>">
                &bull; Program Pelatihan
            </a>
            <a href="index.php?page=hr_payroll/payroll" class="nav-subitem <?= isNavActive($page, 'hr_payroll/payroll') ? 'active on' : '' ?>">
                &bull; Proses Payroll
            </a>
            <a href="index.php?page=hr_payroll/salary_verification" class="nav-subitem <?= isNavActive($page, 'hr_payroll/salary_verification') ? 'active on' : '' ?>">
                &bull; Verifikasi Gaji
            </a>
            <a href="index.php?page=hr_payroll/approvals" class="nav-subitem <?= isNavActive($page, 'hr_payroll/approvals') ? 'active on' : '' ?>">
                &bull; Persetujuan Gaji
            </a>
            <a href="index.php?page=hr_payroll/payslips" class="nav-subitem <?= isNavActive($page, 'hr_payroll/payslips') ? 'active on' : '' ?>">
                &bull; Slip Gaji
            </a>
            <a href="index.php?page=hr_payroll/terminations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/terminations') ? 'active on' : '' ?>">
                &bull; Berkas Hak Akhir
            </a>
            <a href="index.php?page=hr_payroll/reports" class="nav-subitem <?= isNavActive($page, 'hr_payroll/reports') ? 'active on' : '' ?>">
                &bull; Laporan SDM &amp; Gaji
            </a>

            <div class="smenu nav-section-title">STRUKTUR ORGANISASI</div>
            <a href="index.php?page=master_data/departments" class="nav-subitem <?= isNavActive($page, 'master_data/departments') ? 'active on' : '' ?>">
                &bull; Master Departemen
            </a>
            <a href="index.php?page=master_data/positions" class="nav-subitem <?= isNavActive($page, 'master_data/positions') ? 'active on' : '' ?>">
                &bull; Master Jabatan
            </a>

        <!-- ============================================================== -->
        <!-- SIDEBAR ROLE: MANAGER / SUPERVISOR OPERASIONAL -->
        <!-- ============================================================== -->
        <?php elseif ($roleCode === 'manager'): ?>
            <div class="smenu nav-section-title">OPERASIONAL UTAMA</div>
            <a href="index.php?page=receiving_sales/sales_orders" class="nav-subitem <?= isNavActive($page, 'receiving_sales/sales_orders') ? 'active on' : '' ?>">
                &bull; Pesanan &amp; Sales Order
            </a>
            <a href="index.php?page=production/orders" class="nav-subitem <?= isNavActive($page, 'production/orders') ? 'active on' : '' ?>">
                &bull; Perintah Produksi (SPK)
            </a>
            <a href="index.php?page=expenditure_procurement/po" class="nav-subitem <?= isNavActive($page, 'expenditure_procurement/po') ? 'active on' : '' ?>">
                &bull; Pesanan Pembelian (PO)
            </a>
            <a href="index.php?page=production/hpp_summary" class="nav-subitem <?= isNavActive($page, 'production/hpp_summary') ? 'active on' : '' ?>">
                &bull; Laporan Produksi &amp; HPP
            </a>

            <div class="smenu nav-section-title">OTORISASI SDM</div>
            <a href="index.php?page=hr_payroll/mutations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/mutations') ? 'active on' : '' ?>">
                &bull; Persetujuan Mutasi
            </a>
            <a href="index.php?page=hr_payroll/trainings" class="nav-subitem <?= isNavActive($page, 'hr_payroll/trainings') ? 'active on' : '' ?>">
                &bull; Persetujuan Pelatihan
            </a>
            <a href="index.php?page=hr_payroll/salary_verification" class="nav-subitem <?= isNavActive($page, 'hr_payroll/salary_verification') ? 'active on' : '' ?>">
                &bull; Verifikasi Gaji
            </a>
            <a href="index.php?page=hr_payroll/approvals" class="nav-subitem <?= isNavActive($page, 'hr_payroll/approvals') ? 'active on' : '' ?>">
                &bull; Otorisasi Gaji (Payroll)
            </a>
            <a href="index.php?page=hr_payroll/terminations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/terminations') ? 'active on' : '' ?>">
                &bull; Verifikasi Hak Akhir
            </a>

            <div class="smenu nav-section-title">LAPORAN & PENGAWASAN</div>
            <a href="index.php?page=hr_payroll/reports" class="nav-subitem <?= isNavActive($page, 'hr_payroll/reports') ? 'active on' : '' ?>">
                &bull; Laporan SDM &amp; Jurnal
            </a>
            <a href="index.php?page=reports/journals" class="nav-subitem <?= isNavActive($page, 'reports/journals') ? 'active on' : '' ?>">
                &bull; Jurnal Akuntansi
            </a>
            <a href="index.php?page=reports/index" class="nav-subitem <?= isNavActive($page, 'reports/index') ? 'active on' : '' ?>">
                &bull; Laporan Operasional
            </a>
            <a href="index.php?page=reports/audit" class="nav-subitem <?= isNavActive($page, 'reports/audit') ? 'active on' : '' ?>">
                &bull; Jejak Audit (Audit Trail)
            </a>

        
               <?php elseif ($roleCode === 'atasan'): ?>
            <div class="smenu nav-section-title">ATASAN LANGSUNG</div>
            <a href="index.php?page=hr_payroll/leave_overtime" class="nav-subitem <?= isNavActive($page, 'hr_payroll/leave_overtime') ? 'active on' : '' ?>">
                &bull; Validasi Kehadiran &amp; Lembur
            </a>
            <a href="index.php?page=hr_payroll/mutations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/mutations') ? 'active on' : '' ?>">
                &bull; Usulan Mutasi
            </a>
            <a href="index.php?page=hr_payroll/trainings" class="nav-subitem <?= isNavActive($page, 'hr_payroll/trainings') ? 'active on' : '' ?>">
                &bull; Pelatihan Karyawan
            </a>

        <?php elseif ($roleCode === 'payroll'): ?>
            <div class="smenu nav-section-title">STAFF PAYROLL</div>
            <a href="index.php?page=hr_payroll/payroll" class="nav-subitem <?= isNavActive($page, 'hr_payroll/payroll') ? 'active on' : '' ?>">
                &bull; Hitung Gaji
            </a>
            <a href="index.php?page=hr_payroll/payslips" class="nav-subitem <?= isNavActive($page, 'hr_payroll/payslips') ? 'active on' : '' ?>">
                &bull; Slip Gaji (Terbitkan)
            </a>
            <a href="index.php?page=hr_payroll/terminations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/terminations') ? 'active on' : '' ?>">
                &bull; Hak Akhir
            </a>

        <?php elseif ($roleCode === 'akuntansi'): ?>
            <div class="smenu nav-section-title">STAFF AKUNTANSI</div>
            <a href="index.php?page=reports/journals" class="nav-subitem <?= isNavActive($page, 'reports/journals') ? 'active on' : '' ?>">
                &bull; Jurnal Penggajian
            </a>
            <a href="index.php?page=hr_payroll/reports" class="nav-subitem <?= isNavActive($page, 'hr_payroll/reports') ? 'active on' : '' ?>">
                &bull; Laporan Biaya Tenaga Kerja
            </a>

        <?php elseif ($roleCode === 'umum_it'): ?>
            <div class="smenu nav-section-title">UMUM / IT</div>
            <a href="index.php?page=hr_payroll/terminations" class="nav-subitem <?= isNavActive($page, 'hr_payroll/terminations') ? 'active on' : '' ?>">
                &bull; Pensiun / PHK (Clearance)
            </a>
        <?php endif; ?>

        <?php if ($roleCode !== 'admin' && currentEmployeeId()): ?>
            <div class="smenu nav-section-title">LAYANAN SAYA</div>
            <a href="index.php?page=hr_payroll/my_attendance" class="nav-subitem <?= isNavActive($page, 'hr_payroll/my_attendance') ? 'active on' : '' ?>">
                &bull; Presensi Saya
            </a>
            <a href="index.php?page=hr_payroll/my_requests" class="nav-subitem <?= isNavActive($page, 'hr_payroll/my_requests') ? 'active on' : '' ?>">
                &bull; Pengajuan Cuti / Lembur
            </a>
            <a href="index.php?page=hr_payroll/my_payslip" class="nav-subitem <?= isNavActive($page, 'hr_payroll/my_payslip') ? 'active on' : '' ?>">
                &bull; Slip Gaji Saya
            </a>
        <?php endif; ?>
    </nav>

    <div class="sfoot sidebar-footer">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21V9l6 4V9l6 4V5h6v16z"/></svg>
        <span>Pabrik Tangerang</span>
        <small>SIA PT Mayora Indah Tbk &bull; v1.0</small>
    </div>
</aside>
<script>
(function () {
    var sb = document.getElementById('sia-sidebar');
    if (!sb) return;
    var key = 'sia_sidebar_scroll_' + <?= json_encode($roleCode) ?>;
    var userScrolled = false;

    function getSavedScroll() {
        try {
            var raw = sessionStorage.getItem(key);
            if (raw === null) return null;
            var val = parseInt(raw, 10);
            return (!isNaN(val) && val >= 0) ? val : null;
        } catch (e) {
            return null;
        }
    }

    function saveScroll() {
        try {
            sessionStorage.setItem(key, String(Math.round(sb.scrollTop)));
        } catch (e) {}
    }

    // Pulihkan posisi scroll segera sebelum konten utama dirender untuk mencegah flicker/loncat
    var saved = getSavedScroll();
    if (saved !== null) {
        sb.scrollTop = saved;
        if (typeof requestAnimationFrame === 'function') {
            requestAnimationFrame(function () {
                if (!userScrolled) {
                    sb.scrollTop = saved;
                }
            });
        }
    } else {
        var activeLink = sb.querySelector('a.active, a.on');
        if (activeLink && typeof activeLink.scrollIntoView === 'function') {
            var sbRect = sb.getBoundingClientRect();
            var linkRect = activeLink.getBoundingClientRect();
            if (linkRect.bottom > sbRect.bottom || linkRect.top < sbRect.top) {
                activeLink.scrollIntoView({ block: 'center', behavior: 'auto' });
                saveScroll();
            }
        }
    }

    var rafPending = false;
    sb.addEventListener('scroll', function () {
        userScrolled = true;
        if (!rafPending && typeof requestAnimationFrame === 'function') {
            rafPending = true;
            requestAnimationFrame(function () {
                rafPending = false;
                saveScroll();
            });
        } else {
            saveScroll();
        }
    }, { passive: true });

    sb.addEventListener('click', function (e) {
        if (e.target && e.target.closest && e.target.closest('a')) {
            saveScroll();
        }
    });

    window.addEventListener('pagehide', saveScroll);

    document.addEventListener('click', function (e) {
        var link = e.target && e.target.closest ? e.target.closest('a[href*="page=logout"]') : null;
        if (link) {
            try { sessionStorage.removeItem(key); } catch (err) {}
        }
    });
})();
</script>
