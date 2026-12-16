<?php
/**
 * Modul Permintaan Bahan Baku (Material Requisitions - MR)
 * PT Mayora Indah Tbk.
 * Alur pengeluaran bahan dari Gudang ke Lantai Produksi berdasarkan SPK.
 */

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../services/inventory_service.php';
require_once __DIR__ . '/../../services/journal_service.php';
require_once __DIR__ . '/../../services/notification_service.php';
require_once __DIR__ . '/../../includes/document_pdf.php';

requireLogin();
enforcePageAccess('production/material_requisitions');

$db = getDbConnection();
$user = currentUser();

$canCreateMr = hasRole(['admin', 'Administrator', 'manager', 'manajer', 'Supervisor/Manajer', 'Supervisor / Manajer', 'ppic', 'produksi', 'Petugas Produksi']);
$canIssueMr  = hasRole(['admin', 'Administrator', 'manager', 'manajer', 'Supervisor/Manajer', 'Supervisor / Manajer', 'gudang', 'Petugas Gudang']);
$canCreatePr = hasRole(['admin', 'Administrator', 'manager', 'manajer', 'Supervisor/Manajer', 'Supervisor / Manajer', 'gudang', 'Petugas Gudang', 'purchasing', 'pembelian', 'Petugas Pembelian']);

$search = trim($_GET['q'] ?? '');
$status = trim($_GET['status'] ?? '');
$pageNo = max(1, (int)($_GET['p'] ?? 1));
$perPage = 15;

