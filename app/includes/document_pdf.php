<?php
/**
 * Document PDF (A4) Engine
 * PT Mayora Indah Tbk. - Sistem Informasi Akuntansi
 *
 * Satu mesin cetak A4 untuk seluruh dokumen transaksi 4 siklus
 * (Pendapatan, Pengeluaran, Produksi, SDM & Penggajian).
 *
 * Pendekatan: HTML + CSS @page A4 + browser print ("Cetak / Simpan PDF").
 * Tidak memerlukan library PDF eksternal sehingga aman di shared hosting InfinityFree.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/helpers.php';

function docPdfCompany(): array {
    return [
        'name'    => 'PT MAYORA INDAH Tbk.',
        'tagline' => 'Manufaktur & Distribusi Produk Konsumen',
        'address' => 'Jl. Daan Mogot Km. 18, Tangerang 15122, Banten, Indonesia',
        'contact' => 'Telp. (021) 552 1234  ·  Fax. (021) 552 1235  ·  mayora.co.id',
        'npwp'    => 'NPWP: 01.234.567.8-092.000',
        'cert'    => 'ISO 9001:2015  ·  ISO 22000:2018  ·  BPOM RI',
    ];
}

/**
 * Status yang menandakan dokumen sudah sah/berotoritas (bukan draf).
 */
function docPdfIsAuthorized($status): bool {
    $s = strtolower(trim((string)$status));
    if ($s === '') return false;
    $approved = [
        'approved', 'issued', 'posted', 'verified', 'paid', 'partially_paid', 'partially_received',
        'completed', 'closed', 'transferred', 'accepted', 'applied', 'received', 'matched', 'dibayar',
        'delivered', 'shipped', 'pass', 'selesai', 'disetujui',
        'final', 'active', 'passed', 'partially_accepted', 'ordered', 'overdue',
    ];
    return in_array($s, $approved, true);
}

function docPdfStatusLabel($status): string {
    $s = strtolower(trim((string)$status));
    $map = [
        'draft' => 'DRAF', 'pending_approval' => 'MENUNGGU PERSETUJUAN', 'submitted' => 'DIAJUKAN',
        'review' => 'DALAM REVIEW', 'pending_qc' => 'MENUNGGU QC', 'waiting_qc' => 'MENUNGGU QC',
        'waiting_material' => 'MENUNGGU BAHAN', 'in_progress' => 'SEDANG BERJALAN',
        'approved' => 'DISETUJUI', 'issued' => 'DITERBITKAN', 'posted' => 'DIPOSTING',
        'verified' => 'TERVERIFIKASI', 'paid' => 'LUNAS', 'partially_paid' => 'DIBAYAR SEBAGIAN',
        'completed' => 'SELESAI', 'closed' => 'DITUTUP', 'transferred' => 'DITRANSFER',
        'accepted' => 'DITERIMA', 'rejected' => 'DITOLAK', 'cancelled' => 'DIBATALKAN',
        'applied' => 'DITERAPKAN', 'received' => 'DITERIMA', 'delivered' => 'TERKIRIM',
        'shipped' => 'DIKIRIM', 'packed' => 'DIKEMAS', 'picking' => 'PENGAMBILAN',
        'pass' => 'LOLOS QC', 'fail' => 'GAGAL QC', 'conditional' => 'REWORK',
        'partially_received' => 'DITERIMA SEBAGIAN', 'matched' => 'TERCOCOK', 'pending_finance' => 'MENUNGGU FINANCE',
        'menunggu persetujuan' => 'MENUNGGU PERSETUJUAN', 'disetujui' => 'DISETUJUI', 'dibayar' => 'DIBAYAR',
        'rework' => 'REWORK', 'inspecting' => 'INSPEKSI', 'partially_accepted' => 'DITERIMA SEBAGIAN',
        'void' => 'DIBATALKAN', 'expired' => 'KEDALUWARSA', 'selesai' => 'SELESAI',
        'menunggu' => 'MENUNGGU', 'ditolak' => 'DITOLAK', 'pending' => 'MENUNGGU',
        'passed' => 'LOLOS QC', 'failed' => 'GAGAL QC', 'ordered' => 'DIPESAN', 'overdue' => 'JATUH TEMPO',
        'in_transit' => 'DALAM PERJALANAN', 'revision' => 'REVISI', 'calculating' => 'DALAM PERHITUNGAN',
    ];
    if ($s === '') return 'TANPA STATUS';
    return $map[$s] ?? strtoupper(str_replace('_', ' ', $s));
}

