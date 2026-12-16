<?php
/**
 * Modul Pengeluaran: Daftar Pelunasan / Pembayaran Pemasok
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

requireLogin();
enforcePageAccess('expenditure_procurement/payments');

$pageTitle = 'Pelunasan / Pembayaran Pemasok';
$breadcrumbCategory = 'Pengeluaran';

$db = getDbConnection();
$user = currentUser();
require_once __DIR__ . '/../../includes/document_pdf.php';
$canCreate = hasRole(['Supervisor/Manajer', 'Supervisor / Manajer', 'Administrator', 'Finance/Treasury', 'manajer', 'manager', 'admin', 'finance']);
$canVoid   = $canCreate;

$methodLabels = [
    'transfer' => 'Transfer Bank',
    'cash'     => 'Kas Tunai',
    'giro'     => 'Bilyet Giro',
    'cheque'   => 'Cek Bank',
];
$statusLabels = [
    'draft'     => 'Draf',
    'posted'    => 'Diposting',
    'cancelled' => 'Dibatalkan',
];

// Handle Void / Cancel Payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'void_payment') {
    requireCsrf();

    if (!$canVoid) {
        setFlash('error', 'Anda tidak memiliki hak otorisasi untuk membatalkan pembayaran pemasok.');
        header('Location: index.php?page=expenditure_procurement/payments');
        exit;
    }

    $paymentId = (int)($_POST['payment_id'] ?? 0);
    $voidReason = trim($_POST['void_reason'] ?? '');

    if ($paymentId <= 0 || mb_strlen($voidReason) < 5) {
        setFlash('error', 'Alasan pembatalan/void pembayaran wajib diisi minimal 5 karakter.');
        header('Location: index.php?page=expenditure_procurement/payments');
        exit;
    }

    try {
        $db->beginTransaction();

        $stmtP = $db->prepare("SELECT * FROM supplier_payments WHERE id = :id FOR UPDATE");
        $stmtP->execute([':id' => $paymentId]);
        $payment = $stmtP->fetch(PDO::FETCH_ASSOC);

        if (!$payment) {
            throw new Exception("Data pembayaran tidak ditemukan.");
        }

        if ($payment['status'] === 'cancelled') {
            throw new Exception("Pembayaran {$payment['payment_number']} sudah dibatalkan sebelumnya.");
        }

        // 1. Update payment status to cancelled first so recompute excludes it
        $db->prepare("
            UPDATE supplier_payments
            SET status = 'cancelled', notes = CONCAT_WS(' | Dibatalkan: ', NULLIF(notes, ''), :reason),
                updated_at = NOW(), updated_by = :uid
            WHERE id = :id
        ")->execute([
            ':reason' => $voidReason,
            ':uid'    => $user['id'],
            ':id'     => $paymentId,
        ]);

        // 2. Fetch allocations and recompute invoice balances from remaining valid transactions
        $stmtAlloc = $db->prepare("SELECT * FROM supplier_payment_allocations WHERE supplier_payment_id = :id");
        $stmtAlloc->execute([':id' => $paymentId]);
        $allocations = $stmtAlloc->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allocations as $alloc) {
            $invId = (int)$alloc['supplier_invoice_id'];
            $stmtInv = $db->prepare("SELECT * FROM supplier_invoices WHERE id = :id FOR UPDATE");
            $stmtInv->execute([':id' => $invId]);
            $inv = $stmtInv->fetch(PDO::FETCH_ASSOC);

            if ($inv && $inv['status'] !== 'cancelled') {
                $stmtPaid = $db->prepare("
                    SELECT COALESCE(SUM(spa.allocated_amount), 0)
                    FROM supplier_payment_allocations spa
                    JOIN supplier_payments sp ON spa.supplier_payment_id = sp.id
                    WHERE spa.supplier_invoice_id = :id AND sp.status <> 'cancelled'
                ");
                $stmtPaid->execute([':id' => $invId]);
                $newPaid = round((float)$stmtPaid->fetchColumn(), 2);

                $stmtDm = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM debit_memos WHERE supplier_invoice_id = :id AND status = 'applied'");
                $stmtDm->execute([':id' => $invId]);
                $activeDm = round((float)$stmtDm->fetchColumn(), 2);

                $total = round((float)$inv['total_amount'], 2);
                $newBal = round($total - $newPaid - $activeDm, 2); // Tidak membatasi negatif ke 0 agar over-credit tetap terdeteksi
                if ($newBal <= 0.01) {
                    $newStat = 'paid';
                } elseif ($newPaid > 0 || $activeDm > 0) {
                    $newStat = 'partially_paid';
                } else {
                    $newStat = 'matched';
                }

                $db->prepare("
                    UPDATE supplier_invoices
                    SET paid_amount = :paid, balance = :bal, status = :status,
                        updated_at = NOW(), updated_by = :uid
                    WHERE id = :id
                ")->execute([
                    ':paid'   => $newPaid,
                    ':bal'    => $newBal,
                    ':status' => $newStat,
                    ':uid'    => $user['id'],
                    ':id'     => $invId,
                ]);
            }
        }

        // 3. Reverse accounting journal entry
        JournalService::reverseEntryByRef(
            'supplier_payment',
            $paymentId,
            "Pembalikan/Void Pembayaran Pemasok {$payment['payment_number']}: {$voidReason}",
            $user['id'],
            $db
        );

        logAudit($user['id'], 'cancel', 'supplier_payments', $paymentId, ['status' => $payment['status']], [
            'status' => 'cancelled',
            'reason' => $voidReason,
        ]);

        $db->commit();
        setFlash('success', "Pembayaran {$payment['payment_number']} berhasil dibatalkan. Saldo utang faktur dan jurnal akuntansi telah dipulihkan.");
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        setFlash('error', $e->getMessage());
    }

    header('Location: index.php?page=expenditure_procurement/payments');
    exit;
}

$search = trim($_GET['q'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$pageNo = max(1, (int)($_GET['p'] ?? 1));
$perPage = 15;

$where = ['1=1'];
$params = [];

if ($search !== '') {
    $where[] = '(sp.payment_number LIKE :q OR s.name LIKE :q OR sp.bank_ref LIKE :q OR sp.bank_name LIKE :q)';
    $params[':q'] = "%{$search}%";
}
if ($statusFilter !== '') {
    $where[] = 'sp.status = :status';
    $params[':status'] = $statusFilter;
}

$whereSql = implode(' AND ', $where);

$countStmt = $db->prepare("
    SELECT COUNT(*)
    FROM supplier_payments sp
    JOIN suppliers s ON sp.supplier_id = s.id
    WHERE {$whereSql}
");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$pagination = paginate($totalRows, $pageNo, $perPage);

$stmt = $db->prepare("
    SELECT sp.*, s.name AS supplier_name, s.code AS supplier_code, u.full_name AS creator_name
    FROM supplier_payments sp
    JOIN suppliers s ON sp.supplier_id = s.id
    LEFT JOIN users u ON sp.created_by = u.id
    WHERE {$whereSql}
    ORDER BY sp.id DESC
    LIMIT :offset, :per_page
");

foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
$stmt->bindValue(':per_page', $pagination['per_page'], PDO::PARAM_INT);
$stmt->execute();
$payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Batch load invoice allocations & accounting journal lines for Detail modal
$allocMap = [];
$journalMap = [];
if (!empty($payments)) {
    $paymentIds = array_map(fn($r) => (int)$r['id'], $payments);
    $ph = implode(',', array_fill(0, count($paymentIds), '?'));

    $stmtAl = $db->prepare("
        SELECT spa.supplier_payment_id, si.invoice_number, si.supplier_invoice_number, spa.allocated_amount
        FROM supplier_payment_allocations spa
        JOIN supplier_invoices si ON spa.supplier_invoice_id = si.id
        WHERE spa.supplier_payment_id IN ({$ph})
        ORDER BY spa.id ASC
    ");
    $stmtAl->execute($paymentIds);
    foreach ($stmtAl->fetchAll(PDO::FETCH_ASSOC) as $al) {
        $allocMap[(int)$al['supplier_payment_id']][] = [
            'invoice_number' => $al['invoice_number'],
            'vendor_invoice' => $al['supplier_invoice_number'],
            'amount'         => formatRupiah($al['allocated_amount']),
        ];
    }

    $stmtJe = $db->prepare("
        SELECT je.id AS je_id, je.ref_type, je.ref_id, je.entry_number, je.entry_date, je.status AS je_status,
               je.total_debit, je.total_credit,
               a.code AS account_code, a.name AS account_name, jel.description AS line_desc, jel.debit, jel.credit
        FROM journal_entries je
        JOIN journal_entry_lines jel ON jel.journal_entry_id = je.id
        JOIN accounts a ON jel.account_id = a.id
        WHERE je.ref_type = 'supplier_payment' AND je.ref_id IN ({$ph})
        ORDER BY je.id ASC, jel.id ASC
    ");
    $stmtJe->execute($paymentIds);
    $jeIds = [];
    foreach ($stmtJe->fetchAll(PDO::FETCH_ASSOC) as $jl) {
        $pid = (int)$jl['ref_id'];
        $jid = (int)$jl['je_id'];
        $jeIds[$jid] = $pid;
        if (!isset($journalMap[$pid][$jid])) {
            $journalMap[$pid][$jid] = [
                'entry_number' => $jl['entry_number'],
                'entry_date'   => formatDate($jl['entry_date']),
                'status'       => $jl['je_status'],
                'is_reversal'  => false,
                'total_debit'  => (float)$jl['total_debit'],
                'total_credit' => (float)$jl['total_credit'],
                'lines'        => [],
            ];
        }
        $journalMap[$pid][$jid]['lines'][] = [
            'account_code' => $jl['account_code'],
            'account_name' => $jl['account_name'],
            'description'  => $jl['line_desc'],
            'debit'        => (float)$jl['debit'],
            'credit'       => (float)$jl['credit'],
        ];
    }

    if (!empty($jeIds)) {
        $origJeList = array_keys($jeIds);
        $phJe = implode(',', array_fill(0, count($origJeList), '?'));
        $stmtRev = $db->prepare("
            SELECT je.id AS je_id, je.ref_id AS orig_je_id, je.entry_number, je.entry_date, je.status AS je_status,
                   je.total_debit, je.total_credit,
                   a.code AS account_code, a.name AS account_name, jel.description AS line_desc, jel.debit, jel.credit
            FROM journal_entries je
            JOIN journal_entry_lines jel ON jel.journal_entry_id = je.id
            JOIN accounts a ON jel.account_id = a.id
            WHERE je.ref_type = 'reversal' AND je.ref_id IN ({$phJe})
            ORDER BY je.id ASC, jel.id ASC
        ");
        $stmtRev->execute($origJeList);
        foreach ($stmtRev->fetchAll(PDO::FETCH_ASSOC) as $rl) {
            $pid = $jeIds[(int)$rl['orig_je_id']] ?? 0;
            $jid = (int)$rl['je_id'];
            if (!$pid) continue;
            if (!isset($journalMap[$pid][$jid])) {
                $journalMap[$pid][$jid] = [
                    'entry_number' => $rl['entry_number'],
                    'entry_date'   => formatDate($rl['entry_date']),
                    'status'       => $rl['je_status'],
                    'is_reversal'  => true,
                    'total_debit'  => (float)$rl['total_debit'],
                    'total_credit' => (float)$rl['total_credit'],
                    'lines'        => [],
                ];
            }
            $journalMap[$pid][$jid]['lines'][] = [
                'account_code' => $rl['account_code'],
                'account_name' => $rl['account_name'],
                'description'  => $rl['line_desc'],
                'debit'        => (float)$rl['debit'],
                'credit'       => (float)$rl['credit'],
            ];
        }
    }
}

include __DIR__ . '/../../includes/header.php';
?>

<style>
.sp-search-group {
    flex: 1 1 260px;
    min-width: 240px;
    max-width: 460px;
}
.sp-search-group input {
    width: 100%;
    box-sizing: border-box;
}
#payment-detail-modal.modal-backdrop,
#void-payment-modal.modal-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    z-index: 1060;
    justify-content: center;
    align-items: center;
    padding: 16px;
    box-sizing: border-box;
    overflow-y: auto;
}
#payment-detail-modal.modal-backdrop.show,
#void-payment-modal.modal-backdrop.show {
    display: flex !important;
}
#payment-detail-modal .modal-dialog {
    width: 100%;
    max-width: 720px;
    max-height: 90vh;
    margin: auto;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    box-sizing: border-box;
}
#void-payment-modal .modal-dialog {
    width: 100%;
    max-width: 480px;
    max-height: 90vh;
    margin: auto;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    box-sizing: border-box;
}
#payment-detail-modal .modal-body,
#void-payment-modal .modal-body {
    overflow-y: auto;
    max-height: calc(90vh - 130px);
    box-sizing: border-box;
}
@media (max-width: 640px) {
    #payment-detail-modal .detail-grid {
        grid-template-columns: 1fr !important;
    }
}
</style>

<div class="page-header">
    <div>
        <h1 class="page-title">Pelunasan &amp; Pengeluaran Kas/Bank (Supplier Payments)</h1>
        <div class="page-subtitle">Siklus Pengeluaran &bull; Bukti Transfer Bank / Kas Tunai dan Pengurangan Saldo Utang Pemasok</div>
    </div>
    <div class="page-actions">
        <?php if ($canCreate): ?>
        <a href="index.php?page=expenditure_procurement/payment_create" class="btn btn-primary">
            + Catat Pembayaran Baru
        </a>
        <?php endif; ?>
    </div>
</div>

<form action="index.php" method="GET" class="filter-bar">
    <input type="hidden" name="page" value="expenditure_procurement/payments">
    <div class="filter-group sp-search-group">
        <input type="text" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Cari nomor pembayaran, nama pemasok, akun, atau no. ref bank...">
    </div>
    <div class="filter-group">
        <select name="status" class="form-control" style="min-width: 160px;">
            <option value="">-- Semua Status --</option>
            <option value="posted" <?= $statusFilter === 'posted' ? 'selected' : '' ?>>Diposting</option>
            <option value="cancelled" <?= $statusFilter === 'cancelled' ? 'selected' : '' ?>>Dibatalkan</option>
        </select>
    </div>
    <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
    <?php if ($search !== '' || $statusFilter !== ''): ?>
        <a href="index.php?page=expenditure_procurement/payments" class="btn btn-sm btn-secondary">Reset</a>
    <?php endif; ?>
</form>

<div class="card">
    <div class="table-responsive">
        <table class="table table-striped">
            <thead>
                <tr>
                    <th>No. Pembayaran</th>
                    <th>Tanggal Bayar</th>
                    <th>Pemasok / Vendor</th>
                    <th>Metode Pembayaran</th>
                    <th>Akun Kas/Bank &amp; Referensi</th>
                    <th class="text-right">Total Pembayaran</th>
                    <th>Petugas Treasury</th>
                    <th class="text-center">Status</th>
                    <th class="text-center">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($payments)): ?>
                    <tr>
                        <td colspan="9" class="text-center" style="padding: 28px; color: var(--text-muted);">
                            Belum ada transaksi pembayaran pemasok yang cocok dengan filter.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($payments as $p):
                        $pid = (int)$p['id'];
                        $mKey = strtolower((string)$p['payment_method']);
                        $mLabel = $methodLabels[$mKey] ?? ucfirst($mKey);
                        $refTrim = trim((string)($p['bank_ref'] ?? ''));
                        $isNonCashMissingRef = ($mKey !== 'cash' && $refTrim === '');
                        $isCashWithBankLabel = ($mKey === 'cash' && stripos((string)$p['bank_name'], 'Bank') !== false);
                        $sLabel = $statusLabels[$p['status']] ?? $p['status'];

                        $detailPayload = json_encode([
                            'number'        => (string)$p['payment_number'],
                            'date'          => formatDate($p['payment_date']),
                            'supplier'      => $p['supplier_name'] . ' (' . $p['supplier_code'] . ')',
                            'method'        => $mLabel . ' - ' . ($p['bank_name'] ?: '-'),
                            'method_key'    => $mKey,
                            'bank_ref'      => $refTrim,
                            'missing_ref'   => $isNonCashMissingRef,
                            'cash_mismatch' => $isCashWithBankLabel,
                            'amount'        => formatRupiah($p['amount']),
                            'allocations'   => $allocMap[$pid] ?? [],
                            'journals'      => array_values($journalMap[$pid] ?? []),
                            'creator'       => $p['creator_name'] ?: '-',
                            'status'        => (string)$p['status'],
                            'status_label'  => $sLabel,
                            'notes'         => trim((string)($p['notes'] ?? '')) ?: '-',
                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                        if ($detailPayload === false) {
                            $detailPayload = '{}';
                        }
                    ?>
                        <tr>
                            <td><strong><?= e($p['payment_number']) ?></strong></td>
                            <td><?= formatDate($p['payment_date']) ?></td>
                            <td><?= e($p['supplier_name']) ?></td>
                            <td>
                                <span class="badge <?= $mKey === 'cash' ? 'badge-warning' : 'badge-info' ?>"><?= e($mLabel) ?></span>
                            </td>
                            <td>
                                <div><?= e($p['bank_name'] ?: '-') ?></div>
                                <?php if ($isNonCashMissingRef): ?>
                                    <span class="badge badge-warning" title="Data historis belum memiliki nomor referensi bank">Belum Ada Ref. (Historis)</span>
                                <?php elseif ($mKey === 'cash'): ?>
                                    <span style="font-size: 11.5px; color: var(--text-muted);"><?= $refTrim !== '' ? e($refTrim) : 'Tunai (Non-Bank)' ?></span>
                                    <?php if ($isCashWithBankLabel): ?>
                                        <span class="badge badge-warning" title="Data historis: metode Kas Tunai tercatat dengan label Bank">Audit Historis</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <code><?= e($refTrim) ?></code>
                                <?php endif; ?>
                            </td>
                            <td class="text-right font-weight-bold" style="color: var(--primary); font-size: 13.5px;">
                                <?= formatRupiah($p['amount']) ?>
                            </td>
                            <td><?= e($p['creator_name'] ?: '-') ?></td>
                            <td class="text-center"><?= getStatusBadge($p['status']) ?></td>
                            <td class="text-center" style="white-space: nowrap;">
                                <button type="button"
                                        class="btn btn-sm btn-secondary btn-payment-detail"
                                        data-payment="<?= htmlspecialchars($detailPayload, ENT_QUOTES, 'UTF-8') ?>">
                                    Detail
                                </button>
                                <?= docPdfButton('supplier_payment', $pid, 'PDF A4', 'btn btn-sm btn-outline-secondary') ?>
                                <?php if ($canVoid && $p['status'] !== 'cancelled'): ?>
                                    <button type="button"
                                            class="btn btn-sm btn-danger btn-payment-void"
                                            data-payment-id="<?= $pid ?>"
                                            data-payment-number="<?= e($p['payment_number']) ?>">
                                        Void
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer">
        <?= renderPagination($pagination, 'index.php?page=expenditure_procurement/payments&q=' . urlencode($search) . '&status=' . urlencode($statusFilter)) ?>
    </div>
</div>

<!-- Modal Detail Pembayaran -->
<div id="payment-detail-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="pdm-title">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title" id="pdm-title">Detail Pembayaran Pemasok</h3>
            <button type="button" class="modal-close" onclick="closePaymentModals()" aria-label="Tutup">&times;</button>
        </div>
        <div class="modal-body">
            <div class="detail-grid" style="grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 16px;">
                <div class="detail-item">
                    <div class="detail-label">Nomor Pembayaran</div>
                    <div class="detail-value"><code id="pdm-number"></code></div>
                </div>
                <div class="detail-item">
                    <div class="detail-label">Tanggal Pembayaran</div>
                    <div class="detail-value" id="pdm-date"></div>
                </div>
                <div class="detail-item">
                    <div class="detail-label">Pemasok</div>
                    <div class="detail-value" id="pdm-supplier"></div>
                </div>
                <div class="detail-item">
                    <div class="detail-label">Total Pembayaran</div>
                    <div class="detail-value" id="pdm-amount" style="color: var(--primary); font-weight: 700;"></div>
                </div>
                <div class="detail-item">
                    <div class="detail-label">Metode &amp; Akun Kas/Bank</div>
                    <div class="detail-value" id="pdm-method"></div>
                </div>
                <div class="detail-item">
                    <div class="detail-label">No. Referensi Bank</div>
                    <div class="detail-value" id="pdm-ref"></div>
                </div>
                <div class="detail-item">
                    <div class="detail-label">Petugas Treasury</div>
                    <div class="detail-value" id="pdm-creator"></div>
                </div>
                <div class="detail-item">
                    <div class="detail-label">Status</div>
                    <div class="detail-value" id="pdm-status"></div>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">Faktur Pemasok Terbayar</label>
                <div id="pdm-invoices" style="padding: 8px 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; font-size: 13px;"></div>
            </div>

            <div class="form-group">
                <label class="form-label">Rincian Jurnal Akuntansi</label>
                <div id="pdm-journals"></div>
            </div>

            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label">Catatan</label>
                <div id="pdm-notes" style="padding: 8px 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; font-size: 13px;"></div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closePaymentModals()">Tutup</button>
        </div>
    </div>
</div>

<!-- Modal Void / Batalkan Pembayaran -->
<div id="void-payment-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="vpm-title">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title" id="vpm-title">Void / Batalkan Pembayaran: <span id="vpm-number"></span></h3>
            <button type="button" class="modal-close" onclick="closePaymentModals()" aria-label="Tutup">&times;</button>
        </div>
        <form action="index.php?page=expenditure_procurement/payments" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="void_payment">
            <input type="hidden" name="payment_id" id="vpm-id" value="">
            <div class="modal-body">
                <p style="color: var(--danger); font-size: 13.5px; margin-bottom: 12px;">
                    Perhatian: Membatalkan pembayaran ini akan memulihkan saldo utang faktur pemasok dan secara otomatis menerbitkan Jurnal Pembalik pada buku besar kas/bank.
                </p>
                <div class="form-group" style="margin-bottom: 0;">
                    <label class="form-label required">Alasan Pembatalan / Void (min. 5 karakter)</label>
                    <textarea name="void_reason" id="vpm-reason" class="form-control" rows="3" minlength="5" required placeholder="Contoh: Kesalahan rekening tujuan transfer, cek gagal kliring..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closePaymentModals()">Batal</button>
                <button type="submit" class="btn btn-danger">Ya, Void &amp; Balikkan Jurnal</button>
            </div>
        </form>
    </div>
</div>

<script>
function formatIdr(val) {
    var n = Math.round(Number(val || 0) * 100) / 100;
    return 'Rp ' + n.toLocaleString('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
}

function closePaymentModals() {
    ['payment-detail-modal', 'void-payment-modal'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) {
            el.classList.remove('active', 'show');
            el.style.display = 'none';
        }
    });
    document.body.style.overflow = '';
}

function openSinglePaymentModal(id) {
    closePaymentModals();
    var el = document.getElementById(id);
    if (!el) return;
    el.classList.add('active', 'show');
    el.style.display = 'flex';
    document.body.style.overflow = 'hidden';
}

function escapeHtml(s) {
    return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function showPaymentDetail(data) {
    if (!data || typeof data !== 'object') return;
    document.getElementById('pdm-title').textContent = 'Detail Pembayaran: ' + (data.number || '-');
    document.getElementById('pdm-number').textContent = data.number || '-';
    document.getElementById('pdm-date').textContent = data.date || '-';
    document.getElementById('pdm-supplier').textContent = data.supplier || '-';
    document.getElementById('pdm-amount').textContent = data.amount || '-';
    document.getElementById('pdm-method').textContent = data.method || '-';
    document.getElementById('pdm-creator').textContent = data.creator || '-';

    var refEl = document.getElementById('pdm-ref');
    refEl.innerHTML = '';
    if (data.missing_ref) {
        refEl.innerHTML = '<span class="badge badge-warning">Belum Ada Ref. Bank (Data Historis)</span>';
    } else if (data.method_key === 'cash' && !data.bank_ref) {
        refEl.textContent = 'Tunai (Non-Bank)';
    } else {
        refEl.innerHTML = '<code>' + escapeHtml(data.bank_ref || '-') + '</code>';
    }

    var statusContainer = document.getElementById('pdm-status');
    statusContainer.innerHTML = '';
    var badge = document.createElement('span');
    badge.className = 'badge badge-' + (data.status === 'posted' ? 'success' : (data.status === 'cancelled' ? 'secondary' : 'warning'));
    badge.textContent = data.status_label || data.status || '-';
    statusContainer.appendChild(badge);

    var invBox = document.getElementById('pdm-invoices');
    if (Array.isArray(data.allocations) && data.allocations.length > 0) {
        invBox.innerHTML = data.allocations.map(function (a) {
            return '<div><strong>' + escapeHtml(a.invoice_number) + '</strong> (' + escapeHtml(a.vendor_invoice) + ') &mdash; <strong>' + escapeHtml(a.amount) + '</strong></div>';
        }).join('');
    } else {
        invBox.textContent = '-';
    }

    var jBox = document.getElementById('pdm-journals');
    if (Array.isArray(data.journals) && data.journals.length > 0) {
        jBox.innerHTML = data.journals.map(function (je) {
            var title = (je.is_reversal ? 'Jurnal Pembalik: ' : 'Jurnal: ') + escapeHtml(je.entry_number) + ' (' + escapeHtml(je.entry_date) + ')';
            var rows = (je.lines || []).map(function (ln) {
                return '<tr>'
                    + '<td><code>' + escapeHtml(ln.account_code) + '</code></td>'
                    + '<td>' + escapeHtml(ln.account_name) + '</td>'
                    + '<td class="text-right">' + (ln.debit > 0 ? formatIdr(ln.debit) : '-') + '</td>'
                    + '<td class="text-right">' + (ln.credit > 0 ? formatIdr(ln.credit) : '-') + '</td>'
                    + '</tr>';
            }).join('');
            return '<div style="margin-bottom:10px; border:1px solid #e2e8f0; border-radius:6px; overflow:hidden;">'
                + '<div style="background:#f8fafc; padding:6px 10px; font-size:12px; font-weight:600; border-bottom:1px solid #e2e8f0;">' + title + '</div>'
                + '<div class="table-responsive"><table class="table" style="margin:0; font-size:12.5px;">'
                + '<thead><tr><th>Kode Akun</th><th>Nama Akun</th><th class="text-right">Debit</th><th class="text-right">Kredit</th></tr></thead>'
                + '<tbody>' + rows + '</tbody>'
                + '<tfoot><tr style="background:#f8fafc; font-weight:700;"><td colspan="2">Total</td>'
                + '<td class="text-right">' + formatIdr(je.total_debit) + '</td>'
                + '<td class="text-right">' + formatIdr(je.total_credit) + '</td></tr></tfoot>'
                + '</table></div></div>';
        }).join('');
    } else {
        jBox.innerHTML = '<div style="padding:8px 12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; font-size:12.5px; color:#64748b;">Tidak ada rincian jurnal tercatat.</div>';
    }

    document.getElementById('pdm-notes').textContent = data.notes || '-';
    openSinglePaymentModal('payment-detail-modal');
}

function openVoidModal(id, number) {
    document.getElementById('vpm-id').value = id || '';
    document.getElementById('vpm-number').textContent = number || '';
    var reasonEl = document.getElementById('vpm-reason');
    if (reasonEl) reasonEl.value = '';
    openSinglePaymentModal('void-payment-modal');
}

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.btn-payment-detail').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            try {
                var payload = JSON.parse(btn.getAttribute('data-payment') || '{}');
                showPaymentDetail(payload);
            } catch (err) {
                console.error('Gagal membaca detail pembayaran:', err);
            }
        });
    });

    document.querySelectorAll('.btn-payment-void').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            openVoidModal(btn.getAttribute('data-payment-id'), btn.getAttribute('data-payment-number'));
        });
    });

    ['payment-detail-modal', 'void-payment-modal'].forEach(function (id) {
        var modal = document.getElementById(id);
        if (modal) {
            modal.addEventListener('click', function (e) {
                if (e.target === modal) closePaymentModals();
            });
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closePaymentModals();
    });
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