// Handle Actions (Create MR, Issue MR)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = $_POST['action'] ?? '';
    $mrId   = (int)($_POST['mr_id'] ?? 0);

    if ($action === 'create_mr') {
        if (!$canCreateMr) {
            setFlash('error', 'Anda tidak memiliki hak otorisasi untuk mengajukan Permintaan Bahan (MR).');
            header("Location: index.php?page=production/material_requisitions");
            exit;
        }
        $pdoId = (int)($_POST['production_order_id'] ?? 0);
        $mrNotes = trim($_POST['notes'] ?? '');
        try {
            if ($pdoId <= 0) {
                throw new Exception('Silakan pilih Perintah Kerja Produksi (SPK) yang valid.');
            }
            $db->beginTransaction();
            $stmtPdo = $db->prepare("SELECT pdo.*, i.name AS product_name FROM production_orders pdo JOIN items i ON pdo.product_item_id = i.id WHERE pdo.id = ? FOR UPDATE");
            $stmtPdo->execute([$pdoId]);
            $pdoRow = $stmtPdo->fetch(PDO::FETCH_ASSOC);
            if (!$pdoRow) {
                throw new Exception('Data SPK tidak ditemukan.');
            }
            if (!in_array($pdoRow['status'], ['approved', 'waiting_material', 'in_progress'], true)) {
                throw new Exception("SPK {$pdoRow['po_number']} berstatus '{$pdoRow['status']}' dan tidak dapat diajukan MR.");
            }
            $stmtPm = $db->prepare("
                SELECT pm.*, i.unit_id AS item_unit_id
                FROM production_materials pm
                JOIN items i ON pm.item_id = i.id
                WHERE pm.production_order_id = ?
            ");
            $stmtPm->execute([$pdoId]);
            $pmRows = $stmtPm->fetchAll(PDO::FETCH_ASSOC);
            if (empty($pmRows)) {
                throw new Exception("SPK {$pdoRow['po_number']} belum memiliki daftar bahan baku. Tambahkan rincian bahan melalui menu Pemakaian Bahan Baku.");
            }

            InventoryService::requireMaterialWarehouse($db, (int)$pdoRow['warehouse_material_id']);
            $openMr = $db->prepare("SELECT id FROM material_requisitions WHERE production_order_id = ? AND status IN ('submitted','approved') LIMIT 1");
            $openMr->execute([$pdoId]);
            if ($openMr->fetchColumn()) {
                throw new Exception('SPK sudah memiliki permintaan bahan terbuka.');
            }
            $mrNumber = generateDocNumber('MR', 'material_requisitions', 'requisition_number');
            $stmtInsMr = $db->prepare("
                INSERT INTO material_requisitions (requisition_number, production_order_id, warehouse_id, request_date, status, notes, requested_by, created_at, updated_at)
                VALUES (?, ?, ?, CURDATE(), 'submitted', ?, ?, NOW(), NOW())
            ");
            $stmtInsMr->execute([$mrNumber, $pdoId, $pdoRow['warehouse_material_id'], $mrNotes, $user['id']]);
            $newMrId = (int)$db->lastInsertId();

            $stmtInsMri = $db->prepare("
                INSERT INTO material_requisition_items (material_requisition_id, item_id, unit_id, qty_requested, qty_issued, notes)
                VALUES (?, ?, ?, ?, 0, ?)
            ");
            foreach ($pmRows as $pm) {
                $qtyReq = max(0, (float)$pm['qty_planned'] - (float)$pm['qty_actual']);
                if ($qtyReq <= 0) {
                    $qtyReq = (float)$pm['qty_planned'];
                }
                if ($qtyReq > 0 && !InventoryService::validMaterialQuantity($qtyReq)) {
                    throw new Exception('Kebutuhan SPK tidak sesuai presisi stok dua desimal; koreksi SPK sebelum mengajukan MR.');
                }
                if ($qtyReq > 0) {
                    $stmtInsMri->execute([$newMrId, $pm['item_id'], $pm['unit_id'] ?: $pm['item_unit_id'], $qtyReq, $pm['notes'] ?? null]);
                }
            }

            if (class_exists('NotificationService')) {
                NotificationService::create([
                    'user_id'   => null,
                    'role_code' => 'gudang',
                    'title'     => "Permintaan Bahan Baru {$mrNumber}",
                    'message'   => "Production Manager mengajukan MR {$mrNumber} untuk SPK {$pdoRow['po_number']} ({$pdoRow['product_name']}). Mohon proses pengeluaran bahan.",
                    'type'      => 'info',
                    'category'  => 'production',
                    'link'      => "index.php?page=production/material_requisitions",
                    'ref_type'  => 'material_requisition',
                    'ref_id'    => $newMrId,
                ]);
            }

            logAudit($user['id'], 'create', 'material_requisitions', $newMrId, null, [
                'requisition_number' => $mrNumber,
                'production_order_id' => $pdoId,
                'status' => 'submitted',
            ]);

            $db->commit();
            setFlash('success', "Permintaan Bahan (MR) {$mrNumber} untuk SPK {$pdoRow['po_number']} berhasil diajukan ke Petugas Gudang.");
            header("Location: index.php?page=production/material_requisitions");
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', 'Gagal mengajukan MR: ' . $e->getMessage());
            header("Location: index.php?page=production/material_requisitions");
            exit;
        }
    }

    if ($action === 'issue_materials' && $mrId > 0) {
        if (!$canIssueMr) {
            setFlash('error', 'Anda tidak memiliki hak otorisasi untuk mengeluarkan bahan baku dari gudang.');
            header("Location: index.php?page=production/material_requisitions");
            exit;
        }
        $db->beginTransaction();
        try {
            $stmtMr = $db->prepare("SELECT mr.*, pdo.warehouse_material_id AS order_warehouse_id FROM material_requisitions mr JOIN production_orders pdo ON pdo.id = mr.production_order_id WHERE mr.id = ? FOR UPDATE");
            $stmtMr->execute([$mrId]);
            $mr = $stmtMr->fetch(PDO::FETCH_ASSOC);
            if (!$mr || !in_array($mr['status'], ['submitted', 'approved'], true)) {
                throw new Exception('Permintaan Bahan (MR) tidak valid atau tidak dapat dikeluarkan.');
            }

            $stmtOrder = $db->prepare("SELECT po_number, status FROM production_orders WHERE id = ? FOR UPDATE");
            $stmtOrder->execute([$mr['production_order_id']]);
            $order = $stmtOrder->fetch(PDO::FETCH_ASSOC);
            if (!$order || !in_array($order['status'], ['approved', 'waiting_material', 'in_progress'], true)) {
                throw new Exception('Status SPK tidak valid untuk pengeluaran bahan.');
            }
            if ((int)$mr['warehouse_id'] !== (int)$mr['order_warehouse_id']) {
                throw new Exception('Gudang MR berbeda dari gudang SPK; koreksi permintaan sebelum diproses.');
            }
            $mr['po_number'] = $order['po_number'];
            $whId = (int)$mr['warehouse_id'];
            InventoryService::requireMaterialWarehouse($db, $whId);
            $stmtWh = $db->prepare("SELECT is_active FROM warehouses WHERE id = ?");
            $stmtWh->execute([$whId]);
            if (!(int)$stmtWh->fetchColumn()) {
                throw new Exception('Gudang asal bahan sedang berstatus non-aktif.');
            }

            $stmtMrItems = $db->prepare("SELECT * FROM material_requisition_items
                WHERE material_requisition_id = ? ORDER BY item_id, id FOR UPDATE");
            $stmtMrItems->execute([$mrId]);
            $mrItems = $stmtMrItems->fetchAll(PDO::FETCH_ASSOC);
            if (!$mrItems) {
                throw new Exception('Permintaan Bahan tidak memiliki rincian bahan.');
            }
            foreach (array_unique(array_column($mrItems, 'item_id')) as $itemId) {
                InventoryService::getBalanceForUpdate((int)$itemId, $whId, $db);
            }

            $issueDate = $db->query('SELECT CURDATE()')->fetchColumn();
            $miNum = sprintf('MI-%s-%04d', date('ym'), rand(100, 9999));

            // Create Material Issue
            $stmtMi = $db->prepare("INSERT INTO material_issues (issue_number, production_order_id, warehouse_id, issue_date, status, created_by, created_at, material_requisition_id, material_requisition_previous_status)
                VALUES (?, ?, ?, ?, 'issued', ?, NOW(), ?, ?)");
            $stmtMi->execute([$miNum, $mr['production_order_id'], $whId, $issueDate, $user['id'], $mrId, $mr['status']]);
            $miId = (int)$db->lastInsertId();

            $totalMatCost = 0.0;
            $stmtFindPm = $db->prepare("SELECT id FROM production_materials WHERE production_order_id = ? AND item_id = ? AND unit_id = ? AND qty_planned - qty_actual >= ? ORDER BY id LIMIT 1 FOR UPDATE");
            $stmtInsPm = $db->prepare("INSERT INTO production_materials (production_order_id, item_id, qty_planned, qty_actual, unit_id, notes)
                VALUES (?, ?, ?, 0, ?, 'Ditambahkan saat pengeluaran MR')");
            $stmtUpdPm = $db->prepare("UPDATE production_materials SET qty_actual = qty_actual + ? WHERE id = ?");
            $stmtMii = $db->prepare("INSERT INTO material_issue_items (material_issue_id, production_material_id, item_id, qty, lot_batch, product_batch_id)
                VALUES (?, ?, ?, ?, ?, ?)");
            $stmtUpdMri = $db->prepare("UPDATE material_requisition_items SET qty_issued = qty_requested WHERE id = ?");
            $stmtItem = $db->prepare("SELECT name, cost_price, is_active FROM items WHERE id = ?");

            foreach ($mrItems as $mi) {
                $itemId = (int)$mi['item_id'];
                $qty = (float)$mi['qty_requested'];
                $stmtItem->execute([$itemId]);
                $item = $stmtItem->fetch(PDO::FETCH_ASSOC);
                if (!$item || !(int)$item['is_active'] || !InventoryService::validMaterialQuantity($qty) || (float)$mi['qty_issued'] !== 0.0) {
                    $itemLabel = $item['name'] ?? "#{$itemId}";
                    throw new Exception("Bahan {$itemLabel} non-aktif atau memiliki kuantitas permintaan/pengeluaran yang tidak valid.");
                }
                $allocations = InventoryService::planMaterialIssue($db, $itemId, $whId, $qty, $issueDate);

                $stmtFindPm->execute([$mr['production_order_id'], $itemId, $mi['unit_id'], $qty]);
                $pmId = (int)$stmtFindPm->fetchColumn();
                if ($pmId <= 0) {
                    $stmtInsPm->execute([$mr['production_order_id'], $itemId, $qty, $mi['unit_id']]);
                    $pmId = (int)$db->lastInsertId();
                }

                foreach ($allocations as $allocation) {
                    $stmtMii->execute([$miId, $pmId, $itemId, $allocation['qty'], $allocation['lot_batch'], $allocation['batch_id']]);
                    $lotNote = $allocation['lot_batch'] === null ? '' : ': ' . $allocation['lot_batch'];
                    InventoryService::reduceStock(
                        $itemId,
                        $whId,
                        $allocation['qty'],
                        'material_issue',
                        $miId,
                        $miNum,
                        "Pengeluaran bahan untuk SPK {$mr['po_number']}{$lotNote}",
                        $user['id'],
                        $db
                    );
                    InventoryService::applyMaterialLot($db, $allocation['batch_id'], -$allocation['qty']);
                }

                $stmtUpdPm->execute([$qty, $pmId]);
                $stmtUpdMri->execute([$mi['id']]);
                $totalMatCost += $qty * max(0, (float)$item['cost_price']);
            }

            // Accounting Journal: Debit WIP (1330), Kredit Raw Material (1310)
            if ($totalMatCost > 0) {
                $accWIP = JournalService::requireAccountIdByCode('1330', $db);
                $accRaw = JournalService::requireAccountIdByCode('1310', $db);

                $jLines = [
                    ['account_id' => $accWIP, 'description' => "Persediaan BDP - Bahan SPK {$mr['po_number']}", 'debit' => $totalMatCost, 'credit' => 0],
                    ['account_id' => $accRaw, 'description' => "Pengeluaran Bahan Baku MR {$mr['requisition_number']}", 'debit' => 0, 'credit' => $totalMatCost]
                ];

                JournalService::createEntry(
                    $issueDate,
                    'material_issue',
                    $miId,
                    $miNum,
                    "Pemakaian Bahan Baku SPK {$mr['po_number']} ($miNum)",
                    $jLines,
                    $user['id'],
                    true,
                    $db
                );
            }

            // Update MR status
            $db->prepare("UPDATE material_requisitions SET status = 'issued', updated_at = NOW() WHERE id = ?")->execute([$mrId]);

            // Update SPK status to in_progress if waiting
            $db->prepare("UPDATE production_orders SET status = 'in_progress', actual_start = COALESCE(actual_start, CURDATE()) WHERE id = ? AND status IN ('approved', 'waiting_material')")
               ->execute([$mr['production_order_id']]);

            if (class_exists('NotificationService')) {
                NotificationService::create([
                    'user_id'   => $mr['requested_by'] ?: null,
                    'role_code' => 'ppic',
                    'title'     => "Bahan Baku MR {$mr['requisition_number']} Dikeluarkan",
                    'message'   => "Petugas Gudang telah mengeluarkan bahan baku untuk SPK {$mr['po_number']} ({$miNum}). Produksi siap dijalankan.",
                    'type'      => 'success',
                    'category'  => 'production',
                    'link'      => "index.php?page=production/order_detail&id=" . (int)$mr['production_order_id'],
                    'ref_type'  => 'material_issue',
                    'ref_id'    => $miId,
                ]);
            }

            $db->commit();
            setFlash('success', "Bahan Baku untuk MR {$mr['requisition_number']} berhasil dikeluarkan ($miNum) dan dibukukan ke jurnal!");
            header("Location: index.php?page=production/material_requisitions");
            exit;

        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', 'Gagal memproses pengeluaran bahan: ' . $e->getMessage());
            header("Location: index.php?page=production/material_requisitions");
            exit;
        }
    }
}

// Fetch MR List
$where = ['1=1'];
$params = [];

if ($search !== '') {
    $where[] = '(mr.requisition_number LIKE :q1 OR pdo.po_number LIKE :q2 OR i.name LIKE :q3)';
    $params[':q1'] = "%$search%";
    $params[':q2'] = "%$search%";
    $params[':q3'] = "%$search%";
}
if ($status !== '') {
    $where[] = 'mr.status = :status';
    $params[':status'] = $status;
}
$whereSql = implode(' AND ', $where);

$countStmt = $db->prepare("SELECT COUNT(*) FROM material_requisitions mr 
    JOIN production_orders pdo ON mr.production_order_id = pdo.id 
    JOIN items i ON pdo.product_item_id = i.id 
    WHERE $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$pagination = paginate($totalRows, $pageNo, $perPage);

$stmt = $db->prepare("SELECT mr.*, pdo.po_number, pdo.target_qty, i.name as product_name, i.code as product_code, u.code as unit_code,
    w.name as warehouse_name, u_req.full_name as requester_name
    FROM material_requisitions mr 
    JOIN production_orders pdo ON mr.production_order_id = pdo.id 
    JOIN items i ON pdo.product_item_id = i.id 
    JOIN units u ON i.unit_id = u.id 
    LEFT JOIN warehouses w ON mr.warehouse_id = w.id 
    LEFT JOIN users u_req ON mr.requested_by = u_req.id 
    WHERE $whereSql 
    ORDER BY mr.id DESC 
    LIMIT :offset, :per_page");

foreach ($params as $k => $v) $stmt->bindValue($k, $v);
$stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
$stmt->bindValue(':per_page', $pagination['per_page'], PDO::PARAM_INT);
$stmt->execute();
$requisitions = $stmt->fetchAll(PDO::FETCH_ASSOC);

$eligibleOrdersForMr = [];
if ($canCreateMr) {
    $eligibleOrdersForMr = $db->query("
        SELECT pdo.id, pdo.po_number, pdo.target_qty, pdo.status, i.name AS product_name,
               (SELECT COUNT(*) FROM production_materials pm WHERE pm.production_order_id = pdo.id) AS mat_count
        FROM production_orders pdo
        JOIN items i ON pdo.product_item_id = i.id
        WHERE pdo.status IN ('approved', 'waiting_material', 'in_progress')
        ORDER BY pdo.id DESC
        LIMIT 100
    ")->fetchAll(PDO::FETCH_ASSOC);
}

$pageTitle = 'Permintaan Bahan Baku (Material Requisition)';
$breadcrumbCategory = 'Produksi';
include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px;">
    <div>
        <h1 class="page-title" style="margin: 0; font-size: 22px; font-weight: 700;">Permintaan Bahan Baku (Material Requisition - MR)</h1>
        <div class="page-subtitle" style="color: #64748b; font-size: 13px; margin-top: 4px;">Siklus Produksi &bull; Dokumen otorisasi pemindahan bahan baku dari Gudang ke Lantai Pabrik Mayora</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php if ($canCreateMr): ?>
            <button type="button" onclick="openModal('create-mr-modal')" class="btn btn-primary" style="background: #EE2726; color: #fff; font-weight: 600; padding: 8px 14px; border-radius: 6px; border: none; cursor: pointer;">
                + Ajukan Permintaan Bahan (MR)
            </button>
        <?php endif; ?>
        <?php if ($canCreatePr): ?>
            <a href="index.php?page=expenditure_procurement/pr_create" class="btn btn-warning" style="font-weight: 600; padding: 8px 14px; border-radius: 6px; text-decoration: none;">
                + Ajukan PR Stok Kurang
            </a>
        <?php endif; ?>
        <a href="index.php?page=production/orders" class="btn btn-secondary" style="font-weight: 600; padding: 8px 14px; border-radius: 6px; text-decoration: none;">
            Daftar SPK Produksi &rarr;
        </a>
    </div>
</div>

<!-- Filter Bar -->
<form action="index.php" method="GET" class="filter-bar" style="display: flex; gap: 10px; align-items: center; margin-bottom: 20px; flex-wrap: wrap;">
    <input type="hidden" name="page" value="production/material_requisitions">
    <div class="filter-group">
        <input type="text" name="q" value="<?= e($search) ?>" placeholder="Cari No. MR, SPK, produk..." style="padding: 7px 12px; border: 1px solid #cbd5e1; border-radius: 6px; min-width: 240px; font-size: 13px;">
    </div>
    <div class="filter-group">
        <select name="status" style="padding: 7px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px;">
            <option value="">-- Semua Status MR --</option>
            <option value="draft" <?= $status === 'draft' ? 'selected' : '' ?>>Draft</option>
            <option value="submitted" <?= $status === 'submitted' ? 'selected' : '' ?>>Diajukan (Submitted)</option>
            <option value="approved" <?= $status === 'approved' ? 'selected' : '' ?>>Disetujui Production Manager</option>
            <option value="issued" <?= $status === 'issued' ? 'selected' : '' ?>>Dikeluarkan (Issued)</option>
            <option value="cancelled" <?= $status === 'cancelled' ? 'selected' : '' ?>>Dibatalkan</option>
        </select>
    </div>
    <button type="submit" class="btn btn-secondary btn-sm" style="padding: 7px 14px; border-radius: 6px;">Filter</button>
    <?php if ($search !== '' || $status !== ''): ?>
        <a href="index.php?page=production/material_requisitions" class="btn btn-sm btn-secondary" style="padding: 7px 14px; border-radius: 6px; text-decoration: none;">Reset</a>
    <?php endif; ?>
</form>

<!-- Table MR -->
<div class="card" style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden;">
    <div class="table-responsive">
        <table class="table" style="width: 100%; border-collapse: collapse;">
            <thead>
                <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0; text-align: left; font-size: 12px; color: #475569;">
                    <th style="padding: 12px 16px;">No. Requisition (MR)</th>
                    <th style="padding: 12px 16px;">Ref. Perintah Kerja (SPK)</th>
                    <th style="padding: 12px 16px;">Target Produk Jadi</th>
                    <th style="padding: 12px 16px;">Tanggal Pengajuan</th>
                    <th style="padding: 12px 16px;">Gudang Sumber</th>
                    <th style="padding: 12px 16px; text-align: center;">Status MR</th>
                    <th style="padding: 12px 16px;">Penanggung Jawab &amp; Langkah Berikutnya</th>
                    <th style="padding: 12px 16px; text-align: center;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($requisitions)): ?>
                    <tr>
                        <td colspan="8" style="text-align: center; padding: 36px 16px; color: #94a3b8;">
                            Belum ada dokumen Material Requisition (MR).
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($requisitions as $m): 
                        $statusBadge = [
                            'draft'     => '<span class="badge" style="background:#f1f5f9; color:#475569; font-size:11px;">Draft</span>',
                            'submitted' => '<span class="badge" style="background:#e0f2fe; color:#0369a1; font-size:11px;">Diajukan</span>',
                            'approved'  => '<span class="badge" style="background:#fef3c7; color:#b45309; font-size:11px;">Disetujui</span>',
                            'issued'    => '<span class="badge" style="background:#dcfce7; color:#15803d; font-size:11px;">✓ Dikeluarkan</span>',
                            'cancelled' => '<span class="badge" style="background:#fee2e2; color:#dc2626; font-size:11px;">Batal</span>',
                        ];
                        $wfInfo = getWorkflowStepInfo('material_requisition', $m['status']);
                    ?>
                    <tr style="border-bottom: 1px solid #f1f5f9; font-size: 13px;">
                        <td style="padding: 12px 16px;">
                            <strong><?= e($m['requisition_number']) ?></strong><br>
                            <span style="font-size: 11px; color: #64748b;">Pemohon: <?= e($m['requester_name'] ?: 'Production Manager') ?></span>
                        </td>
                        <td style="padding: 12px 16px;">
                            <a href="index.php?page=production/order_detail&id=<?= (int)$m['production_order_id'] ?>" style="color: #EE2726; font-weight: 600; text-decoration: none;">
                                <?= e($m['po_number']) ?> &rarr;
                            </a>
                        </td>
                        <td style="padding: 12px 16px;">
                            <strong><?= e($m['product_name']) ?></strong><br>
                            <span style="font-size: 11.5px; color: #64748b;">Target: <?= number_format((float)$m['target_qty'], 0, ',', '.') ?> <?= e($m['unit_code']) ?></span>
                        </td>
                        <td style="padding: 12px 16px; font-size: 12.5px;">
                            <?= formatDate($m['request_date']) ?>
                        </td>
                        <td style="padding: 12px 16px; font-size: 12.5px; color: #475569;">
                            <?= e($m['warehouse_name'] ?: 'Gudang Bahan Baku') ?>
                        </td>
                        <td style="padding: 12px 16px; text-align: center;">
                            <?= $statusBadge[$m['status']] ?? $m['status'] ?>
                        </td>
                        <td style="padding: 12px 16px; font-size: 12px;">
                            <div style="font-weight: 700; color: #1e293b;"><?= e($wfInfo['next_role']) ?></div>
                            <div style="color: #64748b; font-size: 11.5px;"><?= e($wfInfo['next_action']) ?></div>
                        </td>
                        <td style="padding: 12px 16px; text-align: center;">
                            <?php if (in_array($m['status'], ['submitted', 'approved']) && $canIssueMr): ?>
                            <form method="POST" action="index.php?page=production/material_requisitions" style="margin: 0; display: inline;">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="issue_materials">
                                <input type="hidden" name="mr_id" value="<?= (int)$m['id'] ?>">
                                <button type="submit" data-confirm="Keluarkan bahan baku dari stok gudang dan bukukan ke jurnal WIP?" data-confirm-title="Konfirmasi Tindakan" class="btn btn-sm btn-primary" style="background: #15803d; color: #fff; font-size: 11px; padding: 5px 10px; border-radius: 4px; border: none; cursor: pointer;">
                                    📦 Keluarkan Bahan
                                </button>
                            </form>
                            <?php else: ?>
                            <a href="index.php?page=production/order_detail&id=<?= (int)$m['production_order_id'] ?>" class="btn btn-sm btn-secondary" style="font-size: 11px; padding: 4px 8px; text-decoration: none;">
                                Lihat SPK
                            </a>
                            <?php endif; ?>
                            <?= docPdfButton('material_requisition', (int)$m['id'], 'PDF A4', 'btn btn-sm btn-outline-secondary') ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer" style="padding: 12px 16px; border-top: 1px solid #e2e8f0; background: #f8fafc;">
        <?= renderPagination($pagination, 'index.php?page=production/material_requisitions&q=' . urlencode($search) . '&status=' . urlencode($status)) ?>
    </div>
</div>

<?php if ($canCreateMr): ?>
<div id="create-mr-modal" class="modal-backdrop">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">Ajukan Permintaan Bahan Baku (MR)</h3>
            <button type="button" class="modal-close" onclick="closeModal('create-mr-modal')">&times;</button>
        </div>
        <form method="POST" action="index.php?page=production/material_requisitions">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_mr">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label required">Pilih Perintah Kerja Produksi (SPK)</label>
                    <select name="production_order_id" class="form-control" required>
                        <option value="">-- Pilih SPK Aktif --</option>
                        <?php foreach ($eligibleOrdersForMr as $eo): ?>
                            <option value="<?= (int)$eo['id'] ?>" <?= (int)$eo['mat_count'] <= 0 ? 'disabled' : '' ?>>
                                <?= e($eo['po_number']) ?> - <?= e($eo['product_name']) ?> (<?= strtoupper($eo['status']) ?>)<?= (int)$eo['mat_count'] <= 0 ? ' [Belum ada rincian bahan]' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Catatan untuk Petugas Gudang</label>
                    <textarea name="notes" class="form-control" rows="2" placeholder="Contoh: Kebutuhan bahan baku untuk Shift 1..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('create-mr-modal')">Batal</button>
                <button type="submit" class="btn btn-primary">Ajukan MR ke Gudang</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
