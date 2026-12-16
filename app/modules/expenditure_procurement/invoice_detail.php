<?php
/**
 * Modul Pengeluaran: Detail Faktur Pemasok & AP Voucher
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

requireLogin();
enforcePageAccess('expenditure_procurement/invoice_detail');

$pageTitle = 'Detail Faktur Pemasok & Utang Usaha';
$breadcrumbCategory = 'Pengeluaran';

$db = getDbConnection();
$user = currentUser();

$invId = (int)($_GET['id'] ?? 0);
if ($invId <= 0) {
    setFlash('error', 'ID Faktur tidak valid.');
    header('Location: index.php?page=expenditure_procurement/invoices');
    exit;
}

// Fetch Invoice Header
$stmt = $db->prepare("
    SELECT si.*, s.name AS supplier_name, s.code AS supplier_code, s.phone AS supplier_phone,
           po.po_number, gr.gr_number, apv.voucher_number, apv.status AS voucher_status,
           twm.match_status, twm.qty_diff, twm.value_diff, twm.notes AS match_notes
    FROM supplier_invoices si
    JOIN suppliers s ON si.supplier_id = s.id
    LEFT JOIN purchase_orders po ON si.purchase_order_id = po.id
    LEFT JOIN goods_receipts gr ON si.goods_receipt_id = gr.id
    LEFT JOIN ap_vouchers apv ON si.id = apv.supplier_invoice_id
    LEFT JOIN three_way_matches twm ON si.id = twm.supplier_invoice_id
    WHERE si.id = :id
");
$stmt->execute([':id' => $invId]);
$inv = $stmt->fetch();

if (!$inv) {
    setFlash('error', 'Data Faktur Pemasok tidak ditemukan.');
    header('Location: index.php?page=expenditure_procurement/invoices');
    exit;
}

// Handle Cancellation Action
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'cancel_invoice') {
            if ($inv['status'] === 'cancelled') {
                throw new Exception("Faktur tagihan pemasok sudah dibatalkan sebelumnya.");
            }

            $cancelReason = trim($_POST['cancel_reason'] ?? '');
            if (empty($cancelReason)) {
                throw new Exception('Alasan pembatalan faktur pemasok wajib diisi.');
            }

            // Check if payment has been made
            if ((float)$inv['paid_amount'] > 0) {
                throw new Exception("Faktur {$inv['invoice_number']} tidak dapat dibatalkan karena telah memiliki pembayaran tercatat sebesar " . formatRupiah($inv['paid_amount']) . ".");
            }

            $refs = checkRecordReferences('supplier_invoices', $invId, $db);
            if (!empty($refs)) {
                throw new Exception("Faktur {$inv['invoice_number']} tidak dapat dibatalkan karena memiliki keterkaitan transaksi: " . implode(', ', $refs));
            }

            $db->beginTransaction();

            // 1. Revert/Cancel AP Voucher linked to this invoice
            $db->prepare("
                UPDATE ap_vouchers 
                SET status = 'cancelled', notes = CONCAT_WS(' | Batal: ', notes, :reason), 
                    updated_at = NOW(), updated_by = :uid 
                WHERE supplier_invoice_id = :id
            ")->execute([
                ':reason' => $cancelReason,
                ':uid'    => $user['id'],
                ':id'     => $invId,
            ]);

            // 2. Reverse Posted Journal Entry or Cancel Draft Journal Entry
            JournalService::reverseEntryByRef(
                'supplier_invoice',
                $invId,
                "Pembatalan Faktur Pemasok {$inv['invoice_number']}: {$cancelReason}",
                $user['id'],
                $db
            );
            $db->prepare("
                UPDATE journal_entries
                SET status = 'cancelled', updated_at = NOW(), updated_by = :uid
                WHERE ref_type = 'supplier_invoice' AND ref_id = :id AND status = 'draft'
            ")->execute([':uid' => $user['id'], ':id' => $invId]);

            // 3. Update Invoice status to cancelled
            $db->prepare("
                UPDATE supplier_invoices 
                SET status = 'cancelled', notes = CONCAT_WS(' | Batal: ', notes, :reason), 
                    balance = 0, updated_at = NOW(), updated_by = :uid 
                WHERE id = :id
            ")->execute([
                ':reason' => $cancelReason,
                ':uid'    => $user['id'],
                ':id'     => $invId,
            ]);

            logAudit($user['id'], 'cancel', 'supplier_invoices', $invId, ['status' => $inv['status']], [
                'status' => 'cancelled',
                'reason' => $cancelReason,
            ]);

            $db->commit();
            setFlash('success', "Faktur Pemasok {$inv['invoice_number']} berhasil dibatalkan beserta pembalikan voucher utang dan jurnal buku besar.");
            header("Location: index.php?page=expenditure_procurement/invoice_detail&id={$invId}");
            exit;
        } elseif ($action === 'authorize_discrepancy') {
            if (!in_array($user['role_code'] ?? '', ['admin', 'manager'], true)) {
                throw new Exception('Hanya Manager atau Admin yang berwenang mengotorisasi selisih Three-Way Matching.');
            }
            if ($inv['status'] !== 'disputed') {
                throw new Exception('Faktur ini tidak berada dalam status sengketa (disputed).');
            }
            $authReason = trim($_POST['discrepancy_reason'] ?? '');
            if (empty($authReason)) {
                throw new Exception('Alasan / catatan otorisasi selisih wajib diisi.');
            }

            $db->beginTransaction();

            $db->prepare("
                UPDATE supplier_invoices
                SET status = 'verified', discrepancy_reason = :reason, updated_at = NOW(), updated_by = :uid
                WHERE id = :id
            ")->execute([':reason' => $authReason, ':uid' => $user['id'], ':id' => $invId]);

            $db->prepare("
                UPDATE ap_vouchers
                SET status = 'verified', updated_at = NOW(), updated_by = :uid
                WHERE supplier_invoice_id = :id AND status = 'draft'
            ")->execute([':uid' => $user['id'], ':id' => $invId]);

            $db->prepare("
                UPDATE journal_entries
                SET status = 'posted', posted_by = :uid, posted_at = NOW(), updated_at = NOW(), updated_by = :uid2
                WHERE ref_type = 'supplier_invoice' AND ref_id = :id AND status = 'draft'
            ")->execute([':uid' => $user['id'], ':uid2' => $user['id'], ':id' => $invId]);

            if (class_exists('ApprovalService')) {
                ApprovalService::approve('supplier_invoice', $invId, $inv['invoice_number'], $user['id'], $authReason, $db);
            }

            logAudit($user['id'], 'authorize_discrepancy', 'supplier_invoices', $invId, ['status' => 'disputed'], [
                'status'             => 'verified',
                'discrepancy_reason' => $authReason,
            ]);

            $db->commit();
            setFlash('success', "Selisih Three-Way Matching untuk {$inv['invoice_number']} telah diotorisasi. AP Voucher dan Jurnal resmi diposting.");
            header("Location: index.php?page=expenditure_procurement/invoice_detail&id={$invId}");
            exit;
        }
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        setFlash('error', $e->getMessage());
        header("Location: index.php?page=expenditure_procurement/invoice_detail&id={$invId}");
        exit;
    }
}

// Fetch Three-Way Matching Item Comparison (GR + PO items)
$twmItems = [];
if (!empty($inv['goods_receipt_id'])) {
    $stmtTwmItems = $db->prepare("
        SELECT gri.item_id, gri.qty_received, gri.qty_accepted, gri.qty_rejected,
               COALESCE(poi.qty_ordered, poi_fb.qty_ordered, gri.qty_received) AS qty_ordered,
               COALESCE(poi.unit_price, poi_fb.unit_price, 0) AS unit_price,
               i.code AS item_code, i.name AS item_name, COALESCE(u.name, 'unit') AS unit_name
        FROM goods_receipt_items gri
        LEFT JOIN purchase_order_items poi ON gri.purchase_order_item_id = poi.id
        LEFT JOIN goods_receipts gr ON gri.goods_receipt_id = gr.id
        LEFT JOIN purchase_order_items poi_fb ON (poi_fb.purchase_order_id = gr.purchase_order_id AND poi_fb.item_id = gri.item_id)
        JOIN items i ON gri.item_id = i.id
        LEFT JOIN units u ON i.unit_id = u.id
        WHERE gri.goods_receipt_id = :gr_id
        ORDER BY gri.id ASC
    ");
    $stmtTwmItems->execute([':gr_id' => $inv['goods_receipt_id']]);
    $twmItems = $stmtTwmItems->fetchAll();
} elseif (!empty($inv['purchase_order_id'])) {
    $stmtPoItems = $db->prepare("
        SELECT poi.item_id, poi.qty_ordered, 0 AS qty_received, 0 AS qty_accepted, 0 AS qty_rejected,
               poi.unit_price, i.code AS item_code, i.name AS item_name, COALESCE(u.name, 'unit') AS unit_name
        FROM purchase_order_items poi
        JOIN items i ON poi.item_id = i.id
        LEFT JOIN units u ON i.unit_id = u.id
        WHERE poi.purchase_order_id = :po_id
        ORDER BY poi.id ASC
    ");
    $stmtPoItems->execute([':po_id' => $inv['purchase_order_id']]);
    $twmItems = $stmtPoItems->fetchAll();
}

$twmPoTotal = 0.0;
$twmGrTotal = 0.0;
$twmQtyDiffTotal = 0.0;
foreach ($twmItems as &$ti) {
    $ti['po_subtotal'] = round((float)$ti['qty_ordered'] * (float)$ti['unit_price'], 2);
    $ti['gr_subtotal'] = round((float)$ti['qty_accepted'] * (float)$ti['unit_price'], 2);
    $ti['qty_diff']    = round((float)$ti['qty_ordered'] - (float)$ti['qty_accepted'], 2);
    $twmPoTotal += $ti['po_subtotal'];
    $twmGrTotal += $ti['gr_subtotal'];
    $twmQtyDiffTotal += abs($ti['qty_diff']);
}
unset($ti);

$invSubtotal = (float)$inv['subtotal'];
$invTax      = (float)$inv['tax_amount'];
$invTotal    = (float)$inv['total_amount'];
$actualValueDiff = round(abs($invSubtotal - $twmGrTotal), 2);
if (!empty($twmItems)) {
    if ($actualValueDiff > 1.0) {
        $computedMatchStatus = 'price_discrepancy';
    } elseif ($twmQtyDiffTotal > 0.001) {
        $computedMatchStatus = 'qty_discrepancy';
    } else {
        $computedMatchStatus = 'matched';
    }
} else {
    $computedMatchStatus = $inv['match_status'] ?: 'matched';
}

// Fetch Payment Allocations
$stmtPayments = $db->prepare("
    SELECT spa.allocated_amount, sp.payment_number, sp.payment_date, sp.payment_method, sp.bank_name, sp.bank_ref, sp.status
    FROM supplier_payment_allocations spa
    JOIN supplier_payments sp ON spa.supplier_payment_id = sp.id
    WHERE spa.supplier_invoice_id = :id
    ORDER BY sp.id DESC
");
$stmtPayments->execute([':id' => $invId]);
$payments = $stmtPayments->fetchAll();

// Compute valid payments, active debit memos, and exact remaining balance (without clamping negative over-credit to 0)
$realPaid = 0.0;
foreach ($payments as $pRow) {
    if (($pRow['status'] ?? '') !== 'cancelled') {
        $realPaid += (float)$pRow['allocated_amount'];
    }
}
$realPaid = round($realPaid, 2);

$stmtDm = $db->prepare("SELECT id, memo_number, memo_date, amount, reason, status FROM debit_memos WHERE supplier_invoice_id = :id ORDER BY id DESC");
$stmtDm->execute([':id' => $invId]);
$debitMemos = $stmtDm->fetchAll(PDO::FETCH_ASSOC);
$realDm = 0.0;
foreach ($debitMemos as $dmRow) {
    if (($dmRow['status'] ?? '') === 'applied') {
        $realDm += (float)$dmRow['amount'];
    }
}
$realDm = round($realDm, 2);

$computedBalance = round($invTotal - $realPaid - $realDm, 2);
$isCancelled = ($inv['status'] === 'cancelled');
$isDraft = ($inv['status'] === 'draft');
$isOverCredit = (!$isCancelled && $computedBalance < -0.01);

if ($isCancelled) {
    $payStatusBadge = '<span class="badge badge-secondary">Dibatalkan</span>';
    $displayBalance = 0.0;
} elseif ($isDraft) {
    $payStatusBadge = '<span class="badge badge-secondary">Draf</span>';
    $displayBalance = $computedBalance;
} elseif ($isOverCredit) {
    $payStatusBadge = '<span class="badge badge-danger">Kelebihan Kredit (Over-Credit)</span>';
    $displayBalance = $computedBalance;
} elseif (abs($computedBalance) <= 0.01) {
    $payStatusBadge = '<span class="badge badge-success">Lunas</span>';
    $displayBalance = 0.0;
} elseif ($realPaid > 0.01 || $realDm > 0.01) {
    $payStatusBadge = '<span class="badge badge-warning">Lunas Sebagian</span>';
    $displayBalance = $computedBalance;
} else {
    $payStatusBadge = '<span class="badge badge-info">Belum Dibayar</span>';
    $displayBalance = $computedBalance;
}

// Fetch Related Journal Entries & Lines
$stmtJv = $db->prepare("
    SELECT je.*, u.full_name AS poster_name
    FROM journal_entries je
    LEFT JOIN users u ON je.created_by = u.id
    WHERE je.ref_type = 'supplier_invoice' AND je.ref_id = :id
    ORDER BY je.id ASC
");
$stmtJv->execute([':id' => $invId]);
$journals = $stmtJv->fetchAll();

$stmtJvLines = $db->prepare("
    SELECT jel.*, acc.code AS account_code, acc.name AS account_name
    FROM journal_entry_lines jel
    JOIN accounts acc ON jel.account_id = acc.id
    WHERE jel.journal_entry_id = :je_id
    ORDER BY jel.id ASC
");
foreach ($journals as &$jv) {
    $stmtJvLines->execute([':je_id' => $jv['id']]);
    $jv['lines'] = $stmtJvLines->fetchAll();
}
unset($jv);

require_once __DIR__ . '/../../includes/document_pdf.php';
include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Faktur Pemasok: <?= e($inv['invoice_number']) ?></h1>
        <div class="page-subtitle">
            No. Vendor: <code><?= e($inv['supplier_invoice_number']) ?></code>
            &bull; Status Pembayaran: <?= $payStatusBadge ?>
            &bull; Matching 3-Arah: <?= getStatusBadge($computedMatchStatus) ?>
            <?php if ($inv['status'] === 'disputed'): ?>
                &bull; <span class="badge badge-danger">Sengketa</span>
            <?php endif; ?>
        </div>
    </div>
    <div class="page-actions" style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="index.php?page=expenditure_procurement/invoices" class="btn btn-secondary">&laquo; Kembali</a>
        <?= docPdfButton('supplier_invoice', (int)$inv['id']) ?>
        
        <?php if (in_array($inv['status'], ['verified', 'matched', 'partially_paid'], true) && $computedBalance > 0.01): ?>
            <a href="index.php?page=expenditure_procurement/payment_create&invoice_id=<?= $inv['id'] ?>" class="btn btn-success">
                Bayar Utang Pemasok
            </a>
        <?php endif; ?>

        <?php if ($inv['status'] === 'disputed' && in_array($user['role_code'] ?? '', ['admin', 'manager'], true)): ?>
            <button type="button" class="btn btn-primary" onclick="openModal('authorize-discrepancy-modal')">
                Otorisasi &amp; Posting Selisih
            </button>
        <?php endif; ?>

        <?php if ($inv['status'] !== 'cancelled' && $realPaid <= 0.01 && $realDm <= 0.01): ?>
            <button type="button" class="btn btn-danger" onclick="openModal('cancel-inv-modal')">
                Batalkan Faktur &amp; Jurnal
            </button>
        <?php endif; ?>
    </div>
</div>

<?php if ($isOverCredit): ?>
    <div class="alert alert-danger" style="margin-bottom: 16px;">
        <strong>Peringatan Over-Credit:</strong> Total pembayaran sah (<?= formatRupiah($realPaid) ?>) ditambah Nota Debit aktif (<?= formatRupiah($realDm) ?>) melebihi total tagihan (<?= formatRupiah($invTotal) ?>) sebesar <strong><?= formatRupiah(abs($computedBalance)) ?></strong>. Saldo negatif ditampilkan apa adanya agar selisih tidak tersembunyi; lakukan audit atau void pembayaran/nota debit yang berlebih.
    </div>
<?php endif; ?>

<?php if ($inv['status'] === 'disputed'): ?>
    <div class="alert alert-warning" style="margin-bottom: 16px;">
        <strong>Menunggu Otorisasi Selisih Three-Way Matching:</strong> Faktur ini memiliki selisih kuantitas/harga sehingga posting AP Voucher &amp; Jurnal Akuntansi (masih berstatus <em>Draf</em>) serta pembayaran utang diblokir sampai diotorisasi oleh <strong>Manager</strong> atau <strong>Admin</strong>.
    </div>
<?php endif; ?>

<div class="detail-grid">
    <div class="detail-item">
        <div class="detail-label">Nomor AP Voucher & Faktur</div>
        <div class="detail-value">
            <code><?= e($inv['voucher_number'] ?: '-') ?></code> &bull; <code><?= e($inv['invoice_number']) ?></code>
        </div>
    </div>
    <div class="detail-item">
        <div class="detail-label">Pemasok / Vendor</div>
        <div class="detail-value"><?= e($inv['supplier_name']) ?> (<?= e($inv['supplier_code']) ?>)</div>
    </div>
    <div class="detail-item">
        <div class="detail-label">Tanggal Faktur / Jatuh Tempo</div>
        <div class="detail-value">
            <?= formatDate($inv['invoice_date']) ?> &bull; Tempo: <?= formatDate($inv['due_date']) ?>
        </div>
    </div>
    <div class="detail-item">
        <div class="detail-label">Rincian Tagihan &amp; Sisa Utang</div>
        <div class="detail-value">
            <div style="font-size: 12.5px; color: var(--text-muted);">
                DPP: <?= formatRupiah($invSubtotal) ?> &bull; PPN: <?= formatRupiah($invTax) ?>
            </div>
            Total: <strong><?= formatRupiah($invTotal) ?></strong><br>
            <div style="font-size: 12.5px; color: #0369a1;">
                Pembayaran Sah: <?= formatRupiah($realPaid) ?> &bull; Nota Debit Aktif: <?= formatRupiah($realDm) ?>
            </div>
            <span style="font-size: 15px; font-weight: 700; color: <?= $isOverCredit ? '#dc2626' : ($displayBalance > 0.01 ? 'var(--danger)' : 'var(--success)') ?>;">
                Sisa Utang: <?= formatRupiah($displayBalance) ?>
            </span>
        </div>
    </div>
</div>

<!-- Three-Way Match Card -->
<div class="card" style="border-left: 4px solid <?= $computedMatchStatus === 'matched' ? 'var(--success)' : 'var(--danger)' ?>;">
    <div class="card-header">
        <span class="card-title">Hasil Rekonsiliasi Dokumen (Three-Way Matching: PO vs GR vs Invoice)</span>
        <?php if ($computedMatchStatus === 'matched'): ?>
            <span class="badge badge-success">✓ Sesuai (Matched)</span>
        <?php else: ?>
            <span class="badge badge-danger">⚠️ <?= e($computedMatchStatus) ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p><strong>Catatan Pencocokan:</strong> <?= e($inv['match_notes'] ?: '-') ?></p>
        <div style="margin-top: 8px; margin-bottom: 14px; font-size: 12.5px; color: var(--text-muted);">
            Referensi Dokumen:
            <?php if ($inv['po_number']): ?>
                <a href="index.php?page=expenditure_procurement/po_detail&id=<?= $inv['purchase_order_id'] ?>"><strong><?= e($inv['po_number']) ?></strong></a>
            <?php else: ?>
                <strong>-</strong>
            <?php endif; ?>
            &bull;
            <?php if ($inv['gr_number']): ?>
                <a href="index.php?page=expenditure_procurement/gr_detail&id=<?= $inv['goods_receipt_id'] ?>"><strong><?= e($inv['gr_number']) ?></strong></a>
            <?php else: ?>
                <strong>-</strong>
            <?php endif; ?>
        </div>

        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th style="width:40px;">No</th>
                        <th>Kode &amp; Nama Barang</th>
                        <th class="text-right">Qty PO</th>
                        <th class="text-right">Qty GR</th>
                        <th class="text-right">Selisih Qty</th>
                        <th class="text-right">Harga Satuan PO</th>
                        <th class="text-right">Nominal PO</th>
                        <th class="text-right">Nominal GR</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($twmItems)): ?>
                        <tr>
                            <td colspan="8" class="text-center" style="padding:16px; color:var(--text-muted);">
                                Rincian barang PO / GR tidak tersedia untuk faktur ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $no = 1; foreach ($twmItems as $ti): ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td>
                                    <strong><?= e($ti['item_name']) ?></strong>
                                    <div style="font-size:11px; color:var(--text-muted);"><code><?= e($ti['item_code']) ?></code> &bull; <?= e($ti['unit_name']) ?></div>
                                </td>
                                <td class="text-right"><?= formatNumber((float)$ti['qty_ordered']) ?></td>
                                <td class="text-right" style="font-weight:600; color:var(--success);"><?= formatNumber((float)$ti['qty_accepted']) ?></td>
                                <td class="text-right" style="color: <?= abs($ti['qty_diff']) > 0.001 ? 'var(--danger)' : 'var(--text-muted)' ?>;">
                                    <?= abs($ti['qty_diff']) > 0.001 ? formatNumber($ti['qty_diff']) : '0' ?>
                                </td>
                                <td class="text-right"><?= formatRupiah((float)$ti['unit_price']) ?></td>
                                <td class="text-right"><?= formatRupiah($ti['po_subtotal']) ?></td>
                                <td class="text-right font-weight-bold"><?= formatRupiah($ti['gr_subtotal']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr style="background:#f8fafc;">
                        <td colspan="6" class="text-right"><strong>Total Nilai PO vs GR (DPP):</strong></td>
                        <td class="text-right"><strong><?= formatRupiah($twmPoTotal) ?></strong></td>
                        <td class="text-right"><strong><?= formatRupiah($twmGrTotal) ?></strong></td>
                    </tr>
                    <tr style="background:#f8fafc;">
                        <td colspan="7" class="text-right">DPP Tagihan Invoice (Subtotal) / PPN / Total Tagihan:</td>
                        <td class="text-right">
                            <strong><?= formatRupiah($invSubtotal) ?></strong> + <?= formatRupiah($invTax) ?> = <strong><?= formatRupiah($invTotal) ?></strong>
                        </td>
                    </tr>
                    <tr style="background:#f8fafc; font-weight:700;">
                        <td colspan="7" class="text-right">Selisih Nilai (DPP Invoice vs GR) &amp; Status Matching Aktual:</td>
                        <td class="text-right" style="color: <?= $actualValueDiff > 1.0 ? 'var(--danger)' : 'var(--success)' ?>;">
                            <?= formatRupiah($actualValueDiff) ?> (<?= $computedMatchStatus === 'matched' ? 'Matched' : e($computedMatchStatus) ?>)
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <?php if ($computedMatchStatus !== 'matched' || (float)$inv['balance'] > 0): ?>
            <div style="margin-top: 12px; padding-top: 12px; border-top: 1px dashed #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                <span style="font-size: 12px; color: #64748b;">Ada selisih harga/kuantitas atau barang retur vendor?</span>
                <a href="index.php?page=expenditure_procurement/returns" class="btn btn-sm btn-outline-danger" style="font-size: 11.5px; text-decoration: none; padding: 4px 10px; border-radius: 4px; border: 1px solid #dc2626; color: #dc2626;">
                    📄 Terbitkan Nota Debit (Debit Memo) &rarr;
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Jurnal Akuntansi Terkait -->
<?php if (!empty($journals)): ?>
    <?php foreach ($journals as $jv):
        $totDr = 0.0;
        $totCr = 0.0;
        foreach ($jv['lines'] as $jl) {
            $totDr += (float)$jl['debit'];
            $totCr += (float)$jl['credit'];
        }
        $isBalanced = abs($totDr - $totCr) < 0.01;
    ?>
        <div class="card">
            <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <span class="card-title">Jurnal Akuntansi: <code><?= e($jv['entry_number']) ?></code> (<?= formatDate($jv['entry_date']) ?>)</span>
                <div style="display:flex; gap:8px; align-items:center;">
                    <?= getStatusBadge($jv['status']) ?>
                    <span class="badge <?= $isBalanced ? 'badge-success' : 'badge-danger' ?>">
                        <?= $isBalanced ? '✓ Berimbang' : '✕ Tidak Berimbang' ?>
                    </span>
                </div>
            </div>
            <div class="card-body" style="padding:0;">
                <div style="padding: 10px 16px; font-size: 12.5px; color: var(--text-muted); border-bottom: 1px solid #e2e8f0;">
                    <?= e($jv['description']) ?>
                </div>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Kode Akun</th>
                                <th>Nama Akun</th>
                                <th>Keterangan Baris</th>
                                <th class="text-right">Debit (Rp)</th>
                                <th class="text-right">Kredit (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($jv['lines'] as $jl): ?>
                                <tr>
                                    <td><code><?= e($jl['account_code']) ?></code></td>
                                    <td><strong><?= e($jl['account_name']) ?></strong></td>
                                    <td><?= e($jl['description'] ?: '-') ?></td>
                                    <td class="text-right"><?= (float)$jl['debit'] > 0 ? formatRupiah((float)$jl['debit']) : '-' ?></td>
                                    <td class="text-right"><?= (float)$jl['credit'] > 0 ? formatRupiah((float)$jl['credit']) : '-' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr style="background-color: #f8fafc; font-weight: 700;">
                                <td colspan="3" class="text-right">
                                    Total Jurnal (<?= $isBalanced ? 'Berimbang' : 'TIDAK BERIMBANG' ?>):
                                </td>
                                <td class="text-right" style="color: <?= $isBalanced ? 'var(--success)' : 'var(--danger)' ?>;"><?= formatRupiah($totDr) ?></td>
                                <td class="text-right" style="color: <?= $isBalanced ? 'var(--success)' : 'var(--danger)' ?>;"><?= formatRupiah($totCr) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<!-- Riwayat Pembayaran / Pelunasan -->
<div class="card">
    <div class="card-header">
        <span class="card-title">Riwayat Pembayaran ke Pemasok (Disbursement)</span>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>No. Pembayaran</th>
                    <th>Tanggal Bayar</th>
                    <th>Metode &amp; Akun Kas/Bank</th>
                    <th>Nomor Referensi Bank</th>
                    <th class="text-center">Status</th>
                    <th class="text-right">Nominal Dibayar</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($payments)): ?>
                    <tr>
                        <td colspan="6" class="text-center" style="padding: 18px; color: var(--text-muted);">
                            Belum ada riwayat pembayaran yang dialokasikan untuk faktur ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($payments as $p):
                        $pmKey = strtolower((string)$p['payment_method']);
                        $pRef = trim((string)($p['bank_ref'] ?? ''));
                    ?>
                        <tr>
                            <td><strong><?= e($p['payment_number']) ?></strong></td>
                            <td><?= formatDate($p['payment_date']) ?></td>
                            <td><?= $pmKey === 'cash' ? 'Kas Tunai' : ucfirst(e($p['payment_method'])) ?> &bull; <?= e($p['bank_name']) ?></td>
                            <td>
                                <?php if ($pmKey !== 'cash' && $pRef === ''): ?>
                                    <span class="badge badge-warning">Belum Ada Ref. (Historis)</span>
                                <?php elseif ($pmKey === 'cash' && $pRef === ''): ?>
                                    <span style="font-size: 12px; color: var(--text-muted);">Tunai (Non-Bank)</span>
                                <?php else: ?>
                                    <code><?= e($pRef) ?></code>
                                <?php endif; ?>
                            </td>
                            <td class="text-center"><?= getStatusBadge($p['status']) ?></td>
                            <td class="text-right font-weight-bold" style="color: <?= $p['status'] === 'cancelled' ? '#94a3b8; text-decoration: line-through' : 'var(--success)' ?>;"><?= formatRupiah($p['allocated_amount']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr style="background-color: #f8fafc; font-weight: 700;">
                    <td colspan="5" class="text-right">TOTAL PEMBAYARAN SAH:</td>
                    <td class="text-right" style="color: var(--success); font-size: 14px;"><?= formatRupiah($realPaid) ?></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- Modal Otorisasi Selisih Three-Way Matching -->
<div id="authorize-discrepancy-modal" class="modal-overlay">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">Otorisasi Selisih Three-Way Matching: <?= e($inv['invoice_number']) ?></h3>
            <button type="button" class="modal-close" onclick="closeModal('authorize-discrepancy-modal')">&times;</button>
        </div>
        <form action="index.php?page=expenditure_procurement/invoice_detail&id=<?= $invId ?>" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="authorize_discrepancy">
            <div class="modal-body">
                <p style="font-size: 13.5px; margin-bottom: 12px;">
                    Dengan mengotorisasi selisih ini, status faktur akan berubah menjadi <strong>Terverifikasi</strong>, AP Voucher akan diverifikasi, dan Jurnal Akuntansi akan resmi <strong>Diposting</strong> ke Buku Besar.
                </p>
                <div class="form-group">
                    <label class="form-label required">Alasan / Catatan Otorisasi Selisih</label>
                    <textarea name="discrepancy_reason" class="form-control" rows="3" required placeholder="Contoh: Selisih harga disetujui sesuai addendum PO atau pengiriman parsial disepakati..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('authorize-discrepancy-modal')">Batal</button>
                <button type="submit" class="btn btn-primary">✓ Setujui Otorisasi &amp; Posting Jurnal</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Pembatalan Faktur Pemasok -->
<div id="cancel-inv-modal" class="modal-overlay">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">Batalkan Faktur Pemasok: <?= e($inv['invoice_number']) ?></h3>
            <button type="button" class="modal-close" onclick="closeModal('cancel-inv-modal')">&times;</button>
        </div>
        <form action="index.php?page=expenditure_procurement/invoice_detail&id=<?= $invId ?>" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cancel_invoice">
            <div class="modal-body">
                <p style="color: var(--danger); font-size: 13.5px; margin-bottom: 12px;">
                    Perhatian: Pembatalan faktur ini akan membatalkan voucher utang usaha (AP Voucher) dan secara otomatis menerbitkan Jurnal Pembalik (Reversing Entry) pada buku besar akuntansi.
                </p>
                <div class="form-group">
                    <label class="form-label required">Alasan Pembatalan Faktur Pemasok</label>
                    <textarea name="cancel_reason" class="form-control" rows="3" required placeholder="Contoh: Kesalahan nominal tagihan dari vendor atau revisi invoice..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('cancel-inv-modal')">Batal</button>
                <button type="submit" class="btn btn-danger">Ya, Batalkan & Buat Jurnal Pembalik</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
