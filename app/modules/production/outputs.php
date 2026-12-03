<?php
/**
 * Modul Produksi: Input Realisasi Produksi, Hasil Selesai, & Scrap Afkir
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Sesuai Acuan Desain: Input Data Realisasi Produksi (Produksi).png
 */

$pageTitle = 'Input Data Realisasi Produksi & Move Ticket';
$breadcrumbCategory = 'Produksi';

$db = getDbConnection();
$user = currentUser();

$activeTab = $_GET['tab'] ?? 'input';
$selectedPdoId = (int)($_GET['pdo_id'] ?? ($_POST['production_order_id'] ?? 0));
$selectedPdo = null;

// Ambil SPK yang siap realisasi (In Progress, Rework, Waiting QC, dan bahan baku sudah dikeluarkan)
$runningOrders = $db->query("
    SELECT pdo.*, i.name AS product_name, i.code AS product_code, u.name AS unit_name,
           b.code AS bom_code, wm.name AS wh_mat_name, wo.name AS wh_out_name
    FROM production_orders pdo
    JOIN items i ON pdo.product_item_id = i.id
    LEFT JOIN units u ON i.unit_id = u.id
    LEFT JOIN boms b ON pdo.bom_id = b.id
    JOIN warehouses wm ON pdo.warehouse_material_id = wm.id
    JOIN warehouses wo ON pdo.warehouse_output_id = wo.id
    WHERE pdo.status IN ('in_progress', 'rework', 'waiting_qc')
      AND EXISTS (
          SELECT 1 FROM material_issues mi
          WHERE mi.production_order_id = pdo.id AND mi.status = 'issued'
      )
    ORDER BY CASE WHEN pdo.status IN ('in_progress', 'rework') THEN 1 ELSE 2 END, pdo.id DESC
")->fetchAll();

if ($selectedPdoId <= 0 && !empty($runningOrders)) {
    $selectedPdoId = (int)$runningOrders[0]['id'];
}

$selectedPdoIssuedCount = 0;
$selectedPdoCanRealize = false;
$realizationBlockReason = '';

if ($selectedPdoId > 0) {
    $stmtPdo = $db->prepare("
        SELECT pdo.*, i.name AS product_name, i.code AS product_code, i.cost_price, u.name AS unit_name,
               b.code AS bom_code, wm.name AS wh_mat_name, wo.name AS wh_out_name
        FROM production_orders pdo
        JOIN items i ON pdo.product_item_id = i.id
        LEFT JOIN units u ON i.unit_id = u.id
        LEFT JOIN boms b ON pdo.bom_id = b.id
        JOIN warehouses wm ON pdo.warehouse_material_id = wm.id
        JOIN warehouses wo ON pdo.warehouse_output_id = wo.id
        WHERE pdo.id = :id
    ");
    $stmtPdo->execute([':id' => $selectedPdoId]);
    $selectedPdo = $stmtPdo->fetch();

    if ($selectedPdo) {
        $stmtMiCnt = $db->prepare("SELECT COUNT(*) FROM material_issues WHERE production_order_id = :id AND status = 'issued'");
        $stmtMiCnt->execute([':id' => $selectedPdoId]);
        $selectedPdoIssuedCount = (int)$stmtMiCnt->fetchColumn();

        if (!in_array($selectedPdo['status'], ['in_progress', 'rework', 'waiting_qc'], true)) {
            $realizationBlockReason = "SPK {$selectedPdo['po_number']} berstatus '" . strtoupper($selectedPdo['status']) . "' dan belum siap untuk realisasi produksi.";
        } elseif ($selectedPdoIssuedCount <= 0) {
            $realizationBlockReason = "Pengeluaran bahan baku (Material Issue) untuk SPK {$selectedPdo['po_number']} belum diproses. Selesaikan pengeluaran bahan terlebih dahulu sebelum mencatat realisasi produksi.";
        } else {
            $selectedPdoCanRealize = true;
        }
    }
}

$allMachines = $db->query("SELECT * FROM machines WHERE status = 'active' ORDER BY id ASC")->fetchAll();

$errors = [];

// Handle Submit Realisasi Output
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_realization'])) {
    requireCsrf();

    $pdoId        = (int)($_POST['production_order_id'] ?? 0);
    $outputDate   = trim($_POST['output_date'] ?? date('Y-m-d'));
    $shift        = trim($_POST['shift'] ?? 'Shift 1 (07:00 - 15:00)');
    $machineId    = (int)($_POST['machine_id'] ?? 0);
    $machineName  = trim($_POST['machine_name'] ?? '');
    $laborHours   = parseDecimal($_POST['labor_hours'] ?? 0);
    $machineHours = parseDecimal($_POST['machine_hours'] ?? 0);
    $qtyGood      = parseDecimal($_POST['qty_good'] ?? 0);
    $qtyRework    = parseDecimal($_POST['qty_rework'] ?? 0);
    $qtyScrap     = parseDecimal($_POST['qty_scrap'] ?? 0);
    $defectCat    = trim($_POST['defect_category'] ?? 'Gosong / Suhu Oven');
    $defectNotes  = trim($_POST['defect_notes'] ?? '');
    $disposition  = trim($_POST['scrap_disposition'] ?? 'Daur Ulang Pakan Ternak');
    $binLocation  = trim($_POST['bin_location'] ?? 'Rak Karantina QC');
    $batchNumber  = trim($_POST['batch_number'] ?? '');
    $expiryDate   = trim($_POST['expiry_date'] ?? date('Y-m-d', strtotime('+1 year')));

    if (!$selectedPdo || (int)$selectedPdo['id'] !== $pdoId) {
        $errors[] = 'Data Perintah Produksi tidak valid.';
    } elseif (!$selectedPdoCanRealize) {
        $errors[] = $realizationBlockReason ?: 'SPK belum memenuhi prasyarat pengeluaran bahan baku dan status pelaksanaan.';
    }
    if ($qtyGood <= 0 && $qtyRework <= 0 && $qtyScrap <= 0) {
        $errors[] = 'Kuantitas hasil produksi (Good, Rework, atau Scrap) harus lebih dari 0.';
    }
    if ($laborHours < 0 || $machineHours < 0) {
        $errors[] = 'Jam tenaga kerja dan jam mesin tidak boleh bernilai negatif.';
    }

    // Lookup mesin jika dipilih via machine_id atau machine_name
    $machineRow = null;
    if ($machineId > 0) {
        $stmtM = $db->prepare("SELECT * FROM machines WHERE id = :id");
        $stmtM->execute([':id' => $machineId]);
        $machineRow = $stmtM->fetch(PDO::FETCH_ASSOC);
    } elseif ($machineName !== '') {
        $stmtM = $db->prepare("SELECT * FROM machines WHERE name = :name LIMIT 1");
        $stmtM->execute([':name' => $machineName]);
        $machineRow = $stmtM->fetch(PDO::FETCH_ASSOC);
        if ($machineRow) {
            $machineId = (int)$machineRow['id'];
        }
    }
    if ($machineRow && in_array($machineRow['status'], ['maintenance', 'offline'], true)) {
        $errors[] = "Mesin {$machineRow['name']} berstatus '{$machineRow['status']}' dan tidak boleh digunakan.";
    }
    if ($machineRow && $machineName === '') {
        $machineName = $machineRow['name'];
    }

    if (empty($errors)) {
        $db->beginTransaction();
        try {
            if (empty($batchNumber)) {
                $batchNumber = sprintf('BATCH-FG-%s-%s-%03d', date('Ymd'), $pdoId, random_int(100, 999));
            }

            // Cegah duplikasi batch pada double submit atau bentrok batch_number di product_batches
            $stmtDupBatch = $db->prepare("SELECT id FROM production_outputs WHERE batch_number = :bnum LIMIT 1");
            $stmtDupBatch->execute([':bnum' => $batchNumber]);
            $stmtDupPb = $db->prepare("SELECT id FROM product_batches WHERE batch_number = :bnum LIMIT 1");
            $stmtDupPb->execute([':bnum' => $batchNumber]);
            if ($stmtDupBatch->fetchColumn() || $stmtDupPb->fetchColumn()) {
                throw new Exception("Nomor Batch {$batchNumber} sudah digunakan sebelumnya. Gunakan nomor batch unik.");
            }

            // 1. Buat antrean QC otomatis (Pending QC) jika ada hasil good/rework
            $qcId = null;
            if ($qtyGood > 0 || $qtyRework > 0) {
                $inspNumber = generateDocNumber('QC', 'qc_inspections', 'inspection_number');
                $stmtQc = $db->prepare("
                    INSERT INTO qc_inspections
                    (inspection_number, ref_type, ref_id, inspection_date, inspector_id, parameters, result, findings, notes, created_by, created_at)
                    VALUES
                    (:inum, 'production', :pdo_id, :idate, :ins_id, :params, 'pending', :find, :notes, :uid, NOW())
                ");
                $stmtQc->execute([
                    ':inum'   => $inspNumber,
                    ':pdo_id' => $pdoId,
                    ':idate'  => $outputDate,
                    ':ins_id' => $user['id'],
                    ':params' => "Batch: {$batchNumber} | Kondisi Kemasan, Berat Netto, Suhu, Visual, Tgl Kedaluwarsa ({$expiryDate})",
                    ':find'   => 'Menunggu Pemeriksaan Lab QC (Karantina)',
                    ':notes'  => "Realisasi {$selectedPdo['po_number']} ({$shift}) - Good: {$qtyGood}, Rework: {$qtyRework}, Scrap: {$qtyScrap}",
                    ':uid'    => $user['id'],
                ]);
                $qcId = (int)$db->lastInsertId();
            }

            // 2. Simpan ke production_outputs dengan status pending_qc (BELUM masuk stok tersedia!)
            $outStatus = ($qtyGood > 0 || $qtyRework > 0) ? 'pending_qc' : 'failed';
            $stmtOut = $db->prepare("
                INSERT INTO production_outputs
                (production_order_id, batch_number, expiry_date, output_date, qty_good, qty_rework, qty_scrap, labor_hours, machine_hours, qc_inspection_id, warehouse_id, machine_id, notes, status, created_by, created_at)
                VALUES
                (:pdo_id, :bnum, :edate, :odate, :good, :rework, :scrap, :lhrs, :mhrs, :qcid, :wh_id, :mach_id, :notes, :status, :uid, NOW())
            ");
            $outNotes = "Shift: {$shift} | Mesin: {$machineName} | Lokasi: {$binLocation} | Batch: {$batchNumber}";
            $stmtOut->execute([
                ':pdo_id'  => $pdoId,
                ':bnum'    => $batchNumber,
                ':edate'   => $expiryDate,
                ':odate'   => $outputDate,
                ':good'    => $qtyGood,
                ':rework'  => $qtyRework,
                ':scrap'   => $qtyScrap,
                ':lhrs'    => $laborHours,
                ':mhrs'    => $machineHours,
                ':qcid'    => $qcId,
                ':wh_id'   => $selectedPdo['warehouse_output_id'],
                ':mach_id' => $machineId > 0 ? $machineId : null,
                ':notes'   => $outNotes,
                ':status'  => $outStatus,
                ':uid'     => $user['id'],
            ]);
            $outputId = (int)$db->lastInsertId();

            // 3. Jika ada scrap, catat ke scrap_records
            if ($qtyScrap > 0) {
                $fullScrapReason = "[Kategori: {$defectCat}] [Disposisi: {$disposition}] " . ($defectNotes !== '' ? $defectNotes : 'Produk cacat produksi');
                $stmtScrap = $db->prepare("
                    INSERT INTO scrap_records
                    (production_order_id, production_output_id, item_id, qty, reason, scrap_date, created_by, created_at)
                    VALUES
                    (:pdo_id, :out_id, :item_id, :qty, :reason, :sdate, :uid, NOW())
                ");
                $stmtScrap->execute([
                    ':pdo_id'  => $pdoId,
                    ':out_id'  => $outputId,
                    ':item_id' => $selectedPdo['product_item_id'],
                    ':qty'     => $qtyScrap,
                    ':reason'  => $fullScrapReason,
                    ':sdate'   => $outputDate,
                    ':uid'     => $user['id'],
                ]);
            }

            // 4. Bentuk Batch Karantina (mfg_date = tanggal produksi, status = 'quarantine') & Move Ticket in_transit
            if ($qtyGood > 0) {
                $stmtBatch = $db->prepare("
                    INSERT INTO product_batches
                    (batch_number, item_id, warehouse_id, production_order_id, qc_inspection_id, initial_qty, current_qty, mfg_date, expiry_date, status, notes, created_at)
                    VALUES
                    (:bnum, :item_id, :wh_id, :pdo_id, :qcid, :init_qty, :cur_qty, :mdate, :edate, 'quarantine', :notes, NOW())
                ");
                $stmtBatch->execute([
                    ':bnum'     => $batchNumber,
                    ':item_id'  => $selectedPdo['product_item_id'],
                    ':wh_id'    => $selectedPdo['warehouse_output_id'],
                    ':pdo_id'   => $pdoId,
                    ':qcid'     => $qcId,
                    ':init_qty' => $qtyGood,
                    ':cur_qty'  => $qtyGood,
                    ':mdate'    => $outputDate,
                    ':edate'    => $expiryDate,
                    ':notes'    => "Karantina Menunggu QC - {$selectedPdo['po_number']}",
                ]);

                $moveTicketNum = generateDocNumber('MT', 'move_tickets', 'ticket_number');
                $stmtMt = $db->prepare("
                    INSERT INTO move_tickets
                    (ticket_number, production_order_id, from_station, to_station, move_date, qty_moved, status, transferred_by, notes, created_at)
                    VALUES
                    (:tnum, :pdo_id, 'Lantai Manufaktur / Packing', :to_st, NOW(), :qty, 'in_transit', :uid, :notes, NOW())
                ");
                $stmtMt->execute([
                    ':tnum'   => $moveTicketNum,
                    ':pdo_id' => $pdoId,
                    ':to_st'  => $selectedPdo['wh_out_name'] . ' (Karantina QC)',
                    ':qty'    => $qtyGood,
                    ':uid'    => $user['id'],
                    ':notes'  => "Batch: {$batchNumber} | Lokasi: {$binLocation} | Menunggu Rilis QC",
                ]);
            }

            // 5. Catat aktivitas mesin & biaya aktual tenaga kerja / BOP mesin (tanpa angka persentase acak)
            if ($machineId > 0 && $machineHours > 0) {
                $durMin = (int)round($machineHours * 60);
                $stmtMl = $db->prepare("
                    INSERT INTO machine_logs (production_order_id, machine_id, machine_name, start_time, end_time, duration_minutes, operator, notes, created_by, created_at)
                    VALUES (:pdo_id, :mid, :mname, NOW(), DATE_ADD(NOW(), INTERVAL :dur MINUTE), :dur2, :op, :notes, :uid, NOW())
                ");
                $stmtMl->execute([
                    ':pdo_id' => $pdoId,
                    ':mid'    => $machineId,
                    ':mname'  => $machineName,
                    ':dur'    => $durMin,
                    ':dur2'   => $durMin,
                    ':op'     => $user['full_name'],
                    ':notes'  => "Realisasi batch {$batchNumber} ({$shift})",
                    ':uid'    => $user['id'],
                ]);

                $machRate = $machineRow ? (float)$machineRow['hourly_rate'] : 0.0;
                if ($machRate > 0) {
                    $bopAmount = round($machineHours * $machRate, 2);
                    $db->prepare("
                        INSERT INTO production_costs (production_order_id, cost_type, description, amount, notes, created_by, created_at)
                        VALUES (:pdo_id, 'overhead', :desc, :amt, :notes, :uid, NOW())
                    ")->execute([
                        ':pdo_id' => $pdoId,
                        ':desc'   => "Biaya Mesin {$machineName} ({$machineHours} jam @ Rp " . number_format($machRate, 0, ',', '.') . ")",
                        ':amt'    => $bopAmount,
                        ':notes'  => "Batch {$batchNumber}",
                        ':uid'    => $user['id'],
                    ]);
                }
            }

            if ($laborHours > 0) {
                $laborHourlyRate = 35000.00; // Tarif upah standar tenaga kerja pabrik per jam
                $laborAmount = round($laborHours * $laborHourlyRate, 2);
                $db->prepare("
                    INSERT INTO production_costs (production_order_id, cost_type, description, amount, notes, created_by, created_at)
                    VALUES (:pdo_id, 'labor', :desc, :amt, :notes, :uid, NOW())
                ")->execute([
                    ':pdo_id' => $pdoId,
                    ':desc'   => "Biaya Tenaga Kerja Langsung ({$laborHours} jam @ Rp " . number_format($laborHourlyRate, 0, ',', '.') . ")",
                    ':amt'    => $laborAmount,
                    ':notes'  => "Batch {$batchNumber}",
                    ':uid'    => $user['id'],
                ]);
            }

            // 6. Update status SPK menjadi waiting_qc (actual_qty bertambah setelah QC meloloskan barang jadi)
            $newScrap = (float)$selectedPdo['scrap_qty'] + $qtyScrap;
            $newOrderStatus = ($qtyGood > 0 || $qtyRework > 0) ? 'waiting_qc' : $selectedPdo['status'];
            $db->prepare("
                UPDATE production_orders
                SET scrap_qty = :scrap, status = :status, actual_start = COALESCE(actual_start, :ostart),
                    updated_at = NOW(), updated_by = :uid
                WHERE id = :id
            ")->execute([
                ':scrap'  => $newScrap,
                ':status' => $newOrderStatus,
                ':ostart' => $outputDate,
                ':uid'    => $user['id'],
                ':id'     => $pdoId,
            ]);

            // 7. Kirim notifikasi ke QC untuk pemeriksaan batch
            if ($qcId && class_exists('NotificationService')) {
                NotificationService::create([
                    'user_id'   => null,
                    'role_code' => 'qc',
                    'title'     => "Antrean QC Baru: {$selectedPdo['po_number']}",
                    'message'   => "Batch {$batchNumber} ({$selectedPdo['product_name']}) sebanyak " . formatNumber($qtyGood, 2) . " {$selectedPdo['unit_name']} menunggu inspeksi QC sebelum rilis ke Gudang Barang Jadi.",
                    'type'      => 'warning',
                    'category'  => 'qc',
                    'link'      => 'index.php?page=production/qc_inspections&tab=pending',
                    'ref_type'  => 'qc_inspection',
                    'ref_id'    => $qcId,
                ]);
            }

            logAudit($user['id'], 'output_realization', 'production_orders', $pdoId, null, [
                'output_id' => $outputId,
                'qc_id'     => $qcId,
                'good'      => $qtyGood,
                'rework'    => $qtyRework,
                'scrap'     => $qtyScrap,
                'batch'     => $batchNumber,
                'status'    => $outStatus,
            ]);

            $db->commit();
            setFlash('success', "Realisasi produksi {$selectedPdo['po_number']} (Batch: {$batchNumber}) berhasil dicatat ke karantina Menunggu QC. Barang jadi akan masuk stok tersedia setelah dinyatakan LOLOS oleh QC.");
            header('Location: index.php?page=production/outputs&tab=good');
            exit;
        } catch (Exception $e) {
            $db->rollBack();
            $errors[] = 'Gagal menyimpan realisasi produksi: ' . $e->getMessage();
        }
    }
}

// Fetch Good Outputs
$outputs = $db->query("
    SELECT po.*, pdo.po_number, i.name AS product_name, i.code AS product_code, u.name AS unit_name,
           w.name AS warehouse_name, usr.full_name AS recorder_name
    FROM production_outputs po
    JOIN production_orders pdo ON po.production_order_id = pdo.id
    JOIN items i ON pdo.product_item_id = i.id
    LEFT JOIN units u ON i.unit_id = u.id
    JOIN warehouses w ON po.warehouse_id = w.id
    LEFT JOIN users usr ON po.created_by = usr.id
    ORDER BY po.id DESC
    LIMIT 20
")->fetchAll();

// Fetch Scrap Records
$scraps = $db->query("
    SELECT sr.*, pdo.po_number, i.name AS item_name, u.name AS unit_name, usr.full_name AS recorder_name
    FROM scrap_records sr
    JOIN production_orders pdo ON sr.production_order_id = pdo.id
    JOIN items i ON sr.item_id = i.id
    LEFT JOIN units u ON i.unit_id = u.id
    LEFT JOIN users usr ON sr.created_by = usr.id
    ORDER BY sr.id DESC
    LIMIT 20
")->fetchAll();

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
.tab-nav-item:hover { color: #EE2726; }
.tab-nav-item.active { color: #EE2726; border-bottom-color: #EE2726; }

.realization-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    margin-bottom: 20px;
    overflow: hidden;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
}
.realization-header {
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    padding: 14px 18px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.realization-title {
    font-size: 14px;
    font-weight: 700;
    color: #1e293b;
    margin: 0;
    display: flex;
    align-items: center;
    gap: 8px;
}
.realization-body {
    padding: 18px;
}
.yield-metric-box {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 14px 18px;
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    text-align: center;
}
@media (max-width: 768px) {
    .yield-metric-box { grid-template-columns: repeat(2, 1fr); }
}
</style>

<!-- Header & Breadcrumb -->
<div class="page-header" style="margin-bottom: 18px;">
    <div>
        <div style="font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">
            <span>Produksi</span> &nbsp;/&nbsp; 
            <span>Eksekusi Produksi</span> &nbsp;/&nbsp; 
            <span style="color: #EE2726;">Input Realisasi Produksi</span>
        </div>
        <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
            Input Data Realisasi Produksi &amp; Move Ticket
        </h1>
        <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
            Pencatatan batch hasil produksi aktual, pemilahan produk lolos standar (good), produk cacat/afkir (scrap), dan serah terima ke gudang barang jadi
        </div>
    </div>
    <div class="page-actions" style="display: flex; gap: 8px;">
        <a href="index.php?page=production/orders" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
            &laquo; Kembali ke SPK
        </a>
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
    <a href="index.php?page=production/outputs&tab=input" class="tab-nav-item <?= $activeTab === 'input' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
        Form Input Realisasi Batch
    </a>
    <a href="index.php?page=production/outputs&tab=good" class="tab-nav-item <?= $activeTab === 'good' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
        Barang Jadi Selesai (Good)
        <span style="font-size: 11px; background: #dcfce7; color: #166534; padding: 2px 7px; border-radius: 9999px;">
            <?= count($outputs) ?>
        </span>
    </a>
    <a href="index.php?page=production/outputs&tab=scrap" class="tab-nav-item <?= $activeTab === 'scrap' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
        Catatan Scrap &amp; Afkir
        <span style="font-size: 11px; background: #fee2e2; color: #991b1b; padding: 2px 7px; border-radius: 9999px;">
            <?= count($scraps) ?>
        </span>
    </a>
</div>

<!-- ============================================== -->
<!-- TAB 1: FORM INPUT REALISASI PRODUKSI           -->
<!-- ============================================== -->
<?php if ($activeTab === 'input'): ?>

    <!-- Step 1: Pilih SPK Terkait -->
    <div class="card" style="margin-bottom: 20px;">
        <div class="card-header" style="background: #f8fafc; padding: 12px 18px;">
            <span class="card-title" style="font-size: 13.5px; font-weight: 700; color: #1e293b;">
                Pilih Perintah Produksi (SPK) yang Sedang Berjalan
            </span>
        </div>
        <div class="card-body" style="padding: 16px 18px;">
            <form action="index.php" method="GET" style="display: flex; gap: 12px; align-items: center; margin: 0;">
                <input type="hidden" name="page" value="production/outputs">
                <input type="hidden" name="tab" value="input">
                <div style="flex: 1;">
                    <select name="pdo_id" class="form-control" style="font-size: 13.5px; font-weight: 600;" onchange="this.form.submit()">
                        <option value="">-- Pilih SPK yang Sedang Diproduksi --</option>
                        <?php foreach ($runningOrders as $ro): ?>
                            <option value="<?= $ro['id'] ?>" <?= ($selectedPdo && $selectedPdo['id'] == $ro['id']) ? 'selected' : '' ?>>
                                <?= e($ro['po_number']) ?> &bull; <?= e($ro['product_name']) ?> (Target: <?= number_format($ro['target_qty']) ?> <?= e($ro['unit_name']) ?>) [<?= strtoupper($ro['status']) ?>]
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
                    Muat Data SPK
                </button>
            </form>
        </div>
    </div>

    <?php if ($selectedPdo && !$selectedPdoCanRealize): ?>
        <div class="alert alert-danger" style="border-radius: 8px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
            <div>
                <strong>Realisasi Produksi Diblokir:</strong> <?= e($realizationBlockReason) ?>
            </div>
            <a href="index.php?page=production/material_issues&tab=issue&pdo_id=<?= $selectedPdo['id'] ?>" class="btn btn-sm btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700;">
                Proses Pengeluaran Bahan &rarr;
            </a>
        </div>
    <?php elseif ($selectedPdo && $selectedPdoCanRealize): ?>
        
        <form action="index.php?page=production/outputs&tab=input&pdo_id=<?= $selectedPdo['id'] ?>" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="submit_realization" value="1">
            <input type="hidden" name="production_order_id" value="<?= $selectedPdo['id'] ?>">

            <!-- Card 1: Informasi SPK & Shift Operasional -->
            <div class="realization-card">
                <div class="realization-header">
                    <h3 class="realization-title">
                        <svg width="18" height="18" fill="none" stroke="#64748b" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                        Informasi SPK &amp; Shift Pelaksanaan
                    </h3>
                    <span style="font-size: 11.5px; font-weight: 700; color: #1e40af; background: #dbeafe; padding: 2px 8px; border-radius: 4px;">
                        Target SPK: <?= number_format($selectedPdo['target_qty']) ?> <?= e($selectedPdo['unit_name']) ?>
                    </span>
                </div>
                <div class="realization-body">
                    <div class="form-row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label required" style="font-size: 12px; font-weight: 600;">Tanggal Realisasi Output</label>
                                <input type="date" name="output_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label required" style="font-size: 12px; font-weight: 600;">Shift Kerja</label>
                                <select name="shift" class="form-control">
                                    <option value="Shift 1 (07:00 - 15:00)">Shift 1 (07:00 - 15:00)</option>
                                    <option value="Shift 2 (15:00 - 23:00)">Shift 2 (15:00 - 23:00)</option>
                                    <option value="Shift 3 (23:00 - 07:00)">Shift 3 (23:00 - 07:00)</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label required" style="font-size: 12px; font-weight: 600;">Lini / Mesin Eksekusi</label>
                                <select name="machine_name" class="form-control" required>
                                    <?php foreach ($allMachines as $m): ?>
                                        <option value="<?= e($m['name']) ?>"><?= e($m['name']) ?> (<?= e($m['location']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Supervisor / Operator</label>
                                <input type="text" class="form-control" value="<?= e($user['full_name']) ?>" readonly style="background:#f8fafc;">
                            </div>
                        </div>
                    </div>
                    <div class="form-row" style="margin-top:8px;">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Jam Tenaga Kerja (BTKL)</label>
                                <input type="number" name="labor_hours" class="form-control" value="8" min="0" step="0.5" placeholder="Contoh: 8">
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Jam Penggunaan Mesin (BOP)</label>
                                <input type="number" name="machine_hours" class="form-control" value="6" min="0" step="0.5" placeholder="Contoh: 6">
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Kuantitas Rework</label>
                                <input type="number" name="qty_rework" class="form-control" value="0" min="0" step="any">
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Status Batch Awal</label>
                                <input type="text" class="form-control" value="KARANTINA / MENUNGGU QC" readonly style="background:#fffbeb; color:#92400e; font-weight:700; font-size:12px;">
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card 2: Kuantitas Output & Scrap -->
            <div class="realization-card">
                <div class="realization-header">
                    <h3 class="realization-title">
                        <svg width="18" height="18" fill="none" stroke="#64748b" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                        Realisasi Kuantitas Output (Good vs Scrap)
                    </h3>
                </div>
                <div class="realization-body">
                    <div class="form-row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required" style="font-size: 13px; font-weight: 700; color: #166534;">
                                    Kuantitas Produk Lolos Standar (Good Output)
                                </label>
                                <div style="display: flex; gap: 8px;">
                                    <input type="number" id="inputQtyGood" name="qty_good" class="form-control" style="font-weight: 800; font-size: 16px; color: #15803d;" value="<?= max(0, (float)$selectedPdo['target_qty'] - (float)$selectedPdo['actual_qty']) ?>" min="0" step="any" oninput="calculateYield();" required>
                                    <span class="btn btn-secondary" style="font-weight: 600; cursor: default; background: #f1f5f9;">
                                        <?= e($selectedPdo['unit_name']) ?>
                                    </span>
                                </div>
                                <div style="font-size: 11px; color: #64748b; margin-top: 4px;">Masuk karantina (Menunggu QC) sebelum tersedia untuk dijual</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 13px; font-weight: 700; color: #991b1b;">
                                    Kuantitas Produk Cacat / Afkir (Scrap)
                                </label>
                                <div style="display: flex; gap: 8px;">
                                    <input type="number" id="inputQtyScrap" name="qty_scrap" class="form-control" style="font-weight: 800; font-size: 16px; color: #dc2626;" value="0" min="0" step="any" oninput="calculateYield();">
                                    <span class="btn btn-secondary" style="font-weight: 600; cursor: default; background: #f1f5f9;">
                                        <?= e($selectedPdo['unit_name']) ?>
                                    </span>
                                </div>
                                <div style="font-size: 11px; color: #64748b; margin-top: 4px;">Produk gagal spesifikasi / afkir mesin</div>
                            </div>
                        </div>
                    </div>

                    <!-- Panel Metrik Yield & Scrap Rate -->
                    <div class="yield-metric-box">
                        <div>
                            <div style="font-size: 11px; font-weight: 600; color: #64748b;">Target Rencana SPK</div>
                            <div style="font-size: 16px; font-weight: 800; color: #0f172a; margin-top: 2px;">
                                <?= number_format($selectedPdo['target_qty']) ?> <?= e($selectedPdo['unit_name']) ?>
                            </div>
                        </div>
                        <div>
                            <div style="font-size: 11px; font-weight: 600; color: #64748b;">Total Diproses Batch Ini</div>
                            <div id="metricTotalProcessed" style="font-size: 16px; font-weight: 800; color: #0f172a; margin-top: 2px;">
                                <?= number_format($selectedPdo['target_qty']) ?> <?= e($selectedPdo['unit_name']) ?>
                            </div>
                        </div>
                        <div>
                            <div style="font-size: 11px; font-weight: 600; color: #166534;">Tingkat Efisiensi (Yield)</div>
                            <div id="metricYieldPct" style="font-size: 16px; font-weight: 800; color: #16a34a; margin-top: 2px;">
                                100.0%
                            </div>
                        </div>
                        <div>
                            <div style="font-size: 11px; font-weight: 600; color: #991b1b;">Tingkat Cacat (Scrap Rate)</div>
                            <div id="metricScrapPct" style="font-size: 16px; font-weight: 800; color: #dc2626; margin-top: 2px;">
                                0.0%
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card 3: Klasifikasi Penyebab Scrap / Defect -->
            <div class="realization-card">
                <div class="realization-header">
                    <h3 class="realization-title">
                        <svg width="18" height="18" fill="none" stroke="#64748b" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                        Klasifikasi Cacat &amp; Disposisi Scrap (Jika Ada)
                    </h3>
                </div>
                <div class="realization-body">
                    <div class="form-row">
                        <div class="col-md-4">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Kategori Penyebab Defect</label>
                                <select name="defect_category" class="form-control">
                                    <option value="Gosong / Suhu Oven Terlalu Tinggi">Gosong / Suhu Oven Terlalu Tinggi</option>
                                    <option value="Patah / Hancur saat Conveyor & Packing">Patah / Hancur saat Conveyor &amp; Packing</option>
                                    <option value="Kemasan Rusak / Seal Bocor">Kemasan Rusak / Seal Bocor</option>
                                    <option value="Berat Tidak Sesuai Spesifikasi (Underweight)">Berat Tidak Sesuai Spesifikasi (Underweight)</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Tindakan Disposisi Scrap</label>
                                <select name="scrap_disposition" class="form-control">
                                    <option value="Daur Ulang Pakan Ternak (Animal Feed)">Daur Ulang Pakan Ternak (Animal Feed)</option>
                                    <option value="Pemusnahan Limbah Pabrik">Pemusnahan Limbah Pabrik</option>
                                    <option value="Rework / Repacking Kemasan">Rework / Repacking Kemasan</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Catatan Tambahan Defect</label>
                                <input type="text" name="defect_notes" class="form-control" placeholder="Contoh: Terjadi lonjakan suhu oven di menit ke-45">
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card 4: Informasi Batch & Gudang Penerimaan (Move Ticket) -->
            <div class="realization-card">
                <div class="realization-header">
                    <h3 class="realization-title">
                        <svg width="18" height="18" fill="none" stroke="#64748b" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
                        Penerimaan Barang Jadi &amp; Nomor Batch (FEFO)
                    </h3>
                </div>
                <div class="realization-body">
                    <div class="form-row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label required" style="font-size: 12px; font-weight: 600;">Nomor Batch Baru</label>
                                <?php
                                $batchPrefix = 'BATCH-FG-' . date('Ymd') . '-';
                                $stmtLastB = $db->prepare("
                                    SELECT batch_number FROM (
                                        SELECT batch_number FROM product_batches WHERE batch_number LIKE :p1
                                        UNION ALL
                                        SELECT batch_number FROM production_outputs WHERE batch_number LIKE :p2
                                    ) t ORDER BY batch_number DESC LIMIT 1
                                ");
                                $stmtLastB->execute([':p1' => $batchPrefix . '%', ':p2' => $batchPrefix . '%']);
                                $lastB = $stmtLastB->fetchColumn();
                                $nextSeq = 1;
                                if ($lastB && preg_match('/-(\d+)$/', $lastB, $bm)) {
                                    $nextSeq = (int)$bm[1] + 1;
                                }
                                $defaultBatchNum = $batchPrefix . str_pad((string)$nextSeq, 3, '0', STR_PAD_LEFT);
                                ?>
                                <input type="text" name="batch_number" class="form-control" style="font-weight: 700; color: #0f172a;" value="<?= e($defaultBatchNum) ?>" required>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label required" style="font-size: 12px; font-weight: 600;">Tanggal Kadaluarsa (Expired Date)</label>
                                <input type="date" name="expiry_date" class="form-control" value="<?= date('Y-m-d', strtotime('+1 year')) ?>" required>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Gudang Penyimpanan Tujuan</label>
                                <input type="text" class="form-control" value="<?= e($selectedPdo['wh_out_name']) ?>" readonly style="background:#f8fafc; font-weight: 600;">
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label" style="font-size: 12px; font-weight: 600;">Lokasi Rak / Bin</label>
                                <input type="text" name="bin_location" class="form-control" value="Rak A-04" placeholder="Contoh: Rak A-04">
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="card-footer" style="background: #f8fafc; padding: 14px 18px; display: flex; justify-content: space-between; align-items: center;">
                    <div style="font-size: 12px; color: #64748b;">
                        * Penyerahan hasil produksi otomatis menerbitkan <strong>Move Ticket</strong> dan memotong WIP ke persediaan barang jadi.
                    </div>
                    <button type="submit" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700; padding: 10px 24px; font-size: 14px; display: inline-flex; align-items: center; gap: 8px;">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                        Submit Realisasi &amp; Cetak Move Ticket
                    </button>
                </div>
            </div>

        </form>

    <?php endif; ?>

<!-- ============================================== -->
<!-- TAB 2: DAFTAR BARANG JADI SELESAI (GOOD)       -->
<!-- ============================================== -->
<?php elseif ($activeTab === 'good'): ?>

    <div class="card" style="border-radius: 10px; overflow: hidden;">
        <div class="card-header" style="background: #f8fafc; padding: 14px 18px;">
            <span class="card-title" style="font-size: 14px; font-weight: 700; color: #1e293b;">
                Riwayat Barang Jadi Lulus Standar (Masuk Persediaan Gudang)
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-striped" style="font-size: 13px;">
                <thead>
                    <tr>
                        <th style="padding: 12px 14px;">No. SPK Produksi</th>
                        <th style="padding: 12px 14px;">Tanggal Output</th>
                        <th style="padding: 12px 14px;">Produk Jadi</th>
                        <th class="text-right" style="padding: 12px 14px;">Kuantitas Lulus</th>
                        <th style="padding: 12px 14px;">Gudang Penyimpanan</th>
                        <th style="padding: 12px 14px;">Petugas Pencatat</th>
                        <th class="text-center" style="padding: 12px 14px;">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($outputs)): ?>
                        <tr><td colspan="7" class="text-center text-muted" style="padding: 24px;">Belum ada hasil barang jadi yang dicatat.</td></tr>
                    <?php else: ?>
                        <?php foreach ($outputs as $out): ?>
                            <tr>
                                <td style="padding: 12px 14px;">
                                    <a href="index.php?page=production/order_detail&id=<?= $out['production_order_id'] ?>" style="color: #EE2726; font-weight: 700; text-decoration: none;">
                                        <?= e($out['po_number']) ?>
                                    </a>
                                </td>
                                <td style="padding: 12px 14px;"><?= formatDate($out['output_date']) ?></td>
                                <td style="padding: 12px 14px;">
                                    <strong><?= e($out['product_name']) ?></strong>
                                    <div style="font-size: 11px; color: #64748b;"><?= e($out['product_code']) ?></div>
                                </td>
                                <td class="text-right" style="padding: 12px 14px; font-weight: 800; color: #15803d; font-size: 14px;">
                                    <?= number_format($out['qty_good']) ?> <?= e($out['unit_name']) ?>
                                </td>
                                <td style="padding: 12px 14px;"><?= e($out['warehouse_name']) ?></td>
                                <td style="padding: 12px 14px;"><?= e($out['recorder_name'] ?: 'Petugas Produksi') ?></td>
                                <td class="text-center" style="padding: 12px 14px;">
                                    <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                        Lolos Standar
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<!-- ============================================== -->
<!-- TAB 3: DAFTAR CATATAN SCRAP & AFKIR            -->
<!-- ============================================== -->
<?php elseif ($activeTab === 'scrap'): ?>

    <div class="card" style="border-radius: 10px; overflow: hidden; border-left: 4px solid #dc2626;">
        <div class="card-header" style="background: #f8fafc; padding: 14px 18px;">
            <span class="card-title" style="font-size: 14px; font-weight: 700; color: #991b1b;">
                Catatan Produk Gagal, Remuk, &amp; Afkir (Scrap Records)
            </span>
        </div>
        <div class="table-responsive">
            <table class="table" style="font-size: 13px;">
                <thead>
                    <tr style="background: #fef2f2;">
                        <th style="padding: 12px 14px;">No. SPK Produksi</th>
                        <th style="padding: 12px 14px;">Tanggal Scrap</th>
                        <th style="padding: 12px 14px;">Item / Produk Afkir</th>
                        <th class="text-right" style="padding: 12px 14px;">Kuantitas Afkir</th>
                        <th style="padding: 12px 14px;">Penyebab &amp; Disposisi</th>
                        <th style="padding: 12px 14px;">Petugas Pencatat</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($scraps)): ?>
                        <tr><td colspan="6" class="text-center text-muted" style="padding: 24px;">Tidak ada catatan scrap produksi.</td></tr>
                    <?php else: ?>
                        <?php foreach ($scraps as $sc): ?>
                            <tr>
                                <td style="padding: 12px 14px;">
                                    <a href="index.php?page=production/order_detail&id=<?= $sc['production_order_id'] ?>" style="color: #EE2726; font-weight: 700; text-decoration: none;">
                                        <?= e($sc['po_number']) ?>
                                    </a>
                                </td>
                                <td style="padding: 12px 14px;"><?= formatDate($sc['scrap_date']) ?></td>
                                <td style="padding: 12px 14px;"><strong><?= e($sc['item_name']) ?></strong></td>
                                <td class="text-right" style="padding: 12px 14px; font-weight: 800; color: #dc2626; font-size: 14px;">
                                    <?= number_format($sc['qty']) ?> <?= e($sc['unit_name']) ?>
                                </td>
                                <td style="padding: 12px 14px; font-size: 12px; color: #475569;"><?= e($sc['reason']) ?></td>
                                <td style="padding: 12px 14px;"><?= e($sc['recorder_name'] ?: 'Petugas Produksi') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php endif; ?>

<script>
function calculateYield() {
    var good = parseFloat(document.getElementById('inputQtyGood').value) || 0;
    var scrap = parseFloat(document.getElementById('inputQtyScrap').value) || 0;
    var total = good + scrap;

    document.getElementById('metricTotalProcessed').textContent = total.toLocaleString('id-ID');
    
    if (total > 0) {
        var yieldPct = (good / total) * 100;
        var scrapPct = (scrap / total) * 100;
        document.getElementById('metricYieldPct').textContent = yieldPct.toFixed(1) + '%';
        document.getElementById('metricScrapPct').textContent = scrapPct.toFixed(1) + '%';
    } else {
        document.getElementById('metricYieldPct').textContent = '0.0%';
        document.getElementById('metricScrapPct').textContent = '0.0%';
    }
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
