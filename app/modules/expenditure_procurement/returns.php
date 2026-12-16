<?php
/**
 * Modul Retur Pemasok & Nota Debit (Debit Memo)
 * PT Mayora Indah Tbk.
 *
 * Alur berjenjang (segregation of duties):
 *   Purchasing/Gudang  -> mengajukan (draft)
 *   Manager            -> menyetujui (approved)
 *   Finance/Akuntansi  -> memposting jurnal (applied)
 * Void hanya oleh Finance/Admin, menghasilkan jurnal pembalik + pemulihan saldo utang & hak klaim.
 */

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../services/journal_service.php';
require_once __DIR__ . '/../../services/notification_service.php';

requireLogin();
enforcePageAccess('expenditure_procurement/returns');

$db = getDbConnection();
$user = currentUser();
$userId = (int)$user['id'];
$roleCode = strtolower((string)($user['role_code'] ?? ''));
$isAdmin      = ($roleCode === 'admin');
$isPurchasing = in_array($roleCode, ['purchasing', 'pembelian'], true);
$isManager    = in_array($roleCode, ['manager', 'manajer'], true);
$isFinance    = in_array($roleCode, ['finance', 'akuntansi'], true);
$canCreate = $isAdmin || $isPurchasing;
$canApprove = $isAdmin || $isManager;
$canPost = $isAdmin || $isFinance;
$canVoid = $isAdmin || $isFinance;

const DM_MIN_REASON = 10;

if (empty($_SESSION['returns_form_token'])) {
    $_SESSION['returns_form_token'] = bin2hex(random_bytes(16));
}
$formToken = $_SESSION['returns_form_token'];

function dmRedirect(array $params = []) {
    $target = 'index.php?page=expenditure_procurement/returns';
    if (!empty($params)) {
        $target .= '&' . http_build_query($params);
    }
    header('Location: ' . $target);
    exit;
}

/**
 * Ambil konteks barang retur/ditolak QC beserta relasi PO, GR, supplier, dan QC.
 */
