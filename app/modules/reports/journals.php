<?php
/**
 * Modul Laporan & Audit: Buku Jurnal Umum & Buku Besar Akun (General Journal & Ledger)
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Sesuai Acuan Desain: Buku Besar & Riwayat Jurnal (Produksi).png & Buku Besar - Tab View (Produksi).png
 */

$pageTitle = 'Buku Jurnal Umum & Buku Besar Akun';
$breadcrumbCategory = 'Laporan & Audit';

$db = getDbConnection();
$user = currentUser();

$activeTab = $_GET['tab'] ?? 'journal';

// Handle Reversal Action (Finance & Admin only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reverse') {
    requireRole(['Administrator', 'admin', 'Finance/Treasury', 'finance', 'Supervisor/Manajer', 'Supervisor / Manajer', 'manajer', 'manager', 'akuntansi']);
    requireCsrf();

    $journalId = (int)($_POST['journal_id'] ?? 0);
    $reason = trim($_POST['reason'] ?? 'Pembalikan transaksi pembatalan/koreksi');

    if ($journalId <= 0) {
        setFlash('error', 'ID Jurnal tidak valid.');
        header('Location: index.php?page=reports/journals&tab=' . $activeTab);
        exit;
    }

    try {
        $reversalId = JournalService::reverseEntry($journalId, $reason, $user['id'], $db);
        logAudit($user['id'], 'reverse', 'journal_entries', $journalId, null, [
            'reversal_id' => $reversalId,
            'reason'      => $reason,
        ]);
        setFlash('success', 'Voucher jurnal berhasil dibalik (reversal entry berhasil dicatat).');
        header('Location: index.php?page=reports/journals&tab=' . $activeTab);
        exit;
    } catch (Exception $e) {
        setFlash('error', 'Gagal membalik jurnal: ' . $e->getMessage());
        header('Location: index.php?page=reports/journals&tab=' . $activeTab);
        exit;
    }
}

// Global Filter Variables
$startDate      = trim($_GET['start_date'] ?? date('Y-01-01'));
$endDate        = trim($_GET['end_date'] ?? date('Y-m-t'));
$refTypeFilter  = trim($_GET['ref_type'] ?? '');
$statusFilter   = trim($_GET['status'] ?? '');
$search         = trim($_GET['q'] ?? '');

// ==============================================================
// 1. DATA UNTUK TAB 1: JURNAL UMUM (GENERAL JOURNAL ENTRIES)
// ==============================================================
$where = ["1=1"];
$params = [];

if ($startDate !== '') {
    $where[] = "je.entry_date >= :start_date";
    $params[':start_date'] = $startDate;
}
if ($endDate !== '') {
    $where[] = "je.entry_date <= :end_date";
    $params[':end_date'] = $endDate;
}
if ($refTypeFilter !== '') {
    $where[] = "je.ref_type = :ref_type";
    $params[':ref_type'] = $refTypeFilter;
}
if ($statusFilter !== '') {
    $where[] = "je.status = :status";
    $params[':status'] = $statusFilter;
}
if ($search !== '') {
    $where[] = "(je.entry_number LIKE :q OR je.ref_number LIKE :q OR je.description LIKE :q)";
    $params[':q'] = "%{$search}%";
}

$whereSql = implode(' AND ', $where);

// Handle CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $stmtExport = $db->prepare("
        SELECT je.entry_number, je.entry_date, je.ref_type, je.ref_number, je.description AS header_desc,
               je.status, a.code AS account_code, a.name AS account_name,
               jel.description AS line_desc, jel.debit, jel.credit
        FROM journal_entries je
        JOIN journal_entry_lines jel ON je.id = jel.journal_entry_id
        JOIN accounts a ON jel.account_id = a.id
        WHERE {$whereSql}
        ORDER BY je.entry_date DESC, je.id DESC, jel.id ASC
    ");
    $stmtExport->execute($params);
    $rows = $stmtExport->fetchAll();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=jurnal_umum_' . date('Ymd_His') . '.csv');

    $fp = fopen('php://output', 'w');
    fprintf($fp, chr(0xEF).chr(0xBB).chr(0xBF));

    fputcsv($fp, ['No. Jurnal', 'Tanggal', 'Tipe Referensi', 'No. Referensi', 'Keterangan Jurnal', 'Status', 'Kode Akun', 'Nama Akun', 'Keterangan Baris', 'Debit', 'Kredit']);

    foreach ($rows as $r) {
        fputcsv($fp, [
            $r['entry_number'],
            formatDate($r['entry_date']),
            $r['ref_type'],
            $r['ref_number'] ?: '-',
            $r['header_desc'],
            strtoupper($r['status']),
            $r['account_code'],
            $r['account_name'],
            $r['line_desc'],
            $r['debit'],
            $r['credit']
        ]);
    }
    fclose($fp);
    exit;
}

