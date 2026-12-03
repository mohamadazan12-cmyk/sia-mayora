<?php
/**
 * Modul Pengeluaran: Catat Pembayaran / Pelunasan Utang Pemasok
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

requireLogin();
enforcePageAccess('expenditure_procurement/payment_create');

$pageTitle = 'Catat Pembayaran Pemasok';
$breadcrumbCategory = 'Pengeluaran';

$db = getDbConnection();
$user = currentUser();

$canPay = hasRole(['Supervisor/Manajer', 'Supervisor / Manajer', 'Administrator', 'Finance/Treasury', 'manajer', 'manager', 'admin', 'finance']);
if (!$canPay) {
    setFlash('error', 'Hanya Finance/Treasury, Manager, atau Admin yang berwenang mencatat pembayaran pemasok.');
    header('Location: index.php?page=expenditure_procurement/payments');
    exit;
}

if (empty($_SESSION['payment_create_token'])) {
    $_SESSION['payment_create_token'] = bin2hex(random_bytes(16));
}
$formToken = $_SESSION['payment_create_token'];

// Akun Kas & Bank dari Chart of Accounts
$cashAccounts = $db->query("SELECT id, code, name FROM accounts WHERE code IN ('1110') ORDER BY code ASC")->fetchAll(PDO::FETCH_ASSOC);
if (empty($cashAccounts)) {
    $cashAccounts = [['id' => 0, 'code' => '1110', 'name' => 'Kas Kecil Operasional']];
}
$bankAccounts = $db->query("SELECT id, code, name FROM accounts WHERE code IN ('1120', '1130') ORDER BY code ASC")->fetchAll(PDO::FETCH_ASSOC);
if (empty($bankAccounts)) {
    $bankAccounts = [
        ['id' => 0, 'code' => '1120', 'name' => 'Bank BCA Operasional'],
        ['id' => 0, 'code' => '1130', 'name' => 'Bank Mandiri Distribusi'],
    ];
}
$cashNames = array_column($cashAccounts, 'name');
$bankNames = array_column($bankAccounts, 'name');
$cashCodeByName = array_column($cashAccounts, 'code', 'name');
$bankCodeByName = array_column($bankAccounts, 'code', 'name');

// Fetch unpaid or partially paid supplier invoices
$unpaidInvoices = $db->query("
    SELECT si.*, s.name AS supplier_name, s.code AS supplier_code
    FROM supplier_invoices si
    JOIN suppliers s ON si.supplier_id = s.id
    WHERE si.status IN ('verified', 'matched', 'partially_paid') AND si.balance > 0.01
    ORDER BY si.due_date ASC, si.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$selectedInvId = (int)($_GET['invoice_id'] ?? ($_POST['supplier_invoice_id'] ?? 0));
$selectedInvoice = null;

if ($selectedInvId > 0) {
    $stmtInv = $db->prepare("
        SELECT si.*, s.name AS supplier_name, s.code AS supplier_code,
               COALESCE((SELECT SUM(dm.amount) FROM debit_memos dm WHERE dm.supplier_invoice_id = si.id AND dm.status = 'applied'), 0) AS debit_memo_amount
        FROM supplier_invoices si
        JOIN suppliers s ON si.supplier_id = s.id
        WHERE si.id = :id AND si.status IN ('verified', 'matched', 'partially_paid') AND si.balance > 0.01
    ");
    $stmtInv->execute([':id' => $selectedInvId]);
    $selectedInvoice = $stmtInv->fetch(PDO::FETCH_ASSOC) ?: null;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_payment'])) {
    requireCsrf();

    if (!hash_equals($_SESSION['payment_create_token'] ?? '', (string)($_POST['form_token'] ?? ''))) {
        $errors[] = 'Form sudah pernah diproses (double submit terdeteksi). Silakan muat ulang halaman.';
    }

    $invoiceId     = (int)($_POST['supplier_invoice_id'] ?? 0);
    $paymentDate   = trim($_POST['payment_date'] ?? date('Y-m-d'));
    $paymentMethod = strtolower(trim($_POST['payment_method'] ?? 'transfer'));
    $bankName      = trim($_POST['bank_name'] ?? '');
    $bankRef       = trim($_POST['bank_ref'] ?? '');
    $amount        = round((float)parseDecimal($_POST['amount'] ?? 0), 2);
    $notes         = trim($_POST['notes'] ?? '');

    if ($invoiceId <= 0) {
        $errors[] = 'Faktur tagihan pemasok wajib dipilih.';
    }
    if (empty($paymentDate)) {
        $errors[] = 'Tanggal pembayaran wajib diisi.';
    } else {
        $dt = DateTime::createFromFormat('Y-m-d', $paymentDate);
        if (!$dt || $dt->format('Y-m-d') !== $paymentDate) {
            $errors[] = 'Format tanggal pembayaran tidak valid.';
        }
    }
    if (!in_array($paymentMethod, ['transfer', 'cash', 'giro', 'cheque'], true)) {
        $errors[] = 'Metode pembayaran tidak valid.';
    }
    if ($amount <= 0) {
        $errors[] = 'Nominal pembayaran harus lebih besar dari 0.';
    }

    // Validasi metode pembayaran vs Akun Kas/Bank
    if ($paymentMethod === 'cash') {
        if (!in_array($bankName, $cashNames, true)) {
            $errors[] = 'Metode Kas Tunai (CASH) hanya boleh menggunakan akun Kas yang sesuai (' . implode(', ', $cashNames) . ').';
        }
    } else {
        if (!in_array($bankName, $bankNames, true)) {
            $errors[] = 'Metode Transfer/Giro/Cek hanya boleh menggunakan akun Bank yang sesuai (' . implode(', ', $bankNames) . ').';
        }
        if ($bankRef === '') {
            $errors[] = 'Nomor referensi bank / nomor bukti transfer wajib diisi untuk metode pembayaran ' . strtoupper($paymentMethod) . '.';
        }
    }

    if (empty($errors)) {
        $db->beginTransaction();
        try {
            $stmtLock = $db->prepare("SELECT * FROM supplier_invoices WHERE id = :id FOR UPDATE");
            $stmtLock->execute([':id' => $invoiceId]);
            $invRow = $stmtLock->fetch(PDO::FETCH_ASSOC);

            if (!$invRow) {
                throw new Exception('Data faktur pemasok tidak ditemukan.');
            }
            if (in_array($invRow['status'], ['cancelled', 'draft', 'disputed'], true)) {
                throw new Exception("Faktur {$invRow['invoice_number']} berstatus {$invRow['status']} dan tidak dapat dibayar.");
            }

            // Hitung ulang pembayaran sah & nota debit aktif untuk mencegah double payment / over-allocation
            $stmtPaid = $db->prepare("
                SELECT COALESCE(SUM(spa.allocated_amount), 0)
                FROM supplier_payment_allocations spa
                JOIN supplier_payments sp ON spa.supplier_payment_id = sp.id
                WHERE spa.supplier_invoice_id = :id AND sp.status <> 'cancelled'
            ");
            $stmtPaid->execute([':id' => $invoiceId]);
            $realPaid = round((float)$stmtPaid->fetchColumn(), 2);

            $stmtDm = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM debit_memos WHERE supplier_invoice_id = :id AND status = 'applied'");
            $stmtDm->execute([':id' => $invoiceId]);
            $realDm = round((float)$stmtDm->fetchColumn(), 2);

            $currentBalance = round((float)$invRow['total_amount'] - $realPaid - $realDm, 2);

            if ($currentBalance <= 0.01) {
                throw new Exception("Faktur {$invRow['invoice_number']} sudah tidak memiliki sisa utang (sisa: " . formatRupiah($currentBalance) . "). Pembayaran ganda ditolak.");
            }

            if ($amount > $currentBalance + 0.01) {
                throw new Exception("Nominal pembayaran (" . formatRupiah($amount) . ") melebihi sisa utang faktur (" . formatRupiah($currentBalance) . "). Sistem menolak kelebihan alokasi.");
            }

            $paymentNumber = generateDocNumber('SP', 'supplier_payments', 'payment_number');

            $stmtSp = $db->prepare("
                INSERT INTO supplier_payments
                (payment_number, supplier_id, payment_date, amount, payment_method, bank_ref, bank_name, notes, status, created_by, created_at)
                VALUES
                (:pnum, :supp_id, :pdate, :amount, :pmethod, :bref, :bname, :notes, 'posted', :created_by, NOW())
            ");
            $stmtSp->execute([
                ':pnum'       => $paymentNumber,
                ':supp_id'    => $invRow['supplier_id'],
                ':pdate'      => $paymentDate,
                ':amount'     => $amount,
                ':pmethod'    => $paymentMethod,
                ':bref'       => $bankRef !== '' ? $bankRef : null,
                ':bname'      => $bankName,
                ':notes'      => $notes,
                ':created_by' => $user['id'],
            ]);
            $paymentId = (int)$db->lastInsertId();

            $db->prepare("
                INSERT INTO supplier_payment_allocations (supplier_payment_id, supplier_invoice_id, allocated_amount)
                VALUES (:sp_id, :inv_id, :alloc_amt)
            ")->execute([
                ':sp_id'     => $paymentId,
                ':inv_id'    => $invoiceId,
                ':alloc_amt' => $amount,
            ]);

            $newPaid = round($realPaid + $amount, 2);
            $newBalance = round((float)$invRow['total_amount'] - $newPaid - $realDm, 2);
            $newStatus = ($newBalance <= 0.01) ? 'paid' : 'partially_paid';

            $db->prepare("
                UPDATE supplier_invoices
                SET paid_amount = :paid, balance = :bal, status = :status, updated_at = NOW(), updated_by = :uid
                WHERE id = :id
            ")->execute([
                ':paid'   => $newPaid,
                ':bal'    => $newBalance,
                ':status' => $newStatus,
                ':uid'    => $user['id'],
                ':id'     => $invoiceId,
            ]);

            $accUtang = JournalService::requireAccountIdByCode(['2100', '2-1100'], $db);
            $selectedAccCode = ($paymentMethod === 'cash')
                ? ($cashCodeByName[$bankName] ?? '1110')
                : ($bankCodeByName[$bankName] ?? '1120');
            $accKasBank = JournalService::requireAccountIdByCode([$selectedAccCode, '1100'], $db);

            $refLabel = $bankRef !== '' ? " - Ref: {$bankRef}" : '';
            $journalLines = [
                [
                    'account_id'  => $accUtang,
                    'description' => "Pelunasan utang pemasok {$invRow['invoice_number']} ({$invRow['supplier_invoice_number']})",
                    'debit'       => $amount,
                    'credit'      => 0.00,
                ],
                [
                    'account_id'  => $accKasBank,
                    'description' => "Pengeluaran kas/bank ({$bankName}{$refLabel})",
                    'debit'       => 0.00,
                    'credit'      => $amount,
                ],
            ];

            JournalService::createEntry(
                $paymentDate,
                'supplier_payment',
                $paymentId,
                $paymentNumber,
                "Pembayaran Utang Pemasok {$paymentNumber} - {$invRow['supplier_invoice_number']}",
                $journalLines,
                $user['id'],
                true,
                $db
            );

            logAudit($user['id'], 'create', 'supplier_payments', $paymentId, null, [
                'payment_number' => $paymentNumber,
                'invoice_id'     => $invoiceId,
                'method'         => $paymentMethod,
                'account_name'   => $bankName,
                'bank_ref'       => $bankRef,
                'amount'         => $amount,
                'new_balance'    => $newBalance,
                'new_status'     => $newStatus,
            ]);

            $_SESSION['payment_create_token'] = bin2hex(random_bytes(16));
            $db->commit();

            setFlash('success', "Pembayaran {$paymentNumber} sebesar " . formatRupiah($amount) . " berhasil dicatat. Sisa saldo utang faktur kini: " . formatRupiah($newBalance) . " (" . ($newStatus === 'paid' ? 'Lunas' : 'Lunas Sebagian') . ").");
            header('Location: index.php?page=expenditure_procurement/invoice_detail&id=' . $invoiceId);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = 'Gagal memproses pembayaran: ' . $e->getMessage();
        }
    }
}

$postedMethod = strtolower(trim($_POST['payment_method'] ?? 'transfer'));
$postedBankName = trim($_POST['bank_name'] ?? '');
$postedBankRef = trim($_POST['bank_ref'] ?? '');
$postedNotes = trim($_POST['notes'] ?? '');
$postedDate = trim($_POST['payment_date'] ?? date('Y-m-d'));

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Pencatatan Pelunasan Utang Pemasok</h1>
        <div class="page-subtitle">Siklus Pengeluaran &bull; Transfer Bank / Kas Tunai dan Alokasi ke Faktur Pembelian</div>
    </div>
    <div class="page-actions">
        <a href="index.php?page=expenditure_procurement/payments" class="btn btn-secondary">&laquo; Kembali ke Daftar Pembayaran</a>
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

<div class="card">
    <div class="card-header">
        <span class="card-title">Langkah 1: Pilih Faktur Utang yang Akan Dibayar</span>
    </div>
    <div class="card-body">
        <?php if (empty($unpaidInvoices)): ?>
            <div id="empty-unpaid-invoices" style="padding: 20px; background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 8px; text-align: center; margin-bottom: 14px;">
                <div style="font-weight: 700; color: #334155; margin-bottom: 4px;">Tidak ada faktur pemasok yang dapat dibayar saat ini.</div>
                <div style="font-size: 13px; color: #64748b; margin-bottom: 12px;">Seluruh faktur berstatus lunas, dibatalkan, atau belum terverifikasi untuk pembayaran.</div>
                <a href="index.php?page=expenditure_procurement/invoices" class="btn btn-sm btn-secondary">Lihat Daftar Faktur Pemasok</a>
            </div>
        <?php endif; ?>

        <form action="index.php" method="GET" class="filter-bar" style="margin-bottom: 0;">
            <input type="hidden" name="page" value="expenditure_procurement/payment_create">
            <div class="filter-group" style="flex: 1;">
                <select name="invoice_id" class="form-control" style="width: 100%;" onchange="this.form.submit()" <?= empty($unpaidInvoices) ? 'disabled' : '' ?>>
                    <option value=""><?= empty($unpaidInvoices) ? '-- Tidak ada faktur terbuka untuk dibayar --' : '-- Pilih Faktur Tagihan Pemasok --' ?></option>
                    <?php foreach ($unpaidInvoices as $uinv): ?>
                        <option value="<?= (int)$uinv['id'] ?>" <?= ($selectedInvoice && (int)$selectedInvoice['id'] === (int)$uinv['id']) ? 'selected' : '' ?>>
                            <?= e($uinv['invoice_number']) ?> (No Vendor: <?= e($uinv['supplier_invoice_number']) ?>) &bull; <?= e($uinv['supplier_name']) ?> &bull; Sisa Utang: <?= formatRupiah($uinv['balance']) ?> (Tempo: <?= formatDate($uinv['due_date']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" id="btn-select-invoice" class="btn btn-secondary" <?= empty($unpaidInvoices) ? 'disabled' : '' ?>>Pilih Faktur</button>
        </form>
    </div>
</div>

<?php if ($selectedInvoice): ?>
    <form action="index.php?page=expenditure_procurement/payment_create&invoice_id=<?= (int)$selectedInvoice['id'] ?>" method="POST" onsubmit="return lockPaymentSubmit(this)">
        <?= csrfField() ?>
        <input type="hidden" name="supplier_invoice_id" value="<?= (int)$selectedInvoice['id'] ?>">
        <input type="hidden" name="form_token" value="<?= e($formToken) ?>">

        <div class="card">
            <div class="card-header">
                <span class="card-title">Langkah 2: Rincian Pembayaran Kas / Bank</span>
            </div>
            <div class="card-body">
                <div class="detail-grid" style="margin-bottom: 18px;">
                    <div class="detail-item">
                        <div class="detail-label">Pemasok Penerima</div>
                        <div class="detail-value"><?= e($selectedInvoice['supplier_name']) ?> (<?= e($selectedInvoice['supplier_code']) ?>)</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-label">Total Tagihan Faktur</div>
                        <div class="detail-value"><?= formatRupiah($selectedInvoice['total_amount']) ?></div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-label">Telah Dibayar / Nota Debit</div>
                        <div class="detail-value">
                            <?= formatRupiah($selectedInvoice['paid_amount']) ?>
                            <?php if ((float)$selectedInvoice['debit_memo_amount'] > 0): ?>
                                <span style="font-size:12px; color:#64748b;">(+ Nota Debit <?= formatRupiah($selectedInvoice['debit_memo_amount']) ?>)</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-label">Sisa Saldo Utang Saat Ini</div>
                        <div class="detail-value" style="color: var(--danger); font-size: 16px;">
                            <?= formatRupiah($selectedInvoice['balance']) ?>
                        </div>
                    </div>
                </div>

                <div class="form-row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label class="form-label required">Tanggal Pembayaran</label>
                            <input type="date" name="payment_date" class="form-control" value="<?= e($postedDate) ?>" max="<?= date('Y-m-d') ?>" required>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label class="form-label required">Metode Pembayaran</label>
                            <select name="payment_method" id="payment_method" class="form-control" required onchange="syncPaymentAccountOptions()">
                                <option value="transfer" <?= $postedMethod === 'transfer' ? 'selected' : '' ?>>Transfer Bank</option>
                                <option value="cash" <?= $postedMethod === 'cash' ? 'selected' : '' ?>>Kas Tunai (CASH)</option>
                                <option value="giro" <?= $postedMethod === 'giro' ? 'selected' : '' ?>>Bilyet Giro</option>
                                <option value="cheque" <?= $postedMethod === 'cheque' ? 'selected' : '' ?>>Cek Bank</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label class="form-label required">Akun Kas / Bank Pengeluaran</label>
                            <select name="bank_name" id="bank_name" class="form-control" required>
                                <?php foreach ($cashAccounts as $ca): ?>
                                    <option value="<?= e($ca['name']) ?>" data-group="cash" <?= $postedBankName === $ca['name'] ? 'selected' : '' ?>>
                                        <?= e($ca['code'] . ' - ' . $ca['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                                <?php foreach ($bankAccounts as $ba): ?>
                                    <option value="<?= e($ba['name']) ?>" data-group="bank" <?= $postedBankName === $ba['name'] ? 'selected' : '' ?>>
                                        <?= e($ba['code'] . ' - ' . $ba['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="form-row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="form-label required">Nominal Pembayaran (Rp)</label>
                            <?php $postedAmtVal = isset($_POST['amount']) ? trim((string)$_POST['amount']) : formatNumber($selectedInvoice['balance']); ?>
                            <input type="text" name="amount" class="form-control text-right" style="font-size: 15px; font-weight: 600;" value="<?= e($postedAmtVal) ?>" required inputmode="decimal" placeholder="Contoh: 1500000 atau 1.500.000">
                            <div class="form-text">Boleh dibayar sebagian atau lunas (Maksimum: <?= formatRupiah($selectedInvoice['balance']) ?>)</div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="form-label" id="bank_ref_label">Nomor Referensi Bank / No. Bukti Transfer</label>
                            <input type="text" name="bank_ref" id="bank_ref" class="form-control" value="<?= e($postedBankRef) ?>" placeholder="Contoh: TRF-BCA-202612-001">
                            <div class="form-text" id="bank_ref_hint">Wajib diisi untuk pembayaran Transfer Bank, Giro, atau Cek.</div>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Catatan Pembayaran</label>
                    <input type="text" name="notes" class="form-control" value="<?= e($postedNotes) ?>" placeholder="Keterangan pengesahan atau nomor rekening tujuan vendor">
                </div>
            </div>
            <div class="card-footer" style="display: flex; justify-content: flex-end;">
                <button type="submit" name="submit_payment" value="1" class="btn btn-success" style="font-size: 14px; font-weight: 600;">
                    &#10003; Proses Pelunasan Utang &amp; Catat Jurnal
                </button>
            </div>
        </div>
    </form>

<script>
function syncPaymentAccountOptions() {
    var methodEl = document.getElementById('payment_method');
    var bankEl = document.getElementById('bank_name');
    var refEl = document.getElementById('bank_ref');
    var refLabel = document.getElementById('bank_ref_label');
    var refHint = document.getElementById('bank_ref_hint');
    if (!methodEl || !bankEl) return;

    var isCash = (methodEl.value === 'cash');
    var targetGroup = isCash ? 'cash' : 'bank';
    var firstValid = null;

    Array.from(bankEl.options).forEach(function (opt) {
        var ok = (opt.dataset.group === targetGroup);
        opt.hidden = !ok;
        opt.disabled = !ok;
        if (ok && !firstValid) firstValid = opt.value;
    });

    if (bankEl.selectedOptions[0] && bankEl.selectedOptions[0].disabled && firstValid) {
        bankEl.value = firstValid;
    }

    if (refEl && refLabel) {
        if (isCash) {
            refEl.required = false;
            refLabel.classList.remove('required');
            refEl.placeholder = 'Opsional untuk pembayaran Kas Tunai';
            if (refHint) refHint.textContent = 'Opsional untuk pembayaran Kas Tunai.';
        } else {
            refEl.required = true;
            refLabel.classList.add('required');
            refEl.placeholder = 'Wajib diisi, contoh: TRF-BCA-202612-001';
            if (refHint) refHint.textContent = 'Wajib diisi untuk metode Transfer Bank, Bilyet Giro, atau Cek.';
        }
    }
}

function lockPaymentSubmit(form) {
    if (form.dataset.submitted === '1') return false;
    form.dataset.submitted = '1';
    var btn = form.querySelector('button[type="submit"]');
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Memproses...';
    }
    return true;
}

document.addEventListener('DOMContentLoaded', syncPaymentAccountOptions);
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
