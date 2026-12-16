<?php
/**
 * Modul Produksi: Buat Perintah Kerja Produksi (SPK) Baru (Production Manager)
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Alur Eksekusi Produksi Langsung (Tanpa Ketergantungan MPS, MRP, & BOM Wajib)
 */

$pageTitle = 'Buat Perintah Kerja Produksi (SPK)';
$breadcrumbCategory = 'Produksi';

$db = getDbConnection();
$user = currentUser();
$todayJakarta = date('Y-m-d');

// Ambil seluruh produk jadi / setengah jadi aktif (TIDAK mensyaratkan BOM)
$products = $db->query("
    SELECT i.*, u.name AS unit_name, c.name AS category_name, c.type AS item_type
    FROM items i
    LEFT JOIN units u ON i.unit_id = u.id
    LEFT JOIN item_categories c ON i.category_id = c.id
    WHERE i.is_active = 1 AND c.type IN ('barang_jadi', 'semi_finished', 'setengah_jadi')
    ORDER BY i.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

if (empty($products)) {
    $products = $db->query("
        SELECT i.*, u.name AS unit_name, c.name AS category_name
        FROM items i
        LEFT JOIN units u ON i.unit_id = u.id
        LEFT JOIN item_categories c ON i.category_id = c.id
        WHERE i.is_active = 1
        ORDER BY i.name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

// Gudang bahan baku: hanya gudang bertipe bahan_baku (gudang karantina/umum bukan sumber pengeluaran bahan)
$warehousesMat = $db->query("
    SELECT w.*, COALESCE(SUM(sb.qty_available), 0) AS total_stock
    FROM warehouses w
    LEFT JOIN stock_balances sb ON sb.warehouse_id = w.id
    WHERE w.type = 'bahan_baku' AND w.is_active = 1
    GROUP BY w.id
    ORDER BY total_stock DESC, w.name ASC
")->fetchAll(PDO::FETCH_ASSOC);
if (empty($warehousesMat)) {
    $warehousesMat = $db->query("SELECT * FROM warehouses WHERE is_active = 1 AND type <> 'wip' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
}
$warehousesOut = $db->query("
    SELECT w.*, COALESCE(SUM(sb.qty_available), 0) AS total_stock
    FROM warehouses w
    LEFT JOIN stock_balances sb ON sb.warehouse_id = w.id
    WHERE w.type IN ('barang_jadi', 'umum') AND w.is_active = 1
    GROUP BY w.id
    ORDER BY FIELD(w.type, 'barang_jadi', 'umum'), total_stock DESC, w.name ASC
")->fetchAll(PDO::FETCH_ASSOC);
$allMachines   = $db->query("SELECT * FROM machines ORDER BY FIELD(status, 'active', 'idle', 'maintenance', 'offline'), name ASC")->fetchAll(PDO::FETCH_ASSOC);

$selectedProductId = (int)($_GET['product_id'] ?? ($_POST['product_item_id'] ?? 0));
$targetQty         = parseDecimal($_GET['target_qty'] ?? ($_POST['target_qty'] ?? 1000));
$materialWhId      = (int)($_GET['warehouse_material_id'] ?? ($_POST['warehouse_material_id'] ?? ($warehousesMat[0]['id'] ?? 1)));
$selectedWhOutId   = (int)($_POST['warehouse_output_id'] ?? ($warehousesOut[0]['id'] ?? 1));
$machineIdVal      = (int)($_POST['machine_id'] ?? 0);
$shiftVal          = trim($_POST['shift'] ?? ($_GET['shift'] ?? 'Shift 1 (07:00 - 15:00)'));
$plannedStartVal   = trim($_POST['planned_start'] ?? $todayJakarta);
$plannedEndVal     = trim($_POST['planned_end'] ?? date('Y-m-d', strtotime('+2 days')));
$instructionsVal   = trim($_POST['instructions'] ?? '');
$notesVal          = trim($_POST['notes'] ?? '');

// Mode Edit jika ada parameter id
$editId = (int)($_GET['id'] ?? ($_POST['edit_id'] ?? 0));
$isEdit = false;
$existingOrder = null;
$materialRows = [];

if ($editId > 0) {
    $stmtExist = $db->prepare("SELECT * FROM production_orders WHERE id = :id");
    $stmtExist->execute([':id' => $editId]);
    $existingOrder = $stmtExist->fetch(PDO::FETCH_ASSOC);
    if ($existingOrder) {
        if (!in_array($existingOrder['status'], ['draft', 'pending_approval'], true)) {
            setFlash('error', "Perintah produksi ({$existingOrder['po_number']}) tidak dapat diedit karena berstatus '{$existingOrder['status']}'.");
            header("Location: index.php?page=production/order_detail&id={$editId}");
            exit;
        }
        $isEdit = true;
        $pageTitle = 'Edit Perintah Kerja Produksi: ' . $existingOrder['po_number'];
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $selectedProductId = (int)$existingOrder['product_item_id'];
            $targetQty         = (float)$existingOrder['target_qty'];
            $materialWhId      = (int)$existingOrder['warehouse_material_id'];
            $selectedWhOutId   = (int)$existingOrder['warehouse_output_id'];
            $machineIdVal      = (int)($existingOrder['machine_id'] ?? 0);
            $plannedStartVal   = $existingOrder['planned_start'];
            $plannedEndVal     = $existingOrder['planned_end'];
            $instructionsVal   = $existingOrder['instructions'] ?? '';
            $notesVal          = $existingOrder['notes'] ?? '';
            if (!empty($existingOrder['shift'])) {
                $shiftVal = $existingOrder['shift'];
            } elseif (preg_match('/\[Shift:\s*([^\]]+)\]/', $notesVal, $m)) {
                $shiftVal = trim($m[1]);
                $notesVal = trim(str_replace($m[0], '', $notesVal));
            }

            $stmtPm = $db->prepare("SELECT item_id, qty_planned, notes FROM production_materials WHERE production_order_id = :id ORDER BY id ASC");
            $stmtPm->execute([':id' => $editId]);
            $materialRows = $stmtPm->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

// Pastikan gudang SPK lama tetap tampil (walau tipenya bukan bahan_baku) agar tidak berubah diam-diam saat disimpan
if ($isEdit && $existingOrder) {
    $existsInList = false;
    foreach ($warehousesMat as $w) {
        if ((int)$w['id'] === $materialWhId) { $existsInList = true; break; }
    }
    if (!$existsInList) {
        $stmtLegacyWh = $db->prepare("
            SELECT w.*, COALESCE((SELECT SUM(qty_available) FROM stock_balances WHERE warehouse_id = w.id), 0) AS total_stock
            FROM warehouses w WHERE w.id = :id
        ");
        $stmtLegacyWh->execute([':id' => $materialWhId]);
        $legacyWh = $stmtLegacyWh->fetch(PDO::FETCH_ASSOC);
        if ($legacyWh) { $warehousesMat[] = $legacyWh; }
    }
}

$selectedWhIsRaw = false;
foreach ($warehousesMat as $w) {
    if ((int)$w['id'] === $materialWhId && ($w['type'] ?? '') === 'bahan_baku') {
        $selectedWhIsRaw = true;
        break;
    }
}

// Peta stok seluruh gudang bahan baku per item (sumber tunggal: stock_balances)
$rawWhIds = [];
foreach ($warehousesMat as $w) {
    if (($w['type'] ?? '') === 'bahan_baku') { $rawWhIds[] = (int)$w['id']; }
}
$stockMap = [];
$stockTotalRaw = [];
if (!empty($rawWhIds)) {
    require_once __DIR__ . '/../../services/inventory_service.php';
    foreach (InventoryService::materialAvailability($db, $rawWhIds, $todayJakarta) as $rs) {
        $iid = (int)$rs['item_id'];
        $stockMap[$iid][(int)$rs['warehouse_id']] = (float)$rs['usable'];
        $stockTotalRaw[$iid] = ($stockTotalRaw[$iid] ?? 0) + (float)$rs['usable'];
    }
}

// Daftar Bahan Baku & Kemasan aktif beserta stok pada gudang bahan baku terpilih
$stmtMatList = $db->prepare("
    SELECT i.id, i.code, i.name, c.type AS item_type, i.unit_id, i.cost_price, u.name AS unit_name,
           COALESCE(sb.qty_available, 0) AS stock_available
    FROM items i
    LEFT JOIN units u ON i.unit_id = u.id
    LEFT JOIN item_categories c ON i.category_id = c.id
    LEFT JOIN stock_balances sb ON (i.id = sb.item_id AND sb.warehouse_id = :wh_id)
    WHERE i.is_active = 1 AND c.type IN ('bahan_baku', 'packaging', 'bahan_penolong', 'umum')
    ORDER BY i.name ASC
");
$stmtMatList->execute([':wh_id' => $materialWhId]);
$materialItems = $stmtMatList->fetchAll(PDO::FETCH_ASSOC);
if (empty($materialItems)) {
    $stmtMatListAll = $db->prepare("
        SELECT i.id, i.code, i.name, c.type AS item_type, i.unit_id, i.cost_price, u.name AS unit_name,
               COALESCE(sb.qty_available, 0) AS stock_available
        FROM items i
        LEFT JOIN units u ON i.unit_id = u.id
        LEFT JOIN item_categories c ON i.category_id = c.id
        LEFT JOIN stock_balances sb ON (i.id = sb.item_id AND sb.warehouse_id = :wh_id)
        WHERE i.is_active = 1
        ORDER BY i.name ASC
    ");
    $stmtMatListAll->execute([':wh_id' => $materialWhId]);
    $materialItems = $stmtMatListAll->fetchAll(PDO::FETCH_ASSOC);
}
$materialMap = [];
foreach ($materialItems as $miIdx => $mi) {
    $miItemId = (int)$mi['id'];
    $miMap = $stockMap[$miItemId] ?? [];
    $materialItems[$miIdx]['stock_map']       = $miMap;
    $materialItems[$miIdx]['stock_total_raw'] = (float)($stockTotalRaw[$miItemId] ?? 0);
    $materialItems[$miIdx]['stock_available'] = (float)($miMap[$materialWhId] ?? 0);
    $materialMap[$miItemId] = $materialItems[$miIdx];
}

if ($selectedProductId <= 0 && !empty($products)) {
    $selectedProductId = (int)$products[0]['id'];
}

$selectedProduct = null;
foreach ($products as $p) {
    if ((int)$p['id'] === $selectedProductId) {
        $selectedProduct = $p;
        break;
    }
}

// Nomor Dokumen Preview (Auto)
if ($isEdit) {
    $docNumberPreview = $existingOrder['po_number'];
} else {
    $lastId = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM production_orders")->fetchColumn();
    $docNumberPreview = 'PO-' . date('Ym') . '-' . str_pad((string)($lastId + 1), 4, '0', STR_PAD_LEFT);
}

$errors = [];
$fieldErrors = [];

// Proses Submit Form
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_order'])) {
    requireCsrf();

    $productId       = (int)($_POST['product_item_id'] ?? 0);
    $target          = parseDecimal($_POST['target_qty'] ?? 0);
    $whMatId         = (int)($_POST['warehouse_material_id'] ?? 0);
    $whOutId         = (int)($_POST['warehouse_output_id'] ?? 0);
    $machineId       = (int)($_POST['machine_id'] ?? 0);
    $plannedStart    = trim($_POST['planned_start'] ?? '');
    $plannedEnd      = trim($_POST['planned_end'] ?? '');
    $selectedShift   = trim($_POST['shift'] ?? 'Shift 1 (07:00 - 15:00)');
    $instructions    = trim($_POST['instructions'] ?? '');
    $rawNotes        = trim($_POST['notes'] ?? '');
    $statusAction    = $_POST['status_action'] ?? 'approved';

    $postedItemIds   = $_POST['mat_item_id'] ?? [];
    $postedQtys      = $_POST['mat_qty'] ?? [];
    $postedMatNotes  = $_POST['mat_notes'] ?? [];

    $materialRows = [];
    foreach ($postedItemIds as $idx => $mItemId) {
        $mId  = (int)$mItemId;
        $mQty = parseDecimal($postedQtys[$idx] ?? 0);
        $mNote = trim($postedMatNotes[$idx] ?? '');
        if ($mId > 0 || $mQty > 0) {
            $materialRows[] = [
                'item_id'     => $mId,
                'qty_planned' => $mQty,
                'notes'       => $mNote,
            ];
        }
    }

    // Validasi Produk & Kuantitas
    if ($productId <= 0 || !$selectedProduct) {
        $fieldErrors['product_item_id'] = 'Produk yang akan diproduksi wajib dipilih.';
        $errors[] = $fieldErrors['product_item_id'];
    }
    if ($target <= 0) {
        $fieldErrors['target_qty'] = 'Target kuantitas produksi harus lebih besar dari 0.';
        $errors[] = $fieldErrors['target_qty'];
    }
    $validMatWhIds = array_map(static function ($w) { return (int)$w['id']; }, $warehousesMat);
    if ($whMatId <= 0 || $whOutId <= 0) {
        $fieldErrors['warehouses'] = 'Gudang asal bahan baku dan gudang tujuan barang jadi wajib ditentukan.';
        $errors[] = $fieldErrors['warehouses'];
    } elseif (!in_array($whMatId, $validMatWhIds, true)) {
        $fieldErrors['warehouse_material_id'] = 'Gudang bahan baku yang dipilih tidak valid atau tidak aktif.';
        $errors[] = $fieldErrors['warehouse_material_id'];
    }

    // Validasi Kesiapan Mesin
    if ($machineId <= 0) {
        $fieldErrors['machine_id'] = 'Mesin produksi wajib dipilih untuk verifikasi kesiapan lini.';
        $errors[] = $fieldErrors['machine_id'];
    } else {
        $stmtMach = $db->prepare("SELECT id, name, code, status FROM machines WHERE id = :id");
        $stmtMach->execute([':id' => $machineId]);
        $machRow = $stmtMach->fetch(PDO::FETCH_ASSOC);
        if (!$machRow) {
            $fieldErrors['machine_id'] = 'Mesin yang dipilih tidak ditemukan.';
            $errors[] = $fieldErrors['machine_id'];
        } elseif (in_array($machRow['status'], ['maintenance', 'offline'], true)) {
            $fieldErrors['machine_id'] = "Mesin {$machRow['name']} ({$machRow['code']}) sedang berstatus '{$machRow['status']}' dan tidak boleh digunakan sebelum status diselesaikan.";
            $errors[] = $fieldErrors['machine_id'];
        }
    }

    // Validasi Tanggal (Timezone Asia/Jakarta)
    $dtStart = DateTime::createFromFormat('Y-m-d', $plannedStart);
    $dtEnd   = DateTime::createFromFormat('Y-m-d', $plannedEnd);
    if (!$dtStart || $dtStart->format('Y-m-d') !== $plannedStart) {
        $fieldErrors['planned_start'] = 'Format tanggal mulai tidak valid (YYYY-MM-DD).';
        $errors[] = $fieldErrors['planned_start'];
    } elseif (!$isEdit && $plannedStart < $todayJakarta) {
        $fieldErrors['planned_start'] = "Tanggal rencana mulai SPK baru ({$plannedStart}) tidak boleh sebelum tanggal hari ini ({$todayJakarta} WIB).";
        $errors[] = $fieldErrors['planned_start'];
    }

    if (!$dtEnd || $dtEnd->format('Y-m-d') !== $plannedEnd) {
        $fieldErrors['planned_end'] = 'Format target tanggal selesai tidak valid (YYYY-MM-DD).';
        $errors[] = $fieldErrors['planned_end'];
    } elseif ($dtStart && $plannedEnd < $plannedStart) {
        $fieldErrors['planned_end'] = "Target tanggal selesai ({$plannedEnd}) tidak boleh sebelum tanggal mulai ({$plannedStart}).";
        $errors[] = $fieldErrors['planned_end'];
    }

    // Validasi Kebutuhan Bahan Langsung
    $validMaterials = [];
    foreach ($materialRows as $mr) {
        $mId  = (int)$mr['item_id'];
        $mQty = (float)$mr['qty_planned'];
        if ($mId <= 0 || !isset($materialMap[$mId])) {
            $errors[] = 'Terdapat baris bahan baku yang belum dipilih item-nya secara valid.';
            continue;
        }
        if ($mQty <= 0) {
            $errors[] = "Kuantitas kebutuhan untuk {$materialMap[$mId]['name']} harus lebih dari 0.";
            continue;
        }
        $validMaterials[] = [
            'item_id'     => $mId,
            'qty_planned' => $mQty,
            'unit_id'     => (int)$materialMap[$mId]['unit_id'],
            'cost_price'  => (float)$materialMap[$mId]['cost_price'],
            'notes'       => $mr['notes'] ?: 'Kebutuhan bahan langsung SPK',
        ];
    }

    if (empty($validMaterials)) {
        $fieldErrors['materials'] = 'Minimal satu baris bahan baku dan kuantitas kebutuhan harus diinput pada SPK.';
        $errors[] = $fieldErrors['materials'];
    }

    $finalNotes = "[Shift: {$selectedShift}]" . ($rawNotes !== '' ? " {$rawNotes}" : '');

    if (empty($errors)) {
        $db->beginTransaction();
        try {
            $status = ($statusAction === 'draft') ? 'draft' : 'approved';

            if ($isEdit) {
                $stmtUpd = $db->prepare("
                    UPDATE production_orders
                    SET product_item_id = :pid, machine_id = :mach_id, warehouse_material_id = :wh_mat, warehouse_output_id = :wh_out,
                        target_qty = :target, planned_start = :pstart, planned_end = :pend, shift = :shift,
                        instructions = :inst, notes = :notes, status = :status, updated_at = NOW(), updated_by = :uid
                    WHERE id = :id
                ");
                $stmtUpd->execute([
                    ':pid'     => $productId,
                    ':mach_id' => $machineId,
                    ':wh_mat'  => $whMatId,
                    ':wh_out'  => $whOutId,
                    ':target'  => $target,
                    ':pstart'  => $plannedStart,
                    ':pend'    => $plannedEnd,
                    ':shift'   => $selectedShift,
                    ':inst'    => $instructions,
                    ':notes'   => $finalNotes,
                    ':status'  => $status,
                    ':uid'     => $user['id'],
                    ':id'      => $editId,
                ]);
                $pdoId = $editId;
                $spkNumber = $existingOrder['po_number'];

                $db->prepare("DELETE FROM production_materials WHERE production_order_id = :id")->execute([':id' => $pdoId]);
            } else {
                $spkNumber = generateDocNumber('PO', 'production_orders', 'po_number');
                $stmtPdo = $db->prepare("
                    INSERT INTO production_orders
                    (po_number, product_item_id, bom_id, machine_id, warehouse_material_id, warehouse_output_id,
                     target_qty, actual_qty, scrap_qty, planned_start, planned_end, shift, instructions, notes, status, created_by, created_at)
                    VALUES
                    (:pnum, :pid, NULL, :mach_id, :wh_mat, :wh_out,
                     :target, 0, 0, :pstart, :pend, :shift, :inst, :notes, :status, :created_by, NOW())
                ");
                $stmtPdo->execute([
                    ':pnum'       => $spkNumber,
                    ':pid'        => $productId,
                    ':mach_id'    => $machineId,
                    ':wh_mat'     => $whMatId,
                    ':wh_out'     => $whOutId,
                    ':target'     => $target,
                    ':pstart'     => $plannedStart,
                    ':pend'       => $plannedEnd,
                    ':shift'      => $selectedShift,
                    ':inst'       => $instructions,
                    ':notes'      => $finalNotes,
                    ':status'     => $status,
                    ':created_by' => $user['id'],
                ]);
                $pdoId = (int)$db->lastInsertId();
            }

            // Simpan snapshot kebutuhan bahan langsung per SPK (tanpa ketergantungan BOM)
            $stmtMat = $db->prepare("
                INSERT INTO production_materials
                (production_order_id, item_id, qty_planned, qty_actual, unit_id, notes)
                VALUES
                (:pdo_id, :item_id, :qty_planned, 0, :unit_id, :notes)
            ");
            foreach ($validMaterials as $vm) {
                $stmtMat->execute([
                    ':pdo_id'      => $pdoId,
                    ':item_id'     => $vm['item_id'],
                    ':qty_planned' => $vm['qty_planned'],
                    ':unit_id'     => $vm['unit_id'],
                    ':notes'       => $vm['notes'],
                ]);
            }

            // Notifikasi Gudang jika SPK langsung diterbitkan (approved)
            if ($status === 'approved' && class_exists('NotificationService')) {
                NotificationService::create([
                    'user_id'   => null,
                    'role_code' => 'gudang',
                    'title'     => "Kebutuhan Bahan SPK {$spkNumber}",
                    'message'   => "SPK {$spkNumber} ({$selectedProduct['name']}) telah diterbitkan. Silakan siapkan pengeluaran bahan baku via FEFO.",
                    'type'      => 'info',
                    'category'  => 'production',
                    'link'      => "index.php?page=production/material_issues&tab=issue&pdo_id={$pdoId}",
                    'ref_type'  => 'production_order_materials',
                    'ref_id'    => $pdoId,
                ]);
            }

            logAudit($user['id'], $isEdit ? 'update' : 'create', 'production_orders', $pdoId, $existingOrder, [
                'po_number'  => $spkNumber,
                'product_id' => $productId,
                'machine_id' => $machineId,
                'target_qty' => $target,
                'status'     => $status,
            ]);

            $db->commit();
            setFlash('success', "SPK {$spkNumber} berhasil " . ($isEdit ? 'diperbarui' : 'diterbitkan') . " dengan status " . strtoupper($status) . ".");
            header('Location: index.php?page=production/order_detail&id=' . $pdoId);
            exit;
        } catch (Exception $e) {
            $db->rollBack();
            $errors[] = 'Gagal menyimpan SPK: ' . $e->getMessage();
        }
    }
}

if (empty($materialRows)) {
    $materialRows = [['item_id' => 0, 'qty_planned' => '', 'notes' => '']];
}

include __DIR__ . '/../../includes/header.php';
?>

<style>
.po-create-grid {
    display: grid;
    grid-template-columns: 1fr 1.35fr;
    gap: 20px;
    align-items: start;
}
@media (max-width: 1024px) {
    .po-create-grid { grid-template-columns: 1fr; }
}
.po-section-card {
    background: #fff;
    border-radius: 10px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    margin-bottom: 20px;
    overflow: hidden;
}
.po-section-header {
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    padding: 13px 18px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.po-section-title {
    font-size: 14px;
    font-weight: 700;
    color: #0f172a;
    margin: 0;
    display: flex;
    align-items: center;
    gap: 8px;
}
.po-section-body { padding: 18px; }
.form-static-input {
    background: #f8fafc !important;
    color: #334155 !important;
    font-weight: 600;
    border: 1px solid #cbd5e1;
}
.field-err {
    color: #dc2626;
    font-size: 11.5px;
    font-weight: 600;
    margin-top: 4px;
}
.mat-stock-cell .stock-alt-hint {
    display: block;
    font-size: 10.5px;
    font-weight: 600;
    color: #b45309;
    margin-top: 2px;
}
</style>

<div class="page-header" style="margin-bottom: 18px;">
    <div>
        <div style="font-size: 12px; color: #64748b; margin-bottom: 2px;">
            Produksi &rsaquo; <a href="index.php?page=production/orders" style="color: #64748b; text-decoration: none;">Perintah Kerja Produksi (SPK)</a> &rsaquo;
            <span style="color: #EE2726; font-weight: 600;"><?= $isEdit ? 'Edit SPK' : 'Buat SPK Baru' ?></span>
        </div>
        <h1 class="page-title" style="font-size: 20px; font-weight: 800; color: #0f172a; margin: 0;">
            <?= $isEdit ? 'Edit Perintah Kerja Produksi: ' . e($existingOrder['po_number']) : 'Buat Perintah Kerja Produksi (SPK) Baru' ?>
        </h1>
        <p style="font-size: 12.5px; color: #64748b; margin: 4px 0 0 0;">
            Alur Eksekusi Langsung (Tanpa MPS/MRP/BOM wajib): Tentukan produk, mesin, jadwal, dan kebutuhan bahan baku per SPK.
        </p>
    </div>
    <div class="page-actions">
        <a href="index.php?page=production/orders" class="btn btn-secondary btn-sm">&laquo; Kembali ke Daftar SPK</a>
    </div>
</div>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger" style="margin-bottom: 18px;">
        <strong>Validasi Gagal:</strong>
        <ul style="margin: 6px 0 0 18px; padding: 0;">
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form id="formCreateOrder" action="index.php?page=production/order_create<?= $isEdit ? '&id=' . $editId : '' ?>" method="POST">
    <?= csrfField() ?>
    <?php if ($isEdit): ?>
        <input type="hidden" name="edit_id" value="<?= $editId ?>">
    <?php endif; ?>

    <div class="po-create-grid">
        <!-- KOLOM KIRI: Info Umum, Produk, Jadwal, Mesin, Gudang -->
        <div>
            <div class="po-section-card">
                <div class="po-section-header">
                    <h3 class="po-section-title">1. Informasi Umum SPK</h3>
                    <span class="badge" style="background:#FFF2F2; color:#EE2726; border:1px solid #fecaca;">
                        <?= $isEdit ? strtoupper(e($existingOrder['status'])) : 'BARU' ?>
                    </span>
                </div>
                <div class="po-section-body">
                    <div class="form-row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label">No. Dokumen (SPK)</label>
                                <input type="text" class="form-control form-static-input" value="<?= e($docNumberPreview) ?>" readonly>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label">Penanggung Jawab</label>
                                <input type="text" class="form-control form-static-input" value="<?= e($user['full_name']) ?> (Production Manager)" readonly>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label required">Produk yang Diproduksi</label>
                        <select name="product_item_id" id="selectProduct" class="form-control" required>
                            <option value="">-- Pilih Produk Jadi / Setengah Jadi --</option>
                            <?php foreach ($products as $p): ?>
                                <option value="<?= (int)$p['id'] ?>" data-unit="<?= e($p['unit_name'] ?? 'Unit') ?>" <?= ($selectedProductId === (int)$p['id']) ? 'selected' : '' ?>>
                                    <?= e($p['name']) ?> (<?= e($p['code']) ?>) &bull; <?= e($p['unit_name'] ?? 'Unit') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (isset($fieldErrors['product_item_id'])): ?>
                            <div class="field-err"><?= e($fieldErrors['product_item_id']) ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="form-row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Target Kuantitas</label>
                                <div style="display:flex; gap:8px;">
                                    <input type="number" name="target_qty" id="inputTargetQty" class="form-control" value="<?= (float)$targetQty ?>" min="0.01" step="any" required style="font-weight:700;">
                                    <span id="unitLabelSpan" class="btn btn-secondary" style="cursor:default; background:#f1f5f9;"><?= e($selectedProduct['unit_name'] ?? 'Unit') ?></span>
                                </div>
                                <?php if (isset($fieldErrors['target_qty'])): ?>
                                    <div class="field-err"><?= e($fieldErrors['target_qty']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Shift Produksi</label>
                                <select name="shift" class="form-control" required>
                                    <?php
                                    $shifts = ['Shift 1 (07:00 - 15:00)', 'Shift 2 (15:00 - 23:00)', 'Shift 3 (23:00 - 07:00)'];
                                    foreach ($shifts as $sh):
                                    ?>
                                        <option value="<?= e($sh) ?>" <?= $shiftVal === $sh ? 'selected' : '' ?>><?= e($sh) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Tanggal Rencana Mulai</label>
                                <input type="date" name="planned_start" id="plannedStart" class="form-control"
                                       value="<?= e($plannedStartVal) ?>"
                                       <?= !$isEdit ? 'min="' . e($todayJakarta) . '"' : '' ?> required>
                                <?php if (isset($fieldErrors['planned_start'])): ?>
                                    <div class="field-err"><?= e($fieldErrors['planned_start']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Target Tanggal Selesai</label>
                                <input type="date" name="planned_end" id="plannedEnd" class="form-control"
                                       value="<?= e($plannedEndVal) ?>"
                                       min="<?= e($plannedStartVal ?: $todayJakarta) ?>" required>
                                <?php if (isset($fieldErrors['planned_end'])): ?>
                                    <div class="field-err"><?= e($fieldErrors['planned_end']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label required">Mesin / Lini Produksi (Kesiapan Mesin)</label>
                        <select name="machine_id" class="form-control" required>
                            <option value="">-- Pilih Mesin Produksi --</option>
                            <?php foreach ($allMachines as $m): ?>
                                <?php
                                $isBlocked = in_array($m['status'], ['maintenance', 'offline'], true);
                                $statusText = [
                                    'active'      => 'SIAP (Active)',
                                    'idle'        => 'SIAP (Idle)',
                                    'maintenance' => 'MAINTENANCE (Tidak Tersedia)',
                                    'offline'     => 'RUSAK / OFFLINE (Tidak Tersedia)',
                                ][$m['status']] ?? strtoupper($m['status']);
                                ?>
                                <option value="<?= (int)$m['id'] ?>" <?= ($machineIdVal === (int)$m['id']) ? 'selected' : '' ?> <?= $isBlocked ? 'disabled' : '' ?>>
                                    <?= e($m['code']) ?> - <?= e($m['name']) ?> [<?= $statusText ?>]
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (isset($fieldErrors['machine_id'])): ?>
                            <div class="field-err"><?= e($fieldErrors['machine_id']) ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="form-row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Gudang Bahan Baku</label>
                                <select name="warehouse_material_id" id="selectWhMat" class="form-control" required>
                                    <?php foreach ($warehousesMat as $w): ?>
                                        <option value="<?= (int)$w['id'] ?>" data-type="<?= e($w['type'] ?? '') ?>" <?= ($materialWhId === (int)$w['id']) ? 'selected' : '' ?>>
                                            <?= e($w['name']) ?> (<?= e($w['code']) ?>)<?= (($w['type'] ?? '') !== 'bahan_baku') ? ' - bukan gudang bahan baku' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if (!$selectedWhIsRaw): ?>
                                    <div class="field-err" style="color:#b45309;">Gudang terpilih bukan gudang bahan baku. Pilih gudang bahan baku agar stok dan pengeluaran FEFO tersedia.</div>
                                <?php endif; ?>
                                <?php if (isset($fieldErrors['warehouse_material_id'])): ?>
                                    <div class="field-err"><?= e($fieldErrors['warehouse_material_id']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Gudang Barang Jadi</label>
                                <select name="warehouse_output_id" class="form-control" required>
                                    <?php foreach ($warehousesOut as $w): ?>
                                        <option value="<?= (int)$w['id'] ?>" <?= ($selectedWhOutId === (int)$w['id']) ? 'selected' : '' ?>>
                                            <?= e($w['name']) ?> (<?= e($w['code']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Standar / Instruksi Produksi</label>
                        <textarea name="instructions" class="form-control" rows="2" placeholder="Contoh: Suhu oven 185C, kadar air maks 3.5%, cek segel kemasan"><?= e($instructionsVal) ?></textarea>
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label class="form-label">Catatan Tambahan</label>
                        <textarea name="notes" class="form-control" rows="2" placeholder="Catatan operasional shift atau prioritas pengiriman..."><?= e($notesVal) ?></textarea>
                    </div>
                </div>
            </div>
        </div>

        <!-- KOLOM KANAN: Input Kebutuhan Bahan Baku Langsung -->
        <div>
            <div class="po-section-card">
                <div class="po-section-header">
                    <h3 class="po-section-title">2. Daftar Kebutuhan Bahan Baku Langsung</h3>
                    <button type="button" id="btnAddMatRow" class="btn btn-outline-primary btn-sm">+ Tambah Baris Bahan</button>
                </div>
                <div class="po-section-body">
                    <p style="font-size:12px; color:#64748b; margin-top:0; margin-bottom:12px;">
                        Input kebutuhan bahan secara langsung untuk SPK ini (snapshot tersimpan per SPK dan terhubung otomatis ke Material Requisition &amp; Pengeluaran FEFO Gudang).
                    </p>
                    <?php if (isset($fieldErrors['materials'])): ?>
                        <div class="alert alert-danger" style="padding:8px 12px; font-size:12px; margin-bottom:10px;">
                            <?= e($fieldErrors['materials']) ?>
                        </div>
                    <?php endif; ?>

                    <div class="table-responsive">
                        <table class="table" id="tblMaterials" style="font-size:12.5px; margin-bottom:0;">
                            <thead>
                                <tr style="background:#f1f5f9;">
                                    <th style="width:40%;">Bahan Baku / Kemasan <span style="color:#dc2626;">*</span></th>
                                    <th style="width:18%;" class="text-right">Stok Tersedia</th>
                                    <th style="width:20%;">Qty Kebutuhan <span style="color:#dc2626;">*</span></th>
                                    <th style="width:14%;">Catatan</th>
                                    <th style="width:8%;" class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody id="matRowsBody">
                                <?php foreach ($materialRows as $mr): ?>
                                    <?php
                                    $selId = (int)($mr['item_id'] ?? 0);
                                    $selInfo = $materialMap[$selId] ?? null;
                                    ?>
                                    <tr class="mat-row">
                                        <td>
                                            <select name="mat_item_id[]" class="form-control mat-item-select" style="font-size:12px;" required>
                                                <option value="">-- Pilih Bahan --</option>
                                                <?php foreach ($materialItems as $mi): ?>
                                                    <option value="<?= (int)$mi['id'] ?>"
                                                            data-stock="<?= (float)$mi['stock_available'] ?>"
                                                            data-stock-total="<?= (float)$mi['stock_total_raw'] ?>"
                                                            data-stock-map="<?= e(json_encode($mi['stock_map'], JSON_FORCE_OBJECT)) ?>"
                                                            data-unit="<?= e($mi['unit_name'] ?? 'Unit') ?>"
                                                            <?= $selId === (int)$mi['id'] ? 'selected' : '' ?>>
                                                        <?= e($mi['code']) ?> - <?= e($mi['name']) ?> (<?= e($mi['unit_name'] ?? 'Unit') ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td class="text-right mat-stock-cell" style="vertical-align:middle; font-weight:600; color:#334155;">
                                            <?php if ($selInfo): ?>
                                                <?= formatNumber((float)$selInfo['stock_available'], 2) . ' ' . e($selInfo['unit_name'] ?? '') ?>
                                                <?php if ((float)$selInfo['stock_available'] <= 0 && (float)$selInfo['stock_total_raw'] > 0): ?>
                                                    <br><span class="stock-alt-hint">tersedia <?= formatNumber((float)$selInfo['stock_total_raw'], 2) . ' ' . e($selInfo['unit_name'] ?? '') ?> di gudang bahan baku lain</span>
                                                <?php endif; ?>
                                            <?php else: ?>-<?php endif; ?>
                                        </td>
                                        <td>
                                            <input type="number" name="mat_qty[]" class="form-control mat-qty-input text-right" min="0.0001" step="any"
                                                   value="<?= e((string)($mr['qty_planned'] ?? '')) ?>" placeholder="0" required>
                                        </td>
                                        <td>
                                            <input type="text" name="mat_notes[]" class="form-control" value="<?= e($mr['notes'] ?? '') ?>" placeholder="Opsional" style="font-size:12px;">
                                        </td>
                                        <td class="text-center" style="vertical-align:middle;">
                                            <button type="button" class="btn btn-sm btn-outline-danger btn-remove-mat" title="Hapus Baris Bahan" aria-label="Hapus Baris Bahan">Hapus</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div id="matStockWarning" style="display:none; margin-top:12px; padding:10px 12px; background:#fffbeb; border:1px solid #fde68a; border-radius:6px; font-size:12px; color:#92400e;">
                        <strong>Catatan Stok:</strong> Terdapat bahan dengan kebutuhan melebihi stok tersedia saat ini. SPK tetap dapat dibuat sebagai Draft atau Approved, namun pengeluaran bahan oleh Gudang tetap menunggu stok tersedia.
                    </div>

                    <div style="margin-top:20px; padding-top:16px; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:10px; flex-wrap:wrap;">
                        <a href="index.php?page=production/orders" class="btn btn-secondary">Batal</a>
                        <button type="submit" name="submit_order" value="1" onclick="document.getElementById('statusActionInput').value='draft';" class="btn btn-outline-secondary">
                            Simpan sebagai Draf
                        </button>
                        <button type="submit" name="submit_order" value="1" onclick="document.getElementById('statusActionInput').value='approved';" class="btn btn-primary"
                                style="background:#EE2726; border-color:#EE2726; font-weight:700;">
                            <?= $isEdit ? 'Simpan &amp; Terbitkan SPK' : 'Terbitkan SPK Produksi' ?>
                        </button>
                        <input type="hidden" name="status_action" id="statusActionInput" value="approved">
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>

<script>
(function () {
    var prodSel = document.getElementById('selectProduct');
    var unitSpan = document.getElementById('unitLabelSpan');
    if (prodSel && unitSpan) {
        prodSel.addEventListener('change', function () {
            var opt = prodSel.options[prodSel.selectedIndex];
            unitSpan.textContent = (opt && opt.getAttribute('data-unit')) ? opt.getAttribute('data-unit') : 'Unit';
        });
    }

    var startEl = document.getElementById('plannedStart');
    var endEl = document.getElementById('plannedEnd');
    if (startEl && endEl) {
        startEl.addEventListener('change', function () {
            if (startEl.value) {
                endEl.min = startEl.value;
                if (endEl.value && endEl.value < startEl.value) {
                    endEl.value = startEl.value;
                }
            }
        });
    }

    function currentWhId() {
        var whSel = document.getElementById('selectWhMat');
        return whSel ? String(whSel.value) : '';
    }

    function fmtQty(n) {
        return (Number(n) || 0).toLocaleString('id-ID', { maximumFractionDigits: 2 });
    }

    function stockForOption(opt, whId) {
        if (!opt || !opt.value) return { stock: 0, total: 0 };
        var total = parseFloat(opt.getAttribute('data-stock-total') || '0') || 0;
        var map = {};
        try { map = JSON.parse(opt.getAttribute('data-stock-map') || '{}') || {}; } catch (err) { map = {}; }
        var stock;
        if (Object.keys(map).length > 0) {
            stock = parseFloat(map[whId]) || 0;
        } else {
            stock = parseFloat(opt.getAttribute('data-stock') || '0') || 0;
        }
        return { stock: stock, total: total };
    }

    function refreshRowInfo(row) {
        var sel = row.querySelector('.mat-item-select');
        var stockCell = row.querySelector('.mat-stock-cell');
        var qtyInput = row.querySelector('.mat-qty-input');
        if (!sel || !stockCell) return;
        var opt = sel.options[sel.selectedIndex];
        var info = stockForOption(opt, currentWhId());
        var unit = opt ? (opt.getAttribute('data-unit') || '') : '';
        stockCell.textContent = '';
        if (!sel.value) {
            stockCell.textContent = '-';
            stockCell.style.color = '#334155';
        } else {
            stockCell.appendChild(document.createTextNode(fmtQty(info.stock) + ' ' + unit));
            if (info.stock <= 0 && info.total > 0) {
                var hint = document.createElement('span');
                hint.className = 'stock-alt-hint';
                hint.textContent = '\u00A0tersedia ' + fmtQty(info.total) + ' ' + unit + ' di gudang bahan baku lain';
                stockCell.appendChild(hint);
            }
            var need = parseFloat((qtyInput && qtyInput.value) ? qtyInput.value : '0') || 0;
            stockCell.style.color = (need > info.total) ? '#dc2626' : (need > info.stock ? '#b45309' : '#15803d');
        }
        checkAnyStockShortage();
    }

    function checkAnyStockShortage() {
        var warn = document.getElementById('matStockWarning');
        if (!warn) return;
        var whId = currentWhId();
        var shortage = false;
        document.querySelectorAll('#matRowsBody .mat-row').forEach(function (row) {
            var sel = row.querySelector('.mat-item-select');
            var qtyInput = row.querySelector('.mat-qty-input');
            if (!sel || !sel.value || !qtyInput) return;
            var opt = sel.options[sel.selectedIndex];
            var info = stockForOption(opt, whId);
            var need = parseFloat(qtyInput.value || '0') || 0;
            if (need > info.stock) shortage = true;
        });
        warn.style.display = shortage ? 'block' : 'none';
    }

    var tbody = document.getElementById('matRowsBody');
    var addBtn = document.getElementById('btnAddMatRow');
    if (tbody && addBtn) {
        addBtn.addEventListener('click', function () {
            var firstRow = tbody.querySelector('.mat-row');
            if (!firstRow) return;
            var clone = firstRow.cloneNode(true);
            clone.querySelector('.mat-item-select').value = '';
            clone.querySelector('.mat-qty-input').value = '';
            clone.querySelector('input[name="mat_notes[]"]').value = '';
            clone.querySelector('.mat-stock-cell').textContent = '-';
            clone.querySelector('.mat-stock-cell').style.color = '#334155';
            tbody.appendChild(clone);
        });

        tbody.addEventListener('change', function (e) {
            if (e.target.classList.contains('mat-item-select')) {
                refreshRowInfo(e.target.closest('.mat-row'));
            }
        });
        tbody.addEventListener('input', function (e) {
            if (e.target.classList.contains('mat-qty-input')) {
                refreshRowInfo(e.target.closest('.mat-row'));
            }
        });
        tbody.addEventListener('click', function (e) {
            var rm = e.target.closest('.btn-remove-mat');
            if (rm) {
                var rows = tbody.querySelectorAll('.mat-row');
                if (rows.length <= 1) {
                    if (typeof window.siaToast === 'function') {
                        window.siaToast('warning', 'Minimal satu baris bahan baku harus ada pada SPK.');
                    }
                    return;
                }
                rm.closest('.mat-row').remove();
                checkAnyStockShortage();
            }
        });
    }
    var whSelEl = document.getElementById('selectWhMat');
    if (whSelEl) {
        whSelEl.addEventListener('change', function () {
            document.querySelectorAll('#matRowsBody .mat-row').forEach(refreshRowInfo);
        });
    }

    document.querySelectorAll('#matRowsBody .mat-row').forEach(refreshRowInfo);
})();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