function docPdfFetchOne(PDO $db, string $sql, array $params = []): ?array {
    $st = $db->prepare($sql);
    $st->execute($params);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function docPdfFetchAll(PDO $db, string $sql, array $params = []): array {
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function docPdfUser(PDO $db, $userId): ?array {
    $userId = (int)$userId;
    if ($userId <= 0) return null;
    return docPdfFetchOne($db, "
        SELECT u.id, u.full_name, u.username, r.role_name, r.role_code
        FROM users u LEFT JOIN roles r ON u.role_id = r.id
        WHERE u.id = :id
    ", [':id' => $userId]);
}

function docPdfApproval(PDO $db, string $entityType, int $entityId): ?array {
    $row = docPdfFetchOne($db, "
        SELECT a.*, u.full_name, r.role_name
        FROM approvals a
        LEFT JOIN users u ON a.approved_by = u.id
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE a.entity_type = :et AND a.entity_id = :eid
        ORDER BY a.id DESC LIMIT 1
    ", [':et' => $entityType, ':eid' => $entityId]);
    return ($row['decision'] ?? '') === 'approved' ? $row : null;
}

function docPdfPayrollApproval(PDO $db, int $periodId, string $stage = 'finance_approval'): ?array {
    $row = docPdfFetchOne($db, "
        SELECT pa.*, u.full_name, r.role_name
        FROM payroll_approvals pa
        LEFT JOIN users u ON pa.decided_by = u.id
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE pa.payroll_period_id = :id AND pa.approval_type = :stage
        ORDER BY pa.id DESC LIMIT 1
    ", [':id' => $periodId, ':stage' => $stage]);
    return ($row['status'] ?? '') === 'approved' ? $row : null;
}

// 'signed' controls a demo mark only. Never infer an actor from a job title or the viewer.
function docPdfSigner(string $role, ?array $user, bool $authorized, ?string $at = null): array {
    $id = (int)($user['id'] ?? 0);
    $name = trim((string)($user['full_name'] ?? ''));
    $title = trim((string)($user['role_name'] ?? ''));
    return [
        'role' => $role, 'actor_id' => $id, 'at' => $at,
        'name' => $name !== '' ? $name : ($id ? 'Nama tidak tersedia' : 'Belum tercatat'),
        'title' => $title !== '' ? $title : ($id ? 'Peran tidak tercatat' : ''),
        'signed' => $authorized && $id > 0 && $name !== '',
    ];
}

function docPdfSignerFromApproval(string $role, ?array $approval, bool $authorized): array {
    // The row ID identifies the decision, not the person.
    $actor = $approval['approved_by'] ?? $approval['decided_by'] ?? 0;
    return docPdfSigner($role, ['id' => $actor] + ($approval ?? []), $authorized, $approval['decided_at'] ?? null);
}

function docPdfPayrollSigners(PDO $db, int $periodId, bool $authorized): array {
    $review = docPdfPayrollApproval($db, $periodId, 'hr_review');
    $finance = docPdfPayrollApproval($db, $periodId);
    if ($review && $finance && $review['id'] > $finance['id']) $finance = null;
    return [
        docPdfSignerFromApproval('Peninjau Periode (HR)', $review, $authorized),
        docPdfSignerFromApproval('Persetujuan Periode (Keuangan)', $finance, $authorized),
    ];
}

function docPdfFinalizeEvidence(array $doc): array {
    $doc['authorized'] = docPdfIsAuthorized($doc['status']);
    $counts = array_count_values(array_column($doc['signatures'], 'actor_id'));
    foreach ($doc['signatures'] as &$entry) {
        $id = $entry['actor_id'];
        if (!$doc['authorized']) $entry['signed'] = false;
        if ($id && $counts[$id] > 1) {
            $entry['signed'] = false;
            $doc['evidence_note'] = 'Akun yang sama tercatat pada beberapa tahap. Catatan ini bukan bukti persetujuan independen.';
        }
    }
    unset($entry);
    return $doc;
}

/**
 * Katalog seluruh dokumen yang dapat dicetak + izin role.
 */
function docPdfTypes(): array {
    $all = ['admin', 'manager', 'manajer'];
    return [
        // Siklus Pendapatan
        'sales_order'        => ['label' => 'Sales Order (Pesanan Penjualan)', 'cycle' => 'Pendapatan', 'roles' => array_merge($all, ['penjualan'])],
        'delivery_order'     => ['label' => 'Surat Jalan (Delivery Order)', 'cycle' => 'Pendapatan', 'roles' => array_merge($all, ['penjualan', 'gudang'])],
        'sales_invoice'      => ['label' => 'Faktur Penjualan (Sales Invoice)', 'cycle' => 'Pendapatan', 'roles' => array_merge($all, ['penjualan', 'finance', 'akuntansi'])],
        'customer_receipt'   => ['label' => 'Bukti Penerimaan Kas', 'cycle' => 'Pendapatan', 'roles' => array_merge($all, ['penjualan', 'finance', 'akuntansi'])],
        'credit_note'        => ['label' => 'Nota Kredit (Credit Note)', 'cycle' => 'Pendapatan', 'roles' => array_merge($all, ['penjualan', 'finance', 'akuntansi'])],

        // Siklus Pengeluaran
        'purchase_requisition' => ['label' => 'Purchase Requisition (PR)', 'cycle' => 'Pengeluaran', 'roles' => array_merge($all, ['purchasing', 'pembelian', 'gudang', 'finance'])],
        'purchase_order'       => ['label' => 'Purchase Order (PO)', 'cycle' => 'Pengeluaran', 'roles' => array_merge($all, ['purchasing', 'pembelian', 'gudang', 'finance'])],
        'goods_receipt'        => ['label' => 'Goods Receipt (Penerimaan Barang)', 'cycle' => 'Pengeluaran', 'roles' => array_merge($all, ['purchasing', 'pembelian', 'gudang', 'qc'])],
        'supplier_invoice'     => ['label' => 'Faktur Pemasok (Supplier Invoice)', 'cycle' => 'Pengeluaran', 'roles' => array_merge($all, ['purchasing', 'pembelian', 'finance', 'akuntansi'])],
        'supplier_payment'     => ['label' => 'Bukti Pengeluaran Kas', 'cycle' => 'Pengeluaran', 'roles' => array_merge($all, ['finance', 'akuntansi'])],
        'debit_memo'           => ['label' => 'Nota Debit (Debit Memo)', 'cycle' => 'Pengeluaran', 'roles' => array_merge($all, ['purchasing', 'pembelian', 'finance', 'akuntansi'])],

        // Siklus Produksi
        'production_order'     => ['label' => 'Surat Perintah Kerja (SPK)', 'cycle' => 'Produksi', 'roles' => array_merge($all, ['ppic', 'produksi', 'qc', 'gudang'])],
        'material_requisition' => ['label' => 'Material Requisition (MR)', 'cycle' => 'Produksi', 'roles' => array_merge($all, ['ppic', 'produksi', 'qc', 'gudang'])],
        'material_issue'       => ['label' => 'Bukti Pengeluaran Bahan Baku', 'cycle' => 'Produksi', 'roles' => array_merge($all, ['ppic', 'produksi', 'qc', 'gudang'])],
        'production_output'    => ['label' => 'Realisasi Produksi', 'cycle' => 'Produksi', 'roles' => array_merge($all, ['ppic', 'produksi', 'qc', 'gudang'])],
        'move_ticket'          => ['label' => 'Move Ticket (Pemindahan Stasiun)', 'cycle' => 'Produksi', 'roles' => array_merge($all, ['ppic', 'produksi', 'qc', 'gudang'])],
        'qc_inspection'        => ['label' => 'Laporan QC (Sertifikat Rilis)', 'cycle' => 'Produksi', 'roles' => array_merge($all, ['ppic', 'produksi', 'qc', 'gudang'])],
        'production_hpp'       => ['label' => 'Laporan HPP Produksi', 'cycle' => 'Produksi', 'roles' => array_merge($all, ['ppic', 'produksi', 'finance', 'akuntansi'])],

        // Siklus SDM & Penggajian
        'leave_overtime'       => ['label' => 'Surat Pengajuan Cuti / Lembur', 'cycle' => 'SDM & Penggajian', 'roles' => array_merge($all, ['hr', 'payroll', 'atasan', 'karyawan'])],
        'payroll_period'       => ['label' => 'Rekap Penggajian', 'cycle' => 'SDM & Penggajian', 'roles' => array_merge($all, ['hr', 'payroll', 'finance', 'akuntansi'])],
        'payroll_record'       => ['label' => 'Rincian Penggajian', 'cycle' => 'SDM & Penggajian', 'roles' => array_merge($all, ['hr', 'payroll', 'finance', 'akuntansi'])],
        'payslip'              => ['label' => 'Slip Gaji', 'cycle' => 'SDM & Penggajian', 'roles' => array_merge($all, ['hr', 'payroll', 'finance', 'akuntansi', 'karyawan'])],
        'employee_mutation'    => ['label' => 'Surat Mutasi Karyawan', 'cycle' => 'SDM & Penggajian', 'roles' => array_merge($all, ['hr', 'payroll', 'atasan'])],
        'employee_termination' => ['label' => 'Surat PHK / Hak Akhir', 'cycle' => 'SDM & Penggajian', 'roles' => array_merge($all, ['hr', 'payroll'])],
    ];
}

function docPdfCanAccess(string $type, array $user, PDO $db, int $docId): bool {
    $types = docPdfTypes();
    if (!isset($types[$type])) return false;
    $role = strtolower((string)($user['role_code'] ?? ''));
    if (!in_array($role, $types[$type]['roles'], true)) return false;

    if ($type === 'leave_overtime' && in_array($role, ['karyawan', 'atasan'], true)) {
        $ownerCondition = $role === 'karyawan' ? 'e.user_id = :uid' : 's.user_id = :uid';
        return docPdfFetchOne($db, "
            SELECT req.id FROM leave_overtime_requests req
            JOIN employees e ON e.id = req.employee_id
            LEFT JOIN employees s ON s.id = e.supervisor_id AND s.status = 'active'
            WHERE req.id = :id AND {$ownerCondition}
        ", [':id' => $docId, ':uid' => (int)$user['id']]) !== null;
    }

    // Dokumen payroll sangat sensitif: Karyawan hanya boleh membaca miliknya,
    // sedangkan HR/payroll/finance hanya boleh bila perannya diizinkan.
    if ($type === 'payslip' && $role === 'karyawan') {
        return docPdfFetchOne($db, "
            SELECT ps.id FROM payslips ps
            JOIN payroll_records pr ON pr.id = ps.payroll_record_id
                AND pr.employee_id = ps.employee_id AND pr.payroll_period_id = ps.payroll_period_id
            JOIN employees e ON e.id = ps.employee_id
            JOIN payroll_periods pp ON pp.id = ps.payroll_period_id
            WHERE ps.id = :id AND e.user_id = :uid AND e.status = 'active'
                AND pp.status IN ('approved', 'transferred', 'closed')
        ", [':id' => $docId, ':uid' => (int)$user['id']]) !== null;
    }
    return true;
}

/**
 * Bangun struktur dokumen (judul, metadata, baris, total, tanda tangan).
 */
function docPdfBuild(PDO $db, string $type, int $id): ?array {
    $doc = [
        'type' => $type, 'title' => '', 'subtitle' => '', 'number' => '-', 'date' => '',
        'status' => '', 'meta' => [], 'columns' => [], 'rows' => [], 'totals' => [],
        'notes' => '', 'signatures' => [], 'extra_sections' => [],
    ];
    $money = function ($v) { return formatRupiah((float)$v); };
    $qty = function ($v) { return formatNumber((float)$v, 2); };

    switch ($type) {
        case 'sales_order': {
            $row = docPdfFetchOne($db, "
                SELECT so.*, c.code AS customer_code, c.name AS customer_name, c.address AS customer_address,
                       c.npwp AS customer_npwp, u.full_name AS creator_name
                FROM sales_orders so
                JOIN customers c ON so.customer_id = c.id
                LEFT JOIN users u ON so.created_by = u.id
                WHERE so.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $items = docPdfFetchAll($db, "
                SELECT soi.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name
                FROM sales_order_items soi
                JOIN items i ON soi.item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                WHERE soi.sales_order_id = :id ORDER BY soi.id
            ", [':id' => $id]);
            $doc['title'] = 'SALES ORDER';
            $doc['subtitle'] = 'Pesanan Penjualan';
            $doc['number'] = $row['so_number'];
            $doc['date'] = $row['so_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Pelanggan', 'value' => $row['customer_name'] . ' (' . $row['customer_code'] . ')'],
                ['label' => 'Alamat', 'value' => $row['customer_address'] ?: '-'],
                ['label' => 'NPWP Pelanggan', 'value' => $row['customer_npwp'] ?: '-'],
                ['label' => 'Jatuh Tempo', 'value' => formatDate($row['due_date'])],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '6%'],
                ['label' => 'Kode', 'width' => '12%'],
                ['label' => 'Produk', 'width' => '34%'],
                ['label' => 'Qty', 'align' => 'right', 'width' => '10%'],
                ['label' => 'Satuan', 'width' => '10%'],
                ['label' => 'Harga', 'align' => 'right', 'width' => '14%'],
                ['label' => 'Subtotal', 'align' => 'right', 'width' => '14%'],
            ];
            $n = 0;
            foreach ($items as $it) {
                $doc['rows'][] = [++$n, $it['item_code'], $it['item_name'], $qty($it['qty_ordered']), $it['unit_name'] ?: '-', $money($it['unit_price']), $money($it['subtotal'])];
            }
            $doc['totals'] = [['label' => 'Total Pesanan', 'value' => $money($row['total_amount']), 'strong' => true]];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $approval = docPdfApproval($db, 'sales_order', $id);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at'] ?? null),
                docPdfSignerFromApproval('Disetujui Oleh', $approval, $auth),
            ];
            break;
        }

        case 'delivery_order': {
            $row = docPdfFetchOne($db, "
                SELECT d.*, so.so_number, c.name AS customer_name, w.name AS warehouse_name, u.full_name AS creator_name
                FROM delivery_orders d
                LEFT JOIN sales_orders so ON d.sales_order_id = so.id
                LEFT JOIN customers c ON so.customer_id = c.id
                LEFT JOIN warehouses w ON d.warehouse_id = w.id
                LEFT JOIN users u ON d.created_by = u.id
                WHERE d.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $items = docPdfFetchAll($db, "
                SELECT doi.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name
                FROM delivery_order_items doi
                JOIN items i ON doi.item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                WHERE doi.delivery_order_id = :id ORDER BY doi.id
            ", [':id' => $id]);
            $doc['title'] = 'SURAT JALAN';
            $doc['subtitle'] = 'Delivery Order';
            $doc['number'] = $row['do_number'];
            $doc['date'] = $row['do_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Pelanggan', 'value' => $row['customer_name'] ?: '-'],
                ['label' => 'Ref. Sales Order', 'value' => $row['so_number'] ?: '-'],
                ['label' => 'Gudang Asal', 'value' => $row['warehouse_name'] ?: '-'],
                ['label' => 'Penerima', 'value' => ($row['recipient_name'] ?: '-') . ($row['recipient_address'] ? ' — ' . $row['recipient_address'] : '')],
                ['label' => 'Pengemudi', 'value' => trim(($row['driver_name'] ?: '-') . ' / ' . ($row['vehicle_number'] ?: '-'))],
                ['label' => 'Waktu Kirim', 'value' => $row['delivered_at'] ? formatDateTime($row['delivered_at']) : '-'],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '6%'],
                ['label' => 'Kode', 'width' => '14%'],
                ['label' => 'Produk', 'width' => '56%'],
                ['label' => 'Qty Kirim', 'align' => 'right', 'width' => '12%'],
                ['label' => 'Satuan', 'width' => '12%'],
            ];
            $n = 0;
            foreach ($items as $it) {
                $doc['rows'][] = [++$n, $it['item_code'], $it['item_name'], $qty($it['qty_shipped']), $it['unit_name'] ?: '-'];
            }
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at'] ?? null),
            ];
            break;
        }

        case 'sales_invoice': {
            $row = docPdfFetchOne($db, "
                SELECT si.*, c.name AS customer_name, c.address AS customer_address, c.npwp AS customer_npwp,
                       so.so_number, d.do_number, u.full_name AS creator_name
                FROM sales_invoices si
                JOIN customers c ON si.customer_id = c.id
                LEFT JOIN sales_orders so ON si.sales_order_id = so.id
                LEFT JOIN delivery_orders d ON si.delivery_order_id = d.id
                LEFT JOIN users u ON si.created_by = u.id
                WHERE si.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $items = docPdfFetchAll($db, "
                SELECT sii.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name
                FROM sales_invoice_items sii
                JOIN items i ON sii.item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                WHERE sii.sales_invoice_id = :id ORDER BY sii.id
            ", [':id' => $id]);
            if (empty($items)) {
                $items = docPdfFetchAll($db, "
                    SELECT doi.qty_shipped AS qty, soi.unit_price, (doi.qty_shipped * soi.unit_price) AS subtotal,
                           i.code AS item_code, i.name AS item_name, un.name AS unit_name
                    FROM delivery_order_items doi
                    JOIN sales_order_items soi ON doi.sales_order_item_id = soi.id
                    JOIN items i ON doi.item_id = i.id
                    LEFT JOIN units un ON i.unit_id = un.id
                    WHERE doi.delivery_order_id = :doid ORDER BY doi.id
                ", [':doid' => (int)$row['delivery_order_id']]);
            }
            $doc['title'] = 'FAKTUR PENJUALAN';
            $doc['subtitle'] = 'Sales Invoice';
            $doc['number'] = $row['invoice_number'];
            $doc['date'] = $row['invoice_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Pelanggan', 'value' => $row['customer_name']],
                ['label' => 'Alamat', 'value' => $row['customer_address'] ?: '-'],
                ['label' => 'NPWP Pelanggan', 'value' => $row['customer_npwp'] ?: '-'],
                ['label' => 'Ref. SO / DO', 'value' => ($row['so_number'] ?: '-') . ' / ' . ($row['do_number'] ?: '-')],
                ['label' => 'Jatuh Tempo', 'value' => formatDate($row['due_date'])],
                ['label' => 'No. Faktur Pajak', 'value' => $row['tax_invoice_number'] ?: '-'],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '6%'],
                ['label' => 'Kode', 'width' => '12%'],
                ['label' => 'Produk', 'width' => '36%'],
                ['label' => 'Qty', 'align' => 'right', 'width' => '10%'],
                ['label' => 'Satuan', 'width' => '10%'],
                ['label' => 'Harga', 'align' => 'right', 'width' => '13%'],
                ['label' => 'Subtotal', 'align' => 'right', 'width' => '13%'],
            ];
            $n = 0;
            foreach ($items as $it) {
                $doc['rows'][] = [++$n, $it['item_code'], $it['item_name'], $qty($it['qty']), $it['unit_name'] ?: '-', $money($it['unit_price']), $money($it['subtotal'])];
            }
            $doc['totals'] = [
                ['label' => 'Subtotal', 'value' => $money($row['subtotal'])],
                ['label' => 'PPN', 'value' => $money($row['tax_amount'])],
                ['label' => 'Total Faktur', 'value' => $money($row['total_amount']), 'strong' => true],
                ['label' => 'Sudah Dibayar', 'value' => $money($row['paid_amount'])],
                ['label' => 'Sisa Piutang', 'value' => $money($row['balance']), 'strong' => true],
            ];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at'] ?? null),
                docPdfSignerFromApproval('Disetujui Oleh', docPdfApproval($db, 'sales_invoice', $id), $auth),
            ];
            break;
        }

        case 'customer_receipt': {
            $row = docPdfFetchOne($db, "
                SELECT cr.*, c.name AS customer_name, u.full_name AS creator_name, v.full_name AS verifier_name
                FROM customer_receipts cr
                JOIN customers c ON cr.customer_id = c.id
                LEFT JOIN users u ON cr.created_by = u.id
                LEFT JOIN users v ON cr.verified_by = v.id
                WHERE cr.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $allocs = docPdfFetchAll($db, "
                SELECT cra.*, si.invoice_number, si.total_amount, si.balance
                FROM customer_receipt_allocations cra
                JOIN sales_invoices si ON cra.sales_invoice_id = si.id
                WHERE cra.customer_receipt_id = :id ORDER BY cra.id
            ", [':id' => $id]);
            $doc['title'] = 'BUKTI PENERIMAAN KAS';
            $doc['subtitle'] = 'Customer Receipt';
            $doc['number'] = $row['receipt_number'];
            $doc['date'] = $row['receipt_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Diterima Dari', 'value' => $row['customer_name']],
                ['label' => 'Metode Pembayaran', 'value' => strtoupper($row['payment_method'] ?: '-')],
                ['label' => 'Bank / Referensi', 'value' => trim(($row['bank_name'] ?: '-') . ' / ' . ($row['bank_ref'] ?: '-'))],
                ['label' => 'Total Diterima', 'value' => $money($row['total_amount'])],
                ['label' => 'Diverifikasi Oleh', 'value' => $row['verifier_name'] ?: 'Belum diverifikasi'],
                ['label' => 'Waktu Verifikasi', 'value' => $row['verified_at'] ? formatDateTime($row['verified_at']) : '-'],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '6%'],
                ['label' => 'No. Faktur', 'width' => '34%'],
                ['label' => 'Total Faktur', 'align' => 'right', 'width' => '20%'],
                ['label' => 'Sisa Sebelum', 'align' => 'right', 'width' => '20%'],
                ['label' => 'Dialokasikan', 'align' => 'right', 'width' => '20%'],
            ];
            $n = 0;
            foreach ($allocs as $al) {
                $doc['rows'][] = [++$n, $al['invoice_number'], $money($al['total_amount']), $money($al['balance'] + $al['allocated_amount']), $money($al['allocated_amount'])];
            }
            $doc['totals'] = [['label' => 'Total Penerimaan', 'value' => $money($row['total_amount']), 'strong' => true]];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at'] ?? null),
                docPdfSigner('Diverifikasi Oleh', docPdfUser($db, $row['verified_by']), $auth && !empty($row['verified_at']), $row['verified_at']),
            ];
            break;
        }

        case 'credit_note': {
            $row = docPdfFetchOne($db, "
                SELECT cn.*, cn.id AS credit_note_id, c.name AS customer_name, c.code AS customer_code, c.address AS customer_address,
                       si.invoice_number, u.full_name AS creator_name
                FROM credit_notes cn
                JOIN customers c ON cn.customer_id = c.id
                LEFT JOIN sales_invoices si ON cn.sales_invoice_id = si.id
                LEFT JOIN users u ON cn.created_by = u.id
                WHERE cn.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $doc['title'] = 'NOTA KREDIT';
            $doc['subtitle'] = 'Credit Note';
            $doc['number'] = $row['cn_number'];
            $doc['date'] = $row['cn_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Pelanggan', 'value' => $row['customer_name']],
                ['label' => 'Faktur Terkait', 'value' => $row['invoice_number'] ?: '-'],
                ['label' => 'Alasan', 'value' => $row['reason'] ?: '-'],
            ];
            $doc['columns'] = [
                ['label' => 'Uraian', 'width' => '70%'],
                ['label' => 'Nilai Kredit', 'align' => 'right', 'width' => '30%'],
            ];
            $doc['rows'][] = ['Retur / koreksi penjualan: ' . ($row['reason'] ?: '-'), $money($row['amount'])];
            $doc['totals'] = [['label' => 'Total Nota Kredit', 'value' => $money($row['amount']), 'strong' => true]];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at'] ?? null),
                docPdfSignerFromApproval('Persetujuan Retur', !empty($row['customer_return_id'])
                    ? docPdfApproval($db, 'customer_return', (int)$row['customer_return_id']) : null, $auth),
            ];
            break;
        }

        case 'purchase_requisition': {
            $row = docPdfFetchOne($db, "
                SELECT pr.*, d.name AS department_name, u.full_name AS requester_name, c.full_name AS creator_name
                FROM purchase_requisitions pr
                LEFT JOIN departments d ON pr.department_id = d.id
                LEFT JOIN users u ON pr.requested_by = u.id
                LEFT JOIN users c ON pr.created_by = c.id
                WHERE pr.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $items = docPdfFetchAll($db, "
                SELECT pri.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name
                FROM purchase_requisition_items pri
                JOIN items i ON pri.item_id = i.id
                LEFT JOIN units un ON pri.unit_id = un.id
                WHERE pri.purchase_requisition_id = :id ORDER BY pri.id
            ", [':id' => $id]);
            $doc['title'] = 'PURCHASE REQUISITION';
            $doc['subtitle'] = 'Permintaan Pembelian';
            $doc['number'] = $row['pr_number'];
            $doc['date'] = $row['request_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Departemen', 'value' => $row['department_name'] ?: '-'],
                ['label' => 'Diminta Oleh', 'value' => $row['requester_name'] ?: '-'],
                ['label' => 'Alasan', 'value' => $row['reason'] ?: '-'],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '6%'],
                ['label' => 'Kode', 'width' => '13%'],
                ['label' => 'Bahan / Barang', 'width' => '39%'],
                ['label' => 'Qty', 'align' => 'right', 'width' => '10%'],
                ['label' => 'Satuan', 'width' => '10%'],
                ['label' => 'Harga Estimasi', 'align' => 'right', 'width' => '11%'],
                ['label' => 'Subtotal', 'align' => 'right', 'width' => '11%'],
            ];
            $n = 0;
            foreach ($items as $it) {
                $doc['rows'][] = [++$n, $it['item_code'], $it['item_name'], $qty($it['qty']), $it['unit_name'] ?: '-', $money($it['estimated_price']), $money($it['subtotal'])];
            }
            $doc['totals'] = [['label' => 'Total Estimasi', 'value' => $money($row['total_estimated']), 'strong' => true]];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at'] ?? null),
                docPdfSignerFromApproval('Disetujui Oleh', docPdfApproval($db, 'purchase_requisition', $id), $auth),
            ];
            break;
        }

        case 'purchase_order': {
            $row = docPdfFetchOne($db, "
                SELECT po.*, s.name AS supplier_name, s.address AS supplier_address, s.npwp AS supplier_npwp,
                       pr.pr_number, u.full_name AS creator_name
                FROM purchase_orders po
                JOIN suppliers s ON po.supplier_id = s.id
                LEFT JOIN purchase_requisitions pr ON po.purchase_requisition_id = pr.id
                LEFT JOIN users u ON po.created_by = u.id
                WHERE po.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $items = docPdfFetchAll($db, "
                SELECT poi.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name
                FROM purchase_order_items poi
                JOIN items i ON poi.item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                WHERE poi.purchase_order_id = :id ORDER BY poi.id
            ", [':id' => $id]);
            $doc['title'] = 'PURCHASE ORDER';
            $doc['subtitle'] = 'Pesanan Pembelian';
            $doc['number'] = $row['po_number'];
            $doc['date'] = $row['po_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Pemasok', 'value' => $row['supplier_name']],
                ['label' => 'Alamat', 'value' => $row['supplier_address'] ?: '-'],
                ['label' => 'NPWP', 'value' => $row['supplier_npwp'] ?: '-'],
                ['label' => 'Ref. PR', 'value' => $row['pr_number'] ?: '-'],
                ['label' => 'Estimasi Kedatangan', 'value' => formatDate($row['expected_delivery'])],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '6%'],
                ['label' => 'Kode', 'width' => '12%'],
                ['label' => 'Barang', 'width' => '36%'],
                ['label' => 'Qty', 'align' => 'right', 'width' => '10%'],
                ['label' => 'Satuan', 'width' => '10%'],
                ['label' => 'Harga', 'align' => 'right', 'width' => '13%'],
                ['label' => 'Subtotal', 'align' => 'right', 'width' => '13%'],
            ];
            $n = 0;
            foreach ($items as $it) {
                $doc['rows'][] = [++$n, $it['item_code'], $it['item_name'], $qty($it['qty_ordered']), $it['unit_name'] ?: '-', $money($it['unit_price']), $money($it['subtotal'])];
            }
            $doc['totals'] = [['label' => 'Total PO', 'value' => $money($row['total_amount']), 'strong' => true]];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at'] ?? null),
                docPdfSignerFromApproval('Disetujui Oleh', docPdfApproval($db, 'purchase_order', $id), $auth),
            ];
            break;
        }

        case 'goods_receipt': {
            $row = docPdfFetchOne($db, "
                SELECT gr.*, s.name AS supplier_name, po.po_number, w.name AS warehouse_name, u.full_name AS creator_name
                FROM goods_receipts gr
                LEFT JOIN suppliers s ON gr.supplier_id = s.id
                LEFT JOIN purchase_orders po ON gr.purchase_order_id = po.id
                LEFT JOIN warehouses w ON gr.warehouse_id = w.id
                LEFT JOIN users u ON gr.created_by = u.id
                WHERE gr.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $items = docPdfFetchAll($db, "
                SELECT gri.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name, qc.inspection_number, qc.result AS qc_result
                FROM goods_receipt_items gri
                JOIN items i ON gri.item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                LEFT JOIN qc_inspections qc ON gri.qc_inspection_id = qc.id
                WHERE gri.goods_receipt_id = :id ORDER BY gri.id
            ", [':id' => $id]);
            $doc['title'] = 'GOODS RECEIPT';
            $doc['subtitle'] = 'Bukti Penerimaan Barang';
            $doc['number'] = $row['gr_number'];
            $doc['date'] = $row['receipt_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Pemasok', 'value' => $row['supplier_name'] ?: '-'],
                ['label' => 'Ref. PO', 'value' => $row['po_number'] ?: '-'],
                ['label' => 'Gudang', 'value' => $row['warehouse_name'] ?: '-'],
                ['label' => 'DO Pemasok', 'value' => $row['do_supplier'] ?: '-'],
                ['label' => 'Blind Receipt', 'value' => ((int)$row['is_blind_receipt'] === 1) ? 'Ya' : 'Tidak'],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '5%'],
                ['label' => 'Kode', 'width' => '11%'],
                ['label' => 'Barang', 'width' => '26%'],
                ['label' => 'Batch', 'width' => '14%'],
                ['label' => 'Expiry', 'align' => 'center', 'width' => '10%'],
                ['label' => 'Diterima', 'align' => 'right', 'width' => '9%'],
                ['label' => 'Diterima Baik', 'align' => 'right', 'width' => '10%'],
                ['label' => 'Ditolak', 'align' => 'right', 'width' => '8%'],
                ['label' => 'QC', 'align' => 'center', 'width' => '7%'],
            ];
            $n = 0;
            foreach ($items as $it) {
                $doc['rows'][] = [++$n, $it['item_code'], $it['item_name'], $it['batch_number'] ?: '-', formatDate($it['expiry_date']), $qty($it['qty_received']), $qty($it['qty_accepted']), $qty($it['qty_rejected']), $it['qc_result'] ? strtoupper($it['qc_result']) : '-'];
            }
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $qc = docPdfFetchOne($db, "SELECT inspector_id, result, inspection_number, inspection_date FROM qc_inspections
                WHERE ref_type = 'goods_receipt' AND ref_id = :id ORDER BY id DESC LIMIT 1", [':id' => $id]);
            if ($qc) $doc['meta'][] = ['label' => 'QC Penerimaan', 'value' => $qc['inspection_number'] . ' · ' . docPdfStatusLabel($qc['result'])];
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at']),
                docPdfSigner('Inspektur QC Penerimaan', docPdfUser($db, $qc['inspector_id'] ?? null), $auth && ($qc['result'] ?? '') === 'pass', $qc['inspection_date'] ?? null),
            ];
            break;
        }

        case 'supplier_invoice': {
            $row = docPdfFetchOne($db, "
                SELECT si.*, s.name AS supplier_name, s.address AS supplier_address, s.npwp AS supplier_npwp,
                       po.po_number, gr.gr_number, u.full_name AS creator_name
                FROM supplier_invoices si
                JOIN suppliers s ON si.supplier_id = s.id
                LEFT JOIN purchase_orders po ON si.purchase_order_id = po.id
                LEFT JOIN goods_receipts gr ON si.goods_receipt_id = gr.id
                LEFT JOIN users u ON si.created_by = u.id
                WHERE si.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $doc['title'] = 'FAKTUR PEMASOK';
            $doc['subtitle'] = 'Supplier Invoice';
            $doc['number'] = $row['invoice_number'];
            $doc['date'] = $row['invoice_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Pemasok', 'value' => $row['supplier_name']],
                ['label' => 'No. Faktur Pemasok', 'value' => $row['supplier_invoice_number'] ?: '-'],
                ['label' => 'Ref. PO / GR', 'value' => ($row['po_number'] ?: '-') . ' / ' . ($row['gr_number'] ?: '-')],
                ['label' => 'Jatuh Tempo', 'value' => formatDate($row['due_date'])],
                ['label' => 'No. Faktur Pajak', 'value' => $row['tax_invoice_number'] ?: '-'],
            ];
            $doc['columns'] = [['label' => 'Uraian', 'width' => '70%'], ['label' => 'Jumlah', 'align' => 'right', 'width' => '30%']];
            $doc['rows'][] = ['Nilai tagihan pemasok (subtotal)', $money($row['subtotal'])];
            if ((float)$row['tax_amount'] > 0) $doc['rows'][] = ['PPN', $money($row['tax_amount'])];
            if ($row['discrepancy_reason']) $doc['rows'][] = ['Catatan selisih: ' . $row['discrepancy_reason'], ''];
            $doc['totals'] = [
                ['label' => 'Total Faktur', 'value' => $money($row['total_amount']), 'strong' => true],
                ['label' => 'Sudah Dibayar', 'value' => $money($row['paid_amount'])],
                ['label' => 'Sisa Utang', 'value' => $money($row['balance']), 'strong' => true],
            ];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $match = docPdfFetchOne($db, 'SELECT verified_by, verified_at, match_status FROM three_way_matches
                WHERE supplier_invoice_id = :id ORDER BY id DESC LIMIT 1', [':id' => $id]);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at']),
                docPdfSigner('Verifikasi Tiga Dokumen', docPdfUser($db, $match['verified_by'] ?? null),
                    $auth && !empty($match['verified_at']) && $match['match_status'] === 'matched', $match['verified_at'] ?? null),
                docPdfSignerFromApproval('Disetujui Oleh', docPdfApproval($db, 'supplier_invoice', $id), $auth),
            ];
            break;
        }

        case 'supplier_payment': {
            $row = docPdfFetchOne($db, "
                SELECT sp.*, s.name AS supplier_name, u.full_name AS creator_name
                FROM supplier_payments sp
                JOIN suppliers s ON sp.supplier_id = s.id
                LEFT JOIN users u ON sp.created_by = u.id
                WHERE sp.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $allocs = docPdfFetchAll($db, "
                SELECT spa.*, si.invoice_number, si.total_amount, si.balance
                FROM supplier_payment_allocations spa
                JOIN supplier_invoices si ON spa.supplier_invoice_id = si.id
                WHERE spa.supplier_payment_id = :id ORDER BY spa.id
            ", [':id' => $id]);
            $doc['title'] = 'BUKTI PENGELUARAN KAS';
            $doc['subtitle'] = 'Supplier Payment';
            $doc['number'] = $row['payment_number'];
            $doc['date'] = $row['payment_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Dibayarkan Kepada', 'value' => $row['supplier_name']],
                ['label' => 'Metode', 'value' => strtoupper($row['payment_method'] ?: '-')],
                ['label' => 'Bank / Referensi', 'value' => trim(($row['bank_name'] ?: '-') . ' / ' . ($row['bank_ref'] ?: '-'))],
                ['label' => 'Jumlah', 'value' => $money($row['amount'])],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '6%'],
                ['label' => 'No. Faktur Pemasok', 'width' => '40%'],
                ['label' => 'Total Faktur', 'align' => 'right', 'width' => '18%'],
                ['label' => 'Sisa', 'align' => 'right', 'width' => '18%'],
                ['label' => 'Dialokasikan', 'align' => 'right', 'width' => '18%'],
            ];
            $n = 0;
            foreach ($allocs as $al) {
                $doc['rows'][] = [++$n, $al['invoice_number'], $money($al['total_amount']), $money($al['balance']), $money($al['allocated_amount'])];
            }
            $doc['totals'] = [['label' => 'Total Pengeluaran Kas', 'value' => $money($row['amount']), 'strong' => true]];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at']),
                docPdfSignerFromApproval('Persetujuan Permintaan Bayar', !empty($row['payment_request_id'])
                    ? docPdfApproval($db, 'payment_request', (int)$row['payment_request_id']) : null, $auth),
            ];
            break;
        }

        case 'debit_memo': {
            $row = docPdfFetchOne($db, "
                SELECT dm.*, s.name AS supplier_name, si.invoice_number, gr.gr_number, u.full_name AS creator_name
                FROM debit_memos dm
                JOIN suppliers s ON dm.supplier_id = s.id
                LEFT JOIN supplier_invoices si ON dm.supplier_invoice_id = si.id
                LEFT JOIN goods_receipts gr ON dm.goods_receipt_id = gr.id
                LEFT JOIN users u ON dm.created_by = u.id
                WHERE dm.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $doc['title'] = 'NOTA DEBIT';
            $doc['subtitle'] = 'Debit Memo';
            $doc['number'] = $row['memo_number'];
            $doc['date'] = $row['memo_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Pemasok', 'value' => $row['supplier_name']],
                ['label' => 'Faktur Terkait', 'value' => $row['invoice_number'] ?: '-'],
                ['label' => 'Penerimaan Barang', 'value' => $row['gr_number'] ?: '-'],
                ['label' => 'Alasan', 'value' => $row['reason'] ?: '-'],
            ];
            $doc['columns'] = [['label' => 'Uraian', 'width' => '70%'], ['label' => 'Nilai Debit', 'align' => 'right', 'width' => '30%']];
            $doc['rows'][] = ['Retur / koreksi pembelian: ' . ($row['reason'] ?: '-'), $money($row['amount'])];
            $doc['totals'] = [['label' => 'Total Nota Debit', 'value' => $money($row['amount']), 'strong' => true]];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at']),
                docPdfSigner('Disetujui Oleh', docPdfUser($db, $row['approved_by']), $auth && !empty($row['approved_at']), $row['approved_at']),
                docPdfSigner('Diposting Oleh', docPdfUser($db, $row['posted_by']), $row['status'] === 'applied' && !empty($row['posted_at']), $row['posted_at']),
            ];
            break;
        }

        case 'production_order': {
            $row = docPdfFetchOne($db, "
                SELECT pdo.*, i.code AS product_code, i.name AS product_name, un.name AS unit_name,
                       m.code AS machine_code, m.name AS machine_name,
                       wm.name AS wh_material_name, wo.name AS wh_output_name,
                       u.full_name AS creator_name
                FROM production_orders pdo
                JOIN items i ON pdo.product_item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                LEFT JOIN machines m ON pdo.machine_id = m.id
                LEFT JOIN warehouses wm ON pdo.warehouse_material_id = wm.id
                LEFT JOIN warehouses wo ON pdo.warehouse_output_id = wo.id
                LEFT JOIN users u ON pdo.created_by = u.id
                WHERE pdo.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $mats = docPdfFetchAll($db, "
                SELECT pm.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name
                FROM production_materials pm
                JOIN items i ON pm.item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                WHERE pm.production_order_id = :id ORDER BY pm.id
            ", [':id' => $id]);
            $doc['title'] = 'SURAT PERINTAH KERJA';
            $doc['subtitle'] = 'Production Order (SPK)';
            $doc['number'] = $row['po_number'];
            $doc['date'] = $row['planned_start'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Produk', 'value' => $row['product_name'] . ' (' . $row['product_code'] . ')'],
                ['label' => 'Target Produksi', 'value' => $qty($row['target_qty']) . ' ' . ($row['unit_name'] ?: '')],
                ['label' => 'Realisasi / Scrap', 'value' => $qty($row['actual_qty']) . ' / ' . $qty($row['scrap_qty']) . ' ' . ($row['unit_name'] ?: '')],
                ['label' => 'Jadwal Produksi', 'value' => formatDate($row['planned_start']) . ' s/d ' . formatDate($row['planned_end'])],
                ['label' => 'Shift', 'value' => $row['shift'] ?: '-'],
                ['label' => 'Mesin / Lini', 'value' => trim(($row['machine_code'] ?: '-') . ' - ' . ($row['machine_name'] ?: ''))],
                ['label' => 'Gudang Bahan', 'value' => $row['wh_material_name'] ?: '-'],
                ['label' => 'Gudang Hasil', 'value' => $row['wh_output_name'] ?: '-'],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '6%'],
                ['label' => 'Kode', 'width' => '14%'],
                ['label' => 'Bahan / Kemasan', 'width' => '40%'],
                ['label' => 'Kebutuhan', 'align' => 'right', 'width' => '13%'],
                ['label' => 'Realisasi', 'align' => 'right', 'width' => '13%'],
                ['label' => 'Satuan', 'width' => '14%'],
            ];
            $n = 0;
            foreach ($mats as $mt) {
                $doc['rows'][] = [++$n, $mt['item_code'], $mt['item_name'], $qty($mt['qty_planned']), $qty($mt['qty_actual']), $mt['unit_name'] ?: '-'];
            }
            $doc['notes'] = trim(($row['instructions'] ?: '') . ($row['notes'] ? ' | ' . $row['notes'] : ''));
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at']),
                docPdfSignerFromApproval('Disetujui Oleh', docPdfApproval($db, 'production_order', $id), $auth),
            ];
            break;
        }

        case 'material_requisition': {
            $row = docPdfFetchOne($db, "
                SELECT mr.*, pdo.po_number, pdo.target_qty, i.name AS product_name, w.name AS warehouse_name,
                       ru.full_name AS requester_name, au.full_name AS approver_name
                FROM material_requisitions mr
                JOIN production_orders pdo ON mr.production_order_id = pdo.id
                JOIN items i ON pdo.product_item_id = i.id
                LEFT JOIN warehouses w ON mr.warehouse_id = w.id
                LEFT JOIN users ru ON mr.requested_by = ru.id
                LEFT JOIN users au ON mr.approved_by = au.id
                WHERE mr.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $items = docPdfFetchAll($db, "
                SELECT mri.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name
                FROM material_requisition_items mri
                JOIN items i ON mri.item_id = i.id
                LEFT JOIN units un ON mri.unit_id = un.id
                WHERE mri.material_requisition_id = :id ORDER BY mri.id
            ", [':id' => $id]);
            $doc['title'] = 'MATERIAL REQUISITION';
            $doc['subtitle'] = 'Permintaan Bahan Baku Produksi';
            $doc['number'] = $row['requisition_number'];
            $doc['date'] = $row['request_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Ref. SPK', 'value' => $row['po_number']],
                ['label' => 'Produk', 'value' => $row['product_name']],
                ['label' => 'Gudang Asal', 'value' => $row['warehouse_name'] ?: '-'],
                ['label' => 'Diminta Oleh', 'value' => $row['requester_name'] ?: '-'],
                ['label' => 'Disetujui Oleh', 'value' => $row['approver_name'] ?: 'Belum disetujui'],
                ['label' => 'Waktu Persetujuan', 'value' => $row['approved_at'] ? formatDateTime($row['approved_at']) : '-'],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '6%'],
                ['label' => 'Kode', 'width' => '14%'],
                ['label' => 'Bahan / Kemasan', 'width' => '40%'],
                ['label' => 'Diminta', 'align' => 'right', 'width' => '13%'],
                ['label' => 'Dikeluarkan', 'align' => 'right', 'width' => '13%'],
                ['label' => 'Satuan', 'width' => '14%'],
            ];
            $n = 0;
            foreach ($items as $it) {
                $doc['rows'][] = [++$n, $it['item_code'], $it['item_name'], $qty($it['qty_requested']), $qty($it['qty_issued']), $it['unit_name'] ?: '-'];
            }
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Diminta Oleh', docPdfUser($db, $row['requested_by']), $auth, $row['created_at']),
                docPdfSigner('Disetujui Oleh', docPdfUser($db, $row['approved_by']), $auth && !empty($row['approved_at']), $row['approved_at']),
            ];
            break;
        }

        case 'material_issue': {
            $row = docPdfFetchOne($db, "
                SELECT mi.*, pdo.po_number, pdo.product_item_id, i.name AS product_name, w.name AS warehouse_name,
                       u.full_name AS creator_name
                FROM material_issues mi
                JOIN production_orders pdo ON mi.production_order_id = pdo.id
                JOIN items i ON pdo.product_item_id = i.id
                LEFT JOIN warehouses w ON mi.warehouse_id = w.id
                LEFT JOIN users u ON mi.created_by = u.id
                WHERE mi.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $items = docPdfFetchAll($db, "
                SELECT mii.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name, i.cost_price
                FROM material_issue_items mii
                JOIN items i ON mii.item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                WHERE mii.material_issue_id = :id ORDER BY mii.id
            ", [':id' => $id]);
            $doc['title'] = 'BUKTI PENGELUARAN BAHAN BAKU';
            $doc['subtitle'] = 'Material Issue';
            $doc['number'] = $row['issue_number'];
            $doc['date'] = $row['issue_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Ref. SPK', 'value' => $row['po_number']],
                ['label' => 'Produk', 'value' => $row['product_name']],
                ['label' => 'Gudang Asal', 'value' => $row['warehouse_name'] ?: '-'],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '5%'],
                ['label' => 'Kode', 'width' => '12%'],
                ['label' => 'Bahan / Kemasan', 'width' => '33%'],
                ['label' => 'Batch / Lot (FEFO)', 'width' => '20%'],
                ['label' => 'Qty', 'align' => 'right', 'width' => '10%'],
                ['label' => 'Satuan', 'width' => '9%'],
                ['label' => 'Nilai', 'align' => 'right', 'width' => '11%'],
            ];
            $n = 0;
            $total = 0;
            foreach ($items as $it) {
                $val = (float)$it['qty'] * (float)$it['cost_price'];
                $total += $val;
                $doc['rows'][] = [++$n, $it['item_code'], $it['item_name'], $it['lot_batch'] ?: '-', $qty($it['qty']), $it['unit_name'] ?: '-', $money($val)];
            }
            $doc['totals'] = [['label' => 'Total Nilai Bahan', 'value' => $money($total), 'strong' => true]];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at']),
            ];
            break;
        }

        case 'production_output': {
            $row = docPdfFetchOne($db, "
                SELECT po.*, pdo.po_number, pdo.target_qty, i.name AS product_name, i.code AS product_code,
                       un.name AS unit_name, w.name AS warehouse_name, m.name AS machine_name, u.full_name AS creator_name
                FROM production_outputs po
                JOIN production_orders pdo ON po.production_order_id = pdo.id
                JOIN items i ON pdo.product_item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                LEFT JOIN warehouses w ON po.warehouse_id = w.id
                LEFT JOIN machines m ON po.machine_id = m.id
                LEFT JOIN users u ON po.created_by = u.id
                WHERE po.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $doc['title'] = 'REALISASI PRODUKSI';
            $doc['subtitle'] = 'Production Output';
            $doc['number'] = $row['batch_number'] ?: ('OUT-' . $row['id']);
            $doc['date'] = $row['output_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Ref. SPK', 'value' => $row['po_number']],
                ['label' => 'Produk', 'value' => $row['product_name'] . ' (' . $row['product_code'] . ')'],
                ['label' => 'Batch', 'value' => $row['batch_number'] ?: '-'],
                ['label' => 'Kedaluwarsa', 'value' => formatDate($row['expiry_date'])],
                ['label' => 'Gudang Hasil', 'value' => $row['warehouse_name'] ?: '-'],
                ['label' => 'Mesin', 'value' => $row['machine_name'] ?: '-'],
            ];
            $doc['columns'] = [['label' => 'Uraian Hasil Produksi', 'width' => '60%'], ['label' => 'Kuantitas', 'align' => 'right', 'width' => '25%'], ['label' => 'Satuan', 'width' => '15%']];
            $doc['rows'] = [
                ['Good Output (lulus proses)', $qty($row['qty_good']), $row['unit_name'] ?: '-'],
                ['Rework (perlu pengerjaan ulang)', $qty($row['qty_rework']), $row['unit_name'] ?: '-'],
                ['Scrap (afkir)', $qty($row['qty_scrap']), $row['unit_name'] ?: '-'],
                ['Jam Tenaga Kerja', $qty($row['labor_hours']), 'Jam'],
                ['Jam Mesin', $qty($row['machine_hours']), 'Jam'],
            ];
            $doc['totals'] = [['label' => 'Total Good Output', 'value' => $qty($row['qty_good']) . ' ' . ($row['unit_name'] ?: ''), 'strong' => true]];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $qc = docPdfFetchOne($db, "SELECT inspector_id, result, inspection_date FROM qc_inspections
                WHERE id = :qc AND ref_type = 'production' AND ref_id = :order_id",
                [':qc' => $row['qc_inspection_id'], ':order_id' => $row['production_order_id']]);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at']),
                docPdfSigner('Inspektur QC', docPdfUser($db, $qc['inspector_id'] ?? null), $auth && ($qc['result'] ?? '') === 'pass', $qc['inspection_date'] ?? null),
            ];
            break;
        }

        case 'move_ticket': {
            $row = docPdfFetchOne($db, "
                SELECT mt.*, pdo.po_number, i.name AS product_name,
                       tu.full_name AS transfer_name, ru.full_name AS receiver_name
                FROM move_tickets mt
                JOIN production_orders pdo ON mt.production_order_id = pdo.id
                JOIN items i ON pdo.product_item_id = i.id
                LEFT JOIN users tu ON mt.transferred_by = tu.id
                LEFT JOIN users ru ON mt.received_by = ru.id
                WHERE mt.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $doc['title'] = 'MOVE TICKET';
            $doc['subtitle'] = 'Tiket Pemindahan Antar Stasiun';
            $doc['number'] = $row['ticket_number'];
            $doc['date'] = $row['move_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Ref. SPK', 'value' => $row['po_number']],
                ['label' => 'Produk', 'value' => $row['product_name']],
                ['label' => 'Stasiun Asal', 'value' => $row['from_station']],
                ['label' => 'Stasiun Tujuan', 'value' => $row['to_station']],
                ['label' => 'Waktu Pindah', 'value' => formatDateTime($row['move_date'])],
            ];
            $doc['columns'] = [['label' => 'Uraian', 'width' => '60%'], ['label' => 'Kuantitas', 'align' => 'right', 'width' => '25%'], ['label' => 'Satuan', 'width' => '15%']];
            $doc['rows'] = [['Pemindahan ' . $row['from_station'] . ' → ' . $row['to_station'], $qty($row['qty_moved']), 'unit']];
            $doc['notes'] = $row['notes'];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dipindahkan Oleh', docPdfUser($db, $row['transferred_by']), $auth, $row['move_date']),
                docPdfSigner('Penerima Tercatat', docPdfUser($db, $row['received_by']), false),
            ];
            break;
        }

        case 'qc_inspection': {
            $row = docPdfFetchOne($db, "
                SELECT qc.*, pdo.po_number, i.name AS product_name, i.code AS product_code,
                       ins.full_name AS inspector_name, insr.role_name AS inspector_role
                FROM qc_inspections qc
                LEFT JOIN production_orders pdo ON (qc.ref_type = 'production' AND qc.ref_id = pdo.id)
                LEFT JOIN items i ON pdo.product_item_id = i.id
                LEFT JOIN users ins ON qc.inspector_id = ins.id
                LEFT JOIN roles insr ON ins.role_id = insr.id
                WHERE qc.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $doc['title'] = 'LAPORAN PEMERIKSAAN MUTU';
            $doc['subtitle'] = $row['result'] === 'pass' ? 'Quality Control Report / Sertifikat Rilis' : 'Quality Control Report';
            $doc['number'] = $row['inspection_number'];
            $doc['date'] = $row['inspection_date'];
            $doc['status'] = $row['result'];
            $doc['meta'] = [
                ['label' => 'Ref. Produksi', 'value' => ($row['ref_type'] === 'production' ? ($row['po_number'] ?: '-') : strtoupper($row['ref_type']) . ' #' . $row['ref_id'])],
                ['label' => 'Produk', 'value' => $row['product_name'] ?: '-'],
                ['label' => 'Inspector', 'value' => ($row['inspector_name'] ?: '-') . ($row['inspector_role'] ? ' (' . $row['inspector_role'] . ')' : '')],
                ['label' => 'Tanggal Uji', 'value' => formatDate($row['inspection_date'])],
            ];
            $doc['columns'] = [['label' => 'Parameter / Temuan Pemeriksaan', 'width' => '60%'], ['label' => 'Hasil', 'width' => '40%']];
            $doc['rows'] = [
                ['Parameter Uji', $row['parameters'] ?: '-'],
                ['Temuan Analisis Lab', $row['findings'] ?: '-'],
                ['Catatan / Rekomendasi', $row['notes'] ?: '-'],
            ];
            $doc['extra_sections'][] = [
                'title' => 'KEPUTUSAN HASIL UJI',
                'html' => '<div style="padding:10px 12px;border:1px solid #cbd5e1;border-radius:4px;font-weight:800;font-size:13px;">' . e(docPdfStatusLabel($row['result'])) . '</div>',
            ];
            $auth = docPdfIsAuthorized($row['result']);
            $doc['signatures'] = [
                docPdfSigner('Inspektur QC', docPdfUser($db, $row['inspector_id']), $auth, $row['inspection_date']),
            ];
            break;
        }

        case 'production_hpp': {
            $row = docPdfFetchOne($db, "
                SELECT pdo.*, i.name AS product_name, i.code AS product_code, un.name AS unit_name, u.full_name AS creator_name
                FROM production_orders pdo
                JOIN items i ON pdo.product_item_id = i.id
                LEFT JOIN units un ON i.unit_id = un.id
                LEFT JOIN users u ON pdo.created_by = u.id
                WHERE pdo.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $costs = docPdfFetchAll($db, "SELECT * FROM production_costs WHERE production_order_id = :id ORDER BY id", [':id' => $id]);
            $matCost = (float)docPdfFetchOne($db, "
                SELECT COALESCE(SUM(mii.qty * COALESCE(i.cost_price, 0)), 0) AS total
                FROM material_issue_items mii
                JOIN material_issues mi ON mii.material_issue_id = mi.id
                JOIN items i ON mii.item_id = i.id
                WHERE mi.production_order_id = :id AND mi.status <> 'cancelled'
            ", [':id' => $id])['total'];
            $doc['title'] = 'LAPORAN HARGA POKOK PRODUKSI';
            $doc['subtitle'] = 'HPP / Cost of Goods Manufactured';
            $doc['number'] = 'HPP-' . $row['po_number'];
            $doc['date'] = $row['actual_end'] ?: $row['planned_end'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Ref. SPK', 'value' => $row['po_number']],
                ['label' => 'Produk', 'value' => $row['product_name'] . ' (' . $row['product_code'] . ')'],
                ['label' => 'Target / Realisasi', 'value' => $qty($row['target_qty']) . ' / ' . $qty($row['actual_qty']) . ' ' . ($row['unit_name'] ?: '')],
                ['label' => 'Scrap', 'value' => $qty($row['scrap_qty']) . ' ' . ($row['unit_name'] ?: '')],
            ];
            $doc['columns'] = [['label' => 'No', 'align' => 'center', 'width' => '6%'], ['label' => 'Komponen Biaya', 'width' => '46%'], ['label' => 'Keterangan', 'width' => '30%'], ['label' => 'Jumlah', 'align' => 'right', 'width' => '18%']];
            $doc['rows'][] = [1, 'Bahan Baku (Material Issue)', 'Pemakaian bahan aktual', $money($matCost)];
            $n = 1;
            $total = $matCost;
            $labels = ['labor' => 'Tenaga Kerja Langsung', 'overhead' => 'Overhead Pabrik (BOP)', 'other' => 'Biaya Lain-lain'];
            foreach ($costs as $c) {
                $n++;
                $total += (float)$c['amount'];
                $doc['rows'][] = [$n, $labels[$c['cost_type']] ?? ucfirst($c['cost_type']), $c['description'] ?: '-', $money($c['amount'])];
            }
            $perUnit = ((float)$row['actual_qty'] > 0) ? $total / (float)$row['actual_qty'] : 0;
            $doc['totals'] = [
                ['label' => 'Total HPP Produksi', 'value' => $money($total), 'strong' => true],
                ['label' => 'HPP per Unit', 'value' => $money($perUnit), 'strong' => true],
            ];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Pembuat SPK', docPdfUser($db, $row['created_by']), false, $row['created_at']),
                docPdfSignerFromApproval('Persetujuan HPP', docPdfApproval($db, 'production_hpp', $id), $auth),
            ];
            break;
        }

        case 'leave_overtime': {
            $row = docPdfFetchOne($db, "
                SELECT lor.*, emp.code AS employee_code, emp.full_name AS employee_name,
                       d.name AS department_name, pos.name AS position_name,
                       u.full_name AS creator_name, hr.full_name AS hr_name, dcid.full_name AS decider_name
                FROM leave_overtime_requests lor
                JOIN employees emp ON lor.employee_id = emp.id
                LEFT JOIN departments d ON emp.department_id = d.id
                LEFT JOIN positions pos ON emp.position_id = pos.id
                LEFT JOIN users u ON lor.created_by = u.id
                LEFT JOIN users hr ON lor.hr_verified_by = hr.id
                LEFT JOIN users dcid ON lor.decided_by = dcid.id
                WHERE lor.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $doc['title'] = strtoupper($row['request_type'] === 'overtime' ? 'SURAT PENGAJUAN LEMBUR' : 'SURAT PENGAJUAN CUTI / IZIN');
            $doc['subtitle'] = 'Human Capital Request';
            $doc['number'] = $row['request_number'];
            $doc['date'] = $row['start_date'];
            $doc['status'] = $row['status'];
            $doc['employee_id'] = (int)$row['employee_id'];
            $doc['meta'] = [
                ['label' => 'Nama Karyawan', 'value' => $row['employee_name'] . ' (' . $row['employee_code'] . ')'],
                ['label' => 'Departemen / Jabatan', 'value' => trim(($row['department_name'] ?: '-') . ' / ' . ($row['position_name'] ?: '-'))],
                ['label' => 'Jenis Pengajuan', 'value' => strtoupper($row['request_type']) . ((int)$row['is_paid'] === 1 ? ' (Dibayar)' : ' (Tidak Dibayar)')],
                ['label' => 'Periode', 'value' => formatDate($row['start_date']) . ' s/d ' . formatDate($row['end_date'])],
                ['label' => 'Jumlah Jam', 'value' => $qty($row['hours']) . ' jam'],
                ['label' => 'Alasan', 'value' => $row['reason'] ?: '-'],
            ];
            $doc['columns'] = [['label' => 'Uraian', 'width' => '60%'], ['label' => 'Keterangan', 'width' => '40%']];
            $doc['rows'] = [
                ['Status Pengajuan', docPdfStatusLabel($row['status'])],
                ['Verifikasi HRD', $row['hr_name'] ? ($row['hr_name'] . ' · ' . formatDateTime($row['hr_verified_at'])) : 'Belum diverifikasi'],
                ['Keputusan Atasan', $row['decider_name'] ? ($row['decider_name'] . ' · ' . formatDateTime($row['decided_at'])) : 'Menunggu keputusan'],
                ['Catatan Keputusan', $row['decision_notes'] ?: '-'],
            ];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, $row['created_at']),
                docPdfSigner('Verifikasi HR', docPdfUser($db, $row['hr_verified_by']), $auth && !empty($row['hr_verified_at']), $row['hr_verified_at']),
                docPdfSigner('Keputusan Oleh', docPdfUser($db, $row['decided_by']), $auth && !empty($row['decided_at']), $row['decided_at']),
            ];
            break;
        }

        case 'payroll_period': {
            $row = docPdfFetchOne($db, "
                SELECT pp.*, u.full_name AS creator_name
                FROM payroll_periods pp LEFT JOIN users u ON pp.created_by = u.id
                WHERE pp.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $records = docPdfFetchAll($db, "
                SELECT pr.*, emp.code AS employee_code, emp.full_name AS employee_name,
                       d.name AS department_name, pos.name AS position_name
                FROM payroll_records pr
                JOIN employees emp ON pr.employee_id = emp.id
                LEFT JOIN departments d ON emp.department_id = d.id
                LEFT JOIN positions pos ON emp.position_id = pos.id
                WHERE pr.payroll_period_id = :id ORDER BY emp.full_name
            ", [':id' => $id]);
            $doc['title'] = 'REKAP PENGGAJIAN';
            $doc['subtitle'] = 'Payroll Summary';
            $doc['number'] = $row['period_code'];
            $doc['date'] = $row['end_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Periode', 'value' => $row['period_code'] . ' (' . $row['period_month'] . '/' . $row['period_year'] . ')'],
                ['label' => 'Rentang Tanggal', 'value' => formatDate($row['start_date']) . ' s/d ' . formatDate($row['end_date'])],
                ['label' => 'Jumlah Karyawan', 'value' => (string)count($records)],
                ['label' => 'Catatan', 'value' => $row['notes'] ?: '-'],
            ];
            $doc['columns'] = [
                ['label' => 'No', 'align' => 'center', 'width' => '5%'],
                ['label' => 'NIK', 'width' => '10%'],
                ['label' => 'Nama Karyawan', 'width' => '28%'],
                ['label' => 'Departemen', 'width' => '18%'],
                ['label' => 'Gaji Pokok', 'align' => 'right', 'width' => '13%'],
                ['label' => 'Penghasilan', 'align' => 'right', 'width' => '13%'],
                ['label' => 'Potongan', 'align' => 'right', 'width' => '13%'],
            ];
            $n = 0;
            $sumNet = 0;
            $sumEarn = 0;
            $sumDed = 0;
            foreach ($records as $r) {
                $sumEarn += (float)$r['total_earnings'];
                $sumDed += (float)$r['total_deductions'];
                $sumNet += (float)$r['net_salary'];
                $doc['rows'][] = [++$n, $r['employee_code'], $r['employee_name'], $r['department_name'] ?: '-', $money($r['base_salary']), $money($r['total_earnings']), $money($r['total_deductions'])];
            }
            $doc['totals'] = [
                ['label' => 'Total Penghasilan', 'value' => $money($sumEarn)],
                ['label' => 'Total Potongan', 'value' => $money($sumDed)],
                ['label' => 'Total Gaji Bersih (Take Home Pay)', 'value' => $money($sumNet), 'strong' => true],
            ];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = array_merge([
                docPdfSigner('Pembuat Periode', docPdfUser($db, $row['created_by']), false, $row['created_at']),
            ], docPdfPayrollSigners($db, $id, $auth));
            break;
        }

        case 'payroll_record':
        case 'payslip': {
            $row = docPdfFetchOne($db, "
                SELECT ps.*, pr.id AS payroll_record_id, pr.base_salary, pr.total_earnings, pr.total_deductions, pr.net_salary,
                       pr.days_present, pr.days_alpha, pr.approved_overtime_hours,
                       emp.code AS employee_code, emp.full_name AS employee_name, emp.bank_name, emp.bank_account,
                       d.name AS department_name, pos.name AS position_name,
                       pp.period_code, pp.start_date, pp.end_date, pp.status AS period_status
                FROM payroll_records pr
                LEFT JOIN payslips ps ON ps.payroll_record_id = pr.id
                    AND ps.employee_id = pr.employee_id AND ps.payroll_period_id = pr.payroll_period_id
                JOIN employees emp ON pr.employee_id = emp.id
                LEFT JOIN departments d ON emp.department_id = d.id
                LEFT JOIN positions pos ON emp.position_id = pos.id
                JOIN payroll_periods pp ON pr.payroll_period_id = pp.id
                WHERE " . ($type === 'payroll_record' ? 'pr.id' : 'ps.id') . " = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $comps = docPdfFetchAll($db, "
                SELECT prc.component_type, prc.amount, pc.name
                FROM payroll_record_components prc
                JOIN payroll_components pc ON prc.payroll_component_id = pc.id
                WHERE prc.payroll_record_id = :id ORDER BY pc.sort_order, pc.id
            ", [':id' => (int)$row['payroll_record_id']]);
            $doc['title'] = 'SLIP GAJI';
            $doc['subtitle'] = 'Payslip - Rahasia';
            $doc['number'] = $row['slip_number'] ?? ('PAYREC-' . $row['payroll_record_id']);
            $doc['date'] = $row['end_date'];
            $doc['status'] = $row['period_status'];
            $doc['employee_id'] = (int)$row['employee_id'];
            $doc['meta'][] = ['label' => 'Status Periode', 'value' => (string)$row['period_status']];
            $doc['meta'] = [
                ['label' => 'Nama Karyawan', 'value' => $row['employee_name'] . ' (' . $row['employee_code'] . ')'],
                ['label' => 'Departemen / Jabatan', 'value' => trim(($row['department_name'] ?: '-') . ' / ' . ($row['position_name'] ?: '-'))],
                ['label' => 'Periode Penggajian', 'value' => $row['period_code'] . ' (' . formatDate($row['start_date']) . ' - ' . formatDate($row['end_date']) . ')'],
                ['label' => 'Rekening Bank', 'value' => trim(($row['bank_name'] ?: '-') . ' / ' . ($row['bank_account'] ?: '-'))],
                ['label' => 'Kehadiran', 'value' => $qty($row['days_present']) . ' hari (alpha ' . $qty($row['days_alpha']) . ')'],
                ['label' => 'Lembur Disetujui', 'value' => $qty($row['approved_overtime_hours']) . ' jam'],
            ];
            $doc['columns'] = [['label' => 'Komponen Penghasilan', 'width' => '50%'], ['label' => 'Jumlah', 'align' => 'right', 'width' => '30%'], ['label' => 'Komponen Potongan', 'width' => '20%']];
            $earnings = [];
            $deductions = [];
            foreach ($comps as $c) {
                if ($c['component_type'] === 'penghasilan') $earnings[] = $c;
                elseif ($c['component_type'] === 'potongan') $deductions[] = $c;
            }
            $maxRows = max(count($earnings), count($deductions), 1);
            for ($i = 0; $i < $maxRows; $i++) {
                $e = $earnings[$i] ?? null;
                $d = $deductions[$i] ?? null;
                $doc['rows'][] = [
                    $e ? $e['name'] : '',
                    $e ? $money($e['amount']) : '',
                    $d ? ($d['name'] . ' — ' . $money($d['amount'])) : '',
                ];
            }
            $doc['rows'][] = ['Gaji Pokok', $money($row['base_salary']), ''];
            $doc['totals'] = [
                ['label' => 'Total Penghasilan', 'value' => $money($row['total_earnings'])],
                ['label' => 'Total Potongan', 'value' => $money($row['total_deductions'])],
                ['label' => 'GAJI BERSIH (TAKE HOME PAY)', 'value' => $money($row['net_salary']), 'strong' => true],
            ];
            $auth = docPdfIsAuthorized($row['period_status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by'] ?? null), false, 'Staff Payroll'),
                ...docPdfPayrollSigners($db, (int)$row['payroll_period_id'], $auth),
            ];
            break;
        }

        case 'employee_mutation': {
            $row = docPdfFetchOne($db, "
                SELECT em.*, em.id AS mutation_id, emp.code AS employee_code, emp.full_name AS employee_name,
                       od.name AS old_department, op.name AS old_position,
                       nd.name AS new_department, np.name AS new_position,
                       u.full_name AS creator_name, dcid.full_name AS decider_name
                FROM employee_mutations em
                JOIN employees emp ON em.employee_id = emp.id
                LEFT JOIN departments od ON em.old_department_id = od.id
                LEFT JOIN positions op ON em.old_position_id = op.id
                LEFT JOIN departments nd ON em.new_department_id = nd.id
                LEFT JOIN positions np ON em.new_position_id = np.id
                LEFT JOIN users u ON em.created_by = u.id
                LEFT JOIN users dcid ON em.decided_by = dcid.id
                WHERE em.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $doc['title'] = 'SURAT MUTASI KARYAWAN';
            $doc['subtitle'] = 'Employee Mutation Letter';
            $doc['number'] = $row['sk_number'] ?: ('MUT-' . $row['id']);
            $doc['date'] = $row['effective_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Nama Karyawan', 'value' => $row['employee_name'] . ' (' . $row['employee_code'] . ')'],
                ['label' => 'Jenis Mutasi', 'value' => strtoupper(str_replace('_', ' ', $row['mutation_type']))],
                ['label' => 'Departemen Lama', 'value' => $row['old_department'] ?: '-'],
                ['label' => 'Jabatan Lama', 'value' => $row['old_position'] ?: '-'],
                ['label' => 'Departemen Baru', 'value' => $row['new_department'] ?: '-'],
                ['label' => 'Jabatan Baru', 'value' => $row['new_position'] ?: '-'],
                ['label' => 'Tanggal Efektif', 'value' => formatDate($row['effective_date'])],
                ['label' => 'Alasan', 'value' => $row['reason'] ?: '-'],
            ];
            $doc['columns'] = [['label' => 'Uraian', 'width' => '60%'], ['label' => 'Keterangan', 'width' => '40%']];
            $doc['rows'] = [
                ['Status Surat', docPdfStatusLabel($row['status'])],
                ['Keputusan', $row['decider_name'] ? ($row['decider_name'] . ' · ' . formatDateTime($row['decided_at'])) : 'Menunggu keputusan'],
                ['Catatan Keputusan', $row['decision_notes'] ?: '-'],
            ];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, 'HR / Payroll'),
                docPdfSigner('Keputusan Oleh', docPdfUser($db, $row['decided_by']), $auth && !empty($row['decided_at']), $row['decided_at']),
            ];
            break;
        }

        case 'employee_termination': {
            $row = docPdfFetchOne($db, "
                SELECT et.*, emp.code AS employee_code, emp.full_name AS employee_name,
                       d.name AS department_name, pos.name AS position_name,
                       u.full_name AS creator_name, dcid.full_name AS decider_name
                FROM employee_terminations et
                JOIN employees emp ON et.employee_id = emp.id
                LEFT JOIN departments d ON emp.department_id = d.id
                LEFT JOIN positions pos ON emp.position_id = pos.id
                LEFT JOIN users u ON et.created_by = u.id
                LEFT JOIN users dcid ON et.decided_by = dcid.id
                WHERE et.id = :id
            ", [':id' => $id]);
            if (!$row) return null;
            $doc['title'] = 'SURAT PEMBERHENTIAN / HAK AKHIR';
            $doc['subtitle'] = 'Employee Termination Letter';
            $doc['number'] = $row['letter_number'] ?: ('PHK-' . $row['id']);
            $doc['date'] = $row['letter_date'] ?: $row['effective_date'];
            $doc['status'] = $row['status'];
            $doc['meta'] = [
                ['label' => 'Nama Karyawan', 'value' => $row['employee_name'] . ' (' . $row['employee_code'] . ')'],
                ['label' => 'Departemen / Jabatan', 'value' => trim(($row['department_name'] ?: '-') . ' / ' . ($row['position_name'] ?: '-'))],
                ['label' => 'Jenis Pemberhentian', 'value' => strtoupper(str_replace('_', ' ', $row['termination_type']))],
                ['label' => 'Tanggal Efektif', 'value' => formatDate($row['effective_date'])],
                ['label' => 'Tanggal Clearance', 'value' => formatDate($row['clearance_date'])],
                ['label' => 'Catatan Aset', 'value' => $row['asset_clearance_notes'] ?: '-'],
            ];
            $doc['columns'] = [['label' => 'Komponen Hak Akhir', 'width' => '60%'], ['label' => 'Jumlah', 'align' => 'right', 'width' => '40%']];
            $doc['rows'] = [
                ['Gaji Terakhir', $money($row['last_salary'])],
                ['Uang Pesangon', $money($row['severance_amount'])],
                ['Potongan Kewajiban', $money($row['obligation_deductions'])],
                ['PPh 21', $money($row['pph21_amount'])],
            ];
            $doc['totals'] = [['label' => 'Total Penyelesaian (Net)', 'value' => $money($row['total_settlement']), 'strong' => true]];
            $auth = docPdfIsAuthorized($row['status']);
            $doc['signatures'] = [
                docPdfSigner('Dibuat Oleh', docPdfUser($db, $row['created_by']), $auth, 'HR / Payroll'),
                docPdfSigner('Keputusan Oleh', docPdfUser($db, $row['decided_by']), $auth && !empty($row['decided_at']), $row['decided_at']),
            ];
            break;
        }

        default:
            return null;
    }

    if ($type === 'debit_memo') {
        $ids = array_map(static function ($s) { return (int)($s['actor_id'] ?? 0); }, $doc['signatures']);
        if ($ids[0] > 0 && $ids[0] === $ids[1] && $ids[1] === $ids[2]) {
            $doc['evidence_note'] = 'Catatan historis: akun yang sama tercatat membuat, menyetujui, dan mem-posting nota. Tidak ada bukti persetujuan independen; cetakan ini tidak mengesahkannya.';
            $doc['simulation_ink'] = true;
            $doc['simulation_label'] = 'SIMULASI VISUAL — BUKAN TANDA TANGAN';
            foreach ($doc['signatures'] as &$s) $s['signed'] = false;
            unset($s);
        }
    }
    return docPdfFinalizeEvidence($doc);
}

