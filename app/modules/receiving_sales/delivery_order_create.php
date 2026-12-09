<?php
/**
 * Modul Penerimaan: Pembuatan Surat Jalan / Delivery Order (DO) Baru
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

$pageTitle = 'Buat Surat Jalan (DO) Baru';
$breadcrumbCategory = 'Penerimaan';

$db = getDbConnection();
$user = currentUser();

requireRole(['admin', 'Administrator', 'manager', 'manajer', 'Supervisor/Manajer', 'Supervisor / Manajer', 'gudang', 'Petugas Gudang']);

$selectedSoId = (int)($_GET['so_id'] ?? 0);
$hasExplicitWarehouse = isset($_GET['warehouse_id']) && $_GET['warehouse_id'] !== '' && empty($_GET['auto_wh']);
$selectedWarehouseId = $hasExplicitWarehouse ? (int)$_GET['warehouse_id'] : 0;

// Fetch approved / in-progress Sales Orders that have unfulfilled items
$soQuery = $db->query("
    SELECT so.id, so.so_number, so.so_date, c.name AS customer_name, c.code AS customer_code,
           COUNT(soi.id) AS total_items,
           SUM(soi.qty_ordered - soi.qty_shipped) AS remaining_qty
    FROM sales_orders so
    JOIN customers c ON so.customer_id = c.id
    JOIN sales_order_items soi ON so.id = soi.sales_order_id
    WHERE so.status IN ('approved', 'picking', 'shipped')
    GROUP BY so.id
    HAVING remaining_qty > 0
    ORDER BY so.id DESC
");
$availableSOs = $soQuery->fetchAll();

// Fetch warehouses (hanya Gudang Barang Jadi yang aktif)
$warehouses = $db->query("SELECT id, code, name, type FROM warehouses WHERE is_active = 1 AND type = 'barang_jadi' ORDER BY id ASC")->fetchAll();
if (empty($warehouses)) {
    $warehouses = $db->query("SELECT id, code, name, type FROM warehouses WHERE is_active = 1 ORDER BY id ASC")->fetchAll();
}
$validWarehouseIds = array_map('intval', array_column($warehouses, 'id'));
if ($selectedWarehouseId > 0 && !in_array($selectedWarehouseId, $validWarehouseIds, true)) {
    $selectedWarehouseId = 0;
}

// Helper: hitung stok efektif (stock_balances & FEFO batch lolos QC non-expired jika ada batch) per item & gudang
$getEffectiveWhStock = function (int $itemId, int $whId) use ($db): array {
    $bal = InventoryService::getBalance($itemId, $whId, $db);
    $qtyAvail = (float)($bal['qty_available'] ?? 0);

    $stmtBAll = $db->prepare("SELECT COUNT(*) FROM product_batches WHERE item_id = :iid AND warehouse_id = :wid");
    $stmtBAll->execute([':iid' => $itemId, ':wid' => $whId]);
    $hasBatches = (int)$stmtBAll->fetchColumn() > 0;

    $fefoQty = null;
    $effective = $qtyAvail;
    if ($hasBatches) {
        $stmtBOk = $db->prepare("
            SELECT COALESCE(SUM(current_qty), 0)
            FROM product_batches
            WHERE item_id = :iid AND warehouse_id = :wid
              AND status = 'passed'
              AND current_qty > 0
              AND (expiry_date IS NULL OR expiry_date >= CURDATE())
        ");
        $stmtBOk->execute([':iid' => $itemId, ':wid' => $whId]);
        $fefoQty = (float)$stmtBOk->fetchColumn();
        $effective = min($qtyAvail, $fefoQty);
    }

    return [
        'qty_available' => $qtyAvail,
        'has_batches'   => $hasBatches,
        'fefo_qty'      => $fefoQty,
        'effective_qty' => max(0.0, $effective),
    ];
};

// If SO is selected, fetch SO details, evaluate all barang_jadi warehouses, & recommend best warehouse
$selectedSO = null;
$soItems = [];
$recommendedWarehouseId = !empty($warehouses) ? (int)$warehouses[0]['id'] : 0;
$warehouseEvaluation = [];
$itemAlternatives = [];

if ($selectedSoId > 0) {
    $stmtSo = $db->prepare("
        SELECT so.*, c.name AS customer_name, c.code AS customer_code, c.address AS customer_address, c.phone AS customer_phone
        FROM sales_orders so
        JOIN customers c ON so.customer_id = c.id
        WHERE so.id = :id
    ");
    $stmtSo->execute([':id' => $selectedSoId]);
    $selectedSO = $stmtSo->fetch();

    if ($selectedSO) {
        $stmtRawItems = $db->prepare("
            SELECT soi.*, i.name AS item_name, i.code AS item_code, u.name AS unit_name
            FROM sales_order_items soi
            JOIN items i ON soi.item_id = i.id
            LEFT JOIN units u ON i.unit_id = u.id
            WHERE soi.sales_order_id = :so_id AND (soi.qty_ordered - soi.qty_shipped) > 0
            ORDER BY soi.id ASC
        ");
        $stmtRawItems->execute([':so_id' => $selectedSoId]);
        $rawSoItems = $stmtRawItems->fetchAll();

        // Evaluate every active barang_jadi warehouse against this SO's items & remaining quantities
        foreach ($warehouses as $wh) {
            $whId = (int)$wh['id'];
            $fullMatch = 0;
            $totalFulfillable = 0.0;
            $totalEffective = 0.0;

            foreach ($rawSoItems as $rit) {
                $rem = max(0.0, (float)$rit['qty_ordered'] - (float)$rit['qty_shipped']);
                $stk = $getEffectiveWhStock((int)$rit['item_id'], $whId);
                $eff = $stk['effective_qty'];
                if ($eff >= $rem && $rem > 0) {
                    $fullMatch++;
                }
                $totalFulfillable += min($rem, $eff);
                $totalEffective += $eff;

                if ($eff > 0) {
                    $itemAlternatives[(int)$rit['item_id']][$whId] = [
                        'warehouse_id'   => $whId,
                        'warehouse_code' => $wh['code'],
                        'warehouse_name' => $wh['name'],
                        'effective_qty'  => $eff,
                        'qty_available'  => $stk['qty_available'],
                    ];
                }
            }

            $warehouseEvaluation[$whId] = [
                'warehouse_id'        => $whId,
                'warehouse_code'      => $wh['code'],
                'warehouse_name'      => $wh['name'],
                'is_fully_sufficient' => (!empty($rawSoItems) && $fullMatch === count($rawSoItems)) ? 1 : 0,
                'full_match_items'    => $fullMatch,
                'total_fulfillable'   => $totalFulfillable,
                'total_effective'     => $totalEffective,
            ];
        }

        if (!empty($warehouseEvaluation)) {
            $ranked = array_values($warehouseEvaluation);
            usort($ranked, function ($a, $b) {
                if ($a['is_fully_sufficient'] !== $b['is_fully_sufficient']) {
                    return $b['is_fully_sufficient'] <=> $a['is_fully_sufficient'];
                }
                if ($a['full_match_items'] !== $b['full_match_items']) {
                    return $b['full_match_items'] <=> $a['full_match_items'];
                }
                if (abs($a['total_fulfillable'] - $b['total_fulfillable']) > 0.0001) {
                    return $b['total_fulfillable'] <=> $a['total_fulfillable'];
                }
                if (abs($a['total_effective'] - $b['total_effective']) > 0.0001) {
                    return $b['total_effective'] <=> $a['total_effective'];
                }
                return $a['warehouse_id'] <=> $b['warehouse_id'];
            });
            $recommendedWarehouseId = (int)$ranked[0]['warehouse_id'];
        }

        if ($selectedWarehouseId <= 0) {
            $selectedWarehouseId = $recommendedWarehouseId;
        }

        // Build $soItems with stock details for the selected warehouse
        foreach ($rawSoItems as $rit) {
            $stk = $getEffectiveWhStock((int)$rit['item_id'], $selectedWarehouseId);
            $rit['stock_available'] = $stk['qty_available'];
            $rit['effective_stock'] = $stk['effective_qty'];
            $rit['has_batches']     = $stk['has_batches'];
            $rit['fefo_qty']        = $stk['fefo_qty'];
            $soItems[] = $rit;
        }
    }
}

if ($selectedWarehouseId <= 0 && !empty($warehouses)) {
    $selectedWarehouseId = (int)$warehouses[0]['id'];
}

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $soId = (int)($_POST['sales_order_id'] ?? 0);
    $warehouseId = (int)($_POST['warehouse_id'] ?? 0);
    $doDate = trim($_POST['do_date'] ?? date('Y-m-d'));
    $recipientName = trim($_POST['recipient_name'] ?? '');
    $recipientAddress = trim($_POST['recipient_address'] ?? '');
    $driverName = trim($_POST['driver_name'] ?? '');
    $vehicleNumber = trim($_POST['vehicle_number'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $itemsInput = $_POST['items'] ?? [];

    $errors = [];

    if ($soId <= 0) {
        $errors[] = 'Silakan pilih Sales Order yang valid.';
    }
    if ($warehouseId <= 0) {
        $errors[] = 'Silakan pilih Gudang Pengeluaran Barang.';
    }
    if (empty($doDate)) {
        $errors[] = 'Tanggal pengiriman wajib diisi.';
    }
    if (empty($itemsInput)) {
        $errors[] = 'Tidak ada item yang dipilih untuk dikirim.';
    }

    // Verify warehouse is barang_jadi
    $stmtWhCheck = $db->prepare("SELECT id, name, type, is_active FROM warehouses WHERE id = :id");
    $stmtWhCheck->execute([':id' => $warehouseId]);
    $whRecord = $stmtWhCheck->fetch();
    if (!$whRecord || (int)$whRecord['is_active'] !== 1) {
        $errors[] = 'Gudang pengeluaran tidak ditemukan atau tidak aktif.';
    } elseif ($whRecord['type'] !== 'barang_jadi') {
        $errors[] = "Gudang '{$whRecord['name']}' bertipe '{$whRecord['type']}'. Pengiriman produk jadi hanya boleh dari Gudang Barang Jadi.";
    }

    // Verify SO status
    $stmtCheck = $db->prepare("SELECT so.*, c.name AS cust_name FROM sales_orders so JOIN customers c ON so.customer_id = c.id WHERE so.id = :id");
    $stmtCheck->execute([':id' => $soId]);
    $soRecord = $stmtCheck->fetch();
    if (!$soRecord || !in_array($soRecord['status'], ['approved', 'picking', 'shipped'], true)) {
        $errors[] = 'Sales Order belum disetujui atau sudah selesai/dibatalkan.';
    } else {
        if ($recipientName === '') {
            $recipientName = $soRecord['cust_name'];
        }
    }

    // Check driver/vehicle schedule conflict on the same do_date for active DOs
    if ($doDate !== '' && ($driverName !== '' || $vehicleNumber !== '')) {
        $stmtConflict = $db->prepare("
            SELECT do_number, driver_name, vehicle_number
            FROM delivery_orders
            WHERE do_date = :dt
              AND status IN ('draft', 'picking', 'packed', 'shipped')
              AND (
                  (:drv != '' AND LOWER(TRIM(driver_name)) = LOWER(:drv2))
                  OR (:veh != '' AND LOWER(TRIM(vehicle_number)) = LOWER(:veh2))
              )
            LIMIT 1
        ");
        $stmtConflict->execute([
            ':dt'   => $doDate,
            ':drv'  => $driverName,
            ':drv2' => $driverName,
            ':veh'  => $vehicleNumber,
            ':veh2' => $vehicleNumber,
        ]);
        $conflictDo = $stmtConflict->fetch();
        if ($conflictDo) {
            $errors[] = "Bentrok jadwal armada pada {$doDate}: Supir/Kendaraan sudah terjadwal pada Surat Jalan aktif {$conflictDo['do_number']} ({$conflictDo['driver_name']} / {$conflictDo['vehicle_number']}).";
        }
    }

    $validItems = [];
    foreach ($itemsInput as $soItemId => $itemData) {
        $qtyShip = (float)($itemData['qty'] ?? 0);
        if ($qtyShip <= 0) {
            continue;
        }

        // Fetch original SO item
        $stmtSoItem = $db->prepare("
            SELECT soi.*, i.name AS item_name, i.code AS item_code 
            FROM sales_order_items soi
            JOIN items i ON soi.item_id = i.id
            WHERE soi.id = :id AND soi.sales_order_id = :so_id
        ");
        $stmtSoItem->execute([':id' => $soItemId, ':so_id' => $soId]);
        $origItem = $stmtSoItem->fetch();

        if (!$origItem) {
            $errors[] = "Item SO ID #{$soItemId} tidak valid.";
            continue;
        }

        $remainingQty = (float)$origItem['qty_ordered'] - (float)$origItem['qty_shipped'];
        if ($qtyShip > $remainingQty + 0.0001) {
            $errors[] = "Kuantitas kirim untuk {$origItem['item_name']} ({$qtyShip}) melebihi sisa pesanan ({$remainingQty}).";
        }

        // Check stock availability in selected warehouse & QC-passed non-expired FEFO batches
        $stockBalance = InventoryService::getBalance($origItem['item_id'], $warehouseId, $db);
        $availableStock = (float)$stockBalance['qty_available'];
        if ($qtyShip > $availableStock + 0.0001) {
            $errors[] = "Stok tidak mencukupi untuk {$origItem['item_name']} di gudang terpilih! Tersedia: {$availableStock}, dibutuhkan: {$qtyShip}.";
        }

        // Check FEFO batch availability (tolak karantina/fail/kedaluwarsa jika batch tercatat di gudang)
        $stmtBatchAll = $db->prepare("SELECT COUNT(*) FROM product_batches WHERE item_id = :iid AND warehouse_id = :wid");
        $stmtBatchAll->execute([':iid' => $origItem['item_id'], ':wid' => $warehouseId]);
        $hasBatches = (int)$stmtBatchAll->fetchColumn() > 0;
        if ($hasBatches) {
            $stmtBatchOk = $db->prepare("
                SELECT COALESCE(SUM(current_qty), 0)
                FROM product_batches
                WHERE item_id = :iid AND warehouse_id = :wid
                  AND status = 'passed'
                  AND current_qty > 0
                  AND (expiry_date IS NULL OR expiry_date >= CURDATE())
            ");
            $stmtBatchOk->execute([':iid' => $origItem['item_id'], ':wid' => $warehouseId]);
            $passedBatchQty = (float)$stmtBatchOk->fetchColumn();
            if ($qtyShip > $passedBatchQty + 0.0001) {
                $errors[] = "Stok batch lolos QC & belum kedaluwarsa untuk {$origItem['item_name']} tidak mencukupi (tersedia di batch FEFO lolos QC: {$passedBatchQty}, dibutuhkan: {$qtyShip}).";
            }
        }

        $validItems[] = [
            'so_item_id' => $origItem['id'],
            'item_id'    => $origItem['item_id'],
            'qty'        => $qtyShip,
            'notes'      => trim($itemData['notes'] ?? ''),
        ];
    }

    if (empty($validItems) && empty($errors)) {
        $errors[] = 'Kuantitas kirim setidaknya harus lebih dari 0 pada satu item.';
    }

    if (empty($errors)) {
        try {
            $db->beginTransaction();

            $doNumber = generateDocNumber('DO', 'delivery_orders', 'do_number');

            // Insert Delivery Order
            $stmtInsert = $db->prepare("
                INSERT INTO delivery_orders 
                (do_number, sales_order_id, warehouse_id, do_date, recipient_name, recipient_address, driver_name, vehicle_number, notes, status, created_by, created_at)
                VALUES 
                (:do_number, :so_id, :warehouse_id, :do_date, :recipient_name, :recipient_address, :driver_name, :vehicle_number, :notes, 'picking', :created_by, NOW())
            ");
            $stmtInsert->execute([
                ':do_number'         => $doNumber,
                ':so_id'             => $soId,
                ':warehouse_id'      => $warehouseId,
                ':do_date'           => $doDate,
                ':recipient_name'    => $recipientName,
                ':recipient_address' => $recipientAddress,
                ':driver_name'       => $driverName,
                ':vehicle_number'    => $vehicleNumber,
                ':notes'             => $notes,
                ':created_by'        => $user['id'],
            ]);
            $doId = $db->lastInsertId();

            // Insert Delivery Order Items
            $stmtInsertItem = $db->prepare("
                INSERT INTO delivery_order_items (delivery_order_id, sales_order_item_id, item_id, qty_shipped, notes)
                VALUES (:do_id, :so_item_id, :item_id, :qty_shipped, :notes)
            ");

            foreach ($validItems as $vItem) {
                $stmtInsertItem->execute([
                    ':do_id'             => $doId,
                    ':so_item_id'        => $vItem['so_item_id'],
                    ':item_id'           => $vItem['item_id'],
                    ':qty_shipped'       => $vItem['qty'],
                    ':notes'             => $vItem['notes'],
                ]);
            }

            // Update SO status to picking if currently approved
            $db->prepare("UPDATE sales_orders SET status = 'picking', updated_at = NOW(), updated_by = :uid WHERE id = :so_id AND status = 'approved'")
               ->execute([':uid' => $user['id'], ':so_id' => $soId]);

            logAudit($user['id'], 'create_delivery_order', 'delivery_orders', $doId, null, [
                'do_number' => $doNumber,
                'so_id'     => $soId,
                'items'     => count($validItems),
            ]);

            $db->commit();
            setFlash('success', "Surat Jalan / Delivery Order {$doNumber} berhasil dibuat dengan status Picking.");
            header("Location: index.php?page=receiving_sales/delivery_order_detail&id={$doId}");
            exit;
        } catch (Exception $e) {
            $db->rollBack();
            $errors[] = 'Gagal menyimpan Surat Jalan: ' . $e->getMessage();
        }
    }
}

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Buat Surat Jalan (Delivery Order) Baru</h1>
        <div class="page-subtitle">Siklus Penerimaan &bull; Alokasikan Barang Jadi dari Gudang ke Pesanan Pelanggan</div>
    </div>
    <div class="page-actions">
        <a href="index.php?page=receiving_sales/delivery_orders" class="btn btn-secondary">
            &larr; Kembali ke Daftar DO
        </a>
    </div>
</div>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger">
        <ul style="margin: 0; padding-left: 20px;">
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<!-- Step 1: Select Sales Order & Warehouse -->
<div class="card mb-4">
    <div class="card-header">
        <h2 class="card-title">1. Pilih Sales Order & Gudang Pengeluaran</h2>
    </div>
    <div class="card-body">
        <form id="doFilterForm" action="index.php" method="GET" style="display: grid; grid-template-columns: 2fr 1fr auto; gap: 15px; align-items: flex-end;">
            <input type="hidden" name="page" value="receiving_sales/delivery_order_create">
            <input type="hidden" name="auto_wh" id="autoWhInput" value="0">
            <div class="form-group" style="margin-bottom:0;">
                <label>Sales Order (SO) Disetujui</label>
                <select name="so_id" id="soSelect" required>
                    <option value="">-- Pilih Sales Order yang Siap Dikirim --</option>
                    <?php foreach ($availableSOs as $aso): ?>
                        <option value="<?= $aso['id'] ?>" <?= $selectedSoId === (int)$aso['id'] ? 'selected' : '' ?>>
                            <?= e($aso['so_number']) ?> &bull; <?= e($aso['customer_name']) ?> (Sisa: <?= formatNumber((float)$aso['remaining_qty']) ?> unit)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="margin-bottom:0;">
                <label>Gudang Pengeluaran</label>
                <select name="warehouse_id" id="warehouseSelect">
                    <?php foreach ($warehouses as $wh): ?>
                        <?php
                            $wId = (int)$wh['id'];
                            $wEval = $warehouseEvaluation[$wId] ?? null;
                            $wSuffix = '';
                            if ($selectedSO && $wEval) {
                                if ($wId === $recommendedWarehouseId) {
                                    $wSuffix .= ' [Rekomendasi]';
                                }
                                $wSuffix .= $wEval['is_fully_sufficient'] ? ' - Stok Cukup' : ($wEval['total_fulfillable'] > 0 ? ' - Stok Sebagian' : ' - Stok Kosong');
                            }
                        ?>
                        <option value="<?= $wId ?>" <?= $selectedWarehouseId === $wId ? 'selected' : '' ?>>
                            <?= e($wh['name']) ?> (<?= e($wh['code']) ?>)<?= e($wSuffix) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-primary" style="height: 42px;">Muat Item SO &rarr;</button>
            </div>
        </form>

        <?php if ($selectedSO && !empty($warehouseEvaluation)): ?>
            <?php
                $recEval = $warehouseEvaluation[$recommendedWarehouseId] ?? null;
                $selEval = $warehouseEvaluation[$selectedWarehouseId] ?? null;
            ?>
            <?php if ($recEval && $selectedWarehouseId === $recommendedWarehouseId): ?>
                <div class="alert <?= $recEval['is_fully_sufficient'] ? 'alert-success' : 'alert-warning' ?>" style="margin-top: 15px; margin-bottom: 0;">
                    <?php if ($recEval['is_fully_sufficient']): ?>
                        <strong>Rekomendasi Gudang Otomatis:</strong> Sistem memilih <strong><?= e($recEval['warehouse_name']) ?> (<?= e($recEval['warehouse_code']) ?>)</strong> karena seluruh item SO memiliki stok efektif mencukupi.
                    <?php elseif ($recEval['total_fulfillable'] > 0): ?>
                        <strong>Peringatan Ketersediaan Stok:</strong> Tidak ada satu gudang barang jadi yang memiliki stok 100% mencukupi. Sistem memilih <strong><?= e($recEval['warehouse_name']) ?> (<?= e($recEval['warehouse_code']) ?>)</strong> sebagai gudang dengan ketersediaan stok tertinggi.
                    <?php else: ?>
                        <strong>Stok Kosong:</strong> Belum ada stok tersedia di gudang barang jadi mana pun untuk item pada Sales Order ini.
                    <?php endif; ?>
                </div>
            <?php elseif ($recEval && $selEval && !$selEval['is_fully_sufficient'] && $recEval['total_fulfillable'] > $selEval['total_fulfillable']): ?>
                <div class="alert alert-warning" style="margin-top: 15px; margin-bottom: 0; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
                    <div>
                        <strong>Stok di <?= e($selEval['warehouse_code']) ?> tidak mencukupi.</strong>
                        Gudang rekomendasi <strong><?= e($recEval['warehouse_name']) ?> (<?= e($recEval['warehouse_code']) ?>)</strong> memiliki stok lebih lengkap untuk SO ini.
                    </div>
                    <a href="index.php?page=receiving_sales/delivery_order_create&so_id=<?= $selectedSoId ?>&warehouse_id=<?= $recommendedWarehouseId ?>" class="btn btn-sm btn-primary">
                        Pindah ke <?= e($recEval['warehouse_code']) ?>
                    </a>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('doFilterForm');
    var soSelect = document.getElementById('soSelect');
    var whSelect = document.getElementById('warehouseSelect');
    var autoWhInput = document.getElementById('autoWhInput');
    if (!form || !soSelect || !whSelect || !autoWhInput) return;

    soSelect.addEventListener('change', function () {
        if (!soSelect.value) return;
        autoWhInput.value = '1';
        form.submit();
    });

    whSelect.addEventListener('change', function () {
        if (!soSelect.value) return;
        autoWhInput.value = '0';
        form.submit();
    });
});
</script>

<?php if ($selectedSO): ?>
<form action="index.php?page=receiving_sales/delivery_order_create&so_id=<?= $selectedSoId ?>&warehouse_id=<?= $selectedWarehouseId ?>" method="POST">
    <?= csrfField() ?>
    <input type="hidden" name="sales_order_id" value="<?= $selectedSoId ?>">
    <input type="hidden" name="warehouse_id" value="<?= $selectedWarehouseId ?>">

    <!-- Details Card -->
    <div class="card mb-4">
        <div class="card-header">
            <h2 class="card-title">2. Informasi Pengiriman & Ekspedisi</h2>
        </div>
        <div class="card-body">
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 15px;">
                <div class="form-group">
                    <label>Pelanggan</label>
                    <input type="text" value="<?= e($selectedSO['customer_name']) ?> (<?= e($selectedSO['customer_code']) ?>)" readonly style="background:#f1f5f9;">
                </div>
                <div class="form-group">
                    <label>Tanggal Surat Jalan *</label>
                    <input type="date" name="do_date" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="form-group">
                    <label>Nama Penerima / Kontak Tujuan</label>
                    <input type="text" name="recipient_name" value="<?= e($selectedSO['customer_name']) ?>" placeholder="Nama PIC Penerima di lokasi tujuan">
                </div>
                <div class="form-group">
                    <label>Nama Supir / Kurir</label>
                    <input type="text" name="driver_name" placeholder="Misal: Budi Santoso (Ekspedisi Internal)">
                </div>
                <div class="form-group">
                    <label>Nomor Polisi / Armada Kendaraan</label>
                    <input type="text" name="vehicle_number" placeholder="Misal: B 9812 SXY (Truk Engkel)">
                </div>
                <div class="form-group" style="grid-column: 1 / -1;">
                    <label>Alamat Pengiriman</label>
                    <textarea name="recipient_address" rows="2" placeholder="Alamat lengkap tujuan pengiriman"><?= e($selectedSO['customer_address'] ?? '') ?></textarea>
                </div>
                <div class="form-group" style="grid-column: 1 / -1;">
                    <label>Catatan Pengiriman / Instruksi Khusus</label>
                    <input type="text" name="notes" placeholder="Misal: Harap bawa tanda terima rangkap 3, hubungi sebelum sampai">
                </div>
            </div>
        </div>
    </div>

    <!-- Items Card -->
    <div class="card mb-4">
        <div class="card-header">
            <h2 class="card-title">3. Daftar Item yang Dikirim</h2>
        </div>
        <div class="card-body" style="padding:0;">
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Kode & Nama Barang</th>
                            <th class="text-right">Dipesan</th>
                            <th class="text-right">Telah Dikirim</th>
                            <th class="text-right">Sisa Belum Kirim</th>
                            <th class="text-right">Stok Gudang</th>
                            <th style="width: 160px;" class="text-right">Qty Kirim Saat Ini *</th>
                            <th>Keterangan Item</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($soItems)): ?>
                            <tr>
                                <td colspan="7" class="text-center" style="padding: 20px; color:#64748b;">
                                    Semua item pada Sales Order ini telah terpenuhi/dikirim secara penuh.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($soItems as $item): ?>
                                <?php 
                                    $remQty = max(0.0, (float)$item['qty_ordered'] - (float)$item['qty_shipped']); 
                                    $stock = (float)$item['stock_available'];
                                    $effectiveStock = (float)($item['effective_stock'] ?? $stock);
                                    $shortage = max(0.0, $remQty - $effectiveStock);
                                    $defaultShip = max(0.0, min($remQty, $effectiveStock));
                                    $unitLabel = $item['unit_name'] ?? 'unit';
                                    $alts = array_filter(
                                        $itemAlternatives[(int)$item['item_id']] ?? [],
                                        fn($a) => (int)$a['warehouse_id'] !== $selectedWarehouseId && (float)$a['effective_qty'] > 0
                                    );
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= e($item['item_name']) ?></strong>
                                        <div class="text-muted" style="font-size: 11px;"><?= e($item['item_code']) ?></div>
                                    </td>
                                    <td class="text-right"><?= formatNumber((float)$item['qty_ordered']) ?> <?= e($unitLabel) ?></td>
                                    <td class="text-right"><?= formatNumber((float)$item['qty_shipped']) ?></td>
                                    <td class="text-right" style="color: #0284c7; font-weight: 600;">
                                        <?= formatNumber($remQty) ?>
                                    </td>
                                    <td class="text-right" style="color: <?= $shortage > 0.0001 ? '#dc2626' : '#16a34a' ?>; font-weight: 600;">
                                        <?= formatNumber($effectiveStock) ?> <?= e($unitLabel) ?>
                                        <?php if (!empty($item['has_batches']) && $item['fefo_qty'] !== null && (float)$item['fefo_qty'] < $stock): ?>
                                            <div style="font-size:10px; color:#64748b; font-weight:400;">
                                                Total saldo: <?= formatNumber($stock) ?> (FEFO lolos QC: <?= formatNumber((float)$item['fefo_qty']) ?>)
                                            </div>
                                        <?php endif; ?>
                                        <?php if ($shortage > 0.0001): ?>
                                            <div style="font-size:11px; color:#dc2626;">Kekurangan: <?= formatNumber($shortage) ?> <?= e($unitLabel) ?></div>
                                            <?php if (!empty($alts)): ?>
                                                <div style="font-size:11px; color:#0369a1; font-weight:500; margin-top:3px;">
                                                    Alternatif:
                                                    <?php $altLinks = []; foreach ($alts as $alt): ?>
                                                        <?php $altLinks[] = '<a href="index.php?page=receiving_sales/delivery_order_create&so_id=' . $selectedSoId . '&warehouse_id=' . (int)$alt['warehouse_id'] . '" style="color:#0369a1; text-decoration:underline;">' . e($alt['warehouse_code']) . ' (' . formatNumber((float)$alt['effective_qty']) . ')</a>'; ?>
                                                    <?php endforeach; ?>
                                                    <?= implode(', ', $altLinks) ?>
                                                </div>
                                            <?php else: ?>
                                                <div style="font-size:10px; color:#991b1b; font-weight:400; margin-top:2px;">Tidak ada stok di gudang barang jadi lain.</div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <input type="number" step="0.01" min="0" max="<?= $defaultShip ?>" 
                                               name="items[<?= $item['id'] ?>][qty]" 
                                               value="<?= $defaultShip > 0 ? $defaultShip : 0 ?>" 
                                               style="text-align: right; font-weight: 600;" required>
                                    </td>
                                    <td>
                                        <input type="text" name="items[<?= $item['id'] ?>][notes]" placeholder="Catatan kemasan/batch...">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer" style="padding: 15px 20px; background: #f8fafc; display: flex; justify-content: flex-end; gap: 10px;">
            <a href="index.php?page=receiving_sales/delivery_orders" class="btn btn-secondary">Batal</a>
            <button type="submit" class="btn btn-primary" <?= empty($soItems) ? 'disabled' : '' ?>>
                Simpan & Lanjutkan ke Picking &rarr;
            </button>
        </div>
    </div>
</form>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
