<?php
/**
 * Modul Produksi: Pengeluaran & Penerimaan Bahan Baku (Material Issue & Return)
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Sesuai Acuan Desain: Pengeluaran & Penerimaan Bahan Baku (Produksi).png & -1.png
 */

$pageTitle = 'Pengeluaran & Penerimaan Bahan Baku';
$breadcrumbCategory = 'Produksi';

$db = getDbConnection();
$user = currentUser();

$activeTab = $_GET['tab'] ?? 'issue';
$selectedPdoId = (int)($_GET['pdo_id'] ?? ($_POST['production_order_id'] ?? 0));
$selectedPdo = null;
$plannedMaterials = [];

// Fetch open Production Orders for dropdown
$openOrders = $db->query("
    SELECT pdo.*, i.name AS product_name, i.code AS product_code, wm.name AS wh_name
    FROM production_orders pdo 
    JOIN items i ON pdo.product_item_id = i.id 
    JOIN warehouses wm ON pdo.warehouse_material_id = wm.id
    WHERE wm.type = 'bahan_baku' AND wm.is_active = 1
      AND pdo.status IN ('approved', 'waiting_material', 'in_progress')
    ORDER BY pdo.id DESC
")->fetchAll();

if ($selectedPdoId <= 0 && !empty($openOrders)) {
    $selectedPdoId = (int)$openOrders[0]['id'];
}

if ($selectedPdoId > 0) {
    $stmtPdo = $db->prepare("
        SELECT pdo.*, i.name AS product_name, i.code AS product_code, u.name AS unit_name, wm.name AS wh_name,
               b.code AS bom_code, usr.full_name AS planner_name
        FROM production_orders pdo
        JOIN items i ON pdo.product_item_id = i.id
        LEFT JOIN units u ON i.unit_id = u.id
        JOIN warehouses wm ON pdo.warehouse_material_id = wm.id
        LEFT JOIN boms b ON pdo.bom_id = b.id
        LEFT JOIN users usr ON pdo.created_by = usr.id
        WHERE pdo.id = :id
    ");
    $stmtPdo->execute([':id' => $selectedPdoId]);
    $selectedPdo = $stmtPdo->fetch();

    if ($selectedPdo && !in_array($selectedPdoId, array_map('intval', array_column($openOrders, 'id')), true)) {
        $selectedPdo = null;
        setFlash('error', 'Periksa status SPK dan gudang bahan baku aktif. Gudang karantina tidak dapat digunakan.');
    }
    if ($selectedPdo) {
        $availableStock = array_column(
            InventoryService::materialAvailability($db, [(int)$selectedPdo['warehouse_material_id']], date('Y-m-d')),
            'usable',
            'item_id'
        );
        $stmtMat = $db->prepare("
            SELECT pm.*, i.code AS item_code, i.name AS item_name, u.name AS unit_name
            FROM production_materials pm
            JOIN items i ON pm.item_id = i.id
            LEFT JOIN units u ON pm.unit_id = u.id
            WHERE pm.production_order_id = :pdo_id
            ORDER BY pm.id ASC
        ");
        $stmtMat->execute([':pdo_id' => $selectedPdoId]);
        $plannedMaterials = $stmtMat->fetchAll(PDO::FETCH_ASSOC);
        foreach ($plannedMaterials as &$pmRow) {
            $pmRow['stock_available'] = (float)($availableStock[$pmRow['item_id']] ?? 0);
        }
        unset($pmRow);

        // Daftar seluruh bahan baku/penolong/kemasan aktif untuk fallback SPK historis atau tambah bahan manual
        $rawMaterialItems = $db->query("
            SELECT i.id, i.code, i.name, i.unit_id, u.name AS unit_name
            FROM items i
            LEFT JOIN units u ON i.unit_id = u.id
            LEFT JOIN item_categories c ON i.category_id = c.id
            WHERE i.is_active = 1 AND c.type IN ('bahan_baku', 'packaging', 'bahan_penolong')
            ORDER BY i.name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rawMaterialItems as &$rawItem) {
            $rawItem['stock_available'] = (float)($availableStock[$rawItem['id']] ?? 0);
        }
        unset($rawItem);

        $shortageItems = [];
        foreach ($plannedMaterials as $pmRow) {
            $rem = max(0, (float)$pmRow['qty_planned'] - (float)$pmRow['qty_actual']);
            if ($rem > 0 && (float)$pmRow['stock_available'] < $rem) {
                $shortageItems[] = [
                    'item_id'   => $pmRow['item_id'],
                    'item_name' => $pmRow['item_name'],
                    'item_code' => $pmRow['item_code'],
                    'short_qty' => $rem - (float)$pmRow['stock_available'],
                    'unit_name' => $pmRow['unit_name'],
                ];
            }
        }
    }
}

$errors = [];

// Handle Tandai Menunggu Bahan (Waiting Material)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_waiting_material'])) {
    requireCsrf();
    if ($selectedPdo && in_array($selectedPdo['status'], ['approved', 'waiting_material'], true)) {
        $db->prepare("UPDATE production_orders SET status = 'waiting_material', updated_at = NOW(), updated_by = :uid WHERE id = :id")
           ->execute([':uid' => $user['id'], ':id' => $selectedPdo['id']]);
        if (class_exists('NotificationService')) {
            NotificationService::create([
                'user_id'   => null,
                'role_code' => 'gudang',
                'title'     => "Kekurangan Bahan Baku SPK {$selectedPdo['po_number']}",
                'message'   => "SPK {$selectedPdo['po_number']} ({$selectedPdo['product_name']}) berstatus Menunggu Bahan. Mohon periksa stok dan ajukan PR ke Pengadaan jika diperlukan.",
                'type'      => 'warning',
                'category'  => 'production',
                'link'      => "index.php?page=expenditure_procurement/pr_create",
                'ref_type'  => 'production_order_shortage',
                'ref_id'    => $selectedPdo['id'],
            ]);
            NotificationService::create([
                'user_id'   => null,
                'role_code' => 'purchasing',
                'title'     => "Kekurangan Bahan Baku SPK {$selectedPdo['po_number']}",
                'message'   => "SPK {$selectedPdo['po_number']} ({$selectedPdo['product_name']}) berstatus Menunggu Bahan. Mohon pantau pengajuan PR/PO.",
                'type'      => 'warning',
                'category'  => 'production',
                'link'      => "index.php?page=expenditure_procurement/pr",
                'ref_type'  => 'production_order_shortage',
                'ref_id'    => $selectedPdo['id'],
            ]);
        }
        setFlash('warning', "SPK {$selectedPdo['po_number']} ditandai MENUNGGU BAHAN (Waiting Material). Silakan ajukan Purchase Requisition (PR) ke Siklus Pengeluaran.");
        header("Location: index.php?page=production/material_issues&tab=issue&pdo_id={$selectedPdo['id']}");
        exit;
    }
}

// Handle Pengeluaran Bahan (Material Issue)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_material_issue'])) {
    requireCsrf();

    $issueDate = trim($_POST['issue_date'] ?? date('Y-m-d'));
    $notes     = trim($_POST['notes'] ?? '');

    $pmIds      = $_POST['pm_id'] ?? [];
    $itemIds    = $_POST['item_id'] ?? [];
    $quantities = $_POST['qty_issue'] ?? [];
    $lotBatches = $_POST['lot_batch'] ?? [];

    if (!$selectedPdo) {
        $errors[] = 'Silakan pilih Perintah Produksi (SPK) yang valid.';
    } elseif (!in_array($selectedPdo['status'], ['approved', 'waiting_material', 'in_progress'], true)) {
        $errors[] = 'Status SPK tidak valid untuk pengeluaran bahan (harus Approved, Waiting Material, atau In Progress).';
    }

    $validIssues = [];
    foreach ($pmIds as $idx => $pmId) {
        $pmId = (int)$pmId;
        $itemId = (int)($itemIds[$idx] ?? 0);
        $inputQty = trim((string)($quantities[$idx] ?? ''));
        $qty = is_numeric($inputQty) ? (float)$inputQty : parseDecimal($inputQty);
        if ($qty > 0 && !InventoryService::validMaterialQuantity($qty)) {
            $errors[] = 'Kuantitas pengeluaran harus minimal 0,01 dan maksimal dua angka desimal.';
            continue;
        }
        $lot = trim($lotBatches[$idx] ?? '');

        if ($itemId > 0 && $qty > 0) {
            // Validasi barang; ketersediaan stok diperiksa oleh FEFO di dalam transaksi.
            $stmtItemChk = $db->prepare("SELECT name, code, is_active FROM items WHERE id = :item_id");
            $stmtItemChk->execute([':item_id' => $itemId]);
            $itChk = $stmtItemChk->fetch(PDO::FETCH_ASSOC);
            $itLabel = $itChk ? "{$itChk['name']} ({$itChk['code']})" : "Item #{$itemId}";

            if (!$itChk || !(int)$itChk['is_active']) {
                $errors[] = "Bahan baku {$itLabel} berstatus non-aktif dan tidak dapat dikeluarkan.";
                continue;
            }

            $validIssues[] = [
                'pm_id'     => $pmId,
                'item_id'   => $itemId,
                'qty'       => $qty,
                'lot_batch' => $lot,
            ];
        }
    }

    if (empty($validIssues) && empty($errors)) {
        $errors[] = 'Minimal satu bahan baku dengan kuantitas lebih dari 0 harus dikeluarkan.';
    }

    if (empty($errors)) {
        $db->beginTransaction();
        try {
            $stmtLockOrder = $db->prepare("SELECT status, warehouse_material_id FROM production_orders WHERE id = ? FOR UPDATE");
            $stmtLockOrder->execute([$selectedPdo['id']]);
            $lockedOrder = $stmtLockOrder->fetch(PDO::FETCH_ASSOC);
            if (!$lockedOrder || !in_array($lockedOrder['status'], ['approved', 'waiting_material', 'in_progress'], true)
                || (int)$lockedOrder['warehouse_material_id'] !== (int)$selectedPdo['warehouse_material_id']) {
                throw new Exception('Status atau gudang bahan SPK berubah; muat ulang formulir.');
            }
            $whId = (int)$lockedOrder['warehouse_material_id'];
            InventoryService::requireMaterialWarehouse($db, $whId);
            // Acquire stock locks in the same item order as MR issue and cancellation.
            $stockItemIds = array_unique(array_column($validIssues, 'item_id'));
            sort($stockItemIds, SORT_NUMERIC);
            foreach ($stockItemIds as $itemId) {
                InventoryService::getBalanceForUpdate($itemId, $whId, $db);
            }

            $issueNumber = generateDocNumber('MI', 'material_issues', 'issue_number');

            $stmtMi = $db->prepare("
                INSERT INTO material_issues (issue_number, production_order_id, warehouse_id, issue_date, notes, status, created_at, created_by)
                VALUES (:inum, :pdo_id, :wh_id, :idate, :notes, 'issued', NOW(), :uid)
            ");
            $stmtMi->execute([
                ':inum'   => $issueNumber,
                ':pdo_id' => $selectedPdo['id'],
                ':wh_id'  => $selectedPdo['warehouse_material_id'],
                ':idate'  => $issueDate,
                ':notes'  => $notes,
                ':uid'    => $user['id'],
            ]);
            $miId = $db->lastInsertId();

            $stmtInsPm = $db->prepare("
                INSERT INTO production_materials (production_order_id, item_id, qty_planned, qty_actual, unit_id, notes)
                SELECT :pdo_id, id, :qty_planned, 0, unit_id, 'Ditambahkan saat pengeluaran bahan'
                FROM items WHERE id = :item_id
            ");

            $stmtCheckPm = $db->prepare("SELECT id FROM production_materials WHERE id = ? AND production_order_id = ? AND item_id = ? FOR UPDATE");
            $stmtMii = $db->prepare("
                INSERT INTO material_issue_items (material_issue_id, production_material_id, item_id, qty, lot_batch, product_batch_id)
                VALUES (:mi_id, :pm_id, :item_id, :qty, :lot, :batch_id)
            ");

            $stmtUpdPm = $db->prepare("
                UPDATE production_materials SET qty_actual = qty_actual + :qty WHERE id = :id
            ");

            $totalIssueCost = 0.0;

            // Potong stok atomik dari gudang bahan baku
            foreach ($validIssues as $vi) {
                $pmId = (int)$vi['pm_id'];
                if ($pmId <= 0) {
                    $stmtInsPm->execute([
                        ':pdo_id'      => $selectedPdo['id'],
                        ':qty_planned' => $vi['qty'],
                        ':item_id'     => $vi['item_id'],
                    ]);
                    $pmId = (int)$db->lastInsertId();
                } else {
                    $stmtCheckPm->execute([$pmId, $selectedPdo['id'], $vi['item_id']]);
                    if (!$stmtCheckPm->fetchColumn()) {
                        throw new Exception('Rincian bahan tidak sesuai dengan SPK yang dipilih.');
                    }
                }

                $allocations = InventoryService::planMaterialIssue($db, $vi['item_id'], $whId, $vi['qty'], $issueDate, $vi['lot_batch']);
                foreach ($allocations as $allocation) {
                    $stmtMii->execute([
                        ':mi_id'    => $miId,
                        ':pm_id'    => $pmId,
                        ':item_id'  => $vi['item_id'],
                        ':qty'      => $allocation['qty'],
                        ':lot'      => $allocation['lot_batch'],
                        ':batch_id' => $allocation['batch_id'],
                    ]);

                    $lotNote = $allocation['lot_batch'] === null ? '' : ': ' . $allocation['lot_batch'];
                    InventoryService::reduceStock(
                        $vi['item_id'],
                        $whId,
                        $allocation['qty'],
                        'material_issue',
                        $miId,
                        $issueNumber,
                        "Pengeluaran bahan SPK {$selectedPdo['po_number']}{$lotNote}",
                        $user['id'],
                        $db
                    );
                    InventoryService::applyMaterialLot($db, $allocation['batch_id'], -$allocation['qty']);
                }

                $stmtUpdPm->execute([
                    ':qty'   => $vi['qty'],
                    ':id'    => $pmId,
                ]);

                // Ambil harga pokok bahan untuk jurnal akuntansi
                $costPrice = (float)$db->query("SELECT cost_price FROM items WHERE id = {$vi['item_id']}")->fetchColumn();
                $lineCost = $vi['qty'] * ($costPrice > 0 ? $costPrice : 0);
                $totalIssueCost += $lineCost;
            }

            // Update status SPK ke in_progress jika masih waiting_material/approved
            if (in_array($lockedOrder['status'], ['approved', 'waiting_material'], true)) {
                $db->prepare("
                    UPDATE production_orders 
                    SET status = 'in_progress', actual_start = COALESCE(actual_start, CURDATE()), updated_at = NOW(), updated_by = :uid 
                    WHERE id = :id
                ")->execute([':uid' => $user['id'], ':id' => $selectedPdo['id']]);
            }

            // Catat Jurnal Double-Entry: Debit Barang Dalam Proses (WIP 1330), Kredit Persediaan Bahan Baku (1310)
            if ($totalIssueCost > 0) {
                $accWIP = JournalService::requireAccountIdByCode('1330', $db);
                $accRaw = JournalService::requireAccountIdByCode('1310', $db);
                JournalService::createEntry(
                    $issueDate,
                    'material_issue',
                    $miId,
                    $issueNumber,
                    "Pengeluaran bahan baku untuk SPK {$selectedPdo['po_number']} ({$selectedPdo['product_name']})",
                    [
                        ['account_id' => $accWIP, 'description' => "Barang Dalam Proses (WIP) - Bahan Baku SPK {$selectedPdo['po_number']}", 'debit' => $totalIssueCost, 'credit' => 0],
                        ['account_id' => $accRaw, 'description' => "Pengurangan Persediaan Bahan Baku ({$issueNumber})", 'debit' => 0, 'credit' => $totalIssueCost],
                    ],
                    $user['id'],
                    true,
                    $db
                );
            }

            logAudit($user['id'], 'create', 'material_issues', $miId, null, [
                'issue_number' => $issueNumber,
                'po_id'        => $selectedPdo['id'],
                'items_count'  => count($validIssues),
                'total_cost'   => $totalIssueCost,
            ]);

            $db->commit();
            setFlash('success', "Bukti Pengeluaran Bahan {$issueNumber} berhasil diproses. Stok gudang telah dipotong dan status SPK kini BERJALAN (In Progress).");
            header('Location: index.php?page=production/material_issues&tab=history');
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            $errors[] = 'Gagal memproses pengeluaran bahan: ' . $e->getMessage();
        }
    }
}

// Handle Pembatalan Pengeluaran Bahan (Cancel Issue)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_cancel_issue'])) {
    requireCsrf();
    $miId = (int)($_POST['material_issue_id'] ?? 0);
    $cancelReason = trim($_POST['cancel_reason'] ?? 'Koreksi administratif');

    try {
        $db->beginTransaction();
        $stmtMi = $db->prepare("SELECT * FROM material_issues WHERE id = :id FOR UPDATE");
        $stmtMi->execute([':id' => $miId]);
        $mi = $stmtMi->fetch();

        if (!$mi || $mi['status'] !== 'issued') {
            throw new Exception('Data pengeluaran bahan tidak valid atau sudah dibatalkan.');
        }

        $mrId = (int)($mi['material_requisition_id'] ?? 0);
        $mrPreviousStatus = $mi['material_requisition_previous_status'] ?? null;
        if ($mrId > 0) {
            // Match the MR issue handler: lock the MR before the production order or stock.
            $stmtMr = $db->prepare("SELECT status, production_order_id, warehouse_id FROM material_requisitions WHERE id = ? FOR UPDATE");
            $stmtMr->execute([$mrId]);
            $mr = $stmtMr->fetch(PDO::FETCH_ASSOC);
            if (!$mr || $mr['status'] !== 'issued' || !in_array($mrPreviousStatus, ['submitted', 'approved'], true)
                || (int)$mr['production_order_id'] !== (int)$mi['production_order_id']
                || (int)$mr['warehouse_id'] !== (int)$mi['warehouse_id']) {
                throw new Exception('Permintaan bahan terkait tidak sesuai dengan bukti pengeluaran.');
            }
        }

        $stmtLockOrder = $db->prepare("SELECT id FROM production_orders WHERE id = ? FOR UPDATE");
        $stmtLockOrder->execute([$mi['production_order_id']]);
        $stmtLockOrder->fetchColumn();

        $stmtItems = $db->prepare("SELECT * FROM material_issue_items WHERE material_issue_id = :id ORDER BY item_id, id");
        $stmtItems->execute([':id' => $miId]);
        $items = $stmtItems->fetchAll();

        if ($mrId > 0) {
            $stmtOtherIssue = $db->prepare("SELECT id FROM material_issues WHERE material_requisition_id = ? AND status = 'issued' AND id <> ? LIMIT 1");
            $stmtOtherIssue->execute([$mrId, $miId]);
            if ($stmtOtherIssue->fetchColumn()) {
                throw new Exception('Permintaan bahan terkait memiliki bukti pengeluaran aktif lainnya.');
            }

            $stmtMrItems = $db->prepare("SELECT item_id, qty_requested, qty_issued FROM material_requisition_items WHERE material_requisition_id = ? ORDER BY item_id, id FOR UPDATE");
            $stmtMrItems->execute([$mrId]);
            $issuedByItem = [];
            foreach ($stmtMrItems->fetchAll(PDO::FETCH_ASSOC) as $mrItem) {
                $units = (int)round((float)$mrItem['qty_issued'] * 10000);
                if ($units <= 0 || $units !== (int)round((float)$mrItem['qty_requested'] * 10000)) {
                    throw new Exception('Kuantitas permintaan bahan terkait telah berubah.');
                }
                $itemId = (int)$mrItem['item_id'];
                $issuedByItem[$itemId] = ($issuedByItem[$itemId] ?? 0) + $units;
            }
            $restoreByItem = [];
            foreach ($items as $item) {
                $itemId = (int)$item['item_id'];
                $restoreByItem[$itemId] = ($restoreByItem[$itemId] ?? 0) + (int)round((float)$item['qty'] * 10000);
            }
            if (!$issuedByItem || $issuedByItem != $restoreByItem) {
                throw new Exception('Kuantitas permintaan bahan terkait tidak sesuai dengan bukti pengeluaran.');
            }
        }

        $whId = (int)$mi['warehouse_id'];
        foreach (array_unique(array_column($items, 'item_id')) as $itemId) {
            InventoryService::getBalanceForUpdate((int)$itemId, $whId, $db);
        }

        $stmtUpdPm = $db->prepare("UPDATE production_materials SET qty_actual = GREATEST(0, qty_actual - :qty) WHERE id = :pm_id");

        foreach ($items as $item) {
            $qty = (float)$item['qty'];
            $batchId = $item['product_batch_id'] === null ? null : (int)$item['product_batch_id'];
            $lotNote = $batchId === null ? '' : ' / ' . $item['lot_batch'];
            InventoryService::addStock(
                $item['item_id'],
                $whId,
                $qty,
                'material_issue_cancel',
                $miId,
                $mi['issue_number'],
                "Pembatalan pengeluaran bahan ({$mi['issue_number']}{$lotNote}): {$cancelReason}",
                $user['id'],
                $db
            );
            InventoryService::applyMaterialLot($db, $batchId, $qty);

            if (!empty($item['production_material_id'])) {
                $stmtUpdPm->execute([':qty' => $item['qty'], ':pm_id' => $item['production_material_id']]);
            }
        }

        if ($mrId > 0) {
            $db->prepare("UPDATE material_requisition_items SET qty_issued = 0 WHERE material_requisition_id = ?")
                ->execute([$mrId]);
            $db->prepare("UPDATE material_requisitions SET status = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$mrPreviousStatus, $mrId]);
        }

        JournalService::reverseEntryByRef('material_issue', $miId, "Pembalik pengeluaran bahan {$mi['issue_number']}: {$cancelReason}", $user['id'], $db);

        $db->prepare("
            UPDATE material_issues 
            SET status = 'cancelled', notes = CONCAT_WS(' | Batal: ', notes, :reason), updated_at = NOW(), updated_by = :uid 
            WHERE id = :id
        ")->execute([':reason' => $cancelReason, ':uid' => $user['id'], ':id' => $miId]);

        logAudit($user['id'], 'cancel', 'material_issues', $miId, ['status' => 'issued'], ['status' => 'cancelled', 'reason' => $cancelReason]);

        $db->commit();
        setFlash('success', "Bukti Pengeluaran Bahan {$mi['issue_number']} berhasil dibatalkan dan seluruh stok telah dikembalikan ke gudang.");
        header('Location: index.php?page=production/material_issues&tab=history');
        exit;
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        setFlash('error', 'Gagal membatalkan pengeluaran bahan: ' . $e->getMessage());
        header('Location: index.php?page=production/material_issues&tab=history');
        exit;
    }
}

// Fetch Riwayat Material Issues (with Smart Search & Filter)
$miSearch = trim($_GET['q'] ?? '');
$miStatus = trim($_GET['status'] ?? '');
$miWh     = (int)($_GET['wh_id'] ?? 0);

$miWhere = ['1=1'];
$miParams = [];
if ($miSearch !== '') {
    $miWhere[] = '(mi.issue_number LIKE :q1 OR pdo.po_number LIKE :q2 OR i.name LIKE :q3 OR u.full_name LIKE :q4)';
    $miParams[':q1'] = "%{$miSearch}%";
    $miParams[':q2'] = "%{$miSearch}%";
    $miParams[':q3'] = "%{$miSearch}%";
    $miParams[':q4'] = "%{$miSearch}%";
}
if ($miStatus !== '') {
    $miWhere[] = 'mi.status = :status';
    $miParams[':status'] = $miStatus;
}
if ($miWh > 0) {
    $miWhere[] = 'mi.warehouse_id = :wh_id';
    $miParams[':wh_id'] = $miWh;
}
$miWhereSql = implode(' AND ', $miWhere);

$stmtIssues = $db->prepare("
    SELECT mi.*, pdo.po_number, i.name AS product_name, w.name AS warehouse_name, u.full_name AS issuer_name
    FROM material_issues mi
    JOIN production_orders pdo ON mi.production_order_id = pdo.id
    JOIN items i ON pdo.product_item_id = i.id
    JOIN warehouses w ON mi.warehouse_id = w.id
    LEFT JOIN users u ON mi.created_by = u.id
    WHERE {$miWhereSql}
    ORDER BY mi.id DESC
    LIMIT 50
");
$stmtIssues->execute($miParams);
$issues = $stmtIssues->fetchAll();

$miWarehouses = $db->query("SELECT id, name FROM warehouses WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

$issueItemsMap = [];
if (!empty($issues)) {
    $miIds = array_column($issues, 'id');
    $inClause = implode(',', array_map('intval', $miIds));
    $stmtAllItems = $db->query("
        SELECT mii.*, i.name AS item_name, i.code AS item_code, u.name AS unit_name
        FROM material_issue_items mii
        JOIN items i ON mii.item_id = i.id
        LEFT JOIN units u ON i.unit_id = u.id
        WHERE mii.material_issue_id IN ({$inClause})
    ");
    while ($row = $stmtAllItems->fetch()) {
        $issueItemsMap[$row['material_issue_id']][] = $row;
    }
}

require_once __DIR__ . '/../../includes/document_pdf.php';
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
.tab-nav-item:hover {
    color: #EE2726;
}
.tab-nav-item.active {
    color: #EE2726;
    border-bottom-color: #EE2726;
}
.po-info-panel {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 16px 20px;
    margin-bottom: 20px;
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
}
@media (max-width: 768px) {
    .po-info-panel { grid-template-columns: repeat(2, 1fr); }
}
.panel-label {
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    color: #64748b;
    margin-bottom: 4px;
}
.panel-val {
    font-size: 14px;
    font-weight: 700;
    color: #0f172a;
}
</style>

<!-- Header & Breadcrumbs -->
<div class="page-header" style="margin-bottom: 18px;">
    <div>
        <div style="font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">
            <span>Produksi</span> &nbsp;/&nbsp; 
            <span>Material Movement</span> &nbsp;/&nbsp; 
            <span style="color: #EE2726;">Pengeluaran &amp; Penerimaan Bahan</span>
        </div>
        <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
            Pengeluaran &amp; Penerimaan Bahan Baku
        </h1>
        <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
            Kelola mutasi bahan baku dari gudang ke lantai produksi dan bukti serah terima material (Material Issue Slip)
        </div>
    </div>
    <div class="page-actions" style="display: flex; gap: 8px;">
        <a href="index.php?page=production/orders" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
            &laquo; Kembali ke SPK
        </a>
        <?php if ($activeTab === 'issue'): ?>
            <button type="button" id="btn-focus-issue-form" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-size: 13px; font-weight: 700;">
                + Buat Pengeluaran Bahan
            </button>
        <?php else: ?>
            <a href="index.php?page=production/material_issues&tab=issue&open_form=1" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-size: 13px; font-weight: 700;">
                + Buat Pengeluaran Bahan
            </a>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger" style="border-radius: 8px; margin-bottom: 20px;">
        <strong>Perhatian:</strong>
        <ul style="margin-left: 20px; margin-top: 4px; font-size: 13px;">
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<!-- Tab Navigation Bar -->
<div class="tab-nav-container">
    <a href="index.php?page=production/material_issues&tab=issue" class="tab-nav-item <?= $activeTab === 'issue' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
        Pengeluaran Bahan (Material Issue)
    </a>
    <a href="index.php?page=production/material_issues&tab=history" class="tab-nav-item <?= $activeTab === 'history' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
        Riwayat Mutasi &amp; Bukti Bon
        <span style="font-size: 11px; background: #e2e8f0; color: #334155; padding: 2px 7px; border-radius: 9999px;">
            <?= count($issues) ?>
        </span>
    </a>
    <a href="index.php?page=production/material_issues&tab=return" class="tab-nav-item <?= $activeTab === 'return' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6"/></svg>
        Pengembalian Sisa Bahan (Material Return)
    </a>
</div>

<!-- ============================================== -->
<!-- TAB 1: FORMULIR PENGELUARAN BAHAN              -->
<!-- ============================================== -->
<?php if ($activeTab === 'issue'): ?>
    
    <!-- Pilih Production Order -->
    <div id="section-material-issue-form" class="card" style="margin-bottom: 20px;">
        <div class="card-header" style="background: #f8fafc; padding: 12px 18px;">
            <span class="card-title" style="font-size: 13.5px; font-weight: 700; color: #1e293b;">
                Langkah 1: Pilih Perintah Produksi (SPK) yang Memerlukan Bahan
            </span>
        </div>
        <div class="card-body" style="padding: 16px 18px;">
            <form action="index.php" method="GET" style="display: flex; gap: 12px; align-items: center; margin: 0;">
                <input type="hidden" name="page" value="production/material_issues">
                <input type="hidden" name="tab" value="issue">
                <div style="flex: 1;">
                    <select id="select-pdo-issue" name="pdo_id" class="form-control" style="font-size: 13.5px; font-weight: 600;" onchange="this.form.submit()">
                        <option value="">-- Pilih SPK yang Membutuhkan Bahan Baku --</option>
                        <?php foreach ($openOrders as $oo): ?>
                            <option value="<?= $oo['id'] ?>" <?= ($selectedPdo && $selectedPdo['id'] == $oo['id']) ? 'selected' : '' ?>>
                                <?= e($oo['po_number']) ?> &bull; <?= e($oo['product_name']) ?> (Target: <?= number_format($oo['target_qty']) ?>) &bull; [Status: <?= strtoupper($oo['status']) ?>]
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
                    Muat Resep Bahan
                </button>
            </form>
        </div>
    </div>

    <?php if ($selectedPdo): ?>
        
        <!-- Panel Detail SPK Terpilih -->
        <div class="po-info-panel">
            <div>
                <div class="panel-label">No. Perintah Produksi</div>
                <div class="panel-val" style="color: #EE2726;"><?= e($selectedPdo['po_number']) ?></div>
            </div>
            <div>
                <div class="panel-label">Produk Jadi / Resep BOM</div>
                <div class="panel-val"><?= e($selectedPdo['product_name']) ?></div>
                <div style="font-size: 11px; color: #64748b;"><?= e($selectedPdo['bom_code']) ?> &bull; Target: <?= number_format($selectedPdo['target_qty']) ?> <?= e($selectedPdo['unit_name']) ?></div>
            </div>
            <div>
                <div class="panel-label">Gudang Asal Bahan</div>
                <div class="panel-val"><?= e($selectedPdo['wh_name']) ?></div>
                <div style="font-size: 11px; color: #64748b;">Lokasi Bahan Baku Utama</div>
            </div>
            <div>
                <div class="panel-label">Status &amp; Planner</div>
                <div class="panel-val"><?= strtoupper($selectedPdo['status']) ?></div>
                <div style="font-size: 11px; color: #64748b;"><?= e($selectedPdo['planner_name'] ?? 'PPIC Team') ?></div>
            </div>
        </div>

        <?php if (!empty($shortageItems)): ?>
            <div class="alert alert-warning" style="border-radius: 8px; margin-bottom: 18px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; background: #fffbeb; border: 1px solid #fde68a; padding: 14px 18px;">
                <div>
                    <strong style="color: #92400e;">Stok Bahan Baku Tidak Mencukupi di <?= e($selectedPdo['wh_name']) ?>:</strong>
                    <ul style="margin: 4px 0 0 18px; font-size: 12.5px; color: #78350f;">
                        <?php foreach ($shortageItems as $si): ?>
                            <li><?= e($si['item_name']) ?> (<?= e($si['item_code']) ?>): kurang <strong><?= formatNumber($si['short_qty'], 2) ?> <?= e($si['unit_name']) ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <div style="display: flex; gap: 8px; align-items: center;">
                    <?php if (hasRole(['admin', 'Administrator', 'manager', 'manajer', 'Supervisor/Manajer', 'Supervisor / Manajer', 'gudang', 'Petugas Gudang', 'purchasing', 'pembelian', 'Petugas Pembelian'])): ?>
                        <a href="index.php?page=expenditure_procurement/pr_create" class="btn btn-sm btn-primary" style="background: #d97706; border-color: #d97706; font-weight: 700;">
                            + Ajukan Pembelian (PR)
                        </a>
                    <?php endif; ?>
                    <?php if ($selectedPdo['status'] === 'approved'): ?>
                        <form action="index.php?page=production/material_issues&tab=issue&pdo_id=<?= $selectedPdo['id'] ?>" method="POST" style="margin: 0;">
                            <?= csrfField() ?>
                            <button type="submit" name="mark_waiting_material" value="1" class="btn btn-sm btn-secondary" style="font-weight: 600;">
                                Tandai Menunggu Bahan
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if (empty($plannedMaterials)): ?>
            <div class="alert alert-info" style="border-radius: 8px; margin-bottom: 18px; background: #eff6ff; border: 1px solid #bfdbfe; padding: 14px 18px; color: #1e40af; font-size: 13px;">
                <strong>SPK Historis Tanpa Rincian Bahan Baku:</strong> SPK <strong><?= e($selectedPdo['po_number']) ?></strong> belum memiliki daftar kebutuhan bahan pada tabel <code>production_materials</code>. Silakan tambahkan baris bahan baku di bawah ini sebelum memproses pengeluaran stok.
            </div>
        <?php endif; ?>

        <!-- Form Pengeluaran Bahan -->
        <form id="form-material-issue" action="index.php?page=production/material_issues&tab=issue&pdo_id=<?= $selectedPdo['id'] ?>" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="production_order_id" value="<?= $selectedPdo['id'] ?>">

            <div id="card-material-issue-items" class="card" style="border-radius: 10px; overflow: hidden; margin-bottom: 24px;">
                <div class="card-header" style="background: #f8fafc; padding: 14px 18px; display: flex; justify-content: space-between; align-items: center;">
                    <span class="card-title" style="font-size: 14px; font-weight: 700; color: #1e293b;">
                        Daftar Rincian Bahan Baku yang Dikeluarkan (Material Issue Slip)
                    </span>
                    <span style="font-size: 12px; color: #64748b;">
                        Otorisasi: Petugas Gudang &amp; Operator Produksi
                    </span>
                </div>
                
                <div class="card-body" style="padding: 18px;">
                    <div class="form-row">
                        <div class="col-md-4">
                            <div class="form-group">
                                <label class="form-label required" style="font-size: 12px; font-weight: 600;">Tanggal Pengeluaran Bahan</label>
                                <input type="date" name="issue_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                            </div>
                        </div>
                        <div class="col-md-8">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Catatan / Serah Terima Gudang</label>
                                <input type="text" name="notes" class="form-control" placeholder="Contoh: Diserahkan ke Supervisor Lini Biskuit 1 untuk batch pagi" value="Pengeluaran bahan baku tahap 1 - Diserahkan ke lantai produksi">
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table" style="font-size: 13px;">
                            <thead>
                                <tr style="background: #f8fafc;">
                                    <th style="padding: 10px 12px;">Kode &amp; Bahan Baku</th>
                                    <th class="text-right" style="padding: 10px 12px;">Kebutuhan BOM</th>
                                    <th class="text-right" style="padding: 10px 12px;">Telah Dikeluarkan</th>
                                    <th class="text-right" style="padding: 10px 12px;">Sisa Diperlukan</th>
                                    <th class="text-right" style="padding: 10px 12px;">Stok Layak Pakai</th>
                                    <th style="padding: 10px 12px; width: 170px;">Lot / Batch FEFO</th>
                                    <th class="text-right" style="padding: 10px 12px; width: 160px; color: #EE2726;">Dikeluarkan Sekarang</th>
                                </tr>
                            </thead>
                            <tbody id="mi-items-tbody">
                                <?php if (empty($plannedMaterials)): ?>
                                    <tr class="mi-dynamic-row">
                                        <td style="padding: 10px 12px;">
                                            <input type="hidden" name="pm_id[]" value="0">
                                            <select name="item_id[]" class="form-control mi-item-select" style="font-size: 12.5px;" onchange="updateMiRowStock(this)" required>
                                                <option value="">-- Pilih Bahan Baku --</option>
                                                <?php foreach ($rawMaterialItems as $rm): ?>
                                                    <option value="<?= $rm['id'] ?>" data-stock="<?= (float)$rm['stock_available'] ?>" data-unit="<?= e($rm['unit_name']) ?>">
                                                        <?= e($rm['code']) ?> - <?= e($rm['name']) ?> (Stok: <?= formatNumber($rm['stock_available'], 2) ?> <?= e($rm['unit_name']) ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td class="text-right" style="padding: 10px 12px; color: #64748b;">-</td>
                                        <td class="text-right" style="padding: 10px 12px; color: #64748b;">0.00</td>
                                        <td class="text-right" style="padding: 10px 12px; color: #64748b;">-</td>
                                        <td class="text-right mi-stock-cell" style="padding: 10px 12px; font-weight: 600;">0.00</td>
                                        <td style="padding: 10px 12px;">
                                            <input type="text" name="lot_batch[]" class="form-control" style="font-size: 12px;" placeholder="Otomatis (FEFO)">
                                        </td>
                                        <td style="padding: 10px 12px;">
                                            <input type="text" name="qty_issue[]" class="form-control text-right" style="font-weight: 700; font-size: 13.5px; color: #0f172a;" value="0" placeholder="0.00">
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($plannedMaterials as $idx => $pm): 
                                        $neededRemaining = max(0, (float)$pm['qty_planned'] - (float)$pm['qty_actual']);
                                        $isSufficient = (float)$pm['stock_available'] >= $neededRemaining;
                                    ?>
                                        <tr>
                                            <td style="padding: 10px 12px;">
                                                <div style="font-weight: 700; color: #1e293b;"><?= e($pm['item_name']) ?></div>
                                                <div style="font-size: 11px; color: #64748b;"><?= e($pm['item_code']) ?> &bull; Satuan: <?= e($pm['unit_name']) ?></div>
                                                <input type="hidden" name="pm_id[]" value="<?= $pm['id'] ?>">
                                                <input type="hidden" name="item_id[]" value="<?= $pm['item_id'] ?>">
                                            </td>
                                            <td class="text-right" style="padding: 10px 12px; font-weight: 600;">
                                                <?= formatNumber($pm['qty_planned'], 2) ?>
                                            </td>
                                            <td class="text-right" style="padding: 10px 12px; color: #64748b;">
                                                <?= formatNumber($pm['qty_actual'], 2) ?>
                                            </td>
                                            <td class="text-right" style="padding: 10px 12px; font-weight: 700; color: #0f172a;">
                                                <?= formatNumber($neededRemaining, 2) ?>
                                            </td>
                                            <td class="text-right" style="padding: 10px 12px; font-weight: 600; color: <?= $isSufficient ? '#16a34a' : '#dc2626' ?>;">
                                                <?= formatNumber($pm['stock_available'], 2) ?>
                                            </td>
                                            <td style="padding: 10px 12px;">
                                                <input type="text" name="lot_batch[]" class="form-control" style="font-size: 12px;" placeholder="Otomatis (FEFO)">
                                            </td>
                                            <td style="padding: 10px 12px;">
                                                <input type="text" name="qty_issue[]" class="form-control text-right" style="font-weight: 700; font-size: 13.5px; color: #0f172a;" value="<?= formatNumber($neededRemaining, $neededRemaining > 0 && !InventoryService::validMaterialQuantity($neededRemaining) ? 4 : 2) ?>">
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (empty($plannedMaterials)): ?>
                        <div style="margin-top: 10px; display: flex; justify-content: space-between; align-items: center;">
                            <button type="button" class="btn btn-sm btn-secondary" onclick="addMiDynamicRow()">+ Tambah Baris Bahan Baku</button>
                            <?php if (hasRole(['admin', 'Administrator', 'manager', 'manajer', 'Supervisor/Manajer', 'Supervisor / Manajer', 'gudang', 'Petugas Gudang', 'purchasing', 'pembelian', 'Petugas Pembelian'])): ?>
                                <a href="index.php?page=expenditure_procurement/pr_create" class="btn btn-sm btn-outline-primary" style="font-weight: 600;">Stok Kurang? Ajukan PR ke Pengadaan &rarr;</a>
                            <?php endif; ?>
                        </div>
                        <script>
                        function updateMiRowStock(sel) {
                            const opt = sel.options[sel.selectedIndex];
                            const stock = parseFloat(opt.getAttribute('data-stock') || '0');
                            const unit = opt.getAttribute('data-unit') || '';
                            const cell = sel.closest('tr').querySelector('.mi-stock-cell');
                            if (cell) {
                                cell.textContent = stock.toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + (unit ? ' ' + unit : '');
                                cell.style.color = stock > 0 ? '#16a34a' : '#dc2626';
                            }
                        }
                        function addMiDynamicRow() {
                            const tbody = document.getElementById('mi-items-tbody');
                            const first = tbody.querySelector('.mi-dynamic-row');
                            if (!first) return;
                            const clone = first.cloneNode(true);
                            clone.querySelector('select').selectedIndex = 0;
                            clone.querySelector('.mi-stock-cell').textContent = '0.00';
                            clone.querySelector('.mi-stock-cell').style.color = '#64748b';
                            clone.querySelector('input[name="qty_issue[]"]').value = '0';
                            clone.querySelector('input[name="lot_batch[]"]').value = '';
                            tbody.appendChild(clone);
                        }
                        </script>
                    <?php endif; ?>
                </div>

                <div class="card-footer" style="background: #f8fafc; padding: 14px 18px; display: flex; justify-content: space-between; align-items: center;">
                    <div style="font-size: 12px; color: #64748b;">
                        * Pemotongan stok gudang dan pencatatan saldo WIP akan dilakukan secara otomatis dan berimbang.
                    </div>
                    <div style="display: flex; gap: 8px;">
                        <button type="submit" name="submit_material_issue" value="1" class="btn btn-primary"
                                data-confirm="Apakah Anda yakin akan memproses pengeluaran bahan baku ini? Stok gudang akan dipotong secara atomik, saldo WIP bertambah, dan jurnal akuntansi akan dicatat."
                                data-confirm-title="Konfirmasi Pengeluaran Bahan"
                                data-confirm-object="SPK: <?= e($selectedPdo['po_number']) ?> — <?= e($selectedPdo['product_name']) ?>"
                                data-confirm-variant="primary"
                                data-confirm-btn="Ya, Proses &amp; Potong Stok"
                                style="background: #EE2726; border-color: #EE2726; font-weight: 700; padding: 10px 22px; font-size: 13.5px; display: flex; align-items: center; gap: 6px;">
                            <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            Proses Pengeluaran &amp; Potong Stok
                        </button>
                    </div>
                </div>
            </div>
        </form>

    <?php endif; ?>

<!-- ============================================== -->
<!-- TAB 2: RIWAYAT BUKTI PENGELUARAN (SLIPS)       -->
<!-- ============================================== -->
<?php elseif ($activeTab === 'history'): ?>

    <form action="index.php" method="GET" class="filter-bar sia-filter-bar" style="margin-bottom: 16px;">
        <input type="hidden" name="page" value="production/material_issues">
        <input type="hidden" name="tab" value="history">
        <div class="filter-group">
            <input type="text" name="q" value="<?= e($miSearch) ?>" placeholder="Cari No. MI, SPK, produk, petugas..." style="min-width: 240px;">
        </div>
        <div class="filter-group">
            <select name="status" onchange="this.form.submit()">
                <option value="">-- Semua Status --</option>
                <option value="issued" <?= $miStatus === 'issued' ? 'selected' : '' ?>>Dikeluarkan (Issued)</option>
                <option value="cancelled" <?= $miStatus === 'cancelled' ? 'selected' : '' ?>>Dibatalkan (Cancelled)</option>
            </select>
        </div>
        <div class="filter-group">
            <select name="wh_id" onchange="this.form.submit()">
                <option value="">-- Semua Gudang Asal --</option>
                <?php foreach ($miWarehouses as $wh): ?>
                    <option value="<?= $wh['id'] ?>" <?= $miWh === (int)$wh['id'] ? 'selected' : '' ?>><?= e($wh['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
        <?php if ($miSearch !== '' || $miStatus !== '' || $miWh > 0): ?>
            <a href="index.php?page=production/material_issues&tab=history" class="btn btn-sm btn-secondary">Reset</a>
        <?php endif; ?>
    </form>

    <div class="card" style="border-radius: 10px; overflow: hidden;">
        <div class="card-header" style="background: #f8fafc; padding: 14px 18px; display: flex; justify-content: space-between; align-items: center;">
            <span class="card-title" style="font-size: 14px; font-weight: 700; color: #1e293b;">
                Riwayat Dokumen Bukti Pengeluaran Bahan (Material Issue Slips)
            </span>
            <span style="font-size: 12px; color: #64748b;">Total: <strong><?= count($issues) ?></strong> Dokumen Diterbitkan</span>
        </div>
        
        <div class="table-responsive">
            <table class="table table-striped" style="font-size: 13px;">
                <thead>
                    <tr>
                        <th style="padding: 12px 14px;">No. Dokumen (MI)</th>
                        <th style="padding: 12px 14px;">Tanggal</th>
                        <th style="padding: 12px 14px;">Perintah Produksi</th>
                        <th style="padding: 12px 14px;">Produk Jadi</th>
                        <th style="padding: 12px 14px;">Gudang Asal</th>
                        <th style="padding: 12px 14px;">Petugas Pengeluar</th>
                        <th class="text-center" style="padding: 12px 14px;">Status</th>
                        <th class="text-center" style="padding: 12px 14px;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($issues)): ?>
                        <tr><td colspan="8" class="text-center text-muted" style="padding: 24px;">Belum ada dokumen pengeluaran bahan yang dicatat.</td></tr>
                    <?php else: ?>
                        <?php foreach ($issues as $mi): ?>
                            <tr>
                                <td style="padding: 12px 14px; font-weight: 700; color: #0f172a;"><?= e($mi['issue_number']) ?></td>
                                <td style="padding: 12px 14px;"><?= formatDate($mi['issue_date']) ?></td>
                                <td style="padding: 12px 14px;"><a href="index.php?page=production/order_detail&id=<?= $mi['production_order_id'] ?>" style="color: #EE2726; font-weight: 700; text-decoration: none;"><?= e($mi['po_number']) ?></a></td>
                                <td style="padding: 12px 14px;"><?= e($mi['product_name']) ?></td>
                                <td style="padding: 12px 14px;"><?= e($mi['warehouse_name']) ?></td>
                                <td style="padding: 12px 14px;"><?= e($mi['issuer_name'] ?: 'Petugas Gudang') ?></td>
                                <td class="text-center" style="padding: 12px 14px;">
                                    <?php if ($mi['status'] === 'issued'): ?>
                                        <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">Dikeluarkan</span>
                                    <?php else: ?>
                                        <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">Dibatalkan</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center" style="white-space:nowrap; padding: 12px 14px;">
                                    <button type="button" class="btn btn-sm btn-secondary btn-detail-mi" 
                                        data-id="<?= $mi['id'] ?>"
                                        data-num="<?= e($mi['issue_number']) ?>"
                                        data-date="<?= formatDate($mi['issue_date']) ?>"
                                        data-po="<?= e($mi['po_number']) ?>"
                                        data-prod="<?= e($mi['product_name']) ?>"
                                        data-wh="<?= e($mi['warehouse_name']) ?>"
                                        data-issuer="<?= e($mi['issuer_name'] ?: 'Petugas Gudang') ?>"
                                        data-notes="<?= e($mi['notes'] ?: '-') ?>"
                                        data-status="<?= e($mi['status']) ?>"
                                        data-items='<?= json_encode($issueItemsMap[$mi['id']] ?? [], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>'
                                        style="font-size: 11px; padding: 3px 8px;">
                                        Lihat Rincian
                                    </button>
                                    <?= docPdfButton('material_issue', (int)$mi['id'], 'PDF A4', 'btn btn-sm btn-outline-secondary') ?>
                                    <?php if ($mi['status'] === 'issued'): ?>
                                        <button type="button" class="btn btn-sm btn-danger btn-cancel-mi"
                                            data-id="<?= $mi['id'] ?>"
                                            data-num="<?= e($mi['issue_number']) ?>"
                                            style="font-size: 11px; padding: 3px 8px;">
                                            Batal
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<!-- ============================================== -->
<!-- TAB 3: PENGEMBALIAN SISA BAHAN (RETURN)        -->
<!-- ============================================== -->
<?php elseif ($activeTab === 'return'): ?>

    <div class="card" style="border-radius: 10px; overflow: hidden;">
        <div class="card-header" style="background: #f8fafc; padding: 14px 18px;">
            <span class="card-title" style="font-size: 14px; font-weight: 700; color: #1e293b;">
                Pengembalian Sisa Bahan Baku ke Gudang (Material Return)
            </span>
        </div>
        <div class="card-body" style="padding: 24px; text-align: center;">
            <div style="max-width: 520px; margin: 0 auto;">
                <div style="width: 56px; height: 56px; background: #eff6ff; color: #2563eb; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px auto;">
                    <svg width="28" height="28" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6"/></svg>
                </div>
                <h3 style="font-size: 16px; font-weight: 700; color: #0f172a; margin-bottom: 8px;">Pengembalian Bahan Sisa Produksi</h3>
                <p style="font-size: 13px; color: #64748b; line-height: 1.6; margin-bottom: 20px;">
                    Material sisa dari batch produksi yang telah selesai dapat dikembalikan ke gudang penyimpanan bahan baku dengan verifikasi tim QC dan tim Gudang.
                </p>
                <a href="index.php?page=production/orders" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700; font-size: 13px; padding: 8px 18px;">
                    Pilih SPK untuk Pengembalian Sisa &rarr;
                </a>
            </div>
        </div>
    </div>

<?php endif; ?>

<!-- MODAL DETAIL MATERIAL ISSUE -->
<div class="modal-backdrop" id="modalDetailMi" tabindex="-1" role="dialog" style="display:none; z-index:9990;">
    <div class="modal-dialog" role="document" style="max-width: 650px;">
        <div class="modal-content" style="border-radius: 10px; overflow: hidden;">
            <div class="modal-header" style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 14px 18px; display: flex; justify-content: space-between; align-items: center;">
                <h5 class="modal-title" style="font-size: 15px; font-weight: 700; margin: 0; color: #0f172a;">
                    Bukti Bon Pengeluaran: <span id="detailNum" style="color: #EE2726;"></span>
                </h5>
                <button type="button" class="modal-close" data-modal-close aria-label="Tutup">&times;</button>
            </div>
            <div class="modal-body" style="padding: 18px;">
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; font-size: 13px; margin-bottom: 16px; background: #f8fafc; padding: 12px; border-radius: 6px;">
                    <div><strong>Perintah Produksi:</strong> <span id="detailPo"></span></div>
                    <div><strong>Tanggal:</strong> <span id="detailDate"></span></div>
                    <div><strong>Produk Jadi:</strong> <span id="detailProd"></span></div>
                    <div><strong>Gudang Asal:</strong> <span id="detailWh"></span></div>
                    <div><strong>Petugas Pengeluar:</strong> <span id="detailIssuer"></span></div>
                    <div><strong>Catatan:</strong> <span id="detailNotes"></span></div>
                </div>

                <div class="table-responsive">
                    <table class="table" style="font-size: 12.5px; margin-bottom: 0;">
                        <thead>
                            <tr style="background: #f1f5f9;">
                                <th>Kode &amp; Bahan Baku</th>
                                <th>No. Lot / Batch</th>
                                <th class="text-right">Kuantitas Dikeluarkan</th>
                            </tr>
                        </thead>
                        <tbody id="detailItemsBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer" style="background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 12px 18px; display: flex; justify-content: space-between;">
                <a class="btn btn-secondary" id="detailMiPdfLink" href="#" target="_blank" rel="noopener" style="font-size:12px;">Cetak Bon A4</a>
                <button type="button" class="btn btn-secondary" data-modal-close style="font-size: 12px;">Tutup</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL CANCEL MATERIAL ISSUE -->
<div class="modal-backdrop" id="modalCancelMi" tabindex="-1" role="dialog" style="display:none; z-index:9990;">
    <div class="modal-dialog modal-sm" role="document" style="max-width: 440px;">
        <div class="modal-content" style="border-radius: 10px; overflow: hidden;">
            <div class="modal-header" style="background: #fef2f2; border-bottom: 1px solid #fecaca; padding: 14px 18px;">
                <h5 class="modal-title" style="font-size: 15px; font-weight: 700; margin: 0; color: #991b1b;">Konfirmasi Pembatalan Bon</h5>
                <button type="button" class="modal-close" data-modal-close aria-label="Tutup">&times;</button>
            </div>
            <form action="index.php?page=production/material_issues" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action_cancel_issue" value="1">
                <input type="hidden" name="material_issue_id" id="cancelMiId">
                <div class="modal-body" style="padding: 18px;">
                    <p style="font-size: 13.5px; color: #334155; margin-bottom: 12px;">
                        Apakah Anda yakin ingin membatalkan bukti pengeluaran <strong id="cancelMiNum"></strong>? Seluruh bahan akan dikembalikan ke stok gudang secara otomatis.
                    </p>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label class="form-label required">Alasan Pembatalan</label>
                        <input type="text" name="cancel_reason" class="form-control" placeholder="Contoh: Kesalahan input kuantitas adonan" required>
                    </div>
                </div>
                <div class="modal-footer" style="background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 12px 18px;">
                    <button type="button" class="btn btn-secondary" data-modal-close>Tutup</button>
                    <button type="submit" class="btn btn-danger" style="font-weight: 700;">Batalkan &amp; Restock Bahan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function focusMaterialIssueForm(showNotice) {
    var section = document.getElementById('section-material-issue-form');
    var formCard = document.getElementById('card-material-issue-items');
    var target = formCard || section;
    if (section) {
        section.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    if (target) {
        target.classList.remove('sia-highlight-pulse');
        void target.offsetWidth;
        target.classList.add('sia-highlight-pulse');
    }
    var spkSel = document.getElementById('select-pdo-issue');
    if (spkSel && !spkSel.value) {
        spkSel.focus();
    } else if (formCard) {
        var firstQty = formCard.querySelector('input[name="qty_issue[]"], input[name="issue_date"]');
        if (firstQty) firstQty.focus();
    }
    if (showNotice && typeof window.siaToast === 'function') {
        window.siaToast('info', 'Formulir Pengeluaran Bahan siap diisi. Periksa SPK, batch/lot, dan kuantitas bahan.');
    }
}

document.addEventListener('DOMContentLoaded', function() {
    var openBtn = document.getElementById('btn-focus-issue-form');
    if (openBtn) {
        openBtn.addEventListener('click', function() {
            focusMaterialIssueForm(true);
        });
    }

    if (window.location.search.indexOf('open_form=1') !== -1) {
        setTimeout(function() { focusMaterialIssueForm(true); }, 150);
    }

    document.querySelectorAll('.btn-detail-mi').forEach(function(btn) {
        btn.addEventListener('click', function() {
            document.getElementById('detailNum').textContent = this.dataset.num;
            var pdfLink = document.getElementById('detailMiPdfLink');
            if (pdfLink) pdfLink.href = 'index.php?page=documents/pdf&type=material_issue&id=' + encodeURIComponent(this.dataset.id);
            document.getElementById('detailPo').textContent = this.dataset.po;
            document.getElementById('detailDate').textContent = this.dataset.date;
            document.getElementById('detailProd').textContent = this.dataset.prod;
            document.getElementById('detailWh').textContent = this.dataset.wh;
            document.getElementById('detailIssuer').textContent = this.dataset.issuer;
            document.getElementById('detailNotes').textContent = this.dataset.notes;

            var items = [];
            try {
                items = JSON.parse(this.dataset.items || '[]');
            } catch(e) {}

            var tbody = document.getElementById('detailItemsBody');
            tbody.innerHTML = '';
            if (items.length === 0) {
                tbody.innerHTML = '<tr><td colspan="3" class="text-center text-muted" style="padding:12px;">Tidak ada item bahan rincian.</td></tr>';
            } else {
                items.forEach(function(it) {
                    var tr = document.createElement('tr');
                    tr.innerHTML = '<td style="padding:8px 10px;"><strong></strong><br><span style="font-size:11px;color:#64748b;"></span></td>' +
                                   '<td style="padding:8px 10px;"></td>' +
                                   '<td class="text-right" style="padding:8px 10px; font-weight:700;"></td>';
                    tr.querySelector('strong').textContent = it.item_name;
                    tr.querySelector('span').textContent = it.item_code;
                    tr.cells[1].textContent = it.lot_batch || '-';
                    tr.cells[2].textContent = Number(it.qty).toLocaleString('id-ID') + ' ' + (it.unit_name || '');
                    tbody.appendChild(tr);
                });
            }

            if (typeof window.openModal === 'function') {
                window.openModal('modalDetailMi');
            } else {
                document.getElementById('modalDetailMi').style.display = 'flex';
            }
        });
    });

    document.querySelectorAll('.btn-cancel-mi').forEach(function(btn) {
        btn.addEventListener('click', function() {
            document.getElementById('cancelMiId').value = this.dataset.id;
            document.getElementById('cancelMiNum').textContent = this.dataset.num;
            if (typeof window.openModal === 'function') {
                window.openModal('modalCancelMi');
            } else {
                document.getElementById('modalCancelMi').style.display = 'flex';
            }
        });
    });
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
