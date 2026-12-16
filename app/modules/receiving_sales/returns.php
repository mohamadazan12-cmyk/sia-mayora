<?php
/**
 * Modul Penerimaan: Retur Penjualan & Nota Kredit (Sales Returns & Credit Notes)
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

$pageTitle = 'Retur Penjualan & Nota Kredit';
$breadcrumbCategory = 'Penerimaan';

$db = getDbConnection();
$user = currentUser();
require_once __DIR__ . '/../../includes/document_pdf.php';

// Handle Create Customer Return (Tahap 1: Pengajuan Retur - Wajib Referensi Faktur Asal)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_create_return'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'admin', 'penjualan', 'finance', 'manager'])) {
        setFlash('error', 'Anda tidak memiliki hak akses untuk mengajukan retur penjualan.');
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }

    $custId = (int)($_POST['customer_id'] ?? 0);
    $invId = (int)($_POST['sales_invoice_id'] ?? 0);
    $returnDate = trim($_POST['return_date'] ?? date('Y-m-d'));
    $reason = trim($_POST['reason'] ?? '');
    $itemId = (int)($_POST['item_id'] ?? 0);
    $qty = (float)($_POST['qty'] ?? 0);
    $conditionNotes = trim($_POST['condition_notes'] ?? '');

    if ($custId <= 0 || $invId <= 0 || $itemId <= 0 || $qty <= 0 || $reason === '') {
        setFlash('error', 'Pelanggan, referensi faktur penjualan asal, barang, kuantitas, dan alasan retur wajib diisi.');
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }

    if ($returnDate > date('Y-m-d')) {
        setFlash('error', 'Tanggal retur tidak boleh berada di masa depan.');
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }

    try {
        $db->beginTransaction();

        // Pastikan item adalah Barang Jadi aktif
        $stmtItemCheck = $db->prepare("
            SELECT i.id, i.name, i.selling_price, c.type AS item_type
            FROM items i
            JOIN item_categories c ON i.category_id = c.id
            WHERE i.id = :iid AND i.is_active = 1
        ");
        $stmtItemCheck->execute([':iid' => $itemId]);
        $itemRow = $stmtItemCheck->fetch();
        if (!$itemRow || $itemRow['item_type'] !== 'barang_jadi') {
            throw new Exception('Hanya produk Barang Jadi aktif yang dapat diajukan dalam retur penjualan.');
        }

        // Validasi ketat terhadap faktur asal (wajib)
        $stmtInv = $db->prepare("SELECT id, customer_id, invoice_number, status FROM sales_invoices WHERE id = :inv_id AND status != 'cancelled'");
        $stmtInv->execute([':inv_id' => $invId]);
        $invRow = $stmtInv->fetch();
        if (!$invRow || (int)$invRow['customer_id'] !== $custId) {
            throw new Exception('Faktur penjualan asal tidak valid atau bukan milik pelanggan yang dipilih.');
        }

        $stmtInvItem = $db->prepare("SELECT qty, unit_price FROM sales_invoice_items WHERE sales_invoice_id = :inv_id AND item_id = :iid LIMIT 1");
        $stmtInvItem->execute([':inv_id' => $invId, ':iid' => $itemId]);
        $invItemRow = $stmtInvItem->fetch();
        if (!$invItemRow) {
            throw new Exception("Produk '{$itemRow['name']}' tidak terdaftar dalam Faktur {$invRow['invoice_number']}.");
        }

        // Cek akumulasi qty retur yang sudah ada untuk faktur & barang tersebut
        $stmtPrevRet = $db->prepare("
            SELECT COALESCE(SUM(cri.qty), 0)
            FROM customer_return_items cri
            JOIN customer_returns cr ON cri.customer_return_id = cr.id
            WHERE cr.sales_invoice_id = :inv_id AND cri.item_id = :iid AND cr.status NOT IN ('cancelled', 'rejected')
        ");
        $stmtPrevRet->execute([':inv_id' => $invId, ':iid' => $itemId]);
        $prevReturned = (float)$stmtPrevRet->fetchColumn();
        $maxReturnable = (float)$invItemRow['qty'] - $prevReturned;
        if ($qty > $maxReturnable + 0.0001) {
            throw new Exception("Kuantitas retur ({$qty}) melebihi sisa kuantitas pada Faktur {$invRow['invoice_number']} (maksimal dapat diretur: {$maxReturnable}).");
        }

        // Gunakan harga satuan resmi dari faktur agar tidak dimanipulasi
        $unitPrice = (float)$invItemRow['unit_price'];
        $subtotal = round($qty * $unitPrice, 2);

        $returnNumber = generateDocNumber('RET', 'customer_returns', 'return_number');

        $stmtIns = $db->prepare("
            INSERT INTO customer_returns 
            (return_number, customer_id, sales_invoice_id, return_date, reason, total_amount, status, created_by, created_at)
            VALUES 
            (:r_num, :c_id, :inv_id, :r_date, :reason, :total, 'draft', :c_by, NOW())
        ");
        $stmtIns->execute([
            ':r_num'   => $returnNumber,
            ':c_id'    => $custId,
            ':inv_id'  => $invId,
            ':r_date'  => $returnDate,
            ':reason'  => $reason,
            ':total'   => $subtotal,
            ':c_by'    => $user['id'],
        ]);
        $returnId = $db->lastInsertId();

        $stmtItem = $db->prepare("
            INSERT INTO customer_return_items (customer_return_id, item_id, qty, unit_price, subtotal, condition_notes)
            VALUES (:ret_id, :item_id, :qty, :price, :subtotal, :notes)
        ");
        $stmtItem->execute([
            ':ret_id'   => $returnId,
            ':item_id'  => $itemId,
            ':qty'      => $qty,
            ':price'    => $unitPrice,
            ':subtotal' => $subtotal,
            ':notes'    => $conditionNotes,
        ]);

        logAudit($user['id'], 'create_customer_return', 'customer_returns', $returnId, null, [
            'return_number'    => $returnNumber,
            'sales_invoice_id' => $invId,
            'total_amount'     => $subtotal,
            'status'           => 'draft',
        ]);

        $db->commit();
        setFlash('success', "Pengajuan Retur {$returnNumber} berhasil dibuat dan menunggu pemeriksaan fisik Gudang/QC.");
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', 'Gagal membuat retur penjualan: ' . $e->getMessage());
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }
}

// Handle Cancel Return
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_cancel_return'])) {
    requireCsrf();
    $returnId = (int)($_POST['return_id'] ?? 0);
    $cancelReason = trim($_POST['cancel_reason'] ?? 'Dibatalkan oleh staf');

    try {
        $stmtRet = $db->prepare("SELECT * FROM customer_returns WHERE id = :id");
        $stmtRet->execute([':id' => $returnId]);
        $ret = $stmtRet->fetch();

        if (!$ret || !in_array($ret['status'], ['draft', 'pending_approval'], true)) {
            throw new Exception('Hanya retur berstatus Draft atau Menunggu Persetujuan yang dapat dibatalkan.');
        }

        if (!hasRole(['Administrator', 'admin', 'manager']) && (int)$ret['created_by'] !== (int)$user['id']) {
            throw new Exception('Anda tidak berwenang membatalkan pengajuan retur milik pengguna lain.');
        }

        $oldStatus = $ret['status'];
        $db->prepare("UPDATE customer_returns SET status = 'cancelled', reason = CONCAT_WS(' | Batal: ', reason, :reason), updated_at = NOW(), updated_by = :uid WHERE id = :id")
           ->execute([':reason' => $cancelReason, ':uid' => $user['id'], ':id' => $returnId]);

        if ($oldStatus === 'pending_approval') {
            ApprovalService::reject('customer_return', $returnId, $ret['return_number'], $user['id'], $cancelReason, $db);
        }
        logAudit($user['id'], 'cancel_customer_return', 'customer_returns', $returnId, ['status' => $oldStatus], ['status' => 'cancelled', 'reason' => $cancelReason]);

        setFlash('warning', "Pengajuan Retur {$ret['return_number']} telah dibatalkan.");
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    } catch (Exception $e) {
        setFlash('error', $e->getMessage());
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }
}

// Handle Tahap 2: Pemeriksaan Fisik Gudang / QC (draft -> pending_approval)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_inspect_return'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'admin', 'gudang', 'qc', 'ppic'])) {
        setFlash('error', 'Hanya Bagian Gudang / QC yang berwenang melakukan pemeriksaan fisik barang retur.');
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }

    $returnId = (int)($_POST['return_id'] ?? 0);
    $itemCondition = trim($_POST['item_condition'] ?? 'layak_jual');
    $warehouseId = (int)($_POST['warehouse_id'] ?? 0);
    $inspectNotes = trim($_POST['inspection_notes'] ?? '');

    if (!in_array($itemCondition, ['layak_jual', 'rusak_karantina'], true)) {
        $itemCondition = 'rusak_karantina';
    }

    try {
        $db->beginTransaction();

        $stmtRet = $db->prepare("SELECT * FROM customer_returns WHERE id = :id FOR UPDATE");
        $stmtRet->execute([':id' => $returnId]);
        $ret = $stmtRet->fetch();

        if (!$ret || $ret['status'] !== 'draft') {
            throw new Exception('Retur tidak ditemukan atau tidak berada pada tahap Pemeriksaan Gudang/QC.');
        }

        // SoD ketat: pengaju retur (atau karyawan yang sama) tidak boleh memeriksa returnya sendiri (tanpa bypass Admin)
        if (isSameActorOrEmployee($ret['created_by'], $user['id'], $db)) {
            throw new Exception('Pelanggaran Pemisahan Tugas (SoD): Pengaju retur tidak dapat melakukan pemeriksaan fisik untuk pengajuannya sendiri.');
        }

        if ($itemCondition === 'layak_jual') {
            if ($warehouseId <= 0) {
                throw new Exception('Gudang Barang Jadi tujuan restock wajib dipilih untuk barang layak jual.');
            }
            $stmtWh = $db->prepare("SELECT id, name, type, is_active FROM warehouses WHERE id = :id");
            $stmtWh->execute([':id' => $warehouseId]);
            $whRow = $stmtWh->fetch();
            if (!$whRow || (int)$whRow['is_active'] !== 1 || $whRow['type'] !== 'barang_jadi') {
                throw new Exception('Restock barang retur hanya diperbolehkan ke Gudang Barang Jadi yang aktif.');
            }
        } else {
            $warehouseId = 0;
        }

        $tag = "[QC:{$itemCondition}|WH:{$warehouseId}|BY:{$user['id']}]";
        $fullCondNote = trim($tag . ($inspectNotes !== '' ? ' ' . $inspectNotes : ''));

        $db->prepare("UPDATE customer_return_items SET condition_notes = :note WHERE customer_return_id = :rid")
           ->execute([':note' => $fullCondNote, ':rid' => $returnId]);

        $db->prepare("UPDATE customer_returns SET status = 'pending_approval', updated_at = NOW(), updated_by = :uid WHERE id = :id")
           ->execute([':uid' => $user['id'], ':id' => $returnId]);

        ApprovalService::submit('customer_return', $returnId, $ret['return_number'], "Hasil Pemeriksaan Gudang/QC ({$itemCondition}) Retur {$ret['return_number']}", $db);
        logAudit($user['id'], 'inspect_customer_return', 'customer_returns', $returnId, ['status' => 'draft'], [
            'status'         => 'pending_approval',
            'item_condition' => $itemCondition,
            'warehouse_id'   => $warehouseId,
        ]);

        $db->commit();
        setFlash('success', "Pemeriksaan fisik Retur {$ret['return_number']} selesai ({$itemCondition}) dan diteruskan untuk persetujuan independen.");
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', 'Gagal mencatat pemeriksaan retur: ' . $e->getMessage());
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }
}

// Handle Tahap 3: Persetujuan Independen (pending_approval -> approved / rejected)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_approve_return'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'admin', 'manager', 'Supervisor/Manajer'])) {
        setFlash('error', 'Hanya Manajer / Approver Independen yang berwenang menyetujui atau menolak pengajuan retur.');
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }

    $returnId = (int)($_POST['return_id'] ?? 0);
    $decision = trim($_POST['decision'] ?? 'approve');
    $approvalNote = trim($_POST['approval_note'] ?? '');

    try {
        $db->beginTransaction();

        $stmtRet = $db->prepare("SELECT * FROM customer_returns WHERE id = :id FOR UPDATE");
        $stmtRet->execute([':id' => $returnId]);
        $ret = $stmtRet->fetch();

        if (!$ret || $ret['status'] !== 'pending_approval') {
            throw new Exception('Retur tidak ditemukan atau tidak dalam status Menunggu Persetujuan.');
        }

        // SoD ketat: Approver independen tidak boleh sama dengan pengaju maupun pemeriksa Gudang/QC (tanpa bypass Admin)
        if (isSameActorOrEmployee($ret['created_by'], $user['id'], $db)) {
            throw new Exception('Pelanggaran Pemisahan Tugas (SoD): Pengaju retur tidak dapat menyetujui returnya sendiri.');
        }
        if (!empty($ret['updated_by']) && isSameActorOrEmployee($ret['updated_by'], $user['id'], $db)) {
            throw new Exception('Pelanggaran Pemisahan Tugas (SoD): Pemeriksa Gudang/QC tidak dapat menjadi penyetuju independen pada retur yang sama.');
        }

        if ($decision === 'reject') {
            if ($approvalNote === '') {
                throw new Exception('Alasan penolakan retur wajib diisi.');
            }
            $db->prepare("UPDATE customer_returns SET status = 'rejected', reason = CONCAT_WS(' | Ditolak: ', reason, :note), updated_at = NOW(), updated_by = :uid WHERE id = :id")
               ->execute([':note' => $approvalNote, ':uid' => $user['id'], ':id' => $returnId]);

            ApprovalService::reject('customer_return', $returnId, $ret['return_number'], $user['id'], $approvalNote, $db);
            logAudit($user['id'], 'reject_customer_return', 'customer_returns', $returnId, ['status' => 'pending_approval'], ['status' => 'rejected', 'note' => $approvalNote]);

            $db->commit();
            setFlash('warning', "Retur {$ret['return_number']} ditolak.");
        } else {
            $db->prepare("UPDATE customer_returns SET status = 'approved', updated_at = NOW(), updated_by = :uid WHERE id = :id")
               ->execute([':uid' => $user['id'], ':id' => $returnId]);

            ApprovalService::approve('customer_return', $returnId, $ret['return_number'], $user['id'], $approvalNote ?: 'Disetujui oleh Approver Independen.', $db);
            logAudit($user['id'], 'approve_customer_return', 'customer_returns', $returnId, ['status' => 'pending_approval'], ['status' => 'approved', 'note' => $approvalNote]);

            $db->commit();
            setFlash('success', "Retur {$ret['return_number']} disetujui dan siap diterbitkan Nota Kredit oleh Finance.");
        }
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', 'Gagal memproses persetujuan retur: ' . $e->getMessage());
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }
}

// Handle Tahap 4: Penerbitan Nota Kredit & Restock oleh Finance (approved -> processed)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_issue_cn'])) {
    requireCsrf();

    if (!hasRole(['Administrator', 'admin', 'finance', 'akuntansi'])) {
        setFlash('error', 'Hanya Bagian Finance / Akuntansi yang berwenang menerbitkan Nota Kredit.');
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }

    $returnId = (int)($_POST['return_id'] ?? 0);

    try {
        $db->beginTransaction();

        $stmtRet = $db->prepare("
            SELECT cr.*, cri.item_id, cri.qty, cri.unit_price, cri.condition_notes, c.name AS customer_name
            FROM customer_returns cr
            JOIN customer_return_items cri ON cr.id = cri.customer_return_id
            JOIN customers c ON cr.customer_id = c.id
            WHERE cr.id = :id FOR UPDATE
        ");
        $stmtRet->execute([':id' => $returnId]);
        $ret = $stmtRet->fetch();

        if (!$ret || $ret['status'] !== 'approved') {
            throw new Exception('Retur tidak ditemukan atau belum disetujui oleh Approver Independen.');
        }

        // SoD ketat: pengaju retur tidak boleh menerbitkan Nota Kredit sendiri (tanpa bypass Admin)
        if (isSameActorOrEmployee($ret['created_by'], $user['id'], $db)) {
            throw new Exception('Pelanggaran Pemisahan Tugas (SoD): Pengaju retur tidak dapat menerbitkan Nota Kredit untuk pengajuannya sendiri.');
        }

        // Parse hasil pemeriksaan Gudang/QC dari condition_notes
        $itemCondition = 'rusak_karantina';
        $restockWarehouseId = 0;
        if (preg_match('/\[QC:(layak_jual|rusak_karantina)\|WH:(\d+)\|BY:\d+\]/', (string)$ret['condition_notes'], $mQc)) {
            $itemCondition = $mQc[1];
            $restockWarehouseId = (int)$mQc[2];
        }

        // 1. Restock to finished goods warehouse ONLY if QC verified layak_jual
        if ($itemCondition === 'layak_jual' && $restockWarehouseId > 0) {
            $stmtWh = $db->prepare("SELECT name, type, is_active FROM warehouses WHERE id = :id");
            $stmtWh->execute([':id' => $restockWarehouseId]);
            $whRow = $stmtWh->fetch();
            if (!$whRow || (int)$whRow['is_active'] !== 1 || $whRow['type'] !== 'barang_jadi') {
                throw new Exception('Gudang tujuan restock tidak valid atau bukan Gudang Barang Jadi.');
            }
            InventoryService::addStock(
                $ret['item_id'],
                $restockWarehouseId,
                (float)$ret['qty'],
                'customer_return',
                $returnId,
                $ret['return_number'],
                "Penerimaan kembali barang retur layak jual {$ret['return_number']}",
                $user['id'],
                $db
            );
        }

        // 2. Generate Credit Note (CN-YYYYMM-XXXX)
        $cnNumber = generateDocNumber('CN', 'credit_notes', 'cn_number');

        $stmtCn = $db->prepare("
            INSERT INTO credit_notes 
            (cn_number, customer_return_id, customer_id, sales_invoice_id, cn_date, amount, reason, status, created_by, created_at)
            VALUES 
            (:cn_num, :ret_id, :c_id, :inv_id, :cn_date, :amt, :reason, 'applied', :c_by, NOW())
        ");
        $stmtCn->execute([
            ':cn_num'  => $cnNumber,
            ':ret_id'  => $returnId,
            ':c_id'    => $ret['customer_id'],
            ':inv_id'  => $ret['sales_invoice_id'],
            ':cn_date' => date('Y-m-d'),
            ':amt'     => $ret['total_amount'],
            ':reason'  => "Nota Kredit atas Retur {$ret['return_number']}: {$ret['reason']}",
            ':c_by'    => $user['id'],
        ]);
        $cnId = $db->lastInsertId();

        // 3. Apply credit note to referenced invoice balance
        if ($ret['sales_invoice_id']) {
            $db->prepare("
                UPDATE sales_invoices 
                SET balance = GREATEST(0, balance - :amt),
                    status = CASE WHEN (balance - :amt) <= 0.001 THEN 'paid' ELSE status END,
                    notes = CONCAT_WS(' | ', notes, :cn_note),
                    updated_at = NOW(),
                    updated_by = :uid
                WHERE id = :inv_id
            ")->execute([
                ':amt'     => $ret['total_amount'],
                ':cn_note' => "Dikurangi Nota Kredit {$cnNumber} (" . formatRupiah((float)$ret['total_amount']) . ")",
                ':uid'     => $user['id'],
                ':inv_id'  => $ret['sales_invoice_id'],
            ]);
        }

        // 4. Sinkronkan customer credit_used secara dinamis
        syncCustomerCreditUsed((int)$ret['customer_id'], $db);

        // 5. Update customer_returns status
        $db->prepare("UPDATE customer_returns SET status = 'processed', updated_at = NOW(), updated_by = :uid WHERE id = :id")
           ->execute([':uid' => $user['id'], ':id' => $returnId]);

        // 6. Balanced Accounting Journal:
        // Dr: Retur dan Potongan Penjualan (4200 / 4-9000) = amount
        // Cr: Piutang Usaha Pelanggan (1200) = amount
        $accRetur   = JournalService::requireAccountIdByCode(['4200', '4-9000'], $db);
        $accPiutang = JournalService::requireAccountIdByCode('1200', $db);

        $journalLines = [
            [
                'account_id'  => $accRetur,
                'description' => "Retur Penjualan {$ret['return_number']} ({$cnNumber})",
                'debit'       => (float)$ret['total_amount'],
                'credit'      => 0,
            ],
            [
                'account_id'  => $accPiutang,
                'description' => "Pengurangan Piutang Nota Kredit {$cnNumber}",
                'debit'       => 0,
                'credit'      => (float)$ret['total_amount'],
            ],
        ];

        JournalService::createEntry(
            date('Y-m-d'),
            'credit_note',
            $cnId,
            $cnNumber,
            "Penerbitan Nota Kredit {$cnNumber} atas Retur {$ret['return_number']}",
            $journalLines,
            $user['id'],
            true,
            $db
        );

        logAudit($user['id'], 'issue_credit_note', 'customer_returns', $returnId, ['status' => 'approved'], ['status' => 'processed', 'cn_number' => $cnNumber]);

        $db->commit();
        setFlash('success', "Nota Kredit {$cnNumber} sebesar " . formatRupiah((float)$ret['total_amount']) . " berhasil diterbitkan untuk Retur {$ret['return_number']}.");
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        setFlash('error', 'Gagal menerbitkan Nota Kredit: ' . $e->getMessage());
        header('Location: index.php?page=receiving_sales/returns');
        exit;
    }
}

// Filter & Fetch list of Returns
$retSearch = trim($_GET['q'] ?? '');
$retStatus = trim($_GET['status'] ?? '');

$retWhere = ['1=1'];
$retParams = [];
if ($retSearch !== '') {
    $retWhere[] = '(cr.return_number LIKE :q OR c.name LIKE :q OR inv.invoice_number LIKE :q OR cn.cn_number LIKE :q)';
    $retParams[':q'] = "%{$retSearch}%";
}
if ($retStatus !== '') {
    $retWhere[] = 'cr.status = :status';
    $retParams[':status'] = $retStatus;
}
$retWhereSql = implode(' AND ', $retWhere);

$stmtReturns = $db->prepare("
    SELECT cr.*, c.name AS customer_name, c.code AS customer_code,
           inv.invoice_number, i.name AS item_name, i.code AS item_code, cri.qty, cri.unit_price, cri.condition_notes,
           u.full_name AS creator_name,
           cn.id AS credit_note_id, cn.cn_number, cn.amount AS cn_amount
    FROM customer_returns cr
    JOIN customers c ON cr.customer_id = c.id
    LEFT JOIN sales_invoices inv ON cr.sales_invoice_id = inv.id
    LEFT JOIN customer_return_items cri ON cr.id = cri.customer_return_id
    LEFT JOIN items i ON cri.item_id = i.id
    LEFT JOIN users u ON cr.created_by = u.id
    LEFT JOIN credit_notes cn ON cn.customer_return_id = cr.id
    WHERE {$retWhereSql}
    ORDER BY cr.id DESC
");
$stmtReturns->execute($retParams);
$returns = $stmtReturns->fetchAll();

// Fetch auxiliary data for Create Return Form (hanya Barang Jadi aktif & Gudang Barang Jadi)
$customers = $db->query("SELECT id, code, name FROM customers WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
$itemsList = $db->query("
    SELECT i.id, i.code, i.name, i.selling_price AS sell_price
    FROM items i
    JOIN item_categories c ON i.category_id = c.id
    WHERE i.is_active = 1 AND c.type = 'barang_jadi'
    ORDER BY i.name ASC
")->fetchAll();
$invoicesList = $db->query("SELECT id, customer_id, invoice_number, total_amount, balance FROM sales_invoices WHERE status != 'cancelled' ORDER BY id DESC LIMIT 80")->fetchAll();
$warehouses = $db->query("SELECT id, code, name FROM warehouses WHERE is_active = 1 AND type = 'barang_jadi' ORDER BY id ASC")->fetchAll();

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Retur Penjualan &amp; Nota Kredit</h1>
        <div class="page-subtitle">Siklus Penerimaan &bull; Pengembalian Barang Rusak/Klaim, Pengembalian Fisik ke Gudang, dan Penerbitan Nota Kredit (Credit Note)</div>
    </div>
</div>

<!-- Create Return Form Collapsible -->
<?php if (hasRole(['Administrator', 'admin', 'penjualan', 'finance', 'manager'])): ?>
<div class="card mb-4">
    <details>
        <summary style="cursor:pointer; padding:15px 20px; font-weight:600; font-size:15px; color:#0284c7; background:#f8fafc; border-radius:6px; list-style:none; display:flex; justify-content:space-between; align-items:center;">
            <span>+ Buat / Ajukan Retur Penjualan Baru</span>
            <span class="btn btn-sm btn-primary">Buka Form Input &darr;</span>
        </summary>
        <div style="padding:20px; border-top:1px solid #e2e8f0;">
            <form action="index.php?page=receiving_sales/returns" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action_create_return" value="1">
                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:15px;">
                    <div class="form-group">
                        <label>Pelanggan *</label>
                        <select name="customer_id" required>
                            <option value="">-- Pilih Pelanggan --</option>
                            <?php foreach ($customers as $c): ?>
                                <option value="<?= $c['id'] ?>"><?= e($c['name']) ?> (<?= e($c['code']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Referensi Faktur Penjualan Asal *</label>
                        <select name="sales_invoice_id" required>
                            <option value="">-- Pilih Faktur Penjualan Asal (Wajib) --</option>
                            <?php foreach ($invoicesList as $inv): ?>
                                <option value="<?= $inv['id'] ?>"><?= e($inv['invoice_number']) ?> (Saldo: <?= formatRupiah((float)$inv['balance']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Tanggal Retur *</label>
                        <input type="date" name="return_date" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Produk / Barang yang Diretur *</label>
                        <select name="item_id" id="ret_item_id" required onchange="var p=this.options[this.selectedIndex].getAttribute('data-price'); if(p){ document.getElementById('ret_unit_price').value = p; }">
                            <option value="">-- Pilih Barang Jadi --</option>
                            <?php foreach ($itemsList as $it): ?>
                                <option value="<?= $it['id'] ?>" data-price="<?= (float)$it['sell_price'] ?>"><?= e($it['name']) ?> (<?= e($it['code']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Jumlah Kuantitas Retur *</label>
                        <input type="number" step="0.01" min="0.01" name="qty" placeholder="Misal: 1" required>
                    </div>
                    <div class="form-group">
                        <label>Nilai Harga Satuan (Mengikuti Faktur Asal)</label>
                        <input type="number" step="0.01" min="0" name="unit_price" id="ret_unit_price" placeholder="Otomatis mengikuti harga faktur asal" readonly style="background:#f1f5f9;">
                    </div>
                    <div class="form-group" style="grid-column: 1 / -1;">
                        <label>Alasan Pengembalian / Klaim *</label>
                        <input type="text" name="reason" placeholder="Misal: Kemasan penyok/bocor saat pengiriman ekspedisi / mendekati kedaluwarsa" required>
                    </div>
                    <div class="form-group" style="grid-column: 1 / -1;">
                        <label>Catatan Awal Pengaju</label>
                        <input type="text" name="condition_notes" placeholder="Catatan awal kondisi saat klaim diajukan pelanggan">
                    </div>
                </div>
                <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:15px;">
                    <button type="submit" class="btn btn-primary">
                        Ajukan Retur Penjualan &rarr;
                    </button>
                </div>
            </form>
        </div>
    </details>
</div>
<?php endif; ?>

<!-- Filter Bar Retur -->
<form action="index.php" method="GET" class="filter-bar sia-filter-bar mb-3">
    <input type="hidden" name="page" value="receiving_sales/returns">
    <div class="filter-group">
        <input type="text" name="q" value="<?= e($retSearch) ?>" placeholder="Cari No. Retur, Pelanggan, Faktur, atau CN..." style="min-width: 260px;">
    </div>
    <div class="filter-group">
        <select name="status" onchange="this.form.submit()">
            <option value="">-- Semua Status Retur --</option>
            <option value="draft" <?= $retStatus === 'draft' ? 'selected' : '' ?>>Menunggu Pemeriksaan Gudang/QC</option>
            <option value="pending_approval" <?= $retStatus === 'pending_approval' ? 'selected' : '' ?>>Menunggu Persetujuan Independen</option>
            <option value="approved" <?= $retStatus === 'approved' ? 'selected' : '' ?>>Siap Terbit Nota Kredit (Finance)</option>
            <option value="processed" <?= $retStatus === 'processed' ? 'selected' : '' ?>>Selesai &amp; CN Terbit</option>
            <option value="rejected" <?= $retStatus === 'rejected' ? 'selected' : '' ?>>Ditolak</option>
            <option value="cancelled" <?= $retStatus === 'cancelled' ? 'selected' : '' ?>>Dibatalkan</option>
        </select>
    </div>
    <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
    <?php if ($retSearch !== '' || $retStatus !== ''): ?>
        <a href="index.php?page=receiving_sales/returns" class="btn btn-sm btn-secondary">Reset</a>
    <?php endif; ?>
</form>

<!-- List of Customer Returns -->
<div class="card mb-4">
    <div class="card-header">
        <h2 class="card-title">Daftar Retur Penjualan &amp; Penerbitan Nota Kredit</h2>
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>No. Retur</th>
                        <th>Pelanggan</th>
                        <th>Barang &amp; Kuantitas</th>
                        <th>Tgl Retur</th>
                        <th class="text-right">Total Nilai Retur</th>
                        <th>Alasan &amp; Kondisi</th>
                        <th>Status</th>
                        <th>Nota Kredit (CN)</th>
                        <th class="text-center">Aksi / Otorisasi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($returns)): ?>
                        <tr>
                            <td colspan="9" class="text-center" style="padding:30px; color:#64748b;">
                                Belum ada transaksi retur penjualan yang tercatat.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($returns as $ret): ?>
                            <tr>
                                <td><strong><?= e($ret['return_number']) ?></strong></td>
                                <td>
                                    <strong><?= e($ret['customer_name']) ?></strong>
                                    <div class="text-muted" style="font-size:11px;"><?= e($ret['customer_code']) ?></div>
                                </td>
                                <td>
                                    <strong><?= e($ret['item_name'] ?: 'Barang') ?></strong>
                                    <div class="text-muted" style="font-size:11px;"><?= formatNumber((float)$ret['qty']) ?> unit &bull; <?= e($ret['item_code'] ?: '') ?></div>
                                </td>
                                <td><?= formatDate($ret['return_date']) ?></td>
                                <td class="text-right font-bold" style="color:#dc2626;">
                                    <?= formatRupiah((float)$ret['total_amount']) ?>
                                </td>
                                <td>
                                    <div><?= e($ret['reason'] ?: '-') ?></div>
                                </td>
                                <td><?= statusBadge($ret['status']) ?></td>
                                <td>
                                    <?php if ($ret['cn_number']): ?>
                                        <span class="badge badge-success"><?= e($ret['cn_number']) ?></span>
                                        <?= docPdfButton('credit_note', (int)$ret['credit_note_id'], 'PDF A4', 'btn btn-sm btn-outline-secondary') ?>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($ret['status'] === 'draft'): ?>
                                        <div class="btn-group">
                                            <?php if (hasRole(['Administrator', 'admin', 'gudang', 'qc', 'ppic']) && !isSameActorOrEmployee($ret['created_by'], $user['id'], $db)): ?>
                                                <button type="button" class="btn btn-sm btn-primary" onclick="openModal('modal-inspect-return-<?= $ret['id'] ?>')">
                                                    Periksa Fisik (QC)
                                                </button>
                                            <?php endif; ?>
                                            <?php if (hasRole(['Administrator', 'admin', 'manager']) || (int)$ret['created_by'] === (int)$user['id']): ?>
                                                <form action="index.php?page=receiving_sales/returns" method="POST" style="display:inline;" data-confirm="Batalkan pengajuan retur <?= e($ret['return_number']) ?>?" data-confirm-title="Konfirmasi Tindakan">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action_cancel_return" value="1">
                                                    <input type="hidden" name="return_id" value="<?= $ret['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-danger">Batalkan</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($ret['status'] === 'pending_approval'): ?>
                                        <div class="btn-group">
                                            <?php if (hasRole(['Administrator', 'admin', 'manager', 'Supervisor/Manajer']) && !isSameActorOrEmployee($ret['created_by'], $user['id'], $db) && (empty($ret['updated_by']) || !isSameActorOrEmployee($ret['updated_by'], $user['id'], $db))): ?>
                                                <button type="button" class="btn btn-sm btn-primary" onclick="openModal('modal-approve-return-<?= $ret['id'] ?>')">
                                                    Persetujuan Independen
                                                </button>
                                            <?php endif; ?>
                                            <?php if (hasRole(['Administrator', 'admin', 'manager']) || (int)$ret['created_by'] === (int)$user['id']): ?>
                                                <form action="index.php?page=receiving_sales/returns" method="POST" style="display:inline;" data-confirm="Batalkan pengajuan retur <?= e($ret['return_number']) ?>?" data-confirm-title="Konfirmasi Tindakan">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action_cancel_return" value="1">
                                                    <input type="hidden" name="return_id" value="<?= $ret['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-danger">Batalkan</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($ret['status'] === 'approved'): ?>
                                        <div class="btn-group">
                                            <?php if (hasRole(['Administrator', 'admin', 'finance', 'akuntansi']) && !isSameActorOrEmployee($ret['created_by'], $user['id'], $db)): ?>
                                                <button type="button" class="btn btn-sm btn-success" onclick="openModal('modal-issue-cn-<?= $ret['id'] ?>')">
                                                    Terbitkan Nota Kredit
                                                </button>
                                            <?php else: ?>
                                                <span class="text-muted" style="font-size:12px;">Menunggu Finance</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted" style="font-size:12px;">Selesai</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modals outside table -->
<?php if (!empty($returns)): ?>
    <?php foreach ($returns as $ret): ?>
        <?php if ($ret['status'] === 'draft'): ?>
            <div id="modal-inspect-return-<?= $ret['id'] ?>" class="modal-backdrop">
                <div class="modal-dialog modal-sm">
                    <div class="modal-header">
                        <h3 class="modal-title">Pemeriksaan Fisik Gudang / QC</h3>
                        <button type="button" class="modal-close" data-modal-close>&times;</button>
                    </div>
                    <form action="index.php?page=receiving_sales/returns" method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="action_inspect_return" value="1">
                        <input type="hidden" name="return_id" value="<?= $ret['id'] ?>">
                        <div class="modal-body">
                            <p style="font-size:13px; margin-bottom:10px;">
                                Periksa fisik barang retur <strong><?= e($ret['return_number']) ?></strong> (<?= e($ret['item_name']) ?> &bull; <?= formatNumber((float)$ret['qty']) ?> unit):
                            </p>
                            <div class="form-group" style="margin-bottom:10px;">
                                <label style="font-size:11px;">Hasil Pemeriksaan Kondisi Barang *</label>
                                <select name="item_condition" required>
                                    <option value="layak_jual">Layak Jual (Kemasan Utuh - Siap Restock ke Gudang BJ)</option>
                                    <option value="rusak_karantina">Rusak / Tidak Layak Jual (Karantina / Musnahkan - Jangan Restock)</option>
                                </select>
                            </div>
                            <div class="form-group" style="margin-bottom:10px;">
                                <label style="font-size:11px;">Gudang Barang Jadi Tujuan (jika Layak Jual) *</label>
                                <select name="warehouse_id">
                                    <?php foreach ($warehouses as $wh): ?>
                                        <option value="<?= $wh['id'] ?>">[<?= e($wh['code']) ?>] <?= e($wh['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label style="font-size:11px;">Catatan Pemeriksaan Gudang/QC</label>
                                <input type="text" name="inspection_notes" placeholder="Segel, tanggal kedaluwarsa, kondisi karton...">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary btn-sm" data-modal-close>Batal</button>
                            <button type="submit" class="btn btn-primary btn-sm">Simpan Hasil Pemeriksaan &rarr;</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php elseif ($ret['status'] === 'pending_approval'): ?>
            <div id="modal-approve-return-<?= $ret['id'] ?>" class="modal-backdrop">
                <div class="modal-dialog modal-sm">
                    <div class="modal-header">
                        <h3 class="modal-title">Persetujuan Independen Retur</h3>
                        <button type="button" class="modal-close" data-modal-close>&times;</button>
                    </div>
                    <form action="index.php?page=receiving_sales/returns" method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="action_approve_return" value="1">
                        <input type="hidden" name="return_id" value="<?= $ret['id'] ?>">
                        <div class="modal-body">
                            <div style="background:#f8fafc; padding:10px; border-radius:6px; margin-bottom:12px; font-size:12.5px; border:1px solid #e2e8f0;">
                                No. Retur: <strong><?= e($ret['return_number']) ?></strong><br>
                                Pelanggan: <strong><?= e($ret['customer_name']) ?></strong><br>
                                Faktur Asal: <strong><?= e($ret['invoice_number'] ?: '-') ?></strong><br>
                                Nilai Retur: <strong style="color:#dc2626;"><?= formatRupiah((float)$ret['total_amount']) ?></strong><br>
                                Hasil QC: <strong><?= e($ret['condition_notes'] ?: '-') ?></strong>
                            </div>
                            <div class="form-group" style="margin-bottom:10px;">
                                <label style="font-size:11px;">Keputusan *</label>
                                <select name="decision" required>
                                    <option value="approve">Setujui Retur (Teruskan ke Finance untuk Nota Kredit)</option>
                                    <option value="reject">Tolak Pengajuan Retur</option>
                                </select>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label style="font-size:11px;">Catatan Persetujuan / Alasan Penolakan</label>
                                <input type="text" name="approval_note" placeholder="Wajib diisi jika menolak">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary btn-sm" data-modal-close>Batal</button>
                            <button type="submit" class="btn btn-success btn-sm">Simpan Keputusan</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php elseif ($ret['status'] === 'approved'): ?>
            <div id="modal-issue-cn-<?= $ret['id'] ?>" class="modal-backdrop">
                <div class="modal-dialog modal-sm">
                    <div class="modal-header">
                        <h3 class="modal-title">Penerbitan Nota Kredit (Finance)</h3>
                        <button type="button" class="modal-close" data-modal-close>&times;</button>
                    </div>
                    <form action="index.php?page=receiving_sales/returns" method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="action_issue_cn" value="1">
                        <input type="hidden" name="return_id" value="<?= $ret['id'] ?>">
                        <div class="modal-body">
                            <p style="font-size:13px; margin-bottom:10px;">
                                Terbitkan Nota Kredit resmi untuk retur <strong><?= e($ret['return_number']) ?></strong>:
                            </p>
                            <div style="background:#f8fafc; padding:10px; border-radius:6px; margin-bottom:12px; font-size:12.5px; border:1px solid #e2e8f0;">
                                Pelanggan: <strong><?= e($ret['customer_name']) ?></strong><br>
                                Faktur Asal: <strong><?= e($ret['invoice_number'] ?: '-') ?></strong><br>
                                Barang: <strong><?= e($ret['item_name']) ?> (<?= formatNumber((float)$ret['qty']) ?> unit)</strong><br>
                                Nilai CN: <strong style="color:#dc2626;"><?= formatRupiah((float)$ret['total_amount']) ?></strong><br>
                                Pemeriksaan QC: <strong><?= e($ret['condition_notes'] ?: '-') ?></strong>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary btn-sm" data-modal-close>Batal</button>
                            <button type="submit" class="btn btn-success btn-sm">Terbitkan Nota Kredit &amp; Posting Jurnal</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