/**
 * SVG contoh tanda tangan simulasi untuk placeholder yang aktornya belum tercatat.
 */
function docPdfSampleSignatureSvg(int $width = 112, int $height = 30, string $stroke = '#64748b'): string {
    $w = max(60, $width);
    $h = max(20, $height);
    $c = htmlspecialchars($stroke, ENT_QUOTES, 'UTF-8');
    return '<svg class="sig-sample-svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 140 38" aria-label="Tanda tangan contoh simulasi" style="display:block;margin:0 auto;">'
        . '<path d="M12,28 C18,10 28,6 32,20 C35,29 26,32 24,24 C22,15 38,8 46,18 C50,23 48,28 54,23 C60,18 65,14 70,22 C74,28 82,16 92,19 C100,21 112,17 128,16" fill="none" stroke="' . $c . '" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'
        . '<path d="M18,31 C45,27 88,25 124,24" fill="none" stroke="#94a3b8" stroke-width="1.1" stroke-linecap="round"/>'
        . '</svg>';
}

/**
 * Cek apakah nama aktor merupakan pelaku nyata yang tercatat (bukan placeholder kosong).
 */
function docPdfHasRecordedActorName(string $name, int $actorId = 1): bool {
    $n = trim($name);
    if ($n === '' || $actorId <= 0) return false;
    $placeholders = [
        'belum tercatat', 'nama tidak tersedia', '-', 'menunggu persetujuan',
        'menunggu posting', 'finance manager', 'hr & payroll manager',
    ];
    $lower = strtolower($n);
    if (in_array($lower, $placeholders, true)) return false;
    if (strpos($n, '...') !== false) return false;
    return true;
}

