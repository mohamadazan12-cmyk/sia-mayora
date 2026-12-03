<?php
/**
 * Modul Pengeluaran: Daftar Faktur Pemasok & Utang Usaha (AP)
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

requireLogin();
enforcePageAccess('expenditure_procurement/invoices');

$pageTitle = 'Faktur Pemasok & Utang Usaha (AP)';
$breadcrumbCategory = 'Pengeluaran';

$db = getDbConnection();
$canCreateInvoice = hasRole([
    'Administrator', 'Supervisor/Manajer', 'Supervisor / Manajer',
    'Finance/Treasury', 'Staff Pembelian', 'admin', 'manager', 'manajer', 'finance', 'purchasing', 'pembelian',
]);

$search = trim($_GET['q'] ?? '');
$status = trim($_GET['status'] ?? '');
$matchFilter = trim($_GET['match'] ?? '');
$pageNo = max(1, (int)($_GET['p'] ?? 1));
$perPage = 15;

$baseJoins = "
    FROM supplier_invoices si
    JOIN suppliers s ON si.supplier_id = s.id
    LEFT JOIN purchase_orders po ON si.purchase_order_id = po.id
    LEFT JOIN goods_receipts gr ON si.goods_receipt_id = gr.id
    LEFT JOIN three_way_matches twm ON si.id = twm.supplier_invoice_id
    LEFT JOIN ap_vouchers apv ON si.id = apv.supplier_invoice_id
    LEFT JOIN (
        SELECT spa.supplier_invoice_id, COALESCE(SUM(spa.allocated_amount), 0) AS real_paid
        FROM supplier_payment_allocations spa
        JOIN supplier_payments sp ON spa.supplier_payment_id = sp.id
        WHERE sp.status <> 'cancelled'
        GROUP BY spa.supplier_invoice_id
    ) sp_agg ON sp_agg.supplier_invoice_id = si.id
    LEFT JOIN (
        SELECT dm.supplier_invoice_id, COALESCE(SUM(dm.amount), 0) AS real_dm
        FROM debit_memos dm
        WHERE dm.status = 'applied' AND dm.supplier_invoice_id IS NOT NULL
        GROUP BY dm.supplier_invoice_id
    ) dm_agg ON dm_agg.supplier_invoice_id = si.id
";

$computedBalExpr = "(si.total_amount - COALESCE(sp_agg.real_paid, 0) - COALESCE(dm_agg.real_dm, 0))";

// Ringkasan over-credit global untuk peringatan
$overCreditSummary = $db->query("
    SELECT COUNT(*) AS cnt, COALESCE(SUM(ABS({$computedBalExpr})), 0) AS total_over
    {$baseJoins}
    WHERE si.status <> 'cancelled' AND {$computedBalExpr} < -0.01
")->fetch(PDO::FETCH_ASSOC);

$where = ['1=1'];
$params = [];

if ($search !== '') {
    $where[] = '(si.invoice_number LIKE :q OR si.supplier_invoice_number LIKE :q OR s.name LIKE :q OR po.po_number LIKE :q OR gr.gr_number LIKE :q)';
    $params[':q'] = "%{$search}%";
}

if ($status !== '') {
    switch ($status) {
        case 'unpaid':
            $where[] = "si.status NOT IN ('cancelled','draft') AND COALESCE(sp_agg.real_paid,0) <= 0.01 AND COALESCE(dm_agg.real_dm,0) <= 0.01 AND {$computedBalExpr} > 0.01";
            break;
        case 'partially_paid':
            $where[] = "si.status NOT IN ('cancelled','draft') AND (COALESCE(sp_agg.real_paid,0) > 0.01 OR COALESCE(dm_agg.real_dm,0) > 0.01) AND {$computedBalExpr} > 0.01";
            break;
        case 'paid':
            $where[] = "si.status <> 'cancelled' AND {$computedBalExpr} <= 0.01 AND {$computedBalExpr} >= -0.01";
            break;
        case 'over_credit':
            $where[] = "si.status <> 'cancelled' AND {$computedBalExpr} < -0.01";
            break;
        case 'draft':
        case 'disputed':
        case 'cancelled':
            $where[] = 'si.status = :status';
            $params[':status'] = $status;
            break;
    }
}

if ($matchFilter !== '') {
    $where[] = 'twm.match_status = :match_status';
    $params[':match_status'] = $matchFilter;
}

$whereSql = implode(' AND ', $where);

// Count
$countStmt = $db->prepare("SELECT COUNT(*) {$baseJoins} WHERE {$whereSql}");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$pagination = paginate($totalRows, $pageNo, $perPage);

// List
$stmt = $db->prepare("
    SELECT si.*, s.name AS supplier_name, po.po_number, gr.gr_number,
           twm.match_status, apv.voucher_number,
           COALESCE(sp_agg.real_paid, 0) AS real_paid,
           COALESCE(dm_agg.real_dm, 0) AS real_dm,
           {$computedBalExpr} AS computed_balance
    {$baseJoins}
    WHERE {$whereSql}
    ORDER BY si.id DESC
    LIMIT :offset, :per_page
");

foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
$stmt->bindValue(':per_page', $pagination['per_page'], PDO::PARAM_INT);
$stmt->execute();
$invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/../../includes/header.php';
?>

<style>
.ap-search-group {
    flex: 1 1 240px;
    min-width: 220px;
    max-width: 380px;
}
.ap-search-group input {
    width: 100%;
    box-sizing: border-box;
}
</style>

<div class="page-header">
    <div>
        <h1 class="page-title">Faktur Tagihan Pemasok &amp; Utang (Accounts Payable)</h1>
        <div class="page-subtitle">Siklus Pengeluaran &bull; Pencocokan 3 Dokumen (Three-Way Matching) dan Rekonsiliasi Utang Usaha</div>
    </div>
    <div class="page-actions">
        <?php if ($canCreateInvoice): ?>
        <a href="index.php?page=expenditure_procurement/invoice_create" class="btn btn-primary">
            + Buat Faktur Pemasok Baru
        </a>
        <?php endif; ?>
    </div>
</div>

<?php if ((int)($overCreditSummary['cnt'] ?? 0) > 0): ?>
<div class="alert alert-danger" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 16px;">
    <div>
        <strong>Peringatan Over-Credit Terdeteksi:</strong>
        Terdapat <strong><?= (int)$overCreditSummary['cnt'] ?></strong> faktur dengan total pembayaran + nota debit melebihi nilai tagihan
        (selisih total: <strong><?= formatRupiah($overCreditSummary['total_over']) ?></strong>). Saldo negatif ditampilkan apa adanya agar selisih tidak tersembunyi.
    </div>
    <a href="index.php?page=expenditure_procurement/invoices&status=over_credit" class="btn btn-sm btn-danger">Lihat Faktur Over-Credit</a>
</div>
<?php endif; ?>

<form action="index.php" method="GET" class="filter-bar">
    <input type="hidden" name="page" value="expenditure_procurement/invoices">
    <div class="filter-group ap-search-group">
        <input type="text" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Cari no. faktur, no. vendor, pemasok, PO, GR...">
    </div>
    <div class="filter-group">
        <select name="status" class="form-control">
            <option value="">-- Semua Status Pembayaran --</option>
            <option value="unpaid" <?= $status === 'unpaid' ? 'selected' : '' ?>>Belum Dibayar</option>
            <option value="partially_paid" <?= $status === 'partially_paid' ? 'selected' : '' ?>>Lunas Sebagian</option>
            <option value="paid" <?= $status === 'paid' ? 'selected' : '' ?>>Lunas</option>
            <option value="over_credit" <?= $status === 'over_credit' ? 'selected' : '' ?>>Kelebihan Kredit (Over-Credit)</option>
            <option value="disputed" <?= $status === 'disputed' ? 'selected' : '' ?>>Sengketa / Selisih</option>
            <option value="draft" <?= $status === 'draft' ? 'selected' : '' ?>>Draf</option>
            <option value="cancelled" <?= $status === 'cancelled' ? 'selected' : '' ?>>Dibatalkan</option>
        </select>
    </div>
    <div class="filter-group">
        <select name="match" class="form-control">
            <option value="">-- Semua Matching 3-Arah --</option>
            <option value="matched" <?= $matchFilter === 'matched' ? 'selected' : '' ?>>Cocok (Matched)</option>
            <option value="qty_discrepancy" <?= $matchFilter === 'qty_discrepancy' ? 'selected' : '' ?>>Selisih Kuantitas</option>
            <option value="price_discrepancy" <?= $matchFilter === 'price_discrepancy' ? 'selected' : '' ?>>Selisih Harga</option>
            <option value="both_discrepancy" <?= $matchFilter === 'both_discrepancy' ? 'selected' : '' ?>>Selisih Qty &amp; Harga</option>
        </select>
    </div>
    <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
    <?php if ($search !== '' || $status !== '' || $matchFilter !== ''): ?>
        <a href="index.php?page=expenditure_procurement/invoices" class="btn btn-sm btn-secondary">Reset</a>
    <?php endif; ?>
</form>

<div class="card">
    <div class="table-responsive">
        <table class="table table-striped">
            <thead>
                <tr>
                    <th>No. Sistem</th>
                    <th>No. Invoice Vendor</th>
                    <th>Pemasok</th>
                    <th>Tanggal / Tempo</th>
                    <th>Ref. PO / GR</th>
                    <th class="text-center">Status Matching</th>
                    <th class="text-right">Total Tagihan</th>
                    <th class="text-right">Pembayaran Sah</th>
                    <th class="text-right">Nota Debit</th>
                    <th class="text-right">Sisa Utang</th>
                    <th class="text-center">Status Pembayaran</th>
                    <th class="text-center">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($invoices)): ?>
                    <tr>
                        <td colspan="12" class="text-center" style="padding: 28px; color: var(--text-muted);">
                            Tidak ada faktur pemasok yang cocok dengan filter.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($invoices as $inv):
                        $totalAmt = round((float)$inv['total_amount'], 2);
                        $realPaid = round((float)$inv['real_paid'], 2);
                        $realDm   = round((float)$inv['real_dm'], 2);
                        $compBal  = round((float)$inv['computed_balance'], 2);
                        $isCancelled = ($inv['status'] === 'cancelled');
                        $isDraft     = ($inv['status'] === 'draft');
                        $isOverCredit = (!$isCancelled && $compBal < -0.01);

                        if ($isCancelled) {
                            $payBadge = '<span class="badge badge-secondary">Dibatalkan</span>';
                            $displayBal = 0.0;
                        } elseif ($isDraft) {
                            $payBadge = '<span class="badge badge-secondary">Draf</span>';
                            $displayBal = $compBal;
                        } elseif ($isOverCredit) {
                            $payBadge = '<span class="badge badge-danger" title="Total pembayaran + nota debit melebihi tagihan">Over-Credit</span>';
                            $displayBal = $compBal;
                        } elseif (abs($compBal) <= 0.01) {
                            $payBadge = '<span class="badge badge-success">Lunas</span>';
                            $displayBal = 0.0;
                        } elseif ($realPaid > 0.01 || $realDm > 0.01) {
                            $payBadge = '<span class="badge badge-warning">Lunas Sebagian</span>';
                            $displayBal = $compBal;
                        } else {
                            $payBadge = '<span class="badge badge-info">Belum Dibayar</span>';
                            $displayBal = $compBal;
                        }
                    ?>
                        <tr>
                            <td><strong><?= e($inv['invoice_number']) ?></strong></td>
                            <td><code><?= e($inv['supplier_invoice_number']) ?></code></td>
                            <td><?= e($inv['supplier_name']) ?></td>
                            <td>
                                <?= formatDate($inv['invoice_date']) ?><br>
                                <span style="font-size: 11px; color: var(--text-muted);">Tempo: <?= formatDate($inv['due_date']) ?></span>
                            </td>
                            <td>
                                <?= e($inv['po_number'] ?: '-') ?><br>
                                <span style="font-size: 11px; color: var(--text-muted);"><?= e($inv['gr_number'] ?: '-') ?></span>
                            </td>
                            <td class="text-center">
                                <?php if (!empty($inv['match_status'])): ?>
                                    <?= getStatusBadge($inv['match_status']) ?>
                                <?php else: ?>
                                    <span class="badge badge-secondary">-</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right font-weight-bold"><?= formatRupiah($totalAmt) ?></td>
                            <td class="text-right" style="color: #0369a1;"><?= formatRupiah($realPaid) ?></td>
                            <td class="text-right" style="color: #7c3aed;"><?= formatRupiah($realDm) ?></td>
                            <td class="text-right font-weight-bold" style="color: <?= $isOverCredit ? '#dc2626' : ($displayBal > 0.01 ? 'var(--danger)' : 'var(--success)') ?>;">
                                <?= formatRupiah($displayBal) ?>
                            </td>
                            <td class="text-center">
                                <?= $payBadge ?>
                                <?php if ($inv['status'] === 'disputed' && !$isCancelled): ?>
                                    <div style="margin-top:2px;"><span class="badge badge-danger">Sengketa</span></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center" style="white-space: nowrap;">
                                <a href="index.php?page=expenditure_procurement/invoice_detail&id=<?= (int)$inv['id'] ?>" class="btn btn-sm btn-secondary">
                                    Detail
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer">
        <?= renderPagination($pagination, 'index.php?page=expenditure_procurement/invoices&q=' . urlencode($search) . '&status=' . urlencode($status) . '&match=' . urlencode($matchFilter)) ?>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