function dmFetchRejectedItem(PDO $db, $griId, $forUpdate = false) {
    $sql = "SELECT gri.id AS gri_id, gri.goods_receipt_id, gri.item_id, gri.qty_received, gri.qty_accepted, gri.qty_rejected,
                   gri.notes AS item_notes, gri.qc_inspection_id,
                   gr.gr_number, gr.supplier_id, gr.purchase_order_id, gr.receipt_date, gr.status AS gr_status,
                   s.name AS supplier_name, s.is_active AS supplier_active,
                   i.name AS item_name, i.code AS item_code, u.code AS unit_code,
                   po.po_number, poi.unit_price AS po_unit_price, poi.qty_ordered,
                   qc.inspection_number, qc.result AS qc_result, qc.findings AS qc_findings
            FROM goods_receipt_items gri
            JOIN goods_receipts gr ON gri.goods_receipt_id = gr.id
            JOIN suppliers s ON gr.supplier_id = s.id
            JOIN items i ON gri.item_id = i.id
            LEFT JOIN units u ON i.unit_id = u.id
            LEFT JOIN purchase_orders po ON gr.purchase_order_id = po.id
            LEFT JOIN purchase_order_items poi ON poi.purchase_order_id = gr.purchase_order_id AND poi.item_id = gri.item_id
            LEFT JOIN qc_inspections qc ON gri.qc_inspection_id = qc.id
            WHERE gri.id = :id" . ($forUpdate ? " FOR UPDATE" : "");
    $stmt = $db->prepare($sql);
    $stmt->execute([':id' => (int)$griId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Nilai barang ditolak yang masih dapat diklaim (qty_rejected x harga PO - klaim aktif).
 */
function dmClaimableValue(PDO $db, array $item, $excludeMemoId = 0) {
    $unitPrice = (float)($item['po_unit_price'] ?? 0);
    $rejectedQty = (float)$item['qty_rejected'];
    $rejectedValue = round($unitPrice * $rejectedQty, 2);

    $stmt = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) FROM debit_memos
        WHERE goods_receipt_item_id = :gri AND status IN ('draft','approved','applied') AND id <> :exclude
    ");
    $stmt->execute([':gri' => (int)$item['gri_id'], ':exclude' => (int)$excludeMemoId]);
    $claimed = round((float)$stmt->fetchColumn(), 2);

    return [
        'rejected_value' => $rejectedValue,
        'claimed'        => $claimed,
        'remaining'      => max(0, round($rejectedValue - $claimed, 2)),
    ];
}

/**
 * Validasi Silang Relasi: Supplier <-> Faktur <-> PO <-> GR <-> QC.
 * Mengembalikan array pesan kesalahan (kosong = valid).
 */
function dmValidateRelations(PDO $db, array $ctx) {
    $errors = [];
    $supplierId = (int)$ctx['supplier_id'];
    $invoice = $ctx['invoice'];
    $item = $ctx['item'];

    if (!$ctx['supplier_active']) {
        $errors[] = 'Pemasok tidak aktif sehingga tidak dapat menerima klaim nota debit.';
    }
    if ($invoice) {
        if ((int)$invoice['supplier_id'] !== $supplierId) {
            $errors[] = 'Klaim lintas vendor ditolak: faktur ' . $invoice['invoice_number']
                . ' bukan milik pemasok yang dipilih.';
        }
        if ($invoice['status'] === 'cancelled') {
            $errors[] = 'Faktur ' . $invoice['invoice_number'] . ' sudah dibatalkan.';
        }
    }
    if ($item) {
        if ((int)$item['supplier_id'] !== $supplierId) {
            $errors[] = 'Klaim lintas vendor ditolak: penerimaan ' . $item['gr_number']
                . ' bukan milik pemasok yang dipilih.';
        }
        if (in_array($item['gr_status'], ['cancelled', 'draft'], true)) {
            $errors[] = 'Penerimaan ' . $item['gr_number'] . ' berstatus ' . $item['gr_status'] . ' dan tidak dapat diklaim.';
        }
        if ((float)$item['qty_rejected'] <= 0) {
            $errors[] = 'Barang pada penerimaan ' . $item['gr_number'] . ' tidak memiliki kuantitas ditolak QC.';
        }
        if (!empty($item['qc_result']) && in_array($item['qc_result'], ['pass', 'pending'], true)) {
            $errors[] = 'QC ' . $item['inspection_number'] . ' berstatus ' . $item['qc_result']
                . ', sehingga barang tidak sah untuk diklaim sebagai retur/reject.';
        }
        if ($invoice) {
            if (!empty($invoice['goods_receipt_id']) && (int)$invoice['goods_receipt_id'] !== (int)$item['goods_receipt_id']) {
                $errors[] = 'Relasi tidak cocok: faktur ' . $invoice['invoice_number']
                    . ' terhubung ke GR yang berbeda dengan barang yang diklaim.';
            }
            if (!empty($invoice['purchase_order_id']) && !empty($item['purchase_order_id'])
                && (int)$invoice['purchase_order_id'] !== (int)$item['purchase_order_id']) {
                $errors[] = 'Relasi tidak cocok: PO pada faktur berbeda dengan PO penerimaan barang.';
            }
        }
    }
    return $errors;
}

/**
 * Rekalkulasi saldo utang faktur dari sumber sah: pembayaran aktif + nota debit 'applied'.
 */
function dmRecomputeInvoice(PDO $db, $invoiceId, $updatedBy) {
    $stmt = $db->prepare("SELECT * FROM supplier_invoices WHERE id = :id");
    $stmt->execute([':id' => (int)$invoiceId]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$inv || $inv['status'] === 'cancelled') {
        return null;
    }

    $stmtPaid = $db->prepare("
        SELECT COALESCE(SUM(spa.allocated_amount), 0)
        FROM supplier_payment_allocations spa
        JOIN supplier_payments sp ON spa.supplier_payment_id = sp.id
        WHERE spa.supplier_invoice_id = :id AND sp.status <> 'cancelled'
    ");
    $stmtPaid->execute([':id' => (int)$invoiceId]);
    $paid = round((float)$stmtPaid->fetchColumn(), 2);

    $stmtDm = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM debit_memos WHERE supplier_invoice_id = :id AND status = 'applied'");
    $stmtDm->execute([':id' => (int)$invoiceId]);
    $debit = round((float)$stmtDm->fetchColumn(), 2);

    $total = round((float)$inv['total_amount'], 2);
    $balance = max(0, round($total - $paid - $debit, 2));
    if ($balance <= 0.01) {
        $status = 'paid';
        $balance = 0.00;
    } elseif ($paid > 0 || $debit > 0) {
        $status = 'partially_paid';
    } else {
        $status = 'matched';
    }

    $db->prepare("
        UPDATE supplier_invoices
        SET paid_amount = :paid, balance = :balance, status = :status, updated_at = NOW(), updated_by = :uid
        WHERE id = :id
    ")->execute([
        ':paid' => $paid, ':balance' => $balance, ':status' => $status, ':uid' => $updatedBy, ':id' => (int)$invoiceId,
    ]);

    return ['old_balance' => (float)$inv['balance'], 'old_status' => $inv['status'], 'balance' => $balance, 'status' => $status];
}

// ============================================================
// POST ACTIONS
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_debit_memo') {
        if (!$canCreate) {
            setFlash('error', 'Hanya Purchasing/Pembelian yang dapat mengajukan Nota Debit.');
            dmRedirect();
        }
        if (!hash_equals($_SESSION['returns_form_token'] ?? '', (string)($_POST['form_token'] ?? ''))) {
            setFlash('error', 'Form sudah pernah diproses (double submit terdeteksi). Muat ulang halaman.');
            dmRedirect();
        }

        $supplierId = (int)($_POST['supplier_id'] ?? 0);
        $invoiceId  = !empty($_POST['supplier_invoice_id']) ? (int)$_POST['supplier_invoice_id'] : null;
        $griId      = !empty($_POST['goods_receipt_item_id']) ? (int)$_POST['goods_receipt_item_id'] : null;
        $amount     = round((float)parseDecimal($_POST['amount'] ?? 0), 2);
        $reason     = trim((string)($_POST['reason'] ?? ''));
        $memoDate   = trim((string)($_POST['memo_date'] ?? date('Y-m-d')));

        $validation = [];
        if ($supplierId <= 0) $validation[] = 'Pemasok wajib dipilih.';
        if ($amount <= 0) $validation[] = 'Nominal klaim harus lebih besar dari 0.';
        if (mb_strlen($reason) < DM_MIN_REASON) $validation[] = 'Alasan nota debit minimal ' . DM_MIN_REASON . ' karakter dan harus menjelaskan penyebab klaim.';
        if (!$invoiceId && !$griId) $validation[] = 'Klaim harus merujuk minimal ke satu Faktur Pemasok atau Barang Ditolak QC (GR).';
        $dateObj = DateTime::createFromFormat('Y-m-d', $memoDate);
        if (!$dateObj || $dateObj->format('Y-m-d') !== $memoDate) {
            $validation[] = 'Tanggal nota debit tidak valid.';
        } elseif ($memoDate > date('Y-m-d')) {
            $validation[] = 'Tanggal nota debit tidak boleh melebihi hari ini.';
        }
        if ($validation) {
            setFlash('error', implode(' ', $validation));
            dmRedirect();
        }

        $db->beginTransaction();
        try {
            $stmtSup = $db->prepare("SELECT id, name, is_active FROM suppliers WHERE id = :id FOR UPDATE");
            $stmtSup->execute([':id' => $supplierId]);
            $supplier = $stmtSup->fetch(PDO::FETCH_ASSOC);
            if (!$supplier) throw new Exception('Pemasok tidak ditemukan.');
            if ((int)$supplier['is_active'] !== 1) throw new Exception('Pemasok tidak aktif.');

            $invoice = null;
            if ($invoiceId) {
                $stmtInv = $db->prepare("SELECT * FROM supplier_invoices WHERE id = :id FOR UPDATE");
                $stmtInv->execute([':id' => $invoiceId]);
                $invoice = $stmtInv->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$invoice) throw new Exception('Faktur pemasok tidak ditemukan.');
                if ((int)$invoice['supplier_id'] !== $supplierId) {
                    throw new Exception('Klaim lintas vendor ditolak: faktur bukan milik pemasok yang dipilih.');
                }
                if ($invoice['status'] === 'cancelled') throw new Exception('Faktur sudah dibatalkan.');
                if ((float)$invoice['balance'] <= 0) throw new Exception('Faktur tidak memiliki sisa utang yang dapat diklaim.');
                if ($amount > (float)$invoice['balance'] + 0.01) {
                    throw new Exception('Nominal klaim melebihi sisa utang faktur (' . 'Rp ' . number_format((float)$invoice['balance'], 0, ',', '.') . ').');
                }
            }

            $item = null;
            if ($griId) {
                $item = dmFetchRejectedItem($db, $griId, true);
                if (!$item) throw new Exception('Baris barang penerimaan tidak ditemukan.');
                $claim = dmClaimableValue($db, $item);
                if ($claim['remaining'] <= 0.01) {
                    throw new Exception('Barang ditolak pada ' . $item['gr_number'] . ' sudah diklaim seluruhnya (double claim ditolak).');
                }
                if ($amount > $claim['remaining'] + 0.01) {
                    throw new Exception('Nominal klaim melebihi nilai barang ditolak yang belum diklaim (maks Rp ' . number_format($claim['remaining'], 0, ',', '.') . ').');
                }
            }

            $relationErrors = dmValidateRelations($db, [
                'supplier_id' => $supplierId,
                'supplier_active' => (int)$supplier['is_active'] === 1,
                'invoice' => $invoice,
                'item' => $item,
            ]);
            if ($relationErrors) {
                throw new Exception(implode(' ', $relationErrors));
            }

            // Klaim tanpa faktur tidak boleh melebihi total utang berjalan pemasok
            if (!$invoiceId) {
                $stmtAp = $db->prepare("SELECT COALESCE(SUM(balance), 0) FROM supplier_invoices WHERE supplier_id = :sid AND status NOT IN ('cancelled','draft')");
                $stmtAp->execute([':sid' => $supplierId]);
                $apBalance = round((float)$stmtAp->fetchColumn(), 2);
                if ($apBalance <= 0.01) {
                    throw new Exception('Pemasok tidak memiliki saldo utang berjalan; klaim tanpa faktur tidak dapat diposting.');
                }
                if ($amount > $apBalance + 0.01) {
                    throw new Exception('Nominal klaim melebihi total saldo utang pemasok (Rp ' . number_format($apBalance, 0, ',', '.') . ').');
                }
            }

            $memoNum = generateDocNumber('DN', 'debit_memos', 'memo_number');
            $returnId = null;
            if ($item) {
                $stmtRet = $db->prepare("SELECT id FROM supplier_returns WHERE goods_receipt_id = :gr AND supplier_id = :sid ORDER BY id DESC LIMIT 1");
                $stmtRet->execute([':gr' => (int)$item['goods_receipt_id'], ':sid' => $supplierId]);
                $returnId = $stmtRet->fetchColumn() ?: null;
            }

            $db->prepare("
                INSERT INTO debit_memos
                    (memo_number, supplier_id, supplier_return_id, supplier_invoice_id, goods_receipt_id, goods_receipt_item_id,
                     memo_date, amount, reason, status, created_by, created_at)
                VALUES
                    (:memo_number, :supplier_id, :return_id, :invoice_id, :gr_id, :gri_id,
                     :memo_date, :amount, :reason, 'draft', :created_by, NOW())
            ")->execute([
                ':memo_number' => $memoNum,
                ':supplier_id' => $supplierId,
                ':return_id'   => $returnId,
                ':invoice_id'  => $invoiceId,
                ':gr_id'       => $item['goods_receipt_id'] ?? null,
                ':gri_id'      => $item['gri_id'] ?? null,
                ':memo_date'   => $memoDate,
                ':amount'      => $amount,
                ':reason'      => $reason,
                ':created_by'  => $userId,
            ]);
            $dmId = (int)$db->lastInsertId();

            logAudit($userId, 'create', 'debit_memos', $dmId, null, [
                'memo_number' => $memoNum, 'status' => 'draft', 'amount' => $amount,
                'supplier_id' => $supplierId, 'invoice_id' => $invoiceId, 'gri_id' => $griId,
            ]);

            NotificationService::create([
                'role_code' => 'manager',
                'title'     => "Pengajuan Nota Debit Menunggu Persetujuan: {$memoNum}",
                'message'   => 'Purchasing mengajukan Nota Debit ' . $memoNum . ' senilai Rp '
                    . number_format($amount, 0, ',', '.') . ' untuk vendor ' . $supplier['name'] . '.',
                'type'      => 'warning',
                'category'  => 'finance',
                'link'      => 'index.php?page=expenditure_procurement/returns',
                'ref_type'  => 'debit_memos',
                'ref_id'    => $dmId,
            ]);

            // Rotasi token agar submit ulang tidak menciptakan dokumen ganda
            $_SESSION['returns_form_token'] = bin2hex(random_bytes(16));

            $db->commit();
            setFlash('success', "Nota Debit {$memoNum} berhasil diajukan (status: Menunggu Persetujuan Manager).");
            dmRedirect();
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', $e->getMessage());
            dmRedirect();
        }
    }

    if ($action === 'approve_debit_memo') {
        $dmId = (int)($_POST['memo_id'] ?? 0);
        if (!$canApprove) {
            setFlash('error', 'Hanya Manager/Supervisor yang berwenang menyetujui Nota Debit.');
            dmRedirect();
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT * FROM debit_memos WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $dmId]);
            $dm = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dm) throw new Exception('Nota Debit tidak ditemukan.');
            if ($dm['status'] !== 'draft') throw new Exception('Hanya dokumen berstatus Draf yang dapat disetujui.');
            if ((int)$dm['created_by'] === $userId) {
                throw new Exception('Self-approval dilarang: pengaju tidak boleh menyetujui dokumennya sendiri.');
            }

            // Validasi ulang batas klaim saat persetujuan (mencegah perubahan data di antara proses)
            $supplierId = (int)$dm['supplier_id'];
            $supplierActive = (int)$db->query("SELECT is_active FROM suppliers WHERE id = " . $supplierId)->fetchColumn();
            $invoice = null;
            if (!empty($dm['supplier_invoice_id'])) {
                $stmtInv = $db->prepare("SELECT * FROM supplier_invoices WHERE id = :id FOR UPDATE");
                $stmtInv->execute([':id' => (int)$dm['supplier_invoice_id']]);
                $invoice = $stmtInv->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($invoice && (float)$dm['amount'] > (float)$invoice['balance'] + 0.01) {
                    throw new Exception('Nominal klaim melebihi sisa utang faktur saat ini.');
                }
            }
            $item = null;
            if (!empty($dm['goods_receipt_item_id'])) {
                $item = dmFetchRejectedItem($db, (int)$dm['goods_receipt_item_id'], true);
                if ($item) {
                    $claim = dmClaimableValue($db, $item, $dmId);
                    if ((float)$dm['amount'] > $claim['remaining'] + 0.01) {
                        throw new Exception('Nominal klaim melebihi sisa nilai barang ditolak yang belum diklaim.');
                    }
                }
            }
            $relationErrors = dmValidateRelations($db, [
                'supplier_id' => $supplierId,
                'supplier_active' => $supplierActive === 1,
                'invoice' => $invoice,
                'item' => $item,
            ]);
            if ($relationErrors) throw new Exception(implode(' ', $relationErrors));

            $db->prepare("UPDATE debit_memos SET status = 'approved', approved_by = :uid, approved_at = NOW(), updated_at = NOW() WHERE id = :id")
               ->execute([':uid' => $userId, ':id' => $dmId]);

            logAudit($userId, 'approve', 'debit_memos', $dmId, ['status' => 'draft'], ['status' => 'approved']);

            NotificationService::create([
                'role_code' => 'finance',
                'title'     => "Nota Debit Disetujui, Siap Posting: {$dm['memo_number']}",
                'message'   => 'Manager menyetujui Nota Debit ' . $dm['memo_number'] . ' senilai Rp '
                    . number_format((float)$dm['amount'], 0, ',', '.') . '. Silakan posting jurnal pengurangan utang.',
                'type'      => 'info',
                'category'  => 'finance',
                'link'      => 'index.php?page=expenditure_procurement/returns',
                'ref_type'  => 'debit_memos',
                'ref_id'    => $dmId,
            ]);
            NotificationService::create([
                'user_id'   => (int)$dm['created_by'],
                'title'     => "Nota Debit Disetujui: {$dm['memo_number']}",
                'message'   => 'Pengajuan Anda telah disetujui Manager dan menunggu posting Finance.',
                'type'      => 'success',
                'category'  => 'finance',
                'link'      => 'index.php?page=expenditure_procurement/returns',
                'ref_type'  => 'debit_memos',
                'ref_id'    => $dmId,
            ]);

            $db->commit();
            setFlash('success', "Nota Debit {$dm['memo_number']} disetujui. Menunggu posting jurnal oleh Finance.");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', $e->getMessage());
        }
        dmRedirect();
    }

    if ($action === 'post_debit_memo') {
        $dmId = (int)($_POST['memo_id'] ?? 0);
        if (!$canPost) {
            setFlash('error', 'Hanya Finance/Akuntansi yang berwenang memposting jurnal Nota Debit.');
            dmRedirect();
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT * FROM debit_memos WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $dmId]);
            $dm = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dm) throw new Exception('Nota Debit tidak ditemukan.');
            if ($dm['status'] !== 'approved') throw new Exception('Hanya dokumen berstatus Disetujui yang dapat diposting.');
            if ((int)$dm['approved_by'] === $userId || (int)$dm['created_by'] === $userId) {
                throw new Exception('Pemisahan tugas dilanggar: pemosting jurnal harus berbeda dari pengaju dan penyetuju.');
            }

            $amount = round((float)$dm['amount'], 2);
            $supplierId = (int)$dm['supplier_id'];
            $supplierName = $db->query("SELECT name FROM suppliers WHERE id = " . $supplierId)->fetchColumn() ?: 'Vendor';

            $invoice = null;
            if (!empty($dm['supplier_invoice_id'])) {
                $stmtInv = $db->prepare("SELECT * FROM supplier_invoices WHERE id = :id FOR UPDATE");
                $stmtInv->execute([':id' => (int)$dm['supplier_invoice_id']]);
                $invoice = $stmtInv->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$invoice) throw new Exception('Faktur terkait tidak ditemukan.');
                if ((int)$invoice['supplier_id'] !== $supplierId) {
                    throw new Exception('Klaim lintas vendor ditolak saat posting.');
                }
                if ($amount > (float)$invoice['balance'] + 0.01) {
                    throw new Exception('Sisa utang faktur tidak cukup untuk memposting klaim ini.');
                }
            } else {
                $stmtAp = $db->prepare("SELECT COALESCE(SUM(balance), 0) FROM supplier_invoices WHERE supplier_id = :sid AND status NOT IN ('cancelled','draft')");
                $stmtAp->execute([':sid' => $supplierId]);
                if ($amount > (float)$stmtAp->fetchColumn() + 0.01) {
                    throw new Exception('Saldo utang pemasok tidak cukup untuk memposting klaim ini.');
                }
            }

            $item = null;
            if (!empty($dm['goods_receipt_item_id'])) {
                $item = dmFetchRejectedItem($db, (int)$dm['goods_receipt_item_id'], true);
                if ($item) {
                    $claim = dmClaimableValue($db, $item, $dmId);
                    if ($amount > $claim['remaining'] + 0.01) {
                        throw new Exception('Nilai barang ditolak sudah diklaim (double claim terdeteksi).');
                    }
                }
            }
            $relationErrors = dmValidateRelations($db, [
                'supplier_id' => $supplierId,
                'supplier_active' => true,
                'invoice' => $invoice,
                'item' => $item,
            ]);
            if ($relationErrors) throw new Exception(implode(' ', $relationErrors));

            $accAP = JournalService::requireAccountIdByCode(['2100', '2-1100'], $db);
            $accRaw = JournalService::requireAccountIdByCode('1310', $db);

            JournalService::createEntry(
                $dm['memo_date'],
                'debit_memo',
                $dmId,
                $dm['memo_number'],
                "Penerbitan Nota Debit (Debit Memo) {$dm['memo_number']} ke {$supplierName}",
                [
                    ['account_id' => $accAP,  'description' => "Pengurangan Utang Usaha {$supplierName} (Nota Debit {$dm['memo_number']})", 'debit' => $amount, 'credit' => 0],
                    ['account_id' => $accRaw, 'description' => "Pengurangan Persediaan atas Retur Barang ({$dm['memo_number']})", 'debit' => 0, 'credit' => $amount],
                ],
                $userId,
                true,
                $db
            );

            $db->prepare("UPDATE debit_memos SET status = 'applied', posted_by = :uid, posted_at = NOW(), updated_at = NOW() WHERE id = :id")
               ->execute([':uid' => $userId, ':id' => $dmId]);

            if ($invoice) {
                dmRecomputeInvoice($db, (int)$invoice['id'], $userId);
            }

            logAudit($userId, 'post', 'debit_memos', $dmId, ['status' => 'approved'], ['status' => 'applied']);

            NotificationService::create([
                'user_id'   => (int)$dm['created_by'],
                'title'     => "Nota Debit Diposting: {$dm['memo_number']}",
                'message'   => 'Finance telah memposting jurnal pengurangan utang untuk Nota Debit ' . $dm['memo_number'] . '.',
                'type'      => 'success',
                'category'  => 'finance',
                'link'      => 'index.php?page=expenditure_procurement/returns',
                'ref_type'  => 'debit_memos',
                'ref_id'    => $dmId,
            ]);

            $db->commit();
            setFlash('success', "Nota Debit {$dm['memo_number']} diposting. Utang usaha dan persediaan telah disesuaikan.");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', $e->getMessage());
        }
        dmRedirect();
    }

    if ($action === 'void_debit_memo') {
        $dmId = (int)($_POST['memo_id'] ?? 0);
        $voidReason = trim((string)($_POST['void_reason'] ?? ''));

        if (!$canVoid) {
            setFlash('error', 'Hanya Finance/Administrator yang berwenang melakukan void Nota Debit.');
            dmRedirect();
        }
        if (mb_strlen($voidReason) < DM_MIN_REASON) {
            setFlash('error', 'Alasan void wajib diisi minimal ' . DM_MIN_REASON . ' karakter.');
            dmRedirect();
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT * FROM debit_memos WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $dmId]);
            $dm = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dm) throw new Exception('Nota Debit tidak ditemukan.');
            if ($dm['status'] === 'cancelled') throw new Exception('Nota Debit sudah dibatalkan sebelumnya.');

            $wasPosted = ($dm['status'] === 'applied');
            if ($wasPosted) {
                JournalService::reverseEntryByRef(
                    'debit_memo',
                    $dmId,
                    'Void Nota Debit ' . $dm['memo_number'] . ': ' . $voidReason,
                    $userId,
                    $db
                );
            }

            $db->prepare("
                UPDATE debit_memos
                SET status = 'cancelled', void_reason = :reason, voided_by = :uid, voided_at = NOW(), updated_at = NOW()
                WHERE id = :id
            ")->execute([':reason' => $voidReason, ':uid' => $userId, ':id' => $dmId]);

            if (!empty($dm['supplier_invoice_id'])) {
                dmRecomputeInvoice($db, (int)$dm['supplier_invoice_id'], $userId);
            }

            logAudit($userId, 'void', 'debit_memos', $dmId, [
                'status' => $dm['status'], 'amount' => (float)$dm['amount'],
            ], ['status' => 'cancelled', 'void_reason' => $voidReason]);

            NotificationService::create([
                'role_code' => 'purchasing',
                'title'     => "Nota Debit Dibatalkan (Void): {$dm['memo_number']}",
                'message'   => 'Finance melakukan void Nota Debit ' . $dm['memo_number'] . '. Alasan: ' . $voidReason
                    . '. Saldo utang dan hak klaim telah dipulihkan.',
                'type'      => 'danger',
                'category'  => 'finance',
                'link'      => 'index.php?page=expenditure_procurement/returns',
                'ref_type'  => 'debit_memos',
                'ref_id'    => $dmId,
            ]);
            NotificationService::create([
                'user_id'   => (int)$dm['created_by'],
                'title'     => "Nota Debit Dibatalkan: {$dm['memo_number']}",
                'message'   => 'Dokumen yang Anda ajukan telah di-void. Alasan: ' . $voidReason,
                'type'      => 'warning',
                'category'  => 'finance',
                'link'      => 'index.php?page=expenditure_procurement/returns',
                'ref_type'  => 'debit_memos',
                'ref_id'    => $dmId,
            ]);

            $db->commit();
            setFlash('success', "Nota Debit {$dm['memo_number']} berhasil di-void. Jurnal pembalik dibuat dan saldo utang dipulihkan.");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', $e->getMessage());
        }
        dmRedirect();
    }
}