/**
 * Render area visual tanda tangan simulasi untuk engine PDF A4.
 * Mempertahankan tampilan otoritatif (termasuk sertifikat QC) dan mengisi
 * placeholder yang kosong dengan tanda tangan simulasi atau contoh.
 */
function docPdfRenderSigArea(array $s, array $doc): string {
    $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    $name = trim((string)($s['name'] ?? ''));
    $actorId = array_key_exists('actor_id', $s) ? (int)$s['actor_id'] : 1;
    $hasActor = docPdfHasRecordedActorName($name, $actorId);

    $html = '<div class="sig-area">';
    if (!empty($s['signed'])) {
        $html .= '<div class="sig-script" aria-label="Tanda visual simulasi, bukan tanda tangan">' . $e($s['name']) . '</div>';
        $html .= '<div class="sig-demo">SIMULASI VISUAL — BUKAN TANDA TANGAN</div>';
    } elseif (!empty($doc['simulation_ink']) && !empty($s['actor_id'])) {
        $html .= '<div class="sig-script" aria-label="Tanda visual simulasi, bukan tanda tangan">' . $e($s['name']) . '</div>';
        $html .= '<div class="sig-demo">REKAMAN AKTOR — SIMULASI, BUKAN PERSETUJUAN INDEPENDEN</div>';
    } elseif ($hasActor) {
        $html .= '<div class="sig-script sig-script-pending" aria-label="Tanda visual simulasi sesuai aktor tercatat">' . $e($name) . '</div>';
        if (!empty($doc['evidence_note'])) {
            $html .= '<div class="sig-demo">REKAMAN AKTOR — SIMULASI, BUKAN PERSETUJUAN INDEPENDEN</div>';
        } elseif (!empty($doc['authorized'])) {
            $html .= '<div class="sig-demo sig-demo-pending">Simulasi — Tercatat</div>';
        } else {
            $html .= '<div class="sig-demo sig-demo-pending">Simulasi — Belum Disahkan</div>';
        }
    } else {
        $html .= docPdfSampleSignatureSvg();
        $html .= '<div class="sig-demo sig-demo-pending">Simulasi — Belum Disahkan</div>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Render kotak tanda tangan simulasi inline untuk template cetak modul (.print-only).
 */
function docPdfModuleSignatureBox(string $actorName, bool $isAuthorized = true, int $height = 70, string $unrecordedLabel = 'Simulasi — Belum Disahkan'): string {
    $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    $name = trim($actorName);
    $hasActor = docPdfHasRecordedActorName($name, 1);
    $h = max(44, $height);

    $html = '<div style="height:' . $h . 'px;display:flex;flex-direction:column;align-items:center;justify-content:center;">';
    if ($hasActor) {
        $inkColor = $isAuthorized ? '#334155' : '#475569';
        $lineColor = $isAuthorized ? '#64748b' : '#94a3b8';
        $labelColor = $isAuthorized ? '#7c2d12' : '#92400e';
        $labelText = $isAuthorized ? 'SIMULASI VISUAL — BUKAN TANDA TANGAN' : $unrecordedLabel;
        $html .= '<div style="font-family:\'Brush Script MT\',\'Segoe Script\',cursive;font-size:21px;color:' . $inkColor . ';line-height:1.05;transform:rotate(-5deg);text-decoration:underline;text-decoration-color:' . $lineColor . ';">' . $e($name) . '</div>';
        $html .= '<div style="font-size:7.5px;color:' . $labelColor . ';letter-spacing:.25px;margin-top:4px;font-weight:700;">' . $e($labelText) . '</div>';
    } else {
        $html .= docPdfSampleSignatureSvg(104, 28, '#64748b');
        $html .= '<div style="font-size:7.5px;color:#92400e;letter-spacing:.2px;margin-top:3px;font-weight:700;">' . $e($unrecordedLabel) . '</div>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Render halaman PDF A4 lengkap (siap print / save as PDF).
 */
function docPdfRender(array $doc, string $backUrl = ''): string {
    $c = docPdfCompany();
    $authorized = !empty($doc['authorized']);
    $statusLabel = docPdfStatusLabel($doc['status'] ?? '');
    $printedAt = function_exists('formatDateTime') ? formatDateTime(date('Y-m-d H:i:s')) : date('d/m/Y H:i');

    $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

    $metaHtml = '';
    foreach ($doc['meta'] as $m) {
        $metaHtml .= '<tr><th>' . $e($m['label']) . '</th><td>: ' . $e($m['value']) . '</td></tr>';
    }

    $headHtml = '';
    foreach ($doc['columns'] as $col) {
        $align = $col['align'] ?? 'left';
        $width = $col['width'] ?? '';
        $headHtml .= '<th style="text-align:' . $e($align) . ';' . ($width ? 'width:' . $e($width) . ';' : '') . '">' . $e($col['label']) . '</th>';
    }

    $bodyHtml = '';
    foreach ($doc['rows'] as $row) {
        $bodyHtml .= '<tr>';
        foreach ($doc['columns'] as $idx => $col) {
            $align = $col['align'] ?? 'left';
            $val = $row[$idx] ?? '';
            $bodyHtml .= '<td style="text-align:' . $e($align) . '">' . $e($val) . '</td>';
        }
        $bodyHtml .= '</tr>';
    }
    if ($bodyHtml === '') {
        $bodyHtml = '<tr><td colspan="' . count($doc['columns']) . '" style="text-align:center;padding:14px;color:#64748b;">Tidak ada rincian.</td></tr>';
    }

    $totalsHtml = '';
    if (!empty($doc['totals'])) {
        $totalsHtml .= '<table class="totals">';
        foreach ($doc['totals'] as $t) {
            $cls = !empty($t['strong']) ? ' class="strong"' : '';
            $totalsHtml .= '<tr' . $cls . '><th>' . $e($t['label']) . '</th><td>' . $e($t['value']) . '</td></tr>';
        }
        $totalsHtml .= '</table>';
    }

    $extraHtml = '';
    foreach ($doc['extra_sections'] ?? [] as $sec) {
        $extraHtml .= '<div class="extra"><div class="extra-title">' . $e($sec['title']) . '</div>' . $sec['html'] . '</div>';
    }

    $sigHtml = '';
    $sigs = array_slice($doc['signatures'], 0, 3);
    $cols = max(1, count($sigs));
    $sigHtml .= '<div class="evidence-heading">Catatan peran dan pelaku tercatat</div><table class="signatures"><tr>';
    foreach ($sigs as $s) {
        $sigHtml .= '<td style="width:' . (100 / $cols) . '%;">';
        $sigHtml .= '<div class="sig-role">' . $e($s['role']) . '</div>';
        $sigHtml .= docPdfRenderSigArea($s, $doc);
        $sigHtml .= '<div class="sig-name">' . $e($s['name']) . '</div>';
        $sigHtml .= '<div class="sig-title">' . $e($s['title']) . '</div>';
        if (!empty($s['at'])) $sigHtml .= '<div class="sig-date">' . $e($s['at']) . '</div>';
        $sigHtml .= '</td>';
    }
    $sigHtml .= '</tr></table>';
    if (!empty($doc['evidence_note'])) $sigHtml .= '<div class="evidence-note">' . $e($doc['evidence_note']) . '</div>';
    if (!empty($doc['simulation_label'])) $sigHtml .= '<div class="simulation-banner">' . $e($doc['simulation_label']) . '</div>';

    $watermark = $authorized ? '' : '<div class="watermark">DRAF</div>';
    $statusClass = $authorized ? 'status-ok' : 'status-draft';
    $notesHtml = !empty($doc['notes']) ? '<div class="notes"><strong>Catatan:</strong> ' . nl2br($e($doc['notes'])) . '</div>' : '';

    return '<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . $e($doc['title'] . ' - ' . $doc['number']) . '</title>
<style>
    @page { size: A4 portrait; margin: 12mm 12mm 14mm 12mm; }
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; }
    body { background: #e8ecf1; font-family: "Segoe UI", Arial, Helvetica, sans-serif; color: #0f172a; font-size: 10.5px; }
    .toolbar { position: sticky; top: 0; z-index: 50; background: #0f172a; color: #fff; padding: 10px 16px; display: flex; gap: 10px; align-items: center; justify-content: space-between; }
    .toolbar .tb-title { font-size: 13px; font-weight: 700; letter-spacing: .3px; }
    .toolbar .tb-actions { display: flex; gap: 8px; }
    .btn { display: inline-block; border: 1px solid transparent; border-radius: 6px; padding: 7px 14px; font-size: 12px; font-weight: 700; cursor: pointer; text-decoration: none; }
    .btn-primary { background: #EE2726; color: #fff; border-color: #EE2726; }
    .btn-light { background: #fff; color: #0f172a; border-color: #cbd5e1; }
    .sheet { position: relative; width: 186mm; min-height: 267mm; margin: 16px auto 40px; background: #fff; padding: 10mm 10mm 8mm; box-shadow: 0 8px 26px rgba(15,23,42,.18); overflow: hidden; }
    .watermark { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; transform: rotate(-32deg); font-size: 92px; font-weight: 900; letter-spacing: 14px; color: rgba(220, 38, 38, .12); z-index: 0; pointer-events: none; }
    .sheet > *:not(.watermark) { position: relative; z-index: 1; }
    .letterhead { display: flex; justify-content: space-between; align-items: flex-start; gap: 18px; border-bottom: 3px solid #EE2726; padding-bottom: 10px; }
    .lh-left { display: flex; gap: 14px; align-items: center; }
    .lh-left img { height: 44px; width: auto; }
    .company-name { font-size: 17px; font-weight: 900; letter-spacing: .4px; color: #0f172a; }
    .company-tag { font-size: 10px; font-weight: 600; color: #b91c1c; text-transform: uppercase; letter-spacing: .6px; }
    .company-addr { font-size: 9.5px; color: #475569; line-height: 1.45; margin-top: 3px; }
    .lh-right { text-align: right; font-size: 9.5px; color: #475569; line-height: 1.5; min-width: 190px; }
    .doc-title-wrap { text-align: center; margin: 14px 0 10px; }
    .doc-title { display: inline-block; font-size: 16px; font-weight: 900; letter-spacing: 1.2px; color: #0f172a; border-bottom: 2px solid #0f172a; padding-bottom: 4px; }
    .doc-subtitle { font-size: 10px; color: #64748b; margin-top: 4px; letter-spacing: .4px; text-transform: uppercase; }
    .top-grid { display: flex; justify-content: space-between; gap: 18px; margin-bottom: 8px; }
    .meta { width: 58%; }
    .meta table { width: 100%; border-collapse: collapse; }
    .meta th { text-align: left; font-weight: 600; color: #64748b; width: 34%; padding: 2.5px 0; vertical-align: top; }
    .meta td { padding: 2.5px 0; color: #0f172a; font-weight: 600; }
    .doc-id { width: 40%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 9px 11px; }
    .doc-id .row { display: flex; justify-content: space-between; gap: 8px; font-size: 10px; padding: 2px 0; }
    .doc-id .row span:first-child { color: #64748b; font-weight: 600; }
    .doc-id .row span:last-child { font-weight: 800; text-align: right; }
    .status-badge { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: 9px; font-weight: 900; letter-spacing: .5px; }
    .status-ok { background: #dcfce7; color: #15803d; }
    .status-draft { background: #fee2e2; color: #b91c1c; }
    table.items { width: 100%; border-collapse: collapse; margin-top: 8px; }
    table.items th { background: #f1f5f9; border: 1px solid #cbd5e1; padding: 6px 7px; font-size: 9.5px; text-transform: uppercase; letter-spacing: .3px; color: #334155; }
    table.items td { border: 1px solid #dbE3ec; padding: 5.5px 7px; font-size: 10px; vertical-align: top; }
    table.items tbody tr:nth-child(even) td { background: #fbfcfe; }
    table.totals { margin-left: auto; margin-top: 8px; border-collapse: collapse; min-width: 58%; }
    table.totals th { text-align: right; font-weight: 600; color: #475569; padding: 4px 10px; border-bottom: 1px solid #e2e8f0; font-size: 10px; }
    table.totals td { text-align: right; font-weight: 700; padding: 4px 0; border-bottom: 1px solid #e2e8f0; font-size: 10.5px; }
    table.totals tr.strong th, table.totals tr.strong td { font-size: 11.5px; font-weight: 900; color: #0f172a; border-bottom: 2px solid #0f172a; }
    .notes { margin-top: 10px; padding: 8px 10px; border-left: 3px solid #cbd5e1; background: #f8fafc; font-size: 9.5px; color: #334155; }
    .extra { margin-top: 10px; }
    .extra-title { font-size: 9.5px; font-weight: 800; letter-spacing: .5px; color: #475569; margin-bottom: 4px; }
    table.signatures { width: 100%; border-collapse: collapse; margin-top: 20px; page-break-inside: avoid; }
    table.signatures td { width: 33.33%; text-align: center; padding: 0 10px; vertical-align: top; }
    .sig-role { font-size: 9.5px; font-weight: 700; color: #475569; text-transform: uppercase; letter-spacing: .4px; }
    .evidence-heading { margin-top: 18px; font-size: 9px; font-weight: 700; color: #334155; }
    .sig-area { height: 58px; display: flex; flex-direction: column; align-items: center; justify-content: center; }
    .sig-script { font-family: "Brush Script MT", "Segoe Script", cursive; font-size: 22px; color: #334155; line-height: 1; transform: rotate(-5deg); text-decoration: underline; text-decoration-color: #64748b; }
    .sig-script-pending { color: #475569; text-decoration-color: #94a3b8; }
    .sig-demo { font-size: 7px; color: #7c2d12; letter-spacing: .25px; margin-top: 4px; font-weight: 700; }
    .sig-demo-pending { color: #92400e; }
    .sig-sample-svg { display: block; margin: 0 auto; }
    .sig-date { font-size: 7.5px; color: #64748b; margin-top: 3px; }
    .evidence-note { margin-top: 8px; padding: 8px; border: 1px solid #b45309; background: #fff7ed; color: #7c2d12; font-size: 9px; }
    .simulation-banner { margin-top: 5px; padding: 5px; border: 1px dashed #b45309; color: #7c2d12; font-weight: 800; text-align: center; font-size: 8px; }
    .sig-name { border-top: 1px solid #0f172a; padding-top: 4px; font-size: 10px; font-weight: 800; }
    .sig-title { font-size: 9px; color: #64748b; margin-top: 1px; }
    .doc-footer { margin-top: 16px; border-top: 1px solid #e2e8f0; padding-top: 6px; display: flex; justify-content: space-between; gap: 12px; font-size: 8px; color: #94a3b8; }
    @media print {
        body { background: #fff; }
        .toolbar, .no-print { display: none !important; }
        .sheet { width: auto; min-height: 0; margin: 0; padding: 0; box-shadow: none; }
    }
</style>
</head>
<body>
<div class="toolbar no-print">
    <div class="tb-title">' . $e($doc['title'] . ' · ' . $doc['number']) . '</div>
    <div class="tb-actions">
        ' . ($backUrl !== '' ? '<a class="btn btn-light" href="' . $e($backUrl) . '">Kembali</a>' : '<button class="btn btn-light" onclick="window.close()">Tutup</button>') . '
        <button class="btn btn-primary" onclick="window.print()">Cetak / Simpan PDF (A4)</button>
    </div>
</div>
<div class="sheet">
    ' . $watermark . '
    <div class="letterhead">
        <div class="lh-left">
            <img src="assets/logo.png" alt="Mayora" onerror="this.onerror=null;this.src=\'img/logo.png\';">
            <div>
                <div class="company-name">' . $e($c['name']) . '</div>
                <div class="company-tag">' . $e($c['tagline']) . '</div>
                <div class="company-addr">' . $e($c['address']) . '<br>' . $e($c['contact']) . '</div>
            </div>
        </div>
        <div class="lh-right">
            ' . $e($c['npwp']) . '<br>' . $e($c['cert']) . '<br>
            <span class="status-badge ' . $statusClass . '">' . $e($statusLabel) . '</span>
        </div>
    </div>

    <div class="doc-title-wrap">
        <div class="doc-title">' . $e($doc['title']) . '</div>
        <div class="doc-subtitle">' . $e($doc['subtitle']) . '</div>
    </div>

    <div class="top-grid">
        <div class="meta"><table>' . $metaHtml . '</table></div>
        <div class="doc-id">
            <div class="row"><span>No. Dokumen</span><span>' . $e($doc['number']) . '</span></div>
            <div class="row"><span>Tanggal</span><span>' . $e(formatDate($doc['date'])) . '</span></div>
            <div class="row"><span>Status</span><span>' . $e($statusLabel) . '</span></div>
            <div class="row"><span>Dicetak</span><span>' . $e($printedAt) . ' WIB</span></div>
        </div>
    </div>

    <table class="items">
        <thead><tr>' . $headHtml . '</tr></thead>
        <tbody>' . $bodyHtml . '</tbody>
    </table>

    ' . $totalsHtml . '
    ' . $notesHtml . '
    ' . $extraHtml . '
    ' . $sigHtml . '

    <div class="doc-footer">
        <div>Dokumen resmi ' . $e($c['name']) . ' — dicetak dari Sistem Informasi Akuntansi.</div>
        <div>Dicetak: ' . $e($printedAt) . ' WIB</div>
    </div>
</div>
<script>
    (function () {
        var params = new URLSearchParams(window.location.search);
        if (params.get("auto") === "1") {
            window.addEventListener("load", function () { setTimeout(function () { window.print(); }, 300); });
        }
    })();
</script>
</body>
</html>';
}

/**
 * Tombol cetak siap pakai untuk halaman detail transaksi.
 */
function docPdfButton(string $type, int $id, string $label = 'Cetak PDF (A4)', string $class = 'btn btn-secondary'): string {
    return '<a class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener" '
        . 'href="index.php?page=documents/pdf&type=' . urlencode($type) . '&id=' . (int)$id . '">'
        . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
}
