<?php
/**
 * Modul Pengeluaran: Catat Faktur Pemasok & Three-Way Matching
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

requireLogin();
enforcePageAccess('expenditure_procurement/invoice_create');

$pageTitle = 'Catat Faktur Pemasok & Three-Way Match';
$breadcrumbCategory = 'Pengeluaran';

$db = getDbConnection();
$user = currentUser();

// Fetch GRs that don't have an active (non-cancelled) invoice yet
$grList = $db->query("
    SELECT gr.*, s.name AS supplier_name, po.po_number, po.total_amount AS po_total
    FROM goods_receipts gr
    JOIN suppliers s ON gr.supplier_id = s.id
    JOIN purchase_orders po ON gr.purchase_order_id = po.id
    LEFT JOIN supplier_invoices si ON gr.id = si.goods_receipt_id AND si.status != 'cancelled'
    WHERE gr.status IN ('accepted', 'partially_accepted') AND si.id IS NULL
    ORDER BY gr.id DESC
")->fetchAll();

$selectedGrId = (int)($_GET['gr_id'] ?? ($_POST['goods_receipt_id'] ?? 0));
$selectedGr = null;
$grItems = [];
$expectedTotal = 0.0;

if ($selectedGrId > 0) {
    $stmtGr = $db->prepare("
        SELECT gr.*, s.name AS supplier_name, s.payment_terms_days,
               po.po_number, po.po_date, po.id AS po_id
        FROM goods_receipts gr
        JOIN suppliers s ON gr.supplier_id = s.id
        JOIN purchase_orders po ON gr.purchase_order_id = po.id
        WHERE gr.id = :id
    ");
    $stmtGr->execute([':id' => $selectedGrId]);
    $selectedGr = $stmtGr->fetch();

    if ($selectedGr) {
        $stmtItems = $db->prepare("
            SELECT gri.*, 
                   COALESCE(poi.unit_price, poi_fb.unit_price, 0) AS unit_price, 
                   COALESCE(poi.qty_ordered, poi_fb.qty_ordered, gri.qty_received) AS qty_ordered, 
                   (gri.qty_accepted * COALESCE(poi.unit_price, poi_fb.unit_price, 0)) AS expected_subtotal,
                   i.code AS item_code, i.name AS item_name, u.name AS unit_name
            FROM goods_receipt_items gri
            LEFT JOIN purchase_order_items poi ON gri.purchase_order_item_id = poi.id
            LEFT JOIN goods_receipts gr ON gri.goods_receipt_id = gr.id
            LEFT JOIN purchase_order_items poi_fb ON (poi_fb.purchase_order_id = gr.purchase_order_id AND poi_fb.item_id = gri.item_id)
            JOIN items i ON gri.item_id = i.id
            LEFT JOIN units u ON i.unit_id = u.id
            WHERE gri.goods_receipt_id = :gr_id
        ");
        $stmtItems->execute([':gr_id' => $selectedGrId]);
        $grItems = $stmtItems->fetchAll();

        foreach ($grItems as $gi) {
            $expectedTotal += (float)$gi['expected_subtotal'];
        }
    }
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_invoice'])) {
    requireCsrf();

    $suppInvNum  = trim($_POST['supplier_invoice_number'] ?? '');
    $invoiceDate = trim($_POST['invoice_date'] ?? date('Y-m-d'));
    $dueDate     = trim($_POST['due_date'] ?? date('Y-m-d', strtotime('+30 days')));
    $subtotal    = round(parseDecimal($_POST['subtotal'] ?? 0), 2);
    $taxAmount   = round(parseDecimal($_POST['tax_amount'] ?? 0), 2);
    $totalAmount = round($subtotal + $taxAmount, 2);
    $taxInvoice  = trim($_POST['tax_invoice_number'] ?? '');
    $notes       = trim($_POST['notes'] ?? '');

    if (!$selectedGr) {
        $errors[] = 'Silakan pilih dokumen Goods Receipt (GR) yang valid.';
    }
    if (empty($suppInvNum)) {
        $errors[] = 'Nomor faktur dari pemasok (Vendor Invoice #) wajib diisi.';
    } elseif (
        mb_strlen($suppInvNum) < 3
        || mb_strlen($suppInvNum) > 100
        || !preg_match('/^[A-Za-z0-9][A-Za-z0-9\-\/\.\s_]{1,98}[A-Za-z0-9]$/', $suppInvNum)
        || !preg_match('/\d/', $suppInvNum)
    ) {
        $errors[] = 'Format nomor faktur pemasok tidak valid. Minimal 3 karakter, harus mengandung angka, dan hanya boleh berisi huruf, angka, atau pemisah (- / . _).';
    }
    if ($subtotal <= 0) {
        $errors[] = 'Nilai DPP (Subtotal) harus lebih besar dari 0.';
    }
    if ($taxAmount < 0) {
        $errors[] = 'Nilai PPN / Pajak tidak boleh negatif.';
    }
    if ($totalAmount <= 0) {
        $errors[] = 'Nominal tagihan harus lebih besar dari 0.';
    }

    if (empty($errors) && $selectedGr) {
        // Early check for duplicate GR or duplicate supplier_invoice_number on same supplier
        $stmtChkGr = $db->prepare("SELECT invoice_number FROM supplier_invoices WHERE goods_receipt_id = :gr_id AND status != 'cancelled' LIMIT 1");
        $stmtChkGr->execute([':gr_id' => $selectedGr['id']]);
        if ($existingInv = $stmtChkGr->fetchColumn()) {
            $errors[] = "Dokumen GR {$selectedGr['gr_number']} sudah ditagihkan pada faktur {$existingInv} dan tidak dapat digunakan ulang.";
        }

        $stmtChkDup = $db->prepare("
            SELECT invoice_number FROM supplier_invoices
            WHERE supplier_id = :supp_id
              AND LOWER(TRIM(supplier_invoice_number)) = LOWER(:supp_inv)
              AND status != 'cancelled'
            LIMIT 1
        ");
        $stmtChkDup->execute([
            ':supp_id'  => $selectedGr['supplier_id'],
            ':supp_inv' => $suppInvNum,
        ]);
        if ($dupInv = $stmtChkDup->fetchColumn()) {
            $errors[] = "Nomor invoice pemasok '{$suppInvNum}' sudah tercatat untuk pemasok {$selectedGr['supplier_name']} pada faktur {$dupInv}.";
        }
    }

    if (empty($errors)) {
        $db->beginTransaction();
        try {
            // Lock GR row and re-verify inside transaction to prevent double submit / race condition
            $stmtLockGr = $db->prepare("SELECT id, status FROM goods_receipts WHERE id = :gr_id FOR UPDATE");
            $stmtLockGr->execute([':gr_id' => $selectedGr['id']]);
            $lockedGr = $stmtLockGr->fetch();
            if (!$lockedGr || !in_array($lockedGr['status'], ['accepted', 'partially_accepted'], true)) {
                throw new Exception("Dokumen GR {$selectedGr['gr_number']} tidak dalam status siap tagih.");
            }

            $stmtLockInvGr = $db->prepare("SELECT invoice_number FROM supplier_invoices WHERE goods_receipt_id = :gr_id AND status != 'cancelled' LIMIT 1 FOR UPDATE");
            $stmtLockInvGr->execute([':gr_id' => $selectedGr['id']]);
            if ($existingInv = $stmtLockInvGr->fetchColumn()) {
                throw new Exception("Dokumen GR {$selectedGr['gr_number']} sudah ditagihkan pada faktur {$existingInv} (cegah penagihan ganda).");
            }

            $stmtLockDup = $db->prepare("
                SELECT invoice_number FROM supplier_invoices
                WHERE supplier_id = :supp_id
                  AND LOWER(TRIM(supplier_invoice_number)) = LOWER(:supp_inv)
                  AND status != 'cancelled'
                LIMIT 1 FOR UPDATE
            ");
            $stmtLockDup->execute([
                ':supp_id'  => $selectedGr['supplier_id'],
                ':supp_inv' => $suppInvNum,
            ]);
            if ($dupInv = $stmtLockDup->fetchColumn()) {
                throw new Exception("Nomor invoice pemasok '{$suppInvNum}' sudah digunakan pada faktur {$dupInv} untuk pemasok yang sama.");
            }

            $invoiceNumber = generateDocNumber('VINV', 'supplier_invoices', 'invoice_number');

            // Three-Way Match Calculation (DPP Invoice vs GR expected DPP, plus Qty PO vs GR)
            $qtyDiff = 0.0;
            foreach ($grItems as $gi) {
                $qtyDiff += abs((float)$gi['qty_ordered'] - (float)$gi['qty_accepted']);
            }
            $qtyDiff = round($qtyDiff, 2);
            $valueDiff = round(abs($subtotal - $expectedTotal), 2);
            $matchStatus = 'matched';
            $matchNotes = 'Kuantitas dan nilai DPP tagihan sesuai dengan PO dan GR.';

            if ($valueDiff > 1.0) { // Tolerance Rp 1
                $matchStatus = 'price_discrepancy';
                $matchNotes = "Terdapat selisih nilai DPP sebesar " . formatRupiah($valueDiff) . " antara tagihan pemasok (" . formatRupiah($subtotal) . ") dan nilai barang GR (" . formatRupiah($expectedTotal) . ").";
            } elseif ($qtyDiff > 0.001) {
                $matchStatus = 'qty_discrepancy';
                $matchNotes = "Terdapat selisih kuantitas PO vs GR sebesar " . formatNumber($qtyDiff) . " unit dengan nilai DPP tagihan sesuai GR (" . formatRupiah($subtotal) . ").";
            }

            // Insert Supplier Invoice
            $stmtInv = $db->prepare("
                INSERT INTO supplier_invoices 
                (invoice_number, supplier_id, purchase_order_id, goods_receipt_id, supplier_invoice_number, 
                 invoice_date, due_date, subtotal, tax_amount, total_amount, paid_amount, balance, tax_invoice_number, notes, status, created_by, created_at)
                VALUES 
                (:inv_num, :supp_id, :po_id, :gr_id, :supp_inv_num,
                 :inv_date, :due_date, :subtotal, :tax_amt, :total_amt, 0, :balance, :tax_inv, :notes, :status, :created_by, NOW())
            ");
            $stmtInv->execute([
                ':inv_num'      => $invoiceNumber,
                ':supp_id'      => $selectedGr['supplier_id'],
                ':po_id'        => $selectedGr['po_id'],
                ':gr_id'        => $selectedGr['id'],
                ':supp_inv_num' => $suppInvNum,
                ':inv_date'     => $invoiceDate,
                ':due_date'     => $dueDate,
                ':subtotal'     => $subtotal,
                ':tax_amt'      => $taxAmount,
                ':total_amt'    => $totalAmount,
                ':balance'      => $totalAmount,
                ':tax_inv'      => $taxInvoice,
                ':notes'        => $notes,
                ':status'       => $matchStatus === 'matched' ? 'matched' : 'disputed',
                ':created_by'   => $user['id'],
            ]);
            $invId = $db->lastInsertId();

            // Insert Three-Way Match record
            $stmtTwm = $db->prepare("
                INSERT INTO three_way_matches 
                (supplier_invoice_id, purchase_order_id, goods_receipt_id, match_status, qty_diff, value_diff, notes, verified_by, verified_at, created_at)
                VALUES 
                (:inv_id, :po_id, :gr_id, :status, :qty_diff, :val_diff, :notes, :verified_by, NOW(), NOW())
            ");
            $stmtTwm->execute([
                ':inv_id'      => $invId,
                ':po_id'       => $selectedGr['po_id'],
                ':gr_id'       => $selectedGr['id'],
                ':status'      => $matchStatus,
                ':qty_diff'    => $qtyDiff,
                ':val_diff'    => $valueDiff,
                ':notes'       => $matchNotes,
                ':verified_by' => $user['id'],
            ]);

            // Create AP Voucher (Pengakuan Utang Resmi)
            // Jika ada selisih Three-Way Matching, status voucher tetap 'draft' & jurnal belum diposting sampai ada otorisasi Manager/Admin
            $isMatched = ($matchStatus === 'matched');
            $voucherNumber = generateDocNumber('AP', 'ap_vouchers', 'voucher_number');
            $stmtApv = $db->prepare("
                INSERT INTO ap_vouchers 
                (voucher_number, supplier_invoice_id, supplier_id, voucher_date, amount, notes, status, created_by, created_at)
                VALUES 
                (:vouch_num, :inv_id, :supp_id, :vouch_date, :amount, :notes, :vouch_status, :created_by, NOW())
            ");
            $stmtApv->execute([
                ':vouch_num'    => $voucherNumber,
                ':inv_id'       => $invId,
                ':supp_id'      => $selectedGr['supplier_id'],
                ':vouch_date'   => $invoiceDate,
                ':amount'       => $totalAmount,
                ':notes'        => 'Pencatatan utang usaha pemasok dari ' . $selectedGr['gr_number'],
                ':vouch_status' => $isMatched ? 'verified' : 'draft',
                ':created_by'   => $user['id'],
            ]);

            // Automatic Internal Accounting Journal (PRD 13: Procurement / GR)
            // Debit: Persediaan Bahan Baku (Akun 1310) = DPP (subtotal)
            // Debit: PPN Masukan / Pajak Dibayar Dimuka (Akun 1400) = PPN Masukan (taxAmount, if > 0)
            // Credit: Utang Usaha (Akun 2100 / 2-1100) = totalAmount
            $accPersediaan = JournalService::requireAccountIdByCode('1310', $db);
            $accUtang      = JournalService::requireAccountIdByCode(['2100', '2-1100'], $db);

            $journalLines = [
                [
                    'account_id'  => $accPersediaan,
                    'description' => "Penerimaan persediaan bahan baku {$selectedGr['gr_number']} ({$suppInvNum})",
                    'debit'       => $subtotal,
                    'credit'      => 0.00,
                ],
            ];

            if ($taxAmount > 0) {
                $accPajak = JournalService::getAccountIdByCode(['1400', '1410', '1-1400'], $db);
                if (!$accPajak) {
                    $db->prepare("INSERT INTO accounts (code, name, type, parent_id, is_active, created_at, updated_at) VALUES ('1400', 'PPN Masukan (Pajak Dibayar Dimuka)', 'asset', NULL, 1, NOW(), NOW())")->execute();
                    $accPajak = (int)$db->lastInsertId();
                }
                $journalLines[] = [
                    'account_id'  => $accPajak,
                    'description' => "PPN Masukan Faktur Pemasok {$suppInvNum}" . ($taxInvoice !== '' ? " (FP: {$taxInvoice})" : ''),
                    'debit'       => $taxAmount,
                    'credit'      => 0.00,
                ];
            }

            $journalLines[] = [
                'account_id'  => $accUtang,
                'description' => "Pengakuan utang pemasok {$selectedGr['supplier_name']} ({$voucherNumber})",
                'debit'       => 0.00,
                'credit'      => $totalAmount,
            ];

            JournalService::createEntry(
                $invoiceDate,
                'supplier_invoice',
                $invId,
                $invoiceNumber,
                "Pencatatan Faktur Pemasok {$suppInvNum} & AP Voucher {$voucherNumber}",
                $journalLines,
                $user['id'],
                $isMatched,
                $db
            );

            if (!$isMatched && class_exists('ApprovalService')) {
                ApprovalService::submit('supplier_invoice', $invId, $invoiceNumber, $matchNotes, $db);
            }

            logAudit($user['id'], 'create', 'supplier_invoices', $invId, null, [
                'invoice_number' => $invoiceNumber,
                'total_amount'   => $totalAmount,
                'match_status'   => $matchStatus,
                'voucher_number' => $voucherNumber,
                'auto_posted'    => $isMatched,
            ]);

            $db->commit();

            if ($isMatched) {
                setFlash('success', "Faktur Pemasok {$invoiceNumber} dan AP Voucher {$voucherNumber} berhasil dibuat dengan status {$matchStatus}.");
            } else {
                setFlash('warning', "Faktur Pemasok {$invoiceNumber} tersimpan dengan status DISPUTED ({$matchStatus}). Posting AP Voucher & Jurnal diblokir menunggu otorisasi Manager/Admin.");
            }
            header('Location: index.php?page=expenditure_procurement/invoice_detail&id=' . $invId);
            exit;
        } catch (Exception $e) {
            $db->rollBack();
            $errors[] = 'Gagal menyimpan Faktur Pemasok: ' . $e->getMessage();
        }
    }
}

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Pencatatan Faktur Pemasok & Three-Way Matching</h1>
        <div class="page-subtitle">Siklus Pengadaan &bull; Rekonsiliasi Otomatis PO, Penerimaan Barang (GR), dan Invoice</div>
    </div>
    <div class="page-actions">
        <a href="index.php?page=expenditure_procurement/invoices" class="btn btn-secondary">&laquo; Kembali ke Daftar Faktur</a>
    </div>
</div>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger">
        <strong>Terjadi Kesalahan:</strong>
        <ul style="margin-left: 20px; margin-top: 6px;">
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<!-- Step 1: Select Goods Receipt -->
<div class="card">
    <div class="card-header">
        <span class="card-title">Langkah 1: Pilih Dokumen Goods Receipt (GR) yang Sudah Diterima</span>
    </div>
    <div class="card-body">
        <?php if (empty($grList)): ?>
            <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; text-align: center;">
                <div style="font-size: 32px; margin-bottom: 8px;">📦</div>
                <h3 style="font-size: 15px; font-weight: 700; color: #1e293b; margin-bottom: 6px;">
                    Semua Dokumen Penerimaan Barang (GR) Telah Selesai Ditagihkan
                </h3>
                <p style="font-size: 13px; color: #64748b; max-width: 600px; margin: 0 auto 16px auto; line-height: 1.5;">
                    Sistem <em>Three-Way Matching</em> memastikan setiap dokumen Goods Receipt (GR) hanya dapat dibuatkan satu faktur pemasok untuk mencegah penagihan ganda. Saat ini seluruh penerimaan barang telah memiliki faktur tagihan resmi.
                </p>
                <div style="display: flex; gap: 10px; justify-content: center; flex-wrap: wrap;">
                    <a href="index.php?page=expenditure_procurement/gr" class="btn btn-secondary" style="font-size: 12.5px;">
                        &larr; Lihat Daftar Penerimaan Barang (GR)
                    </a>
                    <?php if (in_array($user['role_code'] ?? '', ['admin', 'gudang', 'purchasing'])): ?>
                        <a href="index.php?page=expenditure_procurement/gr_create" class="btn btn-primary" style="font-size: 12.5px; background: #EE2726; border-color: #EE2726;">
                            + Catat Penerimaan Barang (GR) Baru
                        </a>
                    <?php endif; ?>
                    <a href="index.php?page=expenditure_procurement/invoices" class="btn btn-secondary" style="font-size: 12.5px;">
                        Daftar Faktur Pemasok &raquo;
                    </a>
                </div>
            </div>
        <?php else: ?>
            <form action="index.php" method="GET" class="filter-bar" style="margin-bottom: 0;">
                <input type="hidden" name="page" value="expenditure_procurement/invoice_create">
                <div class="filter-group" style="flex: 1;">
                    <select name="gr_id" class="form-control" style="width: 100%;" onchange="this.form.submit()">
                        <option value="">-- Pilih Penerimaan Barang (GR) Siap Tagih (<?= count($grList) ?> Tersedia) --</option>
                        <?php foreach ($grList as $gr): ?>
                            <option value="<?= $gr['id'] ?>" <?= ($selectedGr && $selectedGr['id'] == $gr['id']) ? 'selected' : '' ?>>
                                <?= e($gr['gr_number']) ?> &bull; <?= e($gr['supplier_name']) ?> (Ref: <?= e($gr['po_number']) ?> - Tgl: <?= formatDate($gr['receipt_date']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-secondary">Muat Dokumen GR</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($selectedGr): ?>
    <!-- Step 2: Review comparison & enter Vendor Invoice -->
    <form id="supplier-invoice-form" action="index.php?page=expenditure_procurement/invoice_create&gr_id=<?= $selectedGr['id'] ?>" method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="goods_receipt_id" value="<?= $selectedGr['id'] ?>">

        <div class="card">
            <div class="card-header">
                <span class="card-title">Langkah 2: Data Faktur Tagihan dari Vendor</span>
            </div>
            <div class="card-body">
                <div class="form-row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label class="form-label required">Nomor Invoice Pemasok</label>
                            <input type="text" name="supplier_invoice_number" class="form-control"
                                   value="<?= e($_POST['supplier_invoice_number'] ?? '') ?>"
                                   minlength="3" maxlength="100"
                                   placeholder="Contoh: INV-2026-001 atau 1829102930" required>
                            <div class="form-text">Minimal 3 karakter, mengandung angka, unik per pemasok.</div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label class="form-label required">Tanggal Faktur</label>
                            <input type="date" id="inv_date_input" name="invoice_date" class="form-control" value="<?= e($_POST['invoice_date'] ?? date('Y-m-d')) ?>" required>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label class="form-label required">Tanggal Jatuh Tempo</label>
                            <?php $dueDefault = date('Y-m-d', strtotime('+' . ($selectedGr['payment_terms_days'] ?: 30) . ' days')); ?>
                            <input type="date" id="due_date_input" name="due_date" class="form-control" value="<?= e($_POST['due_date'] ?? $dueDefault) ?>" required>
                        </div>
                    </div>
                </div>

                <div class="form-row">
                    <div class="col-md-3">
                        <div class="form-group">
                            <label class="form-label required">Nilai Tagihan DPP (Subtotal Rp)</label>
                            <input type="text" id="subtotal_input" name="subtotal" class="form-control" value="<?= e($_POST['subtotal'] ?? formatNumber($expectedTotal)) ?>" required>
                            <div class="form-text">Acuan DPP GR: <?= formatRupiah($expectedTotal) ?></div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label class="form-label">PPN / Pajak (Rp)</label>
                            <input type="text" id="tax_input" name="tax_amount" class="form-control" value="<?= e($_POST['tax_amount'] ?? '0') ?>">
                            <label style="display:flex; align-items:center; gap:6px; margin-top:6px; font-size:12px; cursor:pointer;">
                                <input type="checkbox" id="auto_ppn_chk"> Hitung PPN 11% otomatis
                            </label>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label class="form-label">Total Tagihan (DPP + PPN)</label>
                            <input type="text" id="total_preview_input" class="form-control" readonly style="background:#f8fafc; font-weight:700; color:#0f172a;" value="<?= formatRupiah($expectedTotal) ?>">
                            <div id="diff_preview_text" class="form-text">Selisih DPP vs GR: Rp 0</div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label class="form-label">Nomor Faktur Pajak (Opsional)</label>
                            <input type="text" name="tax_invoice_number" class="form-control" value="<?= e($_POST['tax_invoice_number'] ?? '') ?>" placeholder="010.000-XX.XXXXXXXX">
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Catatan Tambahan</label>
                    <input type="text" name="notes" class="form-control" value="<?= e($_POST['notes'] ?? '') ?>" placeholder="Catatan tagihan atau nomor rekening pembayaran vendor">
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <span class="card-title">Tabel Rincian Three-Way Matching (PO vs GR vs Tagihan)</span>
            </div>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Barang / Bahan</th>
                            <th class="text-right">Qty Pesan (PO)</th>
                            <th class="text-right" style="color: var(--success);">Qty Diterima (GR)</th>
                            <th class="text-right">Selisih Qty</th>
                            <th class="text-right">Harga Satuan PO</th>
                            <th class="text-right">Nominal PO</th>
                            <th class="text-right">Nominal GR</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $expectedPoTotal = 0.0; foreach ($grItems as $gi):
                            $poLineTotal = (float)$gi['qty_ordered'] * (float)$gi['unit_price'];
                            $expectedPoTotal += $poLineTotal;
                            $lineQtyDiff = (float)$gi['qty_ordered'] - (float)$gi['qty_accepted'];
                        ?>
                            <tr>
                                <td>
                                    <strong><?= e($gi['item_name']) ?></strong><br>
                                    <code><?= e($gi['item_code']) ?></code> (<?= e($gi['unit_name'] ?: 'unit') ?>)
                                </td>
                                <td class="text-right"><?= formatNumber($gi['qty_ordered']) ?></td>
                                <td class="text-right" style="font-weight: 700; color: var(--success);"><?= formatNumber($gi['qty_accepted']) ?></td>
                                <td class="text-right" style="color: <?= abs($lineQtyDiff) > 0.001 ? 'var(--danger)' : 'var(--text-muted)' ?>;">
                                    <?= abs($lineQtyDiff) > 0.001 ? formatNumber($lineQtyDiff) : '0' ?>
                                </td>
                                <td class="text-right"><?= formatRupiah($gi['unit_price']) ?></td>
                                <td class="text-right"><?= formatRupiah($poLineTotal) ?></td>
                                <td class="text-right" style="font-weight: 600;"><?= formatRupiah($gi['expected_subtotal']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr style="background-color: #f8fafc; font-weight: 700;">
                            <td colspan="5" class="text-right">TOTAL NILAI PO / GR (DPP):</td>
                            <td class="text-right"><?= formatRupiah($expectedPoTotal) ?></td>
                            <td class="text-right" style="color: var(--primary); font-size: 14px;"><?= formatRupiah($expectedTotal) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <div class="card-footer" style="display: flex; justify-content: space-between; align-items: center;">
                <span class="form-text" style="color: var(--text-muted); font-size: 12px;">
                    ℹ️ <em>Three-way match membandingkan kuantitas PO vs GR serta DPP tagihan vs nilai GR, lalu menerbitkan AP Voucher &amp; jurnal berimbang.</em>
                </span>
                <button type="submit" id="btn-submit-invoice" name="submit_invoice" value="1" class="btn btn-primary">
                    ✓ Validasi Three-Way Match &amp; Terbitkan Utang (AP)
                </button>
            </div>
        </div>
    </form>
    <script>
    (function() {
        var form = document.getElementById('supplier-invoice-form');
        var submitBtn = document.getElementById('btn-submit-invoice');
        var subInput = document.getElementById('subtotal_input');
        var taxInput = document.getElementById('tax_input');
        var autoPpn = document.getElementById('auto_ppn_chk');
        var totPreview = document.getElementById('total_preview_input');
        var diffText = document.getElementById('diff_preview_text');
        var expectedGr = <?= json_encode(round($expectedTotal, 2)) ?>;

        function parseIdNum(val) {
            if (!val) return 0;
            var s = String(val).replace(/[^\d.,\-]/g, '');
            if (!s || s === '-') return 0;
            var hasDot = s.indexOf('.') !== -1;
            var hasComma = s.indexOf(',') !== -1;
            if (hasDot && hasComma) {
                if (s.lastIndexOf(',') > s.lastIndexOf('.')) {
                    s = s.replace(/\./g, '').replace(',', '.');
                } else {
                    s = s.replace(/,/g, '');
                }
            } else if (hasDot) {
                if (/^-?\d{1,3}(\.\d{3})+$/.test(s)) {
                    s = s.replace(/\./g, '');
                }
            } else if (hasComma) {
                if (/^-?\d{1,3}(,\d{3})+$/.test(s)) {
                    s = s.replace(/,/g, '');
                } else {
                    s = s.replace(',', '.');
                }
            }
            var n = parseFloat(s);
            return isNaN(n) ? 0 : n;
        }

        function fmtRp(n) {
            return 'Rp ' + Math.round(n).toLocaleString('id-ID');
        }

        function recalc() {
            var sub = parseIdNum(subInput.value);
            if (autoPpn && autoPpn.checked) {
                var ppn = Math.round(sub * 0.11);
                taxInput.value = ppn.toLocaleString('id-ID');
            }
            var tax = parseIdNum(taxInput.value);
            var tot = sub + tax;
            totPreview.value = fmtRp(tot);
            var diff = Math.abs(sub - expectedGr);
            diffText.textContent = 'Selisih DPP vs GR: ' + fmtRp(diff);
            diffText.style.color = diff > 1 ? '#dc2626' : '#16a34a';
        }

        if (subInput && taxInput) {
            subInput.addEventListener('input', recalc);
            taxInput.addEventListener('input', function() {
                if (autoPpn && autoPpn.checked) autoPpn.checked = false;
                recalc();
            });
            if (autoPpn) autoPpn.addEventListener('change', recalc);
            recalc();
        }

        if (form && submitBtn) {
            var submitted = false;
            form.addEventListener('submit', function(e) {
                if (submitted) {
                    e.preventDefault();
                    return false;
                }
                submitted = true;
                submitBtn.disabled = true;
                submitBtn.textContent = 'Menyimpan Faktur...';
            });
        }
    })();
    </script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