// ============================================================
// DATA UNTUK TAMPILAN
// ============================================================
$filterSupplier = (int)($_GET['supplier_id'] ?? 0);

$suppliers = $db->query("SELECT id, code, name FROM suppliers WHERE is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

$openInvoices = $db->query("
    SELECT si.id, si.invoice_number, si.supplier_id, si.purchase_order_id, si.goods_receipt_id, si.balance,
           s.name AS supplier_name, gr.gr_number, po.po_number
    FROM supplier_invoices si
    JOIN suppliers s ON si.supplier_id = s.id
    LEFT JOIN goods_receipts gr ON si.goods_receipt_id = gr.id
    LEFT JOIN purchase_orders po ON si.purchase_order_id = po.id
    WHERE si.balance > 0 AND si.status NOT IN ('cancelled','draft')
    ORDER BY si.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Barang ditolak QC yang masih memiliki sisa hak klaim + relasi lengkap
$rejectedCandidates = [];
$rejRows = $db->query("
    SELECT gri.id AS gri_id
    FROM goods_receipt_items gri
    JOIN goods_receipts gr ON gri.goods_receipt_id = gr.id
    WHERE gri.qty_rejected > 0 AND gr.status NOT IN ('cancelled','draft')
    ORDER BY gr.id DESC
")->fetchAll(PDO::FETCH_COLUMN);
foreach ($rejRows as $gid) {
    $it = dmFetchRejectedItem($db, (int)$gid);
    if (!$it) continue;
    $claim = dmClaimableValue($db, $it);
    if ($claim['remaining'] <= 0.01) continue;
    $it['rejected_value'] = $claim['rejected_value'];
    $it['remaining_claim'] = $claim['remaining'];
    $rejectedCandidates[] = $it;
}

$claimableRemaining = 0;
foreach ($rejectedCandidates as $c) { $claimableRemaining += (float)$c['remaining_claim']; }

$sqlList = "
    SELECT dm.*, s.name AS supplier_name, s.code AS supplier_code,
           si.invoice_number AS linked_invoice_number, gr.gr_number AS linked_gr_number,
           i.name AS item_name, gri.qty_rejected,
           cu.full_name AS creator_name, ap.full_name AS approver_name, pu.full_name AS poster_name
    FROM debit_memos dm
    JOIN suppliers s ON dm.supplier_id = s.id
    LEFT JOIN supplier_invoices si ON dm.supplier_invoice_id = si.id
    LEFT JOIN goods_receipts gr ON dm.goods_receipt_id = gr.id
    LEFT JOIN goods_receipt_items gri ON dm.goods_receipt_item_id = gri.id
    LEFT JOIN items i ON gri.item_id = i.id
    LEFT JOIN users cu ON dm.created_by = cu.id
    LEFT JOIN users ap ON dm.approved_by = ap.id
    LEFT JOIN users pu ON dm.posted_by = pu.id
";
$params = [];
if ($filterSupplier > 0) {
    $sqlList .= " WHERE dm.supplier_id = :sid";
    $params[':sid'] = $filterSupplier;
}
$sqlList .= " ORDER BY dm.id DESC LIMIT 100";
$stmtList = $db->prepare($sqlList);
$stmtList->execute($params);
$debitMemos = $stmtList->fetchAll(PDO::FETCH_ASSOC);

$kpi = ['count' => 0, 'amount' => 0.0, 'draft' => 0, 'approved' => 0, 'applied' => 0, 'cancelled' => 0, 'voided_amount' => 0.0];
$stmtKpi = $db->query("SELECT status, COUNT(*) AS c, COALESCE(SUM(amount),0) AS t FROM debit_memos GROUP BY status");
foreach ($stmtKpi->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $kpi[$row['status']] = (int)$row['c'];
    $kpi['count'] += (int)$row['c'];
    if ($row['status'] === 'cancelled') {
        $kpi['voided_amount'] += (float)$row['t'];
    } else {
        $kpi['amount'] += (float)$row['t'];
    }
}

$pendingAction = [];
if ($canApprove && $kpi['draft'] > 0) {
    $pendingAction[] = $kpi['draft'] . ' nota debit menunggu persetujuan Anda.';
}
if ($canPost && $kpi['approved'] > 0) {
    $pendingAction[] = $kpi['approved'] . ' nota debit siap diposting jurnal.';
}
if ($canCreate && count($rejectedCandidates) > 0) {
    $pendingAction[] = count($rejectedCandidates) . ' barang ditolak QC belum diklaim (sisa Rp ' . number_format($claimableRemaining, 0, ',', '.') . ').';
}

$printId = (int)($_GET['print_id'] ?? 0);
$printMemo = null;
if ($printId > 0) {
    require_once __DIR__ . '/../../includes/document_pdf.php';
    $printDocumentUrl = 'index.php?page=documents/pdf&type=debit_memo&id=' . $printId . '&auto=1';
    header('Location: ' . $printDocumentUrl);
    exit;
}
if ($printId > 0) {
    $stmtPrint = $db->prepare("
        SELECT dm.*, s.name AS supplier_name, s.code AS supplier_code, s.address AS supplier_address,
               si.invoice_number AS linked_invoice_number, gr.gr_number AS linked_gr_number, po.po_number AS linked_po_number,
               i.name AS item_name, i.code AS item_code, gri.qty_rejected, gri.notes AS qc_notes,
               cu.full_name AS creator_name, ap.full_name AS approver_name, pu.full_name AS poster_name, vu.full_name AS voider_name,
               qc.inspection_number, qc.result AS qc_result
        FROM debit_memos dm
        JOIN suppliers s ON dm.supplier_id = s.id
        LEFT JOIN supplier_invoices si ON dm.supplier_invoice_id = si.id
        LEFT JOIN goods_receipts gr ON dm.goods_receipt_id = gr.id
        LEFT JOIN purchase_orders po ON gr.purchase_order_id = po.id
        LEFT JOIN goods_receipt_items gri ON dm.goods_receipt_item_id = gri.id
        LEFT JOIN items i ON gri.item_id = i.id
        LEFT JOIN qc_inspections qc ON gri.qc_inspection_id = qc.id
        LEFT JOIN users cu ON dm.created_by = cu.id
        LEFT JOIN users ap ON dm.approved_by = ap.id
        LEFT JOIN users pu ON dm.posted_by = pu.id
        LEFT JOIN users vu ON dm.voided_by = vu.id
        WHERE dm.id = :id
    ");
    $stmtPrint->execute([':id' => $printId]);
    $printMemo = $stmtPrint->fetch(PDO::FETCH_ASSOC) ?: null;
}

$pageTitle = 'Retur Pemasok & Nota Debit (Debit Memo)';
$breadcrumbCategory = 'Pengeluaran';
include __DIR__ . '/../../includes/header.php';
?>

<style>
.dm-modal-backdrop { display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55); z-index: 1050; justify-content: center; align-items: center; padding: 16px; box-sizing: border-box; }
.dm-modal-box { background: #fff; border-radius: 10px; max-width: 600px; width: 100%; max-height: 90vh; overflow-y: auto; overflow-x: hidden; padding: 24px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.15); box-sizing: border-box; }
.dm-field { width: 100%; max-width: 100%; min-width: 0; box-sizing: border-box; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px; background: #fff; }
.dm-select { width: 100%; max-width: 100%; min-width: 0; box-sizing: border-box; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px; background: #fff; text-overflow: ellipsis; overflow: hidden; white-space: nowrap; }
@media print {
    .app > aside, .app > .main > header.top, .no-print { display: none !important; }
    .app, .app > .main, .content { margin: 0 !important; padding: 0 !important; width: 100% !important; max-width: 100% !important; background: #fff !important; }
    .dm-print-sheet { border: none !important; box-shadow: none !important; padding: 0 !important; }
}
</style>

<?php if ($printMemo): ?>
<div class="no-print" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
    <a href="index.php?page=expenditure_procurement/returns" class="btn btn-secondary" style="text-decoration:none; padding:8px 14px; border-radius:6px;">&larr; Kembali ke Daftar</a>
    <button type="button" onclick="window.print()" class="btn btn-primary" style="background:#EE2726; color:#fff; border:none; padding:8px 16px; border-radius:6px; cursor:pointer; font-weight:600;">Cetak Nota Debit</button>
</div>
<div class="card dm-print-sheet" style="background:#fff; border:1px solid #cbd5e1; border-radius:8px; padding:28px; max-width:820px; margin:0 auto;">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; border-bottom:2px solid #0f172a; padding-bottom:14px; margin-bottom:18px;">
        <div>
            <div style="font-size:18px; font-weight:800; color:#0f172a;">PT MAYORA INDAH TBK</div>
            <div style="font-size:12px; color:#475569;">Sistem Informasi Akuntansi &bull; Siklus Pengeluaran</div>
        </div>
        <div style="text-align:right;">
            <div style="font-size:16px; font-weight:800; color:#EE2726;">NOTA DEBIT (DEBIT MEMO)</div>
            <div style="font-family:monospace; font-size:14px; font-weight:700;"><?= e($printMemo['memo_number']) ?></div>
            <div style="font-size:12px; color:#475569;">Tanggal: <?= formatDate($printMemo['memo_date']) ?></div>
        </div>
    </div>

    <?php if ($printMemo['status'] === 'cancelled'): ?>
    <div style="background:#fef2f2; border:2px solid #dc2626; color:#b91c1c; padding:10px 14px; border-radius:6px; margin-bottom:16px; font-weight:700;">
        DOKUMEN DIBATALKAN (VOID) &mdash; <?= e($printMemo['void_reason'] ?: '-') ?>
    </div>
    <?php endif; ?>

    <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:18px; font-size:13px;">
        <div style="background:#f8fafc; padding:12px; border-radius:6px; border:1px solid #e2e8f0;">
            <div style="font-size:11px; text-transform:uppercase; color:#64748b; font-weight:700;">Kepada Pemasok / Vendor</div>
            <div style="font-weight:700; font-size:14px; margin-top:4px;"><?= e($printMemo['supplier_name']) ?></div>
            <div style="color:#475569;">Kode: <?= e($printMemo['supplier_code']) ?></div>
            <?php if (!empty($printMemo['supplier_address'])): ?>
                <div style="color:#475569; margin-top:4px;"><?= e($printMemo['supplier_address']) ?></div>
            <?php endif; ?>
        </div>
        <div style="background:#f8fafc; padding:12px; border-radius:6px; border:1px solid #e2e8f0;">
            <div style="font-size:11px; text-transform:uppercase; color:#64748b; font-weight:700;">Referensi Transaksi</div>
            <div style="margin-top:4px;">Faktur Pemasok: <strong><?= e($printMemo['linked_invoice_number'] ?: 'Umum / Saldo AP') ?></strong></div>
            <div>No. GR: <strong><?= e($printMemo['linked_gr_number'] ?: '-') ?></strong> <?= !empty($printMemo['linked_po_number']) ? '(PO: ' . e($printMemo['linked_po_number']) . ')' : '' ?></div>
            <div>No. QC: <strong><?= e($printMemo['inspection_number'] ?: '-') ?></strong></div>
            <div>Status: <strong><?= strtoupper(e($printMemo['status'])) ?></strong></div>
        </div>
    </div>

    <table style="width:100%; border-collapse:collapse; margin-bottom:18px; font-size:13px;">
        <thead>
            <tr style="background:#f1f5f9; border-top:1px solid #cbd5e1; border-bottom:1px solid #cbd5e1;">
                <th style="padding:10px; text-align:left;">Uraian / Alasan Pemotongan Utang</th>
                <th style="padding:10px; text-align:left;">Barang / Qty Reject</th>
                <th style="padding:10px; text-align:right;">Nominal Klaim</th>
            </tr>
        </thead>
        <tbody>
            <tr style="border-bottom:1px solid #e2e8f0;">
                <td style="padding:12px 10px;"><?= nl2br(e($printMemo['reason'])) ?></td>
                <td style="padding:12px 10px;">
                    <?= !empty($printMemo['item_name']) ? e($printMemo['item_name']) . ' (' . number_format((float)$printMemo['qty_rejected'], 0, ',', '.') . ' unit)' : '-' ?>
                </td>
                <td style="padding:12px 10px; text-align:right; font-weight:700; font-size:14px;">Rp <?= number_format((float)$printMemo['amount'], 0, ',', '.') ?></td>
            </tr>
        </tbody>
    </table>

    <div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:16px; margin-top:28px; text-align:center; font-size:12px;">
        <div>
            <div style="color:#64748b;">Diajukan Oleh (Purchasing)</div>
            <div style="height:48px;"></div>
            <div style="border-top:1px solid #94a3b8; padding-top:4px; font-weight:600;"><?= e($printMemo['creator_name'] ?: '-') ?></div>
        </div>
        <div>
            <div style="color:#64748b;">Disetujui Oleh (Manager)</div>
            <div style="height:48px;"></div>
            <div style="border-top:1px solid #94a3b8; padding-top:4px; font-weight:600;"><?= e($printMemo['approver_name'] ?: 'Menunggu Persetujuan') ?></div>
        </div>
        <div>
            <div style="color:#64748b;">Diposting Oleh (Finance)</div>
            <div style="height:48px;"></div>
            <div style="border-top:1px solid #94a3b8; padding-top:4px; font-weight:600;"><?= e($printMemo['poster_name'] ?: 'Menunggu Posting') ?></div>
        </div>
    </div>
</div>
<?php else: ?>

<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 12px;">
    <div>
        <h1 class="page-title" style="margin: 0; font-size: 22px; font-weight: 700;">Retur Pemasok &amp; Nota Debit (Debit Memo)</h1>
        <div class="page-subtitle" style="color: #64748b; font-size: 13px; margin-top: 4px;">Siklus Pengeluaran &bull; Pengajuan Purchasing &rarr; Persetujuan Manager &rarr; Posting Jurnal Finance.</div>
    </div>
    <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
        <form method="GET" action="index.php" style="display:flex; gap:6px; align-items:center;">
            <input type="hidden" name="page" value="expenditure_procurement/returns">
            <select name="supplier_id" onchange="this.form.submit()" class="dm-select" style="width:auto; min-width:200px; max-width:260px;">
                <option value="0">Semua Pemasok</option>
                <?php foreach ($suppliers as $sp): ?>
                    <option value="<?= (int)$sp['id'] ?>" <?= $filterSupplier === (int)$sp['id'] ? 'selected' : '' ?>><?= e($sp['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
        <?php if ($canCreate): ?>
        <button type="button" onclick="openDebitModal()" class="btn btn-primary" style="background: #EE2726; color: #fff; font-weight: 600; padding: 8px 14px; border-radius: 6px; border: none; cursor: pointer;">
            + Ajukan Nota Debit
        </button>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($pendingAction)): ?>
<div style="background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af; border-radius:8px; padding:12px 16px; margin-bottom:18px; font-size:13px; display:flex; align-items:center; gap:10px;">
    <strong>Tindakan Berikutnya:</strong>
    <span><?= e(implode(' | ', $pendingAction)) ?></span>
</div>
<?php endif; ?>

<!-- KPI Cards -->
<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 16px; margin-bottom: 22px;">
    <div class="card" style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px;">
        <span style="font-size: 11.5px; font-weight: 600; color: #64748b; text-transform: uppercase;">Nota Debit Aktif</span>
        <div style="font-size: 24px; font-weight: 700; color: #0f172a; margin-top: 6px;"><?= $kpi['draft'] + $kpi['approved'] + $kpi['applied'] ?> <span style="font-size: 12px; font-weight: 400; color: #64748b;">Dokumen</span></div>
        <div style="font-size: 11.5px; color: #64748b; margin-top: 4px;">Draf: <?= $kpi['draft'] ?> &bull; Disetujui: <?= $kpi['approved'] ?> &bull; Posted: <?= $kpi['applied'] ?></div>
    </div>
    <div class="card" style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px;">
        <span style="font-size: 11.5px; font-weight: 600; color: #64748b; text-transform: uppercase;">Akumulasi Potongan Utang</span>
        <div style="font-size: 22px; font-weight: 700; color: #15803d; margin-top: 6px;">Rp <?= number_format($kpi['amount'], 0, ',', '.') ?></div>
        <div style="font-size: 11.5px; color: #15803d; margin-top: 4px;">Nilai klaim aktif (tidak termasuk void)</div>
    </div>
    <div class="card" style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px;">
        <span style="font-size: 11.5px; font-weight: 600; color: #dc2626; text-transform: uppercase;">Barang Ditolak QC (Belum Diklaim)</span>
        <div style="font-size: 24px; font-weight: 700; color: #dc2626; margin-top: 6px;"><?= count($rejectedCandidates) ?> <span style="font-size: 12px; font-weight: 400;">Item</span></div>
        <div style="font-size: 11.5px; color: #64748b; margin-top: 4px;">Sisa hak klaim: Rp <?= number_format($claimableRemaining, 0, ',', '.') ?></div>
    </div>
    <div class="card" style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px;">
        <span style="font-size: 11.5px; font-weight: 600; color: #64748b; text-transform: uppercase;">Nota Debit Di-Void</span>
        <div style="font-size: 24px; font-weight: 700; color: #64748b; margin-top: 6px;"><?= $kpi['cancelled'] ?> <span style="font-size: 12px; font-weight: 400;">Dokumen</span></div>
        <div style="font-size: 11.5px; color: #64748b; margin-top: 4px;">Jurnal pembalik &amp; saldo dipulihkan</div>
    </div>
</div>

<!-- Rejected GR Items Banner -->
<?php if (!empty($rejectedCandidates)): ?>
<div class="card" style="background: #fff9f9; border: 1px solid #fecaca; border-radius: 8px; padding: 16px; margin-bottom: 22px;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap:wrap; gap:8px;">
        <h4 style="margin: 0; font-size: 14px; font-weight: 700; color: #b91c1c;">Barang Ditolak QC yang Masih Memiliki Hak Klaim</h4>
        <span style="font-size: 11.5px; color: #7f1d1d;">Item yang sudah diklaim penuh otomatis hilang dari daftar ini</span>
    </div>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(290px, 1fr)); gap: 10px;">
        <?php foreach ($rejectedCandidates as $rej): ?>
            <div style="background: #fff; border: 1px solid #fecaca; border-radius: 6px; padding: 10px 12px; display: flex; justify-content: space-between; align-items: center; gap: 10px;">
                <div style="min-width:0;">
                    <strong><?= e($rej['supplier_name']) ?></strong><br>
                    <span style="font-size: 12px; color: #64748b;"><?= e($rej['gr_number']) ?> &bull; <?= e($rej['item_name']) ?></span><br>
                    <span style="font-size: 11.5px; color: #dc2626; font-weight: 600;">
                        Ditolak: <?= number_format((float)$rej['qty_rejected'], 0, ',', '.') ?> <?= e($rej['unit_code'] ?: 'unit') ?>
                        &bull; Sisa Klaim: Rp <?= number_format((float)$rej['remaining_claim'], 0, ',', '.') ?>
                    </span>
                </div>
                <?php if ($canCreate): ?>
                <button type="button"
                    onclick='prefillDebitMemo(<?= (int)$rej["supplier_id"] ?>, <?= (int)$rej["gri_id"] ?>, <?= (float)$rej["remaining_claim"] ?>, <?= json_encode("Klaim retur barang ditolak QC pada " . $rej["gr_number"] . " - " . $rej["item_name"] . (!empty($rej["item_notes"]) ? " (" . $rej["item_notes"] . ")" : "")) ?>)'
                    class="btn btn-sm btn-primary" style="background: #EE2726; color: #fff; font-size: 11px; padding: 5px 10px; border-radius: 4px; border: none; cursor: pointer; white-space:nowrap;">
                    Klaim Debit
                </button>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- Debit Memos Table -->
<div class="card" style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden;">
    <div style="padding: 14px 20px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:center;">
        <h3 style="margin: 0; font-size: 15px; font-weight: 700; color: #0f172a;">Daftar Nota Debit (Debit Memos)</h3>
        <span style="font-size: 12px; color: #64748b;">Menampilkan <?= count($debitMemos) ?> dokumen terbaru</span>
    </div>
    <div class="table-responsive">
        <table class="table" style="width: 100%; border-collapse: collapse;">
            <thead>
                <tr style="background: #f1f5f9; border-bottom: 2px solid #cbd5e1; text-align: left; font-size: 12px; color: #334155;">
                    <th style="padding: 10px 14px;">No. Nota Debit</th>
                    <th style="padding: 10px 14px;">Tanggal</th>
                    <th style="padding: 10px 14px;">Pemasok</th>
                    <th style="padding: 10px 14px;">Referensi</th>
                    <th style="padding: 10px 14px;">Alasan</th>
                    <th style="padding: 10px 14px; text-align: right;">Nominal</th>
                    <th style="padding: 10px 14px; text-align: center;">Status &amp; Tahap</th>
                    <th style="padding: 10px 14px; text-align: center;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($debitMemos)): ?>
                    <tr><td colspan="8" style="text-align: center; padding: 36px 16px; color: #94a3b8;">Belum ada dokumen Nota Debit.</td></tr>
                <?php else: ?>
                    <?php foreach ($debitMemos as $dm):
                        $st = $dm['status'];
                        $badgeStyle = [
                            'draft'     => 'background:#fef3c7; color:#92400e;',
                            'approved'  => 'background:#dbeafe; color:#1e40af;',
                            'applied'   => 'background:#dcfce7; color:#15803d;',
                            'cancelled' => 'background:#f1f5f9; color:#64748b; text-decoration:line-through;',
                        ][$st] ?? 'background:#f1f5f9; color:#475569;';
                        $statusLabel = [
                            'draft'     => 'Menunggu Manager',
                            'approved'  => 'Siap Posting Finance',
                            'applied'   => 'Posted (Potong Utang)',
                            'cancelled' => 'Void / Dibatalkan',
                        ][$st] ?? $st;
                        $nextHint = [
                            'draft'     => 'Berikutnya: Persetujuan Manager',
                            'approved'  => 'Berikutnya: Posting Jurnal Finance',
                            'applied'   => 'Selesai & Tercatat di Buku Besar',
                            'cancelled' => 'Dibatalkan & Jurnal Dibalik',
                        ][$st] ?? '';
                        $canApproveRow = $canApprove && $st === 'draft' && (int)$dm['created_by'] !== $userId;
                        $canPostRow    = $canPost && $st === 'approved' && (int)$dm['approved_by'] !== $userId && (int)$dm['created_by'] !== $userId;
                        $canVoidRow    = $canVoid && $st !== 'cancelled';
                        $detailPayload = [
                            'memo_number' => $dm['memo_number'],
                            'memo_date'   => formatDate($dm['memo_date']),
                            'supplier'    => $dm['supplier_name'] . ' (' . $dm['supplier_code'] . ')',
                            'invoice'     => $dm['linked_invoice_number'] ?: 'Umum / Saldo AP',
                            'gr'          => $dm['linked_gr_number'] ?: '-',
                            'item'        => $dm['item_name'] ? ($dm['item_name'] . ' (Reject: ' . number_format((float)$dm['qty_rejected'], 0, ',', '.') . ')') : '-',
                            'amount'      => 'Rp ' . number_format((float)$dm['amount'], 0, ',', '.'),
                            'reason'      => $dm['reason'],
                            'status'      => $statusLabel,
                            'next'        => $nextHint,
                            'creator'     => $dm['creator_name'] ?: '-',
                            'approver'    => $dm['approver_name'] ?: '-',
                            'poster'      => $dm['poster_name'] ?: '-',
                            'void_reason' => $dm['void_reason'] ?: '',
                        ];
                    ?>
                    <tr style="border-bottom: 1px solid #f1f5f9; font-size: 12.5px;">
                        <td style="padding: 10px 14px;"><strong style="font-family: monospace;"><?= e($dm['memo_number']) ?></strong></td>
                        <td style="padding: 10px 14px; color: #475569;"><?= formatDate($dm['memo_date']) ?></td>
                        <td style="padding: 10px 14px;"><strong><?= e($dm['supplier_name']) ?></strong></td>
                        <td style="padding: 10px 14px; font-size: 11.5px;">
                            <div><?= !empty($dm['linked_invoice_number']) ? '<code>' . e($dm['linked_invoice_number']) . '</code>' : '<span style="color:#94a3b8;">Umum</span>' ?></div>
                            <?php if (!empty($dm['linked_gr_number'])): ?>
                                <div style="color:#64748b;"><?= e($dm['linked_gr_number']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="padding: 10px 14px; color: #475569; max-width: 240px;"><?= e(mb_strimwidth((string)$dm['reason'], 0, 90, '...')) ?></td>
                        <td style="padding: 10px 14px; text-align: right; font-weight: 700; color: <?= $st === 'cancelled' ? '#94a3b8' : '#15803d' ?>;">
                            Rp <?= number_format((float)$dm['amount'], 0, ',', '.') ?>
                        </td>
                        <td style="padding: 10px 14px; text-align: center;">
                            <span style="<?= $badgeStyle ?> font-size: 11px; font-weight: 600; padding: 3px 8px; border-radius: 4px; display:inline-block;"><?= e($statusLabel) ?></span>
                            <div style="font-size:10.5px; color:#64748b; margin-top:2px;"><?= e($nextHint) ?></div>
                        </td>
                        <td style="padding: 10px 14px; text-align: center; white-space: nowrap;">
                            <div style="display:inline-flex; gap:4px; flex-wrap:wrap; justify-content:center;">
                                <button type="button" onclick='openDetailModal(<?= json_encode($detailPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= (int)$dm["id"] ?>)' style="background:#f1f5f9; color:#334155; border:1px solid #cbd5e1; padding:3px 8px; border-radius:4px; font-size:11px; cursor:pointer;">Detail</button>
                                <a href="index.php?page=expenditure_procurement/returns&print_id=<?= (int)$dm['id'] ?>" target="_blank" style="background:#fff; color:#334155; border:1px solid #cbd5e1; padding:3px 8px; border-radius:4px; font-size:11px; text-decoration:none;">Cetak</a>
                                <?php if ($canApproveRow): ?>
                                    <form method="POST" action="index.php?page=expenditure_procurement/returns" onsubmit="return lockFormSubmit(this)" style="display:inline;">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="approve_debit_memo">
                                        <input type="hidden" name="memo_id" value="<?= (int)$dm['id'] ?>">
                                        <button type="submit" style="background:#2563eb; color:#fff; border:none; padding:3px 8px; border-radius:4px; font-size:11px; cursor:pointer;">Setujui</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($canPostRow): ?>
                                    <form method="POST" action="index.php?page=expenditure_procurement/returns" onsubmit="return lockFormSubmit(this)" style="display:inline;">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="post_debit_memo">
                                        <input type="hidden" name="memo_id" value="<?= (int)$dm['id'] ?>">
                                        <button type="submit" style="background:#16a34a; color:#fff; border:none; padding:3px 8px; border-radius:4px; font-size:11px; cursor:pointer;">Posting</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($canVoidRow): ?>
                                    <button type="button" onclick='openVoidModal(<?= (int)$dm["id"] ?>, <?= json_encode($dm["memo_number"]) ?>)' style="background:#dc2626; color:#fff; border:none; padding:3px 8px; border-radius:4px; font-size:11px; cursor:pointer;">Void</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Modal Ajukan Nota Debit -->
<?php if ($canCreate): ?>
<div id="addDebitMemoModal" class="dm-modal-backdrop">
    <div class="dm-modal-box">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <h3 style="margin: 0; font-size: 17px; font-weight: 700; color: #1e293b;">Ajukan Nota Debit (Debit Memo)</h3>
            <button type="button" onclick="closeModal('addDebitMemoModal')" style="background: none; border: none; font-size: 20px; cursor: pointer; color: #94a3b8;">&times;</button>
        </div>

        <form method="POST" action="index.php?page=expenditure_procurement/returns" onsubmit="return lockFormSubmit(this)">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_debit_memo">
            <input type="hidden" name="form_token" value="<?= e($formToken) ?>">

            <div style="margin-bottom: 12px;">
                <label style="display: block; font-size: 12px; font-weight: 600; color: #475569; margin-bottom: 4px;">Pemasok / Vendor *</label>
                <select id="modal_supplier_id" name="supplier_id" required class="dm-select" onchange="filterModalOptionsBySupplier()">
                    <option value="">-- Pilih Pemasok --</option>
                    <?php foreach ($suppliers as $sp): ?>
                        <option value="<?= (int)$sp['id'] ?>"><?= e($sp['name']) ?> (<?= e($sp['code']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="margin-bottom: 12px;">
                <label style="display: block; font-size: 12px; font-weight: 600; color: #475569; margin-bottom: 4px;">Barang Ditolak QC / GR (Referensi Klaim)</label>
                <select id="modal_gri_id" name="goods_receipt_item_id" class="dm-select" onchange="onGrItemChanged()">
                    <option value="">-- Opsional jika klaim selisih faktur --</option>
                    <?php foreach ($rejectedCandidates as $rc): ?>
                        <option value="<?= (int)$rc['gri_id'] ?>"
                                data-supplier-id="<?= (int)$rc['supplier_id'] ?>"
                                data-gr-id="<?= (int)$rc['goods_receipt_id'] ?>"
                                data-po-id="<?= (int)($rc['purchase_order_id'] ?? 0) ?>"
                                data-remaining="<?= (float)$rc['remaining_claim'] ?>">
                            <?= e($rc['gr_number']) ?> | <?= e(mb_strimwidth($rc['item_name'], 0, 28, '..')) ?> (Sisa: Rp <?= number_format((float)$rc['remaining_claim'], 0, ',', '.') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="margin-bottom: 12px;">
                <label style="display: block; font-size: 12px; font-weight: 600; color: #475569; margin-bottom: 4px;">Faktur Pemasok Terkait</label>
                <select id="modal_invoice_id" name="supplier_invoice_id" class="dm-select" onchange="updateClaimLimitHint()">
                    <option value="">-- Pilih Faktur Pemasok (atau Umum) --</option>
                    <?php foreach ($openInvoices as $oi): ?>
                        <option value="<?= (int)$oi['id'] ?>"
                                data-supplier-id="<?= (int)$oi['supplier_id'] ?>"
                                data-gr-id="<?= (int)($oi['goods_receipt_id'] ?? 0) ?>"
                                data-po-id="<?= (int)($oi['purchase_order_id'] ?? 0) ?>"
                                data-balance="<?= (float)$oi['balance'] ?>">
                            <?= e($oi['invoice_number']) ?> (Sisa: Rp <?= number_format((float)$oi['balance'], 0, ',', '.') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <div id="invoice_empty_hint" style="display:none; font-size:11px; color:#b45309; margin-top:4px;">Tidak ada faktur terbuka untuk pemasok ini.</div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 12px;">
                <div>
                    <label style="display: block; font-size: 12px; font-weight: 600; color: #475569; margin-bottom: 4px;">Tanggal Nota Debit *</label>
                    <input type="date" name="memo_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required class="dm-field">
                </div>
                <div>
                    <label style="display: block; font-size: 12px; font-weight: 600; color: #475569; margin-bottom: 4px;">Nominal Klaim (Rp) *</label>
                    <input type="number" id="modal_amount" name="amount" min="1" step="0.01" required placeholder="Nominal sesuai batas klaim" class="dm-field">
                    <div id="claim_limit_hint" style="font-size:11px; color:#475569; margin-top:3px;"></div>
                </div>
            </div>

            <div style="margin-bottom: 16px;">
                <label style="display: block; font-size: 12px; font-weight: 600; color: #475569; margin-bottom: 4px;">Alasan Penerbitan Nota Debit (min. 10 karakter) *</label>
                <textarea id="modal_reason" name="reason" rows="3" minlength="10" required placeholder="Jelaskan nomor GR, hasil QC, atau selisih faktur secara spesifik" class="dm-field"></textarea>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" onclick="closeModal('addDebitMemoModal')" class="btn btn-secondary" style="padding: 8px 16px; border-radius: 6px;">Batal</button>
                <button type="submit" class="btn btn-primary" style="background: #EE2726; color: #fff; font-weight: 600; padding: 8px 16px; border-radius: 6px; border: none; cursor: pointer;">Ajukan ke Manager</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal Detail Nota Debit -->
<div id="detailDebitMemoModal" class="dm-modal-backdrop">
    <div class="dm-modal-box">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
            <h3 style="margin:0; font-size:17px; font-weight:700;">Detail Nota Debit: <span id="det_number"></span></h3>
            <button type="button" onclick="closeModal('detailDebitMemoModal')" style="background:none; border:none; font-size:20px; cursor:pointer; color:#94a3b8;">&times;</button>
        </div>
        <div id="det_body" style="font-size:13px; line-height:1.6;"></div>
        <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:16px;">
            <a id="det_print_link" href="#" target="_blank" class="btn btn-secondary" style="text-decoration:none; padding:7px 14px; border-radius:6px;">Cetak</a>
            <button type="button" onclick="closeModal('detailDebitMemoModal')" class="btn btn-primary" style="background:#0f172a; color:#fff; border:none; padding:7px 14px; border-radius:6px; cursor:pointer;">Tutup</button>
        </div>
    </div>
</div>

<!-- Modal Void Nota Debit -->
<?php if ($canVoid): ?>
<div id="voidDebitMemoModal" class="dm-modal-backdrop">
    <div class="dm-modal-box" style="max-width:460px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
            <h3 style="margin:0; font-size:17px; font-weight:700; color:#b91c1c;">Void Nota Debit: <span id="void_number"></span></h3>
            <button type="button" onclick="closeModal('voidDebitMemoModal')" style="background:none; border:none; font-size:20px; cursor:pointer; color:#94a3b8;">&times;</button>
        </div>
        <form method="POST" action="index.php?page=expenditure_procurement/returns" onsubmit="return lockFormSubmit(this)">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="void_debit_memo">
            <input type="hidden" id="void_memo_id" name="memo_id" value="">
            <div style="margin-bottom:14px;">
                <label style="display:block; font-size:12px; font-weight:600; color:#475569; margin-bottom:4px;">Alasan Pembatalan / Void (min. 10 karakter) *</label>
                <textarea name="void_reason" rows="3" minlength="10" required class="dm-field" placeholder="Contoh: Koreksi klaim ganda / kesepakatan penggantian barang baru oleh vendor"></textarea>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" onclick="closeModal('voidDebitMemoModal')" class="btn btn-secondary" style="padding:7px 14px; border-radius:6px;">Batal</button>
                <button type="submit" style="background:#dc2626; color:#fff; border:none; padding:7px 14px; border-radius:6px; cursor:pointer; font-weight:600;">Ya, Void &amp; Balikkan Jurnal</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
function openModal(id) {
    var el = document.getElementById(id);
    if (el) el.style.display = 'flex';
}
function closeModal(id) {
    var el = document.getElementById(id);
    if (el) el.style.display = 'none';
}
function lockFormSubmit(form) {
    if (form.dataset.submitted === '1') return false;
    form.dataset.submitted = '1';
    var btn = form.querySelector('button[type="submit"]');
    if (btn) { btn.disabled = true; btn.textContent = 'Memproses...'; }
    return true;
}
function openDebitModal() {
    filterModalOptionsBySupplier();
    openModal('addDebitMemoModal');
}
function filterModalOptionsBySupplier() {
    var supSel = document.getElementById('modal_supplier_id');
    var invSel = document.getElementById('modal_invoice_id');
    var griSel = document.getElementById('modal_gri_id');
    if (!supSel || !invSel || !griSel) return;
    var sid = supSel.value;
    var visibleInv = 0;
    Array.from(invSel.options).forEach(function(opt) {
        if (!opt.value) return;
        var match = sid && opt.dataset.supplierId === sid;
        opt.hidden = !match;
        opt.disabled = !match;
        if (match) visibleInv++;
    });
    if (invSel.selectedOptions[0] && invSel.selectedOptions[0].disabled) invSel.value = '';

    Array.from(griSel.options).forEach(function(opt) {
        if (!opt.value) return;
        var match = sid && opt.dataset.supplierId === sid;
        opt.hidden = !match;
        opt.disabled = !match;
    });
    if (griSel.selectedOptions[0] && griSel.selectedOptions[0].disabled) griSel.value = '';

    var hint = document.getElementById('invoice_empty_hint');
    if (hint) hint.style.display = (sid && visibleInv === 0) ? 'block' : 'none';
    updateClaimLimitHint();
}
function onGrItemChanged() {
    var griSel = document.getElementById('modal_gri_id');
    var invSel = document.getElementById('modal_invoice_id');
    var amtEl  = document.getElementById('modal_amount');
    if (!griSel) return;
    var opt = griSel.selectedOptions[0];
    if (opt && opt.value) {
        var grId = opt.dataset.grId || '';
        Array.from(invSel.options).forEach(function(io) {
            if (!io.value || io.disabled) return;
            if (grId && io.dataset.grId === grId) { invSel.value = io.value; }
        });
        if (amtEl && !amtEl.value && opt.dataset.remaining) {
            amtEl.value = opt.dataset.remaining;
        }
    }
    updateClaimLimitHint();
}
function updateClaimLimitHint() {
    var invSel = document.getElementById('modal_invoice_id');
    var griSel = document.getElementById('modal_gri_id');
    var amtEl  = document.getElementById('modal_amount');
    var hint   = document.getElementById('claim_limit_hint');
    if (!amtEl || !hint) return;
    var limits = [];
    var invOpt = invSel && invSel.selectedOptions[0];
    if (invOpt && invOpt.value && invOpt.dataset.balance) limits.push(parseFloat(invOpt.dataset.balance));
    var griOpt = griSel && griSel.selectedOptions[0];
    if (griOpt && griOpt.value && griOpt.dataset.remaining) limits.push(parseFloat(griOpt.dataset.remaining));
    if (limits.length > 0) {
        var maxVal = Math.min.apply(null, limits);
        amtEl.max = maxVal;
        hint.textContent = 'Maksimal klaim: Rp ' + Math.floor(maxVal).toLocaleString('id-ID');
    } else {
        amtEl.removeAttribute('max');
        hint.textContent = '';
    }
}
function prefillDebitMemo(supplierId, griId, remaining, reason) {
    var supSel = document.getElementById('modal_supplier_id');
    var griSel = document.getElementById('modal_gri_id');
    var amtEl  = document.getElementById('modal_amount');
    var rsnEl  = document.getElementById('modal_reason');
    if (supSel) supSel.value = String(supplierId);
    filterModalOptionsBySupplier();
    if (griSel) griSel.value = String(griId);
    onGrItemChanged();
    if (amtEl) amtEl.value = String(remaining);
    if (rsnEl) rsnEl.value = reason || '';
    updateClaimLimitHint();
    openModal('addDebitMemoModal');
}
function openDetailModal(data, id) {
    document.getElementById('det_number').textContent = data.memo_number;
    document.getElementById('det_print_link').href = 'index.php?page=expenditure_procurement/returns&print_id=' + id;
    var html = '<table style="width:100%; border-collapse:collapse;">'
        + '<tr><td style="padding:5px 0; color:#64748b; width:150px;">Tanggal</td><td><strong>' + escapeHtml(data.memo_date) + '</strong></td></tr>'
        + '<tr><td style="padding:5px 0; color:#64748b;">Pemasok</td><td><strong>' + escapeHtml(data.supplier) + '</strong></td></tr>'
        + '<tr><td style="padding:5px 0; color:#64748b;">Faktur Terkait</td><td>' + escapeHtml(data.invoice) + '</td></tr>'
        + '<tr><td style="padding:5px 0; color:#64748b;">GR / QC</td><td>' + escapeHtml(data.gr) + ' &bull; ' + escapeHtml(data.item) + '</td></tr>'
        + '<tr><td style="padding:5px 0; color:#64748b;">Nominal</td><td><strong style="color:#15803d;">' + escapeHtml(data.amount) + '</strong></td></tr>'
        + '<tr><td style="padding:5px 0; color:#64748b;">Status</td><td><strong>' + escapeHtml(data.status) + '</strong> (' + escapeHtml(data.next) + ')</td></tr>'
        + '<tr><td style="padding:5px 0; color:#64748b;">Alasan</td><td>' + escapeHtml(data.reason) + '</td></tr>'
        + '<tr><td style="padding:5px 0; color:#64748b;">Diajukan / Disetujui / Diposting</td><td>' + escapeHtml(data.creator) + ' / ' + escapeHtml(data.approver) + ' / ' + escapeHtml(data.poster) + '</td></tr>';
    if (data.void_reason) {
        html += '<tr><td style="padding:5px 0; color:#dc2626;">Alasan Void</td><td style="color:#dc2626;">' + escapeHtml(data.void_reason) + '</td></tr>';
    }
    html += '</table>';
    document.getElementById('det_body').innerHTML = html;
    openModal('detailDebitMemoModal');
}
function openVoidModal(id, num) {
    document.getElementById('void_memo_id').value = String(id);
    document.getElementById('void_number').textContent = num;
    openModal('voidDebitMemoModal');
}
function escapeHtml(s) {
    return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
</script>
<?php endif; ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