// Summary Metrics Jurnal Umum
$stmtMetrics = $db->prepare("
    SELECT 
        COUNT(DISTINCT je.id) AS total_entries,
        COALESCE(SUM(je.total_debit), 0) AS total_debit,
        COALESCE(SUM(je.total_credit), 0) AS total_credit
    FROM journal_entries je
    WHERE {$whereSql}
");
$stmtMetrics->execute($params);
$metrics = $stmtMetrics->fetch();

$totalDebitSum  = (float)$metrics['total_debit'];
$totalCreditSum = (float)$metrics['total_credit'];
$isBalanced     = (abs($totalDebitSum - $totalCreditSum) <= 0.01);

// Pagination Tab 1
$stmtCount = $db->prepare("SELECT COUNT(DISTINCT je.id) FROM journal_entries je WHERE {$whereSql}");
$stmtCount->execute($params);
$totalRows = (int)$stmtCount->fetchColumn();

$currentPage = max(1, (int)($_GET['p'] ?? 1));
$perPage = 10;
$pagination = paginate($totalRows, $currentPage, $perPage);

// Fetch Journal Headers
$stmtHeaders = $db->prepare("
    SELECT je.*, u.full_name AS creator_name, p_u.full_name AS poster_name
    FROM journal_entries je
    LEFT JOIN users u ON je.created_by = u.id
    LEFT JOIN users p_u ON je.posted_by = p_u.id
    WHERE {$whereSql}
    ORDER BY je.entry_date DESC, je.id DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) {
    $stmtHeaders->bindValue($k, $v);
}
$stmtHeaders->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
$stmtHeaders->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
$stmtHeaders->execute();
$journals = $stmtHeaders->fetchAll();

// Fetch lines for current page vouchers
$journalIds = array_column($journals, 'id');
$journalLinesMap = [];

if (!empty($journalIds)) {
    $inPlaceholders = implode(',', array_fill(0, count($journalIds), '?'));
    $stmtLines = $db->prepare("
        SELECT jel.*, a.code AS account_code, a.name AS account_name, a.type AS account_type
        FROM journal_entry_lines jel
        JOIN accounts a ON jel.account_id = a.id
        WHERE jel.journal_entry_id IN ({$inPlaceholders})
        ORDER BY jel.journal_entry_id ASC, jel.id ASC
    ");
    $stmtLines->execute($journalIds);
    $allLines = $stmtLines->fetchAll();

    foreach ($allLines as $line) {
        $journalLinesMap[$line['journal_entry_id']][] = $line;
    }
}

// Distinct ref types for filter
$refTypes = $db->query("SELECT DISTINCT ref_type FROM journal_entries WHERE ref_type IS NOT NULL AND ref_type != '' ORDER BY ref_type ASC")->fetchAll(PDO::FETCH_COLUMN);

// ==============================================================
// 2. DATA UNTUK TAB 2: BUKU BESAR T-ACCOUNT (GENERAL LEDGER)
// ==============================================================
$allAccounts = $db->query("SELECT id, code, name, type FROM accounts WHERE is_active = 1 ORDER BY code ASC")->fetchAll();

$selectedAccId = (int)($_GET['account_id'] ?? 0);
if ($selectedAccId <= 0) {
    // Default ke akun Barang Dalam Proses (WIP 1-1320) atau Bahan Baku (1-1310)
    foreach ($allAccounts as $acc) {
        if ($acc['code'] === '1-1320') {
            $selectedAccId = (int)$acc['id'];
            break;
        }
    }
    if ($selectedAccId <= 0 && !empty($allAccounts)) {
        $selectedAccId = (int)$allAccounts[0]['id'];
    }
}

$activeAccount = null;
$ledgerLines = [];
$totalMutasiDebit = 0.0;
$totalMutasiCredit = 0.0;
$endingBalance = 0.0;

if ($selectedAccId > 0) {
    foreach ($allAccounts as $acc) {
        if ($acc['id'] == $selectedAccId) {
            $activeAccount = $acc;
            break;
        }
    }

    if ($activeAccount) {
        $stmtLedger = $db->prepare("
            SELECT jel.*, je.entry_number, je.entry_date, je.ref_type, je.ref_number, je.description AS header_desc,
                   je.status AS entry_status, u.full_name AS creator_name
            FROM journal_entry_lines jel
            JOIN journal_entries je ON jel.journal_entry_id = je.id
            LEFT JOIN users u ON je.created_by = u.id
            WHERE jel.account_id = :acc_id AND je.status = 'posted'
              AND je.entry_date >= :sdate AND je.entry_date <= :edate
            ORDER BY je.entry_date ASC, je.id ASC, jel.id ASC
        ");
        $stmtLedger->execute([
            ':acc_id' => $selectedAccId,
            ':sdate'  => $startDate,
            ':edate'  => $endDate,
        ]);
        $rawLines = $stmtLedger->fetchAll();

        $runningBal = 0.0;
        $isDebitNormal = in_array($activeAccount['type'], ['asset', 'expense']);

        foreach ($rawLines as $row) {
            $dr = (float)$row['debit'];
            $cr = (float)$row['credit'];
            $totalMutasiDebit += $dr;
            $totalMutasiCredit += $cr;

            if ($isDebitNormal) {
                $runningBal += ($dr - $cr);
            } else {
                $runningBal += ($cr - $dr);
            }

            $row['running_balance'] = $runningBal;
            $ledgerLines[] = $row;
        }

        $endingBalance = $runningBal;
    }
}

include __DIR__ . '/../../includes/header.php';
?>

<style>
.tab-nav-container {
    display: flex;
    gap: 8px;
    border-bottom: 2px solid #e2e8f0;
    margin-bottom: 24px;
}
.tab-nav-item {
    padding: 10px 18px;
    font-size: 13.5px;
    font-weight: 700;
    color: #64748b;
    text-decoration: none;
    border-bottom: 2px solid transparent;
    margin-bottom: -2px;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    transition: all 0.15s ease;
}
.tab-nav-item:hover { color: #EE2726; }
.tab-nav-item.active { color: #EE2726; border-bottom-color: #EE2726; }

.ledger-summary-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    margin-bottom: 20px;
}
@media (max-width: 900px) {
    .ledger-summary-grid { grid-template-columns: repeat(2, 1fr); }
}
.ledger-summary-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 14px 18px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
}
</style>

<!-- Header & Breadcrumbs -->
<div class="page-header" style="margin-bottom: 18px;">
    <div>
        <div style="font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">
            <span>Laporan &amp; Audit</span> &nbsp;/&nbsp; 
            <span style="color: #EE2726;">Buku Besar &amp; Riwayat Jurnal</span>
        </div>
        <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
            Buku Besar &amp; Riwayat Jurnal
        </h1>
        <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
            Pencatatan akuntansi double-entry otomatis untuk siklus manufaktur, mutasi bahan baku, WIP, dan verifikasi keseimbangan debit-kredit
        </div>
    </div>
    <div class="page-actions" style="display: flex; gap: 8px;">
        <a href="index.php?page=production/hpp_summary" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
            &laquo; Dashboard HPP
        </a>
        <a href="index.php?page=reports/journals&export=csv<?= $startDate ? '&start_date='.$startDate : '' ?><?= $endDate ? '&end_date='.$endDate : '' ?><?= $refTypeFilter ? '&ref_type='.$refTypeFilter : '' ?><?= $statusFilter ? '&status='.$statusFilter : '' ?><?= $search ? '&q='.urlencode($search) : '' ?>" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
            📥 Ekspor Jurnal (CSV)
        </a>
    </div>
</div>

<!-- Kartu KPI Ringkasan Double-Entry -->
<div class="metrics-grid mb-4" style="grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));">
    <div class="metric-card">
        <div class="metric-value"><?= formatNumber($metrics['total_entries'] ?? 0, 0) ?> Voucher</div>
        <div class="metric-label">Jumlah Dokumen Jurnal</div>
    </div>
    <div class="metric-card">
        <div class="metric-value" style="color:#0284c7;"><?= formatRupiah($totalDebitSum) ?></div>
        <div class="metric-label">Total Debit Terakumulasi</div>
    </div>
    <div class="metric-card">
        <div class="metric-value" style="color:#0284c7;"><?= formatRupiah($totalCreditSum) ?></div>
        <div class="metric-label">Total Kredit Terakumulasi</div>
    </div>
    <div class="metric-card" style="border: <?= $isBalanced ? '1px solid #bbf7d0; background:#f0fdf4;' : '1px solid #fecaca; background:#fef2f2;' ?>">
        <div class="metric-value" style="color: <?= $isBalanced ? '#16a34a' : '#dc2626' ?>;">
            <?= $isBalanced ? '✓ BERIMBANG' : '✗ TIDAK SEIMBANG' ?>
        </div>
        <div class="metric-label">
            <?= $isBalanced ? 'Double-Entry Terverifikasi Pas' : 'Selisih: ' . formatRupiah(abs($totalDebitSum - $totalCreditSum)) ?>
        </div>
    </div>
</div>

<!-- Tab Navigation Bar -->
<div class="tab-nav-container">
    <a href="index.php?page=reports/journals&tab=journal<?= $startDate ? '&start_date='.$startDate : '' ?><?= $endDate ? '&end_date='.$endDate : '' ?>" class="tab-nav-item <?= $activeTab === 'journal' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
        Daftar Jurnal Umum (General Journal)
        <span style="font-size: 11px; background: #e2e8f0; color: #334155; padding: 2px 7px; border-radius: 9999px;">
            <?= count($journals) ?>
        </span>
    </a>
    <a href="index.php?page=reports/journals&tab=ledger<?= $startDate ? '&start_date='.$startDate : '' ?><?= $endDate ? '&end_date='.$endDate : '' ?>" class="tab-nav-item <?= $activeTab === 'ledger' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M3 14h18m-9-4v8m-7 4h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
        Buku Besar Akun (General Ledger T-Account)
    </a>
</div>

<!-- ============================================================== -->
<!-- TAB 1: DAFTAR JURNAL UMUM (VOUCHERS DOUBLE-ENTRY)             -->
<!-- ============================================================== -->
<?php if ($activeTab === 'journal'): ?>

    <!-- Filter Bar -->
    <div class="card mb-4" style="border-radius: 8px;">
        <div style="padding: 14px 18px;">
            <form action="index.php" method="GET" class="filter-bar" style="margin-bottom:0; display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                <input type="hidden" name="page" value="reports/journals">
                <input type="hidden" name="tab" value="journal">

                <div class="filter-group">
                    <input type="text" name="q" value="<?= e($search) ?>" placeholder="Cari No. Jurnal / Memo / Ref..." style="min-width:200px; font-size:13px;">
                </div>

                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Dari:</label>
                    <input type="date" name="start_date" value="<?= e($startDate) ?>" style="font-size:13px;">
                </div>

                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Sampai:</label>
                    <input type="date" name="end_date" value="<?= e($endDate) ?>" style="font-size:13px;">
                </div>

                <div class="filter-group">
                    <select name="ref_type" style="font-size:13px;">
                        <option value="">-- Semua Siklus / Ref --</option>
                        <?php foreach ($refTypes as $rt): ?>
                            <option value="<?= e($rt) ?>" <?= $refTypeFilter === $rt ? 'selected' : '' ?>>
                                <?= e(strtoupper(str_replace('_', ' ', $rt))) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <select name="status" style="font-size:13px;">
                        <option value="">-- Semua Status --</option>
                        <option value="posted" <?= $statusFilter === 'posted' ? 'selected' : '' ?>>Posted</option>
                        <option value="draft" <?= $statusFilter === 'draft' ? 'selected' : '' ?>>Draft</option>
                        <option value="reversed" <?= $statusFilter === 'reversed' ? 'selected' : '' ?>>Reversed</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-secondary btn-sm" style="font-size:12.5px;">Saring Data</button>

                <?php if ($search !== '' || $refTypeFilter !== '' || $statusFilter !== '' || $startDate !== date('Y-01-01') || $endDate !== date('Y-m-t')): ?>
                    <a href="index.php?page=reports/journals&tab=journal" class="btn btn-secondary btn-sm" style="font-size:12.5px;">Reset</a>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <!-- Journal Vouchers List -->
    <?php if (empty($journals)): ?>
        <div class="card p-4 text-center" style="padding:40px; color:#94a3b8; border-radius: 8px;">
            Belum ada voucher jurnal umum yang tercatat pada rentang filter ini.
        </div>
    <?php else: ?>
        <?php foreach ($journals as $j): ?>
            <?php
            $lines = $journalLinesMap[$j['id']] ?? [];
            $headerBalanced = (abs((float)$j['total_debit'] - (float)$j['total_credit']) <= 0.01);
            ?>
            <div class="card mb-4" style="border-radius: 8px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; background:#f8fafc; padding: 12px 18px;">
                    <div>
                        <span style="font-family:monospace; font-weight:700; font-size:14.5px; color:#0284c7;"><?= e($j['entry_number']) ?></span>
                        <span style="margin-left:10px; font-size:13px; color:#64748b;">Tanggal: <strong><?= formatDate($j['entry_date']) ?></strong></span>
                        <span style="margin-left:10px;" class="badge badge-secondary"><?= e(strtoupper(str_replace('_', ' ', $j['ref_type'] ?: 'Manual'))) ?></span>
                        <?php if ($j['ref_number']): ?>
                            <span style="margin-left:6px; font-family:monospace; font-size:12px; color:#475569;">Ref: <?= e($j['ref_number']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <?= getStatusBadge($j['status']) ?>
                        <?php if ($j['status'] === 'posted' && hasRole(['Administrator', 'admin', 'Finance/Treasury', 'finance', 'Supervisor/Manajer', 'Supervisor / Manajer', 'manajer', 'manager'])): ?>
                            <button type="button" class="btn btn-danger btn-sm" onclick="openModal('modal-rev-jnl-<?= $j['id'] ?>')" style="font-size:11.5px; padding:3px 8px;">
                                ↺ Balik Jurnal
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Description -->
                <div style="padding:10px 18px; font-size:13px; color:#334155; border-bottom:1px solid #f1f5f9; background:#fff;">
                    <strong>Deskripsi / Memo:</strong> <?= e($j['description']) ?>
                    <span style="float:right; font-size:12px; color:#94a3b8;">
                        Dibuat oleh: <?= e($j['creator_name'] ?: 'Sistem') ?> &bull; <?= formatDateTime($j['created_at']) ?>
                    </span>
                </div>

                <!-- Double-entry lines table -->
                <div class="card-body" style="padding:0;">
                    <div class="table-responsive">
                        <table class="table" style="margin-bottom:0; font-size: 13px;">
                            <thead>
                                <tr style="background:#fafafa;">
                                    <th style="width:130px; padding: 10px 14px;">Kode Akun</th>
                                    <th style="width:240px; padding: 10px 14px;">Nama Akun Buku Besar</th>
                                    <th style="padding: 10px 14px;">Keterangan Baris Transaksi</th>
                                    <th style="width:160px; text-align:right; padding: 10px 14px;">Debit (Dr)</th>
                                    <th style="width:160px; text-align:right; padding: 10px 14px;">Kredit (Cr)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($lines as $ln): ?>
                                    <tr>
                                        <td style="font-family:monospace; font-weight:600; color:#1e293b; padding: 10px 14px;">
                                            <?= e($ln['account_code']) ?>
                                        </td>
                                        <td style="padding: 10px 14px;">
                                            <span style="font-weight:<?= (float)$ln['debit'] > 0 ? '600' : 'normal' ?>; padding-left:<?= (float)$ln['credit'] > 0 ? '20px' : '0' ?>;">
                                                <?= e($ln['account_name']) ?>
                                            </span>
                                        </td>
                                        <td style="font-size:12px; color:#64748b; padding: 10px 14px;">
                                            <?= e($ln['description'] ?: '-') ?>
                                        </td>
                                        <td style="text-align:right; font-weight:<?= (float)$ln['debit'] > 0 ? '600' : 'normal' ?>; padding: 10px 14px;">
                                            <?= (float)$ln['debit'] > 0 ? formatRupiah($ln['debit']) : '-' ?>
                                        </td>
                                        <td style="text-align:right; font-weight:<?= (float)$ln['credit'] > 0 ? '600' : 'normal' ?>; padding: 10px 14px;">
                                            <?= (float)$ln['credit'] > 0 ? formatRupiah($ln['credit']) : '-' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr style="background:#f8fafc; font-weight:bold; border-top:2px solid #e2e8f0;">
                                    <td colspan="3" style="text-align:right; padding: 10px 14px;">TOTAL ENTRY:</td>
                                    <td style="text-align:right; color:#1e293b; padding: 10px 14px;"><?= formatRupiah($j['total_debit']) ?></td>
                                    <td style="text-align:right; color:#1e293b; padding: 10px 14px;"><?= formatRupiah($j['total_credit']) ?></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>

        <?php if ($pagination['total_pages'] > 1): ?>
            <div class="card-footer" style="padding:15px 20px;">
                <?php
                $baseUrl = 'index.php?page=reports/journals&tab=journal' .
                    ($startDate ? '&start_date='.$startDate : '') .
                    ($endDate ? '&end_date='.$endDate : '') .
                    ($refTypeFilter ? '&ref_type='.$refTypeFilter : '') .
                    ($statusFilter ? '&status='.$statusFilter : '') .
                    ($search ? '&q='.urlencode($search) : '');
                echo renderPagination($pagination, $baseUrl);
                ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

<!-- ============================================================== -->
<!-- TAB 2: BUKU BESAR AKUN MANUFAKTUR (T-ACCOUNT LEDGER)           -->
<!-- ============================================================== -->
<?php elseif ($activeTab === 'ledger'): ?>

    <!-- Pilihan Akun Buku Besar -->
    <div class="card mb-4" style="border-radius: 8px;">
        <div class="card-header" style="background: #f8fafc; padding: 12px 18px;">
            <span class="card-title" style="font-size: 13.5px; font-weight: 700; color: #1e293b;">
                Pilih Akun Buku Besar (General Ledger Account)
            </span>
        </div>
        <div class="card-body" style="padding: 16px 18px;">
            <form action="index.php" method="GET" style="display:flex; flex-wrap:wrap; gap:12px; align-items:center; margin:0;">
                <input type="hidden" name="page" value="reports/journals">
                <input type="hidden" name="tab" value="ledger">

                <div style="flex:1; min-width:320px;">
                    <select name="account_id" class="form-control" style="font-size: 13.5px; font-weight: 600;" onchange="this.form.submit()">
                        <optgroup label="Akun Manufaktur Kunci (Produksi PT Mayora)">
                            <?php foreach ($allAccounts as $acc): ?>
                                <?php if (in_array($acc['code'], ['1-1310', '1-1320', '1-1330', '5-1000', '5-2000', '5-3000', '5-5300'])): ?>
                                    <option value="<?= $acc['id'] ?>" <?= $selectedAccId == $acc['id'] ? 'selected' : '' ?>>
                                        [<?= e($acc['code']) ?>] <?= e($acc['name']) ?> (<?= strtoupper($acc['type']) ?>)
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </optgroup>
                        <optgroup label="Seluruh Akun Buku Besar Lainnya">
                            <?php foreach ($allAccounts as $acc): ?>
                                <?php if (!in_array($acc['code'], ['1-1310', '1-1320', '1-1330', '5-1000', '5-2000', '5-3000', '5-5300'])): ?>
                                    <option value="<?= $acc['id'] ?>" <?= $selectedAccId == $acc['id'] ? 'selected' : '' ?>>
                                        [<?= e($acc['code']) ?>] <?= e($acc['name']) ?> (<?= strtoupper($acc['type']) ?>)
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </optgroup>
                    </select>
                </div>

                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Dari:</label>
                    <input type="date" name="start_date" value="<?= e($startDate) ?>" style="font-size:13px;">
                </div>

                <div class="filter-group">
                    <label style="font-size:12px; margin-right:4px; color:#64748b;">Sampai:</label>
                    <input type="date" name="end_date" value="<?= e($endDate) ?>" style="font-size:13px;">
                </div>

                <button type="submit" class="btn btn-secondary btn-sm" style="font-size:13px; font-weight:600;">
                    Tampilkan Mutasi
                </button>
            </form>
        </div>
    </div>

    <?php if ($activeAccount): ?>

        <!-- Kartu Ringkasan Akun Buku Besar -->
        <div class="ledger-summary-grid">
            <div class="ledger-summary-card">
                <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Kode &amp; Nama Akun</div>
                <div style="font-size: 15px; font-weight: 800; color: #0f172a; margin-top: 4px;">
                    <?= e($activeAccount['code']) ?>
                </div>
                <div style="font-size: 12px; color: #475569;"><?= e($activeAccount['name']) ?></div>
            </div>
            <div class="ledger-summary-card">
                <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Total Mutasi Debit</div>
                <div style="font-size: 17px; font-weight: 800; color: #0284c7; margin-top: 4px;">
                    <?= formatRupiah($totalMutasiDebit) ?>
                </div>
                <div style="font-size: 11px; color: #64748b;">Debet periode berjalan</div>
            </div>
            <div class="ledger-summary-card">
                <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Total Mutasi Kredit</div>
                <div style="font-size: 17px; font-weight: 800; color: #d97706; margin-top: 4px;">
                    <?= formatRupiah($totalMutasiCredit) ?>
                </div>
                <div style="font-size: 11px; color: #64748b;">Kredit periode berjalan</div>
            </div>
            <div class="ledger-summary-card" style="border-left: 4px solid #EE2726;">
                <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Saldo Akhir Berjalan</div>
                <div style="font-size: 17px; font-weight: 800; color: #EE2726; margin-top: 4px;">
                    <?= formatRupiah($endingBalance) ?>
                </div>
                <div style="font-size: 11px; color: #15803d; font-weight: 600;">Posisi Normal: <?= strtoupper($activeAccount['type']) ?></div>
            </div>
        </div>

        <!-- Tabel Mutasi T-Account Buku Besar -->
        <div class="card" style="border-radius: 8px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
            <div class="card-header" style="background: #f8fafc; padding: 12px 18px; display: flex; justify-content: space-between; align-items: center;">
                <span class="card-title" style="font-size: 14px; font-weight: 700; color: #1e293b;">
                    Lembar Mutasi Buku Besar: [<?= e($activeAccount['code']) ?>] <?= e($activeAccount['name']) ?>
                </span>
                <span style="font-size: 12px; color: #64748b;">
                    Total: <strong><?= count($ledgerLines) ?></strong> Baris Mutasi
                </span>
            </div>
            <div class="table-responsive">
                <table class="table table-striped" style="font-size: 13px; margin-bottom: 0;">
                    <thead>
                        <tr style="background: #f1f5f9;">
                            <th style="padding: 10px 14px;">Tanggal</th>
                            <th style="padding: 10px 14px;">No. Voucher Jurnal</th>
                            <th style="padding: 10px 14px;">Referensi</th>
                            <th style="padding: 10px 14px;">Keterangan / Memo Transaksi</th>
                            <th class="text-right" style="padding: 10px 14px; width: 140px;">Debit (Dr)</th>
                            <th class="text-right" style="padding: 10px 14px; width: 140px;">Kredit (Cr)</th>
                            <th class="text-right" style="padding: 10px 14px; width: 160px; color: #EE2726;">Saldo Berjalan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($ledgerLines)): ?>
                            <tr>
                                <td colspan="7" class="text-center text-muted" style="padding: 28px;">
                                    Tidak ada mutasi transaksi pada akun ini dalam rentang tanggal yang dipilih.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($ledgerLines as $row): ?>
                                <tr>
                                    <td style="padding: 10px 14px;"><?= formatDate($row['entry_date']) ?></td>
                                    <td style="padding: 10px 14px; font-family: monospace; font-weight: 700; color: #0284c7;">
                                        <?= e($row['entry_number']) ?>
                                    </td>
                                    <td style="padding: 10px 14px; font-size: 12px; color: #475569;">
                                        <span class="badge badge-secondary"><?= e(strtoupper(str_replace('_', ' ', $row['ref_type'] ?: 'Manual'))) ?></span>
                                        <?= e($row['ref_number'] ? ' ' . $row['ref_number'] : '') ?>
                                    </td>
                                    <td style="padding: 10px 14px;">
                                        <strong><?= e($row['description'] ?: $row['header_desc']) ?></strong>
                                    </td>
                                    <td class="text-right" style="padding: 10px 14px; font-weight: <?= (float)$row['debit'] > 0 ? '700' : 'normal' ?>;">
                                        <?= (float)$row['debit'] > 0 ? formatRupiah($row['debit']) : '-' ?>
                                    </td>
                                    <td class="text-right" style="padding: 10px 14px; font-weight: <?= (float)$row['credit'] > 0 ? '700' : 'normal' ?>;">
                                        <?= (float)$row['credit'] > 0 ? formatRupiah($row['credit']) : '-' ?>
                                    </td>
                                    <td class="text-right" style="padding: 10px 14px; font-weight: 800; color: #0f172a;">
                                        <?= formatRupiah($row['running_balance']) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr style="background: #f8fafc; font-weight: bold; border-top: 2px solid #e2e8f0;">
                            <td colspan="4" class="text-right" style="padding: 12px 14px;">TOTAL MUTASI &amp; SALDO AKHIR:</td>
                            <td class="text-right" style="padding: 12px 14px; color: #0284c7;"><?= formatRupiah($totalMutasiDebit) ?></td>
                            <td class="text-right" style="padding: 12px 14px; color: #d97706;"><?= formatRupiah($totalMutasiCredit) ?></td>
                            <td class="text-right" style="padding: 12px 14px; color: #EE2726; font-size: 14px;"><?= formatRupiah($endingBalance) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

    <?php endif; ?>

<?php endif; ?>

<!-- Modals for Journal Reversal -->
<?php if (!empty($journals)): ?>
    <?php foreach ($journals as $j): ?>
        <?php if ($j['status'] === 'posted' && hasRole(['Administrator', 'admin', 'Finance/Treasury', 'finance', 'Supervisor/Manajer', 'Supervisor / Manajer', 'manajer', 'manager'])): ?>
            <div id="modal-rev-jnl-<?= $j['id'] ?>" class="modal-backdrop">
                <div class="modal-dialog modal-sm">
                    <div class="modal-header" style="background:#fee2e2;">
                        <h3 class="modal-title" style="color:#b91c1c;">↺ Konfirmasi Reversal Voucher</h3>
                        <button type="button" class="modal-close" data-modal-close>&times;</button>
                    </div>
                    <form action="index.php?page=reports/journals&tab=<?= e($activeTab) ?>" method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="reverse">
                        <input type="hidden" name="journal_id" value="<?= $j['id'] ?>">
                        <div class="modal-body">
                            <div style="background:#f8fafc; padding:10px; border-radius:6px; margin-bottom:12px; font-size:12.5px; border:1px solid #e2e8f0;">
                                No. Voucher: <strong><?= e($j['entry_number']) ?></strong><br>
                                Tanggal: <strong><?= formatDate($j['entry_date']) ?></strong><br>
                                Total Nilai: <strong style="color:#0284c7;"><?= formatRupiah((float)$j['total_debit']) ?></strong>
                            </div>
                            <p style="font-size:12px; color:#64748b; margin-bottom:12px;">
                                Jurnal pembalik otomatis akan dibuat di Buku Besar dengan posisi debit dan kredit ditukar untuk menganulir transaksi ini.
                            </p>
                            <div class="form-group mb-0">
                                <label style="font-size:12px;" class="form-label">Alasan Pembalikan / Koreksi *</label>
                                <input type="text" name="reason" class="form-control" placeholder="Contoh: Koreksi pembatalan transaksi" required>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary btn-sm" data-modal-close>Batal</button>
                            <button type="submit" class="btn btn-danger btn-sm">Proses Balik Jurnal</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
