<?php
/**
 * Modul Pengeluaran: Detail Goods Receipt (GR)
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

require_once __DIR__ . '/gr_lots.php';

$pageTitle = 'Detail Penerimaan Barang';
$breadcrumbCategory = 'Pengeluaran';

$db = getDbConnection();
$user = currentUser();

$grId = (int)($_GET['id'] ?? 0);
if ($grId <= 0) {
    setFlash('error', 'ID Penerimaan Barang tidak valid.');
    header('Location: index.php?page=expenditure_procurement/gr');
    exit;
}

// Fetch GR Header
$stmt = $db->prepare("
    SELECT gr.*, s.name AS supplier_name, s.code AS supplier_code,
           po.po_number, po.po_date, w.name AS warehouse_name, u.full_name AS receiver_name
    FROM goods_receipts gr
    JOIN suppliers s ON gr.supplier_id = s.id
    JOIN purchase_orders po ON gr.purchase_order_id = po.id
    JOIN warehouses w ON gr.warehouse_id = w.id
    LEFT JOIN users u ON gr.created_by = u.id
    WHERE gr.id = :id
");
$stmt->execute([':id' => $grId]);
$gr = $stmt->fetch();

if (!$gr) {
    setFlash('error', 'Data Penerimaan Barang tidak ditemukan.');
    header('Location: index.php?page=expenditure_procurement/gr');
    exit;
}

// Fetch Items
$stmtItems = $db->prepare("
    SELECT gri.*, i.code AS item_code, i.name AS item_name, un.name AS unit_name
    FROM goods_receipt_items gri
    JOIN items i ON gri.item_id = i.id
    LEFT JOIN units un ON i.unit_id = un.id
    WHERE gri.goods_receipt_id = :gr_id
    ORDER BY gri.id ASC
");
$stmtItems->execute([':gr_id' => $grId]);
$items = $stmtItems->fetchAll();

// Check if Supplier Invoice exists for this GR
$stmtInv = $db->prepare("SELECT id, invoice_number, status, total_amount FROM supplier_invoices WHERE goods_receipt_id = :gr_id");
$stmtInv->execute([':gr_id' => $grId]);
$existingInvoice = $stmtInv->fetch();

// Handle Cancellation with Physical Inventory Reversal
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'qc_decision') {
            if (!in_array($gr['status'], ['inspecting', 'draft'])) {
                throw new Exception("Inspeksi QC hanya dapat dilakukan pada Penerimaan Barang berstatus 'Inspeksi QC' atau 'Draf'. Status saat ini: {$gr['status']}.");
            }
            if (!in_array($user['role_code'] ?? '', ['admin', 'qc', 'manager'])) {
                throw new Exception('Anda tidak memiliki wewenang untuk mencatat keputusan pengujian mutu QC bahan datang.');
            }

            $decision    = trim($_POST['decision'] ?? 'accepted'); // accepted, partially_accepted, rejected
            $inspDate    = trim($_POST['inspection_date'] ?? date('Y-m-d'));
            $parameters  = trim($_POST['parameters'] ?? 'Uji kadar air, organoleptik, dan kontaminasi bahan baku');
            $findings    = trim($_POST['findings'] ?? 'Lolos uji spesifikasi bahan baku Mayora');
            $notes       = trim($_POST['notes'] ?? '');
            $postedItems = $_POST['items'] ?? [];

            $db->beginTransaction();
            $stmtLockGr = $db->prepare('SELECT status FROM goods_receipts WHERE id = ? FOR UPDATE');
            $stmtLockGr->execute([$grId]);
            if (!in_array($stmtLockGr->fetchColumn(), ['inspecting', 'draft'], true)) {
                throw new RuntimeException('Status Penerimaan Barang sudah berubah. Muat ulang halaman sebelum mencatat QC.');
            }
            $stmtItems->execute([':gr_id' => $grId]);
            $items = $stmtItems->fetchAll();

            $totalAccepted = 0;
            $totalRejected = 0;
            $totalReceived = 0;
            $stockItemIds = [];

            foreach ($items as $it) {
                $p = $postedItems[$it['id']] ?? [];
                $acc = isset($p['qty_accepted']) ? parseDecimal($p['qty_accepted']) : (float)$it['qty_received'];
                $rej = isset($p['qty_rejected']) ? parseDecimal($p['qty_rejected']) : 0.0;
                $itemNotes = trim($p['notes'] ?? $it['notes'] ?? '');

                if ($acc < 0 || $rej < 0) {
                    throw new Exception("Kuantitas yang diterima atau ditolak tidak boleh bernilai negatif pada item: {$it['item_name']}.");
                }
                if ($acc + $rej > (float)$it['qty_received'] + 0.001) {
                    throw new Exception("Total kuantitas diterima + ditolak (" . ($acc + $rej) . ") melebihi kuantitas yang datang (" . (float)$it['qty_received'] . ") pada item: {$it['item_name']}.");
                }

                $totalAccepted += $acc;
                $totalRejected += $rej;
                $totalReceived += (float)$it['qty_received'];
                if ($acc > 0) {
                    $stockItemIds[] = $it['item_id'];
                }
            }

            // Tentukan status GR baru berdasarkan kuantitas & pilihan
            if ($totalAccepted <= 0.0001 && $totalRejected > 0) {
                $newGrStatus = 'rejected';
                $qcResult    = 'fail';
            } elseif ($totalRejected > 0 && $totalAccepted > 0) {
                $newGrStatus = 'partially_accepted';
                $qcResult    = 'conditional';
            } else {
                $newGrStatus = ($decision === 'rejected') ? 'rejected' : 'accepted';
                $qcResult    = ($newGrStatus === 'rejected') ? 'fail' : 'pass';
            }

            if ($newGrStatus !== 'rejected') {
                lockGoodsReceiptBalances($db, (int)$gr['warehouse_id'], $stockItemIds);
            }

            // Catat atau perbarui dokumen qc_inspections
            $stmtExistingQc = $db->prepare("SELECT id, inspection_number FROM qc_inspections WHERE ref_type = 'goods_receipt' AND ref_id = :grid");
            $stmtExistingQc->execute([':grid' => $grId]);
            $existingQc = $stmtExistingQc->fetch();

            if ($existingQc) {
                $qcId = $existingQc['id'];
                $inspNumber = $existingQc['inspection_number'];
                $db->prepare("
                    UPDATE qc_inspections 
                    SET parameters = :params, result = :res, findings = :find, notes = :notes,
                        inspection_date = :idate, inspector_id = :ins_id,
                        updated_at = NOW(), updated_by = :uid
                    WHERE id = :id
                ")->execute([
                    ':params' => $parameters,
                    ':res'    => $qcResult,
                    ':find'   => $findings,
                    ':notes'  => $notes,
                    ':idate'  => $inspDate,
                    ':ins_id' => $user['id'],
                    ':uid'    => $user['id'],
                    ':id'     => $qcId,
                ]);
            } else {
                $inspNumber = generateDocNumber('QC-IN', 'qc_inspections', 'inspection_number');
                $stmtNewQc = $db->prepare("
                    INSERT INTO qc_inspections 
                    (inspection_number, ref_type, ref_id, inspection_date, inspector_id, parameters, result, findings, notes, created_by, created_at)
                    VALUES 
                    (:inum, 'goods_receipt', :grid, :idate, :ins_id, :params, :res, :find, :notes, :uid, NOW())
                ");
                $stmtNewQc->execute([
                    ':inum'   => $inspNumber,
                    ':grid'   => $grId,
                    ':idate'  => $inspDate,
                    ':ins_id' => $user['id'],
                    ':params' => $parameters,
                    ':res'    => $qcResult,
                    ':find'   => $findings,
                    ':notes'  => $notes,
                    ':uid'    => $user['id'],
                ]);
                $qcId = $db->lastInsertId();
            }

            // Update item kuantitas & link QC inspection
            $stmtUpdItem = $db->prepare("
                UPDATE goods_receipt_items 
                SET qty_accepted = :acc, qty_rejected = :rej, qc_inspection_id = :qcid, notes = :notes
                WHERE id = :id
            ");

            // Periksa pergerakan stok untuk mencegah double stock
            $stmtCheckStock = $db->prepare("
                SELECT COUNT(*) FROM stock_movements 
                WHERE ref_type = 'goods_receipt' AND ref_id = :grid AND qty_in > 0
            ");
            $stmtCheckStock->execute([':grid' => $grId]);
            $alreadyStocked = ((int)$stmtCheckStock->fetchColumn() > 0);

            foreach ($items as $it) {
                $p = $postedItems[$it['id']] ?? [];
                $acc = isset($p['qty_accepted']) ? parseDecimal($p['qty_accepted']) : (float)$it['qty_received'];
                $rej = isset($p['qty_rejected']) ? parseDecimal($p['qty_rejected']) : 0.0;
                $itemNotes = trim($p['notes'] ?? $it['notes'] ?? '');

                if ($newGrStatus === 'rejected') {
                    $acc = 0.0;
                    $rej = (float)$it['qty_received'];
                }

                $stmtUpdItem->execute([
                    ':acc'   => $acc,
                    ':rej'   => $rej,
                    ':qcid'  => $qcId,
                    ':notes' => $itemNotes ?: ($acc > 0 ? 'Lolos spesifikasi QC' : 'Ditolak/Afkir QC'),
                    ':id'    => $it['id'],
                ]);

                // Tambahkan stok HANYA jika belum pernah ditambahkan & qty_accepted > 0
                if (!$alreadyStocked && $acc > 0 && in_array($newGrStatus, ['accepted', 'partially_accepted'])) {
                    InventoryService::addStock(
                        $it['item_id'],
                        $gr['warehouse_id'],
                        $acc,
                        'goods_receipt',
                        $grId,
                        $gr['gr_number'],
                        "Penerimaan bahan baku lolos QC dari PO {$gr['po_number']}",
                        $user['id'],
                        $db
                    );
                    recordGoodsReceiptLot($db, $gr, $it, $acc, (int)$qcId);
                }

                // Update progres PO items jika relevan
                $poiId = $it['purchase_order_item_id'];
                if (!$poiId) {
                    $stmtPoi = $db->prepare("SELECT id FROM purchase_order_items WHERE purchase_order_id = ? AND item_id = ? LIMIT 1");
                    $stmtPoi->execute([$gr['purchase_order_id'], $it['item_id']]);
                    $poiId = $stmtPoi->fetchColumn() ?: null;
                }
                if ($poiId && !$alreadyStocked && $acc > 0) {
                    $db->prepare("UPDATE purchase_order_items SET qty_received = qty_received + :qty_acc WHERE id = :id")->execute([
                        ':qty_acc' => $acc,
                        ':id'      => $poiId,
                    ]);
                }
            }

            // Update status PO
            $stmtPoCheck = $db->prepare("
                SELECT SUM(qty_ordered) AS total_ordered, SUM(qty_received) AS total_rec 
                FROM purchase_order_items 
                WHERE purchase_order_id = :po_id
            ");
            $stmtPoCheck->execute([':po_id' => $gr['purchase_order_id']]);
            $poTotals = $stmtPoCheck->fetch();
            $totRec = (float)($poTotals['total_rec'] ?? 0);
            $totOrd = (float)($poTotals['total_ordered'] ?? 0);

            if ($totRec <= 0.001) {
                $newPoStatus = 'approved';
            } elseif ($totRec < $totOrd) {
                $newPoStatus = 'partially_received';
            } else {
                $newPoStatus = 'received';
            }
            $db->prepare("UPDATE purchase_orders SET status = :status, updated_at = NOW(), updated_by = :uid WHERE id = :id")->execute([
                ':status' => $newPoStatus,
                ':uid'    => $user['id'],
                ':id'     => $gr['purchase_order_id'],
            ]);

            // Update status GR
            $db->prepare("
                UPDATE goods_receipts 
                SET status = :status, notes = CONCAT_WS(' | QC: ', notes, :notes),
                    updated_at = NOW(), updated_by = :uid 
                WHERE id = :id
            ")->execute([
                ':status' => $newGrStatus,
                ':notes'  => $findings,
                ':uid'    => $user['id'],
                ':id'     => $grId,
            ]);

            logAudit($user['id'], 'update', 'goods_receipts', $grId, ['status' => $gr['status']], [
                'status'         => $newGrStatus,
                'qc_inspection'  => $inspNumber,
                'total_accepted' => $totalAccepted,
                'total_rejected' => $totalRejected,
            ]);

            $db->commit();
            setFlash('success', "Pemeriksaan mutu QC ({$inspNumber}) berhasil dicatat. Status GR kini: " . strtoupper($newGrStatus) . ".");
            header("Location: index.php?page=expenditure_procurement/gr_detail&id={$grId}");
            exit;
        } elseif ($action === 'cancel_gr') {
            if ($gr['status'] === 'cancelled') {
                throw new Exception("Penerimaan barang {$gr['gr_number']} sudah dibatalkan sebelumnya.");
            }

            $cancelReason = trim($_POST['cancel_reason'] ?? '');
            if (empty($cancelReason)) {
                throw new Exception('Alasan pembatalan Penerimaan Barang wajib diisi.');
            }

            // Verify dependencies: Active invoices or returns
            $refs = checkRecordReferences('goods_receipts', $grId, $db);
            if (!empty($refs)) {
                throw new Exception("Penerimaan Barang {$gr['gr_number']} tidak dapat dibatalkan karena memiliki keterkaitan dokumen aktif: " . implode(', ', $refs));
            }

            $db->beginTransaction();
            $stmtLockGr = $db->prepare('SELECT status FROM goods_receipts WHERE id = ? FOR UPDATE');
            $stmtLockGr->execute([$grId]);
            if ($stmtLockGr->fetchColumn() !== $gr['status']) {
                throw new RuntimeException('Status Penerimaan Barang sudah berubah. Muat ulang halaman sebelum membatalkan.');
            }
            $stockLines = array_filter($items, static fn(array $line): bool => (float)$line['qty_accepted'] > 0);
            lockGoodsReceiptBalances($db, (int)$gr['warehouse_id'], array_column($stockLines, 'item_id'));

            // Revert inventory stock for accepted items
            foreach ($items as $it) {
                $qtyAcc = (float)$it['qty_accepted'];
                if ($qtyAcc > 0) {
                    reverseGoodsReceiptLot($db, (int)$it['id']);
                    InventoryService::reduceStock(
                        $it['item_id'],
                        $gr['warehouse_id'],
                        $qtyAcc,
                        'goods_receipt',
                        $grId,
                        $gr['gr_number'],
                        "Pembatalan Penerimaan Barang GR {$gr['gr_number']}: {$cancelReason}",
                        $user['id'],
                        $db
                    );
                }

                // Revert PO item qty_received
                $db->prepare("
                    UPDATE purchase_order_items 
                    SET qty_received = GREATEST(0, qty_received - :qty_acc) 
                    WHERE id = :poi_id
                ")->execute([
                    ':qty_acc' => $qtyAcc,
                    ':poi_id'  => $it['purchase_order_item_id'],
                ]);
            }

            // Recalculate PO status
            $stmtPoCheck = $db->prepare("
                SELECT SUM(qty_ordered) AS total_ordered, SUM(qty_received) AS total_rec 
                FROM purchase_order_items 
                WHERE purchase_order_id = :po_id
            ");
            $stmtPoCheck->execute([':po_id' => $gr['purchase_order_id']]);
            $poTotals = $stmtPoCheck->fetch();

            $totRec = (float)($poTotals['total_rec'] ?? 0);
            $totOrd = (float)($poTotals['total_ordered'] ?? 0);

            if ($totRec <= 0.001) {
                $newPoStatus = 'approved';
            } elseif ($totRec < $totOrd) {
                $newPoStatus = 'partially_received';
            } else {
                $newPoStatus = 'received';
            }

            $db->prepare("UPDATE purchase_orders SET status = :status, updated_at = NOW(), updated_by = :uid WHERE id = :id")->execute([
                ':status' => $newPoStatus,
                ':uid'    => $user['id'],
                ':id'     => $gr['purchase_order_id'],
            ]);

            // Update GR status to cancelled
            $db->prepare("
                UPDATE goods_receipts 
                SET status = 'cancelled', notes = CONCAT_WS(' | Batal: ', notes, :reason), 
                    updated_at = NOW(), updated_by = :uid 
                WHERE id = :id
            ")->execute([
                ':reason' => $cancelReason,
                ':uid'    => $user['id'],
                ':id'     => $grId,
            ]);

            logAudit($user['id'], 'cancel', 'goods_receipts', $grId, ['status' => $gr['status']], [
                'status' => 'cancelled',
                'reason' => $cancelReason,
            ]);

            $db->commit();
            setFlash('success', "Penerimaan Barang {$gr['gr_number']} berhasil dibatalkan. Kuantitas stok gudang dan progres PO telah dipulihkan.");
            header("Location: index.php?page=expenditure_procurement/gr_detail&id={$grId}");
            exit;
        }
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        setFlash('error', $e->getMessage());
        header("Location: index.php?page=expenditure_procurement/gr_detail&id={$grId}");
        exit;
    }
}

require_once __DIR__ . '/../../includes/document_pdf.php';
include __DIR__ . '/../../includes/header.php';
$canProcessSupplierInvoice = hasRole(['admin', 'Administrator', 'finance', 'Petugas Keuangan / Finance', 'manager', 'manajer', 'Supervisor/Manajer', 'Supervisor / Manajer', 'purchasing', 'pembelian', 'Petugas Pembelian']);
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Detail Penerimaan Barang: <?= e($gr['gr_number']) ?></h1>
        <div class="page-subtitle">Status: <?= getStatusBadge($gr['status']) ?> &bull; Tanggal: <?= formatDate($gr['receipt_date']) ?></div>
    </div>
    <div class="page-actions" style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="index.php?page=expenditure_procurement/gr" class="btn btn-secondary">&laquo; Kembali</a>
        <?= docPdfButton('goods_receipt', (int)$gr['id']) ?>

        <?php if (in_array($gr['status'], ['inspecting', 'draft']) && in_array($user['role_code'] ?? '', ['admin', 'qc', 'manager'])): ?>
            <button type="button" class="btn btn-primary" onclick="openQcModal();" style="background: #EE2726; border-color: #EE2726; font-weight: 700;">
                🧪 Uji &amp; Keputusan QC
            </button>
        <?php endif; ?>
        
        <?php if (!$existingInvoice && in_array($gr['status'], ['accepted', 'partially_accepted'])): ?>
            <?php if ($canProcessSupplierInvoice): ?>
                <a href="index.php?page=expenditure_procurement/invoice_create&gr_id=<?= $gr['id'] ?>" class="btn btn-primary" style="background: #16a34a; border-color: #16a34a; font-weight: 700;">
                    📄 Proses Tagihan Pemasok &amp; Three-Way Match &raquo;
                </a>
            <?php else: ?>
                <span class="badge badge-info" style="padding: 9px 14px; font-size: 12.5px; display: inline-flex; align-items: center; gap: 6px; background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd;">
                    ⏳ Menunggu Tindakan Finance (Tagihan &amp; Three-Way Match)
                </span>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($gr['status'] !== 'cancelled'): ?>
            <button type="button" class="btn btn-danger" onclick="openCancelModal()">
                ✕ Batalkan Penerimaan (Reversal)
            </button>
        <?php endif; ?>
    </div>
</div>

<div class="detail-grid">
    <div class="detail-item">
        <div class="detail-label">Nomor Dokumen GR</div>
        <div class="detail-value"><code><?= e($gr['gr_number']) ?></code></div>
    </div>
    <div class="detail-item">
        <div class="detail-label">Pemasok / Vendor</div>
        <div class="detail-value"><?= e($gr['supplier_name']) ?> (<?= e($gr['supplier_code']) ?>)</div>
    </div>
    <div class="detail-item">
        <div class="detail-label">Referensi PO & Surat Jalan</div>
        <div class="detail-value">
            <a href="index.php?page=expenditure_procurement/po_detail&id=<?= $gr['purchase_order_id'] ?>"><strong><?= e($gr['po_number']) ?></strong></a>
            &bull; SJ: <?= e($gr['do_supplier'] ?: '-') ?>
        </div>
    </div>
    <div class="detail-item">
        <div class="detail-label">Gudang Penerima & Petugas</div>
        <div class="detail-value"><?= e($gr['warehouse_name']) ?> &bull; <?= e($gr['receiver_name']) ?></div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span class="card-title">Daftar Barang Masuk & Hasil Pemeriksaan Kualitas (QC)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-striped">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Kode</th>
                    <th>Nama Barang / Bahan</th>
                    <th class="text-right">Kuantitas Datang</th>
                    <th class="text-right" style="color: var(--success);">Diterima (Stok Masuk)</th>
                    <th class="text-right" style="color: var(--danger);">Ditolak (Reject)</th>
                    <th>Satuan</th>
                    <th>Nomor Lot/Batch</th>
                    <th>Tanggal Kedaluwarsa</th>
                    <th>Catatan Kondisi / QC</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $idx => $it): ?>
                    <tr>
                        <td><?= $idx + 1 ?></td>
                        <td><code><?= e($it['item_code']) ?></code></td>
                        <td><strong><?= e($it['item_name']) ?></strong></td>
                        <td class="text-right"><?= formatNumber($it['qty_received']) ?></td>
                        <td class="text-right" style="font-weight: 700; color: var(--success);">
                            <?= formatNumber($it['qty_accepted']) ?>
                        </td>
                        <td class="text-right" style="color: <?= (float)$it['qty_rejected'] > 0 ? 'var(--danger)' : 'var(--text-muted)' ?>; font-weight: 600;">
                            <?= formatNumber($it['qty_rejected']) ?>
                        </td>
                        <td><?= e($it['unit_name']) ?></td>
                        <td><?= ($it['batch_number'] ?? '') !== '' ? e($it['batch_number']) : '-' ?></td>
                        <td><?= !empty($it['expiry_date']) && $it['expiry_date'] !== '0000-00-00' ? e(formatDate($it['expiry_date'])) : '-' ?></td>
                        <td><?= e($it['notes'] ?: 'Baik / Sesuai') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if (!empty($gr['notes'])): ?>
        <div class="card-footer">
            <strong>Catatan Tambahan:</strong> <?= e($gr['notes']) ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($existingInvoice): ?>
    <div class="card">
        <div class="card-header">
            <span class="card-title">Faktur Tagihan Pemasok Terkait</span>
        </div>
        <div class="card-body" style="display: flex; justify-content: space-between; align-items: center;">
            <div>
                Nomor Invoice: <strong><?= e($existingInvoice['invoice_number']) ?></strong> &bull; Total: <?= formatRupiah($existingInvoice['total_amount']) ?> &bull; Status: <?= getStatusBadge($existingInvoice['status']) ?>
            </div>
            <?php if ($canProcessSupplierInvoice): ?>
                <a href="index.php?page=expenditure_procurement/invoice_detail&id=<?= $existingInvoice['id'] ?>" class="btn btn-sm btn-secondary">
                    Buka Faktur Pemasok &raquo;
                </a>
            <?php else: ?>
                <span style="font-size: 12px; color: #64748b;">Diproses oleh Finance</span>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<!-- Modal Uji & Keputusan QC Bahan Masuk -->
<div id="qc-gr-modal" class="modal modal-backdrop" style="display:none;">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title">Uji Kualitas (QC) &amp; Keputusan Masuk Barang: <?= e($gr['gr_number']) ?></h3>
                <button type="button" class="modal-close" onclick="closeQcModal()">&times;</button>
            </div>
            <form action="index.php?page=expenditure_procurement/gr_detail&id=<?= $grId ?>" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="qc_decision">
                <div class="modal-body">
                    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px 16px; margin-bottom: 16px; display: grid; grid-template-columns: 1fr 1fr; gap: 10px; font-size: 13px;">
                        <div><strong>Vendor:</strong> <?= e($gr['supplier_name']) ?></div>
                        <div><strong>Ref. PO:</strong> <?= e($gr['po_number']) ?></div>
                        <div><strong>Gudang Penerima:</strong> <?= e($gr['warehouse_name']) ?></div>
                        <div><strong>Tanggal GR:</strong> <?= formatDate($gr['receipt_date']) ?></div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px;">
                        <div class="form-group mb-0">
                            <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Tanggal Pengujian QC</label>
                            <input type="date" name="inspection_date" class="form-control" value="<?= date('Y-m-d') ?>" required style="font-size: 13px;">
                        </div>
                        <div class="form-group mb-0">
                            <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Keputusan Umum QC</label>
                            <select name="decision" id="qcDecisionSelect" class="form-control" required style="font-size: 13px;" onchange="handleQcDecisionChange(this.value)">
                                <option value="accepted" selected>Diterima Penuh (Accepted) &rarr; Masuk Stok Gudang</option>
                                <option value="partially_accepted">Diterima Sebagian (Partially Accepted)</option>
                                <option value="rejected">Ditolak Total (Rejected) &rarr; Tidak Masuk Stok</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Parameter Pengujian Mutu (Fisik, Kimia, CCP, SNI)</label>
                        <textarea name="parameters" class="form-control" rows="2" required style="font-size: 12.5px;" placeholder="Kadar Air, FFA, Kemasan Utuh, Bebas Cemaran Fisik/Kimia/Biologi">Uji kadar air, organoleptik aroma/rasa, integritas kemasan primer, bebas kontaminasi fisik/biologis sesuai standar Mayora QA.</textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Temuan Analisis Mutu</label>
                        <input type="text" name="findings" class="form-control" style="font-size: 12.5px;" value="Seluruh parameter uji memenuhi batas spesifikasi penerimaan bahan baku Mayora." required>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label" style="font-weight: 700; font-size: 12.5px;">Rincian Kuantitas Diterima &amp; Ditolak per Item</label>
                        <div class="table-responsive" style="max-height: 240px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 6px;">
                            <table class="table table-bordered" style="font-size: 12.5px; margin-bottom: 0;">
                                <thead style="background: #f8fafc;">
                                    <tr>
                                        <th>Nama Barang</th>
                                        <th class="text-right" style="width: 100px;">Qty Datang</th>
                                        <th class="text-right" style="width: 130px;">Qty Diterima (Stok)</th>
                                        <th class="text-right" style="width: 130px;">Qty Ditolak (Reject)</th>
                                        <th>Catatan</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($items as $it): ?>
                                        <tr>
                                            <td>
                                                <strong><?= e($it['item_name']) ?></strong>
                                                <div style="font-size: 11px; color: #64748b;"><?= e($it['unit_name']) ?></div>
                                            </td>
                                            <td class="text-right" style="font-weight: 700;">
                                                <?= formatNumber($it['qty_received']) ?>
                                                <input type="hidden" id="max_qty_<?= $it['id'] ?>" value="<?= (float)$it['qty_received'] ?>">
                                            </td>
                                            <td>
                                                <input type="number" step="0.01" min="0" max="<?= (float)$it['qty_received'] ?>" 
                                                    name="items[<?= $it['id'] ?>][qty_accepted]" 
                                                    id="qty_acc_<?= $it['id'] ?>"
                                                    value="<?= (float)($it['qty_accepted'] > 0 ? $it['qty_accepted'] : $it['qty_received']) ?>" 
                                                    class="form-control form-control-sm text-right item-qty-acc" 
                                                    oninput="updateItemRej(<?= $it['id'] ?>)" required>
                                            </td>
                                            <td>
                                                <input type="number" step="0.01" min="0" max="<?= (float)$it['qty_received'] ?>" 
                                                    name="items[<?= $it['id'] ?>][qty_rejected]" 
                                                    id="qty_rej_<?= $it['id'] ?>"
                                                    value="<?= (float)$it['qty_rejected'] ?>" 
                                                    class="form-control form-control-sm text-right item-qty-rej" 
                                                    oninput="updateItemAcc(<?= $it['id'] ?>)" required>
                                            </td>
                                            <td>
                                                <input type="text" name="items[<?= $it['id'] ?>][notes]" value="<?= e($it['notes'] ?: 'Kondisi baik & sesuai standar') ?>" class="form-control form-control-sm" placeholder="Catatan item...">
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div style="font-size: 11px; color: #64748b; margin-top: 4px;">
                            Hanya kuantitas yang berstatus "Diterima" yang akan dimasukkan ke stok persediaan gudang.
                        </div>
                    </div>

                    <div class="form-group mb-0">
                        <label class="form-label" style="font-weight: 700; font-size: 12.5px;">Catatan Tambahan Keputusan QC</label>
                        <input type="text" name="notes" class="form-control" style="font-size: 12.5px;" placeholder="Catatan rilis atau instruksi karantina/retur...">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeQcModal()">Tutup</button>
                    <button type="submit" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700;">
                        Simpan Keputusan QC &amp; Perbarui Stok
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Pembatalan GR -->
<div id="cancel-gr-modal" class="modal modal-backdrop" style="display:none;">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title">Konfirmasi Pembatalan Penerimaan Barang: <?= e($gr['gr_number']) ?></h3>
                <button type="button" class="modal-close" onclick="closeCancelModal()">&times;</button>
            </div>
            <form action="index.php?page=expenditure_procurement/gr_detail&id=<?= $grId ?>" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="cancel_gr">
                <div class="modal-body">
                    <p style="color: var(--danger); font-size: 13.5px; margin-bottom: 12px;">
                        Peringatan: Membatalkan penerimaan barang ini akan secara otomatis menarik kembali (mengurangi) stok fisik dari gudang <strong><?= e($gr['warehouse_name']) ?></strong> dan mengembalikan kuantitas sisa pesanan pada PO terkait.
                    </p>
                    <div class="form-group">
                        <label class="form-label required">Alasan Pembatalan / Retur ke Vendor</label>
                        <textarea name="cancel_reason" class="form-control" rows="3" required placeholder="Jelaskan alasan resmi pembatalan penerimaan barang..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeCancelModal()">Tutup</button>
                    <button type="submit" class="btn btn-danger">Ya, Batalkan & Tarik Stok</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openQcModal() {
    const modal = document.getElementById('qc-gr-modal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active', 'show');
        document.body.style.overflow = 'hidden';
    }
}

function closeQcModal() {
    const modal = document.getElementById('qc-gr-modal');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active', 'show');
        document.body.style.overflow = '';
    }
}

function openCancelModal() {
    const modal = document.getElementById('cancel-gr-modal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active', 'show');
        document.body.style.overflow = 'hidden';
    }
}

function closeCancelModal() {
    const modal = document.getElementById('cancel-gr-modal');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active', 'show');
        document.body.style.overflow = '';
    }
}

function updateItemRej(itemId) {
    const maxQty = parseFloat(document.getElementById('max_qty_' + itemId).value) || 0;
    const accInput = document.getElementById('qty_acc_' + itemId);
    const rejInput = document.getElementById('qty_rej_' + itemId);
    let acc = parseFloat(accInput.value) || 0;
    if (acc > maxQty) { acc = maxQty; accInput.value = maxQty; }
    if (acc < 0) { acc = 0; accInput.value = 0; }
    rejInput.value = (maxQty - acc).toFixed(2);
}

function updateItemAcc(itemId) {
    const maxQty = parseFloat(document.getElementById('max_qty_' + itemId).value) || 0;
    const accInput = document.getElementById('qty_acc_' + itemId);
    const rejInput = document.getElementById('qty_rej_' + itemId);
    let rej = parseFloat(rejInput.value) || 0;
    if (rej > maxQty) { rej = maxQty; rejInput.value = maxQty; }
    if (rej < 0) { rej = 0; rejInput.value = 0; }
    accInput.value = (maxQty - rej).toFixed(2);
}

function handleQcDecisionChange(val) {
    const accInputs = document.querySelectorAll('.item-qty-acc');
    const rejInputs = document.querySelectorAll('.item-qty-rej');

    if (val === 'rejected') {
        accInputs.forEach(function(inp) {
            const id = inp.id.replace('qty_acc_', '');
            inp.value = '0.00';
            const max = document.getElementById('max_qty_' + id).value;
            document.getElementById('qty_rej_' + id).value = parseFloat(max).toFixed(2);
        });
    } else if (val === 'accepted') {
        accInputs.forEach(function(inp) {
            const id = inp.id.replace('qty_acc_', '');
            const max = document.getElementById('max_qty_' + id).value;
            inp.value = parseFloat(max).toFixed(2);
            document.getElementById('qty_rej_' + id).value = '0.00';
        });
    }
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeQcModal();
        closeCancelModal();
    }
});

document.querySelectorAll('.modal, .modal-backdrop').forEach(function(m) {
    m.addEventListener('click', function(e) {
        if (e.target === m) {
            m.style.display = 'none';
            m.classList.remove('active', 'show');
            document.body.style.overflow = '';
        }
    });
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
