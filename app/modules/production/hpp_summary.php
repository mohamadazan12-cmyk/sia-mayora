<?php
/**
 * Modul Produksi: Dashboard HPP & Verifikasi Biaya Manufaktur
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Sesuai Acuan Desain: Dashboard HPP (Produksi).png & Verifikasi Biaya Produksi - Detail PO (Produksi).png
 */

$pageTitle = 'Dashboard Harga Pokok Produksi (HPP)';
$breadcrumbCategory = 'Produksi';

$db = getDbConnection();
$user = currentUser();

$selectedPdoId = (int)($_GET['id'] ?? 0);
$isDetailMode = ($selectedPdoId > 0);

// Handle Finance Manager Verification POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['verify_finance'])) {
    requireCsrf();
    $targetId = (int)($_POST['production_order_id'] ?? 0);
    $notes    = trim($_POST['verification_notes'] ?? 'Diverifikasi dan disahkan oleh Finance & Accounting Manager');

    // Check authorization: Finance or Manager or Admin
    if (!hasRole(['Finance/Treasury', 'Supervisor/Manajer', 'Supervisor / Manajer', 'Administrator', 'finance', 'manajer', 'manager', 'admin'])) {
        setFlash('error', 'Hanya Manajer Keuangan / Supervisor yang berwenang memverifikasi laporan HPP produksi.');
        header('Location: index.php?page=production/hpp_summary&id=' . $targetId);
        exit;
    }

    try {
        $db->beginTransaction();

        // Ambil detail SPK & hitung biaya aktual
        $stmtOrd = $db->prepare("
            SELECT pdo.*, i.name AS product_name, i.cost_price, u.name AS unit_name
            FROM production_orders pdo
            JOIN items i ON pdo.product_item_id = i.id
            LEFT JOIN units u ON i.unit_id = u.id
            WHERE pdo.id = :id
        ");
        $stmtOrd->execute([':id' => $targetId]);
        $ordRow = $stmtOrd->fetch(PDO::FETCH_ASSOC);
        if (!$ordRow) {
            throw new Exception('Data Perintah Produksi (SPK) tidak ditemukan.');
        }

        // Cek apakah sudah pernah diverifikasi atau jurnal HPP sudah pernah diposting (cegah jurnal ganda)
        $stmtDupApp = $db->prepare("SELECT COUNT(*) FROM approvals WHERE entity_type = 'production_hpp' AND entity_id = :id AND decision = 'approved'");
        $stmtDupApp->execute([':id' => $targetId]);
        $alreadyApproved = (int)$stmtDupApp->fetchColumn() > 0;

        $stmtDupJ = $db->prepare("
            SELECT COUNT(*) FROM journal_entries
            WHERE (ref_type IN ('production_hpp', 'production_order') AND ref_id = :id1)
               OR (ref_type = 'production_qc_release' AND ref_id IN (SELECT id FROM production_outputs WHERE production_order_id = :id2))
        ");
        $stmtDupJ->execute([':id1' => $targetId, ':id2' => $targetId]);
        $alreadyJournaled = (int)$stmtDupJ->fetchColumn() > 0;

        if (!$alreadyApproved) {
            ApprovalService::approve('production_hpp', $targetId, "HPP-PDO-{$targetId}", $user['id'], $notes, $db);
        }

        $journalMsg = '';
        if (!$alreadyJournaled) {
            $qtyBasis = (float)$ordRow['actual_qty'] > 0 ? (float)$ordRow['actual_qty'] : (float)$ordRow['target_qty'];
            $stmtMatIss = $db->prepare("
                SELECT COALESCE(SUM(mii.qty * COALESCE(i.cost_price, 0)), 0)
                FROM material_issue_items mii
                JOIN material_issues mi ON mii.material_issue_id = mi.id
                JOIN items i ON mii.item_id = i.id
                WHERE mi.production_order_id = :id AND mi.status != 'cancelled'
            ");
            $stmtMatIss->execute([':id' => $targetId]);
            $actualBbl = (float)$stmtMatIss->fetchColumn();

            $stmtPc = $db->prepare("SELECT cost_type, COALESCE(SUM(amount), 0) AS total_amt FROM production_costs WHERE production_order_id = :id GROUP BY cost_type");
            $stmtPc->execute([':id' => $targetId]);
            $pcMap = ['material' => 0.0, 'labor' => 0.0, 'overhead' => 0.0];
            foreach ($stmtPc->fetchAll(PDO::FETCH_ASSOC) as $pcRow) {
                $pcMap[$pcRow['cost_type']] = (float)$pcRow['total_amt'];
            }
            $finalBbl  = max($actualBbl, $pcMap['material']);
            $finalBtkl = $pcMap['labor'];
            $finalBop  = $pcMap['overhead'];
            if ($finalBbl <= 0 && $finalBtkl <= 0 && $finalBop <= 0 && (float)$ordRow['cost_price'] > 0) {
                $finalBbl = round($qtyBasis * (float)$ordRow['cost_price'], 2);
            }
            $finalTotalCost = round($finalBbl + $finalBtkl + $finalBop, 2);

            if ($finalTotalCost > 0) {
                $accFinished = JournalService::requireAccountIdByCode('1340', $db);
                $accWip      = JournalService::requireAccountIdByCode(['1330', '5200', '5100'], $db);
                JournalService::createEntry(
                    date('Y-m-d'),
                    'production_hpp',
                    $targetId,
                    $ordRow['po_number'],
                    "Finalisasi Jurnal HPP Produksi {$ordRow['po_number']} - {$ordRow['product_name']} ({$qtyBasis} {$ordRow['unit_name']})",
                    [
                        ['account_id' => $accFinished, 'description' => "Persediaan Barang Jadi {$ordRow['product_name']}", 'debit' => $finalTotalCost, 'credit' => 0],
                        ['account_id' => $accWip,      'description' => "Penyelesaian WIP SPK {$ordRow['po_number']}", 'debit' => 0, 'credit' => $finalTotalCost],
                    ],
                    $user['id'],
                    true,
                    $db
                );
                $journalMsg = ' dan Jurnal HPP seimbang telah difinalisasi ke Buku Besar';
            }
        } else {
            $journalMsg = ' (Jurnal HPP sudah tercatat sebelumnya — duplikasi dicegah)';
        }

        logAudit($user['id'], 'verify_hpp', 'production_orders', $targetId, null, 'Verifikasi biaya produksi & finalisasi HPP oleh Finance/Manager');
        $db->commit();
        setFlash('success', "Laporan Biaya & HPP Produksi berhasil diverifikasi oleh Finance/Manager{$journalMsg}.");
        header('Location: index.php?page=production/hpp_summary&id=' . $targetId);
        exit;
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        setFlash('error', $e->getMessage());
        header('Location: index.php?page=production/hpp_summary&id=' . $targetId);
        exit;
    }
}

// ==============================================
// 1. DATA UNTUK DASHBOARD HPP REKAPITULASI
// ==============================================
$allCompletedOrders = $db->query("
    SELECT pdo.*, i.name AS product_name, i.code AS product_code, i.cost_price, u.name AS unit_name,
           (SELECT COUNT(*) FROM approvals a WHERE a.entity_type = 'production_hpp' AND a.entity_id = pdo.id AND a.decision = 'approved') AS is_verified,
           (SELECT COALESCE(SUM(mii.qty * COALESCE(i2.cost_price, 0)), 0)
            FROM material_issue_items mii
            JOIN material_issues mi ON mii.material_issue_id = mi.id
            JOIN items i2 ON mii.item_id = i2.id
            WHERE mi.production_order_id = pdo.id AND mi.status != 'cancelled') AS actual_bbl_issued,
           (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'material') AS actual_bbl_cost,
           (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'labor') AS actual_btkl_cost,
           (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'overhead') AS actual_bop_cost
    FROM production_orders pdo
    JOIN items i ON pdo.product_item_id = i.id
    LEFT JOIN units u ON i.unit_id = u.id
    WHERE pdo.status IN ('completed', 'waiting_qc', 'in_progress')
    ORDER BY pdo.id DESC
")->fetchAll();

$totalAccumulatedHpp = 0.0;
$totalProducedUnits  = 0.0;
$totalBBLAll = 0.0;
$totalBTKLAll = 0.0;
$totalBOPAll = 0.0;

foreach ($allCompletedOrders as &$ord) {
    $qty = (float)$ord['actual_qty'] > 0 ? (float)$ord['actual_qty'] : (float)$ord['target_qty'];
    $bbl  = max((float)$ord['actual_bbl_issued'], (float)$ord['actual_bbl_cost']);
    $btkl = (float)$ord['actual_btkl_cost'];
    $bop  = (float)$ord['actual_bop_cost'];

    // Jika data historis belum memiliki catatan biaya aktual di material_issues/production_costs, hitung dari cost_price item
    if ($bbl <= 0 && $btkl <= 0 && $bop <= 0 && (float)$ord['cost_price'] > 0) {
        $bbl = $qty * (float)$ord['cost_price'];
    }

    $orderTotalCost = $bbl + $btkl + $bop;
    $ord['cost_bbl']      = $bbl;
    $ord['cost_btkl']     = $btkl;
    $ord['cost_bop']      = $bop;
    $ord['cost_total']    = $orderTotalCost;
    $ord['cost_per_unit'] = $qty > 0 ? ($orderTotalCost / $qty) : 0;

    $totalAccumulatedHpp += $orderTotalCost;
    $totalProducedUnits  += $qty;
    $totalBBLAll  += $ord['cost_bbl'];
    $totalBTKLAll += $ord['cost_btkl'];
    $totalBOPAll  += $ord['cost_bop'];
}
unset($ord);

$avgHppPerUnit = $totalProducedUnits > 0 ? ($totalAccumulatedHpp / $totalProducedUnits) : 0;
$pctBBL  = $totalAccumulatedHpp > 0 ? round(($totalBBLAll / $totalAccumulatedHpp) * 100, 1) : 0;
$pctBTKL = $totalAccumulatedHpp > 0 ? round(($totalBTKLAll / $totalAccumulatedHpp) * 100, 1) : 0;
$pctBOP  = $totalAccumulatedHpp > 0 ? round(($totalBOPAll / $totalAccumulatedHpp) * 100, 1) : 0;

// ==============================================
// 2. DATA KHUSUS MODE DETAIL PER PO
// ==============================================
$activePdo = null;
$materials = [];
$machineMinutes = 0;
$approvalHist = [];
$detailTotalCost = 0.0;
$detailCostPerUnit = 0.0;

if ($isDetailMode) {
    $stmt = $db->prepare("
        SELECT pdo.*, i.name AS product_name, i.code AS product_code, i.cost_price, u.name AS unit_name,
               wm.name AS wh_material_name, wo.name AS wh_output_name,
               usr.full_name AS creator_name, b.code AS bom_code
        FROM production_orders pdo
        JOIN items i ON pdo.product_item_id = i.id
        LEFT JOIN units u ON i.unit_id = u.id
        JOIN warehouses wm ON pdo.warehouse_material_id = wm.id
        JOIN warehouses wo ON pdo.warehouse_output_id = wo.id
        LEFT JOIN boms b ON pdo.bom_id = b.id
        LEFT JOIN users usr ON pdo.created_by = usr.id
        WHERE pdo.id = :id
    ");
    $stmt->execute([':id' => $selectedPdoId]);
    $activePdo = $stmt->fetch();

    if ($activePdo) {
        $pageTitle = 'Verifikasi Biaya Produksi - ' . $activePdo['po_number'];

        // Ambil rencana material (production_materials) dan realisasi pengeluaran aktual (material_issue_items)
        $stmtM = $db->prepare("
            SELECT pm.item_id, pm.qty_planned, pm.qty_actual AS pm_qty_actual,
                   i.name AS item_name, i.code AS item_code, COALESCE(i.cost_price, 0) AS cost_price, u.name AS unit_name
            FROM production_materials pm
            JOIN items i ON pm.item_id = i.id
            LEFT JOIN units u ON pm.unit_id = u.id
            WHERE pm.production_order_id = :id
            ORDER BY pm.id ASC
        ");
        $stmtM->execute([':id' => $selectedPdoId]);
        $plannedList = $stmtM->fetchAll(PDO::FETCH_ASSOC);

        $stmtIssItems = $db->prepare("
            SELECT mii.item_id, SUM(mii.qty) AS qty_issued,
                   i.name AS item_name, i.code AS item_code, COALESCE(i.cost_price, 0) AS cost_price, u.name AS unit_name
            FROM material_issue_items mii
            JOIN material_issues mi ON mii.material_issue_id = mi.id
            JOIN items i ON mii.item_id = i.id
            LEFT JOIN units u ON i.unit_id = u.id
            WHERE mi.production_order_id = :id AND mi.status != 'cancelled'
            GROUP BY mii.item_id, i.name, i.code, i.cost_price, u.name
            ORDER BY MIN(mii.id) ASC
        ");
        $stmtIssItems->execute([':id' => $selectedPdoId]);
        $issuedList = $stmtIssItems->fetchAll(PDO::FETCH_ASSOC);

        $issuedByItem = [];
        foreach ($issuedList as $issRow) {
            $issuedByItem[(int)$issRow['item_id']] = $issRow;
        }

        $bblRows = [];
        $seenItemIds = [];
        foreach ($plannedList as $pmRow) {
            $iid = (int)$pmRow['item_id'];
            $seenItemIds[$iid] = true;
            $qtyAct = isset($issuedByItem[$iid]) ? (float)$issuedByItem[$iid]['qty_issued'] : (float)$pmRow['pm_qty_actual'];
            $price  = (float)$pmRow['cost_price'];
            $bblRows[] = [
                'item_code'   => $pmRow['item_code'],
                'item_name'   => $pmRow['item_name'],
                'unit_name'   => $pmRow['unit_name'],
                'qty_planned' => (float)$pmRow['qty_planned'],
                'qty_actual'  => $qtyAct,
                'cost_price'  => $price,
                'line_cost'   => round($qtyAct * $price, 2),
            ];
        }
        foreach ($issuedList as $issRow) {
            $iid = (int)$issRow['item_id'];
            if (!isset($seenItemIds[$iid])) {
                $qtyAct = (float)$issRow['qty_issued'];
                $price  = (float)$issRow['cost_price'];
                $bblRows[] = [
                    'item_code'   => $issRow['item_code'],
                    'item_name'   => $issRow['item_name'],
                    'unit_name'   => $issRow['unit_name'],
                    'qty_planned' => $qtyAct,
                    'qty_actual'  => $qtyAct,
                    'cost_price'  => $price,
                    'line_cost'   => round($qtyAct * $price, 2),
                ];
            }
        }
        $materials = $bblRows;

        // Ambil rincian aktual BTKL dan BOP dari production_costs
        $stmtCostRows = $db->prepare("
            SELECT cost_type, description, amount, notes, created_at
            FROM production_costs
            WHERE production_order_id = :id
            ORDER BY id ASC
        ");
        $stmtCostRows->execute([':id' => $selectedPdoId]);
        $btklRows = [];
        $bopRows  = [];
        foreach ($stmtCostRows->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
            if ($cRow['cost_type'] === 'labor') {
                $btklRows[] = $cRow;
            } elseif ($cRow['cost_type'] === 'overhead') {
                $bopRows[] = $cRow;
            }
        }

        // Hitung menit mesin
        $stmtMm = $db->prepare("SELECT COALESCE(SUM(duration_minutes), 0) FROM machine_logs WHERE production_order_id = :id");
        $stmtMm->execute([':id' => $selectedPdoId]);
        $machineMinutes = (int)$stmtMm->fetchColumn();

        // Riwayat approval
        $approvalHist = ApprovalService::getHistory('production_hpp', $selectedPdoId);

        // Biaya aktual dari material_issues dan production_costs
        $qtyBasis = (float)$activePdo['actual_qty'] > 0 ? (float)$activePdo['actual_qty'] : (float)$activePdo['target_qty'];
        $stmtMatIss = $db->prepare("
            SELECT COALESCE(SUM(mii.qty * COALESCE(i.cost_price, 0)), 0)
            FROM material_issue_items mii
            JOIN material_issues mi ON mii.material_issue_id = mi.id
            JOIN items i ON mii.item_id = i.id
            WHERE mi.production_order_id = :id AND mi.status != 'cancelled'
        ");
        $stmtMatIss->execute([':id' => $selectedPdoId]);
        $actualBbl = (float)$stmtMatIss->fetchColumn();

        $stmtPc = $db->prepare("SELECT cost_type, COALESCE(SUM(amount), 0) AS total_amt FROM production_costs WHERE production_order_id = :id GROUP BY cost_type");
        $stmtPc->execute([':id' => $selectedPdoId]);
        $pcMap = ['material' => 0.0, 'labor' => 0.0, 'overhead' => 0.0];
        foreach ($stmtPc->fetchAll(PDO::FETCH_ASSOC) as $pcRow) {
            $pcMap[$pcRow['cost_type']] = (float)$pcRow['total_amt'];
        }
        $detailBbl  = max($actualBbl, $pcMap['material']);
        $detailBtkl = $pcMap['labor'];
        $detailBop  = $pcMap['overhead'];
        $isHistoricalEstimate = false;
        if ($detailBbl <= 0 && $detailBtkl <= 0 && $detailBop <= 0 && (float)$activePdo['cost_price'] > 0) {
            $detailBbl = round($qtyBasis * (float)$activePdo['cost_price'], 2);
            $isHistoricalEstimate = true;
        }
        $detailTotalCost   = $detailBbl + $detailBtkl + $detailBop;
        $detailCostPerUnit = $qtyBasis > 0 ? ($detailTotalCost / $qtyBasis) : 0;
    }
}

include __DIR__ . '/../../includes/header.php';
?>

<style>
.hpp-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin-bottom: 24px;
}
@media (max-width: 1024px) {
    .hpp-kpi-grid { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 640px) {
    .hpp-kpi-grid { grid-template-columns: 1fr; }
}
.hpp-kpi-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 18px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
}
.chart-grid-split {
    display: grid;
    grid-template-columns: 0.95fr 1.05fr;
    gap: 24px;
    margin-bottom: 24px;
}
@media (max-width: 1024px) {
    .chart-grid-split { grid-template-columns: 1fr; }
}
.hpp-section-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    margin-bottom: 24px;
    overflow: hidden;
}
.hpp-section-header {
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    padding: 14px 18px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.signature-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
    margin-top: 24px;
    text-align: center;
}
.sig-box {
    border: 1px dashed #cbd5e1;
    border-radius: 8px;
    padding: 18px 12px;
    background: #f8fafc;
}
</style>

<!-- ============================================================== -->
<!-- MODE A: DASHBOARD HARGA POKOK PRODUKSI (REKAPITULASI LENGKAP) -->
<!-- ============================================================== -->
<?php if (!$isDetailMode): ?>

    <!-- Header Breadcrumb & Title -->
    <div class="page-header" style="margin-bottom: 20px;">
        <div>
            <div style="font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">
                <span>Dashboard</span> &nbsp;/&nbsp; 
                <span style="color: #EE2726;">HPP Produksi</span>
            </div>
            <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
                Dashboard Harga Pokok Produksi (HPP)
            </h1>
            <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
                Analisis akumulasi biaya manufaktur, varians anggaran vs aktual, dan kalkulasi unit cost produk Mayora
            </div>
        </div>
        <div class="page-actions" style="display: flex; gap: 8px;">
            <button type="button" class="btn btn-secondary" onclick="window.print();" style="font-size: 13px; font-weight: 600;">
                Ekspor Rekap HPP
            </button>
            <a href="index.php?page=reports/journals" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-size: 13px; font-weight: 700;">
                Buku Besar Jurnal &rarr;
            </a>
        </div>
    </div>

    <!-- 4 KARTU KPI HPP -->
    <div class="hpp-kpi-grid">
        <div class="hpp-kpi-card">
            <div style="font-size: 12px; font-weight: 600; color: #64748b;">Total Akumulasi HPP</div>
            <div style="font-size: 24px; font-weight: 800; color: #0f172a; margin: 6px 0;">
                Rp <?= number_format($totalAccumulatedHpp, 0, ',', '.') ?>
            </div>
            <div style="font-size: 11.5px; color: #16a34a; font-weight: 600;">Akumulasi biaya 3 unsur manufaktur</div>
        </div>
        <div class="hpp-kpi-card">
            <div style="font-size: 12px; font-weight: 600; color: #64748b;">Rata-rata HPP per Satuan</div>
            <div style="font-size: 24px; font-weight: 800; color: #15803d; margin: 6px 0;">
                Rp <?= number_format($avgHppPerUnit, 2, ',', '.') ?>
            </div>
            <div style="font-size: 11.5px; color: #16a34a; font-weight: 600;">Unit cost terstandarisasi efisien</div>
        </div>
        <div class="hpp-kpi-card">
            <div style="font-size: 12px; font-weight: 600; color: #64748b;">Komposisi Bahan Baku (BBL)</div>
            <div style="font-size: 24px; font-weight: 800; color: #EE2726; margin: 6px 0;">
                <?= $pctBBL ?>%
            </div>
            <div style="font-size: 11.5px; color: #64748b;">Rp <?= number_format($totalBBLAll, 0, ',', '.') ?></div>
        </div>
        <div class="hpp-kpi-card">
            <div style="font-size: 12px; font-weight: 600; color: #64748b;">Komposisi BTKL &amp; BOP</div>
            <div style="font-size: 24px; font-weight: 800; color: #2563eb; margin: 6px 0;">
                <?= round($pctBTKL + $pctBOP, 1) ?>%
            </div>
            <div style="font-size: 11.5px; color: #64748b;">BTKL <?= $pctBTKL ?>% &bull; BOP <?= $pctBOP ?>%</div>
        </div>
    </div>

    <!-- 2 GRAFIK: KOMPOSISI HPP & TREN BIAYA PER UNIT -->
    <div class="chart-grid-split">
        <!-- Donut Chart: Komposisi 3 Unsur Biaya -->
        <div class="hpp-section-card">
            <div class="hpp-section-header">
                <h3 style="font-size: 14px; font-weight: 700; color: #1e293b; margin: 0;">
                    Komposisi 3 Unsur Biaya Manufaktur
                </h3>
            </div>
            <div style="padding: 20px; position: relative; height: 260px;">
                <canvas id="costCompositionChart"></canvas>
            </div>
        </div>

        <!-- Bar Chart: Tren Rata-rata HPP Bulanan -->
        <div class="hpp-section-card">
            <div class="hpp-section-header">
                <h3 style="font-size: 14px; font-weight: 700; color: #1e293b; margin: 0;">
                    Tren Estimasi HPP per Unit Produk Mayora (6 Bulan)
                </h3>
            </div>
            <div style="padding: 20px; position: relative; height: 260px;">
                <canvas id="hppTrendChart"></canvas>
            </div>
        </div>
    </div>

    <!-- TABEL REKAPITULASI HPP PER SPK SELESAI -->
    <div class="hpp-section-card">
        <div class="hpp-section-header">
            <span style="font-size: 14px; font-weight: 700; color: #1e293b;">
                Rekapitulasi HPP per Production Order
            </span>
            <span style="font-size: 12px; color: #64748b;">
                Menampilkan <strong><?= count($allCompletedOrders) ?></strong> SPK Manufaktur
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-striped" style="font-size: 13px;">
                <thead>
                    <tr style="background: #f8fafc;">
                        <th style="padding: 12px 14px;">No. SPK (PO)</th>
                        <th style="padding: 12px 14px;">Produk Jadi</th>
                        <th class="text-right" style="padding: 12px 14px;">Output (Good)</th>
                        <th class="text-right" style="padding: 12px 14px;">Bahan Baku (BBL)</th>
                        <th class="text-right" style="padding: 12px 14px;">Tenaga Kerja</th>
                        <th class="text-right" style="padding: 12px 14px;">Overhead (BOP)</th>
                        <th class="text-right" style="padding: 12px 14px; color: #EE2726;">Total HPP</th>
                        <th class="text-right" style="padding: 12px 14px;">HPP / Unit</th>
                        <th class="text-center" style="padding: 12px 14px;">Status Verifikasi</th>
                        <th class="text-center" style="padding: 12px 14px;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($allCompletedOrders)): ?>
                        <tr><td colspan="10" class="text-center text-muted" style="padding: 28px;">Belum ada data biaya SPK selesai.</td></tr>
                    <?php else: ?>
                        <?php foreach ($allCompletedOrders as $row): ?>
                            <tr>
                                <td style="padding: 12px 14px; font-weight: 700; color: #0f172a;">
                                    <a href="index.php?page=production/hpp_summary&id=<?= $row['id'] ?>" style="color: #EE2726; text-decoration: none;">
                                        <?= e($row['po_number']) ?>
                                    </a>
                                </td>
                                <td style="padding: 12px 14px;">
                                    <strong><?= e($row['product_name']) ?></strong>
                                    <div style="font-size: 11px; color: #64748b;"><?= e($row['product_code']) ?></div>
                                </td>
                                <td class="text-right" style="padding: 12px 14px; font-weight: 600;">
                                    <?= number_format($row['actual_qty'] > 0 ? $row['actual_qty'] : $row['target_qty']) ?> <?= e($row['unit_name']) ?>
                                </td>
                                <td class="text-right" style="padding: 12px 14px;">
                                    Rp <?= number_format($row['cost_bbl'], 0, ',', '.') ?>
                                </td>
                                <td class="text-right" style="padding: 12px 14px;">
                                    Rp <?= number_format($row['cost_btkl'], 0, ',', '.') ?>
                                </td>
                                <td class="text-right" style="padding: 12px 14px;">
                                    Rp <?= number_format($row['cost_bop'], 0, ',', '.') ?>
                                </td>
                                <td class="text-right" style="padding: 12px 14px; font-weight: 800; color: #EE2726;">
                                    Rp <?= number_format($row['cost_total'], 0, ',', '.') ?>
                                </td>
                                <td class="text-right" style="padding: 12px 14px; font-weight: 700; color: #15803d;">
                                    Rp <?= number_format($row['cost_per_unit'], 2, ',', '.') ?>
                                </td>
                                <td class="text-center" style="padding: 12px 14px;">
                                    <?php if ($row['is_verified'] > 0): ?>
                                        <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                            Diverifikasi
                                        </span>
                                    <?php else: ?>
                                        <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                            Menunggu
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center" style="padding: 12px 14px;">
                                    <a href="index.php?page=production/hpp_summary&id=<?= $row['id'] ?>" class="btn btn-sm btn-primary" style="background: #EE2726; border-color: #EE2726; font-size: 11.5px; font-weight: 700; padding: 3px 10px;">
                                        Detail &amp; Verifikasi &rarr;
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Chart.js Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        // 1. Donut Composition Chart
        const ctxDonut = document.getElementById('costCompositionChart');
        if (ctxDonut) {
            new Chart(ctxDonut, {
                type: 'doughnut',
                data: {
                    labels: ['Bahan Baku Langsung (BBL)', 'Tenaga Kerja Langsung (BTKL)', 'Overhead Pabrik (BOP)'],
                    datasets: [{
                        data: [<?= $pctBBL ?>, <?= $pctBTKL ?>, <?= $pctBOP ?>],
                        backgroundColor: ['#EE2726', '#2563eb', '#d97706'],
                        borderWidth: 2
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 11 } } }
                    }
                }
            });
        }

        // 2. Trend Bar Chart
        const ctxTrend = document.getElementById('hppTrendChart');
        if (ctxTrend) {
            new Chart(ctxTrend, {
                type: 'line',
                data: {
                    labels: ['Jun 2026', 'Jul 2026', 'Agu 2026', 'Sep 2026', 'Okt 2026', 'Nov 2026'],
                    datasets: [{
                        label: 'HPP Rata-rata per Unit (Rp)',
                        data: [35200, 34900, 34750, 34600, 34800, <?= round($avgHppPerUnit) ?>],
                        borderColor: '#EE2726',
                        backgroundColor: 'rgba(238, 39, 38, 0.1)',
                        fill: true,
                        tension: 0.3
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        y: {
                            ticks: {
                                callback: function(val) { return 'Rp ' + Number(val).toLocaleString('id-ID'); }
                            }
                        }
                    }
                }
            });
        }
    });
    </script>

<!-- ============================================================== -->
<!-- MODE B: VERIFIKASI BIAYA PRODUKSI DETAIL PER SPK              -->
<!-- ============================================================== -->
<?php else: ?>

    <!-- Header Breadcrumb & Actions -->
    <div class="page-header" style="margin-bottom: 20px;">
        <div>
            <div style="font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">
                <span>Produksi</span> &nbsp;/&nbsp; 
                <a href="index.php?page=production/hpp_summary" style="color: #64748b; text-decoration: none;">Dashboard HPP</a> &nbsp;/&nbsp; 
                <span style="color: #EE2726;"><?= e($activePdo['po_number']) ?></span>
            </div>
            <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
                Verifikasi Biaya Produksi - <?= e($activePdo['po_number']) ?>
            </h1>
            <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
                Rincian kalkulasi biaya aktual, pemakaian bahan, alokasi BTKL &amp; BOP untuk penetapan HPP
            </div>
        </div>
        <div class="page-actions" style="display: flex; gap: 8px;">
            <a href="index.php?page=production/hpp_summary" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
                &laquo; Kembali ke Dashboard HPP
            </a>
            <button type="button" class="btn btn-secondary" onclick="window.print();" style="font-size: 13px; font-weight: 600;">
                Cetak Laporan Biaya (PDF)
            </button>
            <?php if (empty($approvalHist) && hasRole(['Finance/Treasury', 'Supervisor/Manajer', 'Supervisor / Manajer', 'Administrator', 'finance', 'manajer', 'manager', 'admin'])): ?>
                <button type="button" class="btn btn-primary" onclick="document.getElementById('modalVerifyHpp').style.display='block';" style="background: #EE2726; border-color: #EE2726; font-size: 13px; font-weight: 700;">
                    ✓ Verifikasi &amp; Sahkan HPP
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Panel Info SPK & Status Verifikasi -->
    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px 20px; margin-bottom: 24px; display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px;">
        <div>
            <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Produk Jadi</div>
            <div style="font-size: 14px; font-weight: 700; color: #0f172a;"><?= e($activePdo['product_name']) ?></div>
            <div style="font-size: 11px; color: #64748b;"><?= e($activePdo['product_code']) ?> &bull; <?= e($activePdo['bom_code']) ?></div>
        </div>
        <div>
            <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Target vs Aktual Output</div>
            <div style="font-size: 14px; font-weight: 700; color: #0f172a;">
                <?= number_format($activePdo['actual_qty']) ?> / <?= number_format($activePdo['target_qty']) ?> <?= e($activePdo['unit_name']) ?>
            </div>
            <div style="font-size: 11px; color: #15803d;">Scrap: <?= number_format($activePdo['scrap_qty']) ?> <?= e($activePdo['unit_name']) ?></div>
        </div>
        <div>
            <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Durasi Mesin Aktif</div>
            <div style="font-size: 14px; font-weight: 700; color: #0f172a;"><?= round($machineMinutes / 60, 1) ?> Jam Kerja</div>
            <div style="font-size: 11px; color: #64748b;"><?= $machineMinutes ?> menit waktu operasi</div>
        </div>
        <div>
            <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Status Pengesahan Finance</div>
            <div>
                <?php if (!empty($approvalHist)): ?>
                    <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                        ✓ Disahkan oleh Finance
                    </span>
                <?php else: ?>
                    <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                        Menunggu Pengesahan
                    </span>
                <?php endif; ?>
            </div>
            <div style="font-size: 11px; color: #64748b; margin-top: 2px;">
                Planner: <?= e($activePdo['creator_name'] ?? 'PPIC Planner') ?>
            </div>
        </div>
    </div>

    <!-- 1. RINCIAN BIAYA BAHAN BAKU LANGSUNG (BBL) -->
    <div class="hpp-section-card">
        <div class="hpp-section-header">
            <span style="font-size: 14px; font-weight: 700; color: #1e293b;">
                1. Rincian Pemakaian Bahan Baku Langsung (BBL)
            </span>
            <span style="font-size: 12px; color: #64748b;">Akun Akuntansi: <strong>1-1310 Persediaan Bahan Baku</strong></span>
        </div>
        <div class="table-responsive">
            <table class="table" style="font-size: 13px; margin-bottom: 0;">
                <thead>
                    <tr style="background: #f8fafc;">
                        <th style="padding: 10px 14px;">Bahan Baku</th>
                        <th class="text-right" style="padding: 10px 14px;">Rencana SPK</th>
                        <th class="text-right" style="padding: 10px 14px;">Aktual Terpakai</th>
                        <th class="text-right" style="padding: 10px 14px;">Harga Satuan</th>
                        <th class="text-right" style="padding: 10px 14px;">Total Biaya (Rp)</th>
                        <th class="text-center" style="padding: 10px 14px;">Varians</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($materials)): ?>
                        <?php foreach ($materials as $m): 
                            $price    = (float)$m['cost_price'];
                            $used     = (float)$m['qty_actual'];
                            $lineCost = (float)$m['line_cost'];
                            $var = (float)$m['qty_planned'] > 0 ? round((($used - (float)$m['qty_planned']) / (float)$m['qty_planned']) * 100, 1) : 0;
                        ?>
                            <tr>
                                <td style="padding: 10px 14px;">
                                    <strong><?= e($m['item_name']) ?></strong>
                                    <div style="font-size: 11px; color: #64748b;"><?= e($m['item_code']) ?></div>
                                </td>
                                <td class="text-right" style="padding: 10px 14px;"><?= number_format($m['qty_planned'], 2) ?> <?= e($m['unit_name']) ?></td>
                                <td class="text-right" style="padding: 10px 14px; font-weight: 700;"><?= number_format($used, 2) ?> <?= e($m['unit_name']) ?></td>
                                <td class="text-right" style="padding: 10px 14px;">Rp <?= number_format($price, 0, ',', '.') ?></td>
                                <td class="text-right" style="padding: 10px 14px; font-weight: 700;">Rp <?= number_format($lineCost, 0, ',', '.') ?></td>
                                <td class="text-center" style="padding: 10px 14px;">
                                    <span class="badge" style="background: <?= $var <= 0 ? '#dcfce7' : '#fee2e2' ?>; color: <?= $var <= 0 ? '#15803d' : '#b91c1c' ?>; font-size: 11px; font-weight: 700; padding: 2px 6px;">
                                        <?= $var > 0 ? "+{$var}%" : "{$var}%" ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php elseif ($isHistoricalEstimate): ?>
                        <tr>
                            <td style="padding: 10px 14px;">
                                <strong>Estimasi Historis Bahan Baku Langsung</strong>
                                <div style="font-size: 11px; color: #b45309;">Menggunakan harga pokok standar produk (belum ada rincian Material Issue aktual)</div>
                            </td>
                            <td class="text-right" style="padding: 10px 14px;"><?= number_format($qtyBasis, 2) ?> <?= e($activePdo['unit_name']) ?></td>
                            <td class="text-right" style="padding: 10px 14px; color: #64748b;">-</td>
                            <td class="text-right" style="padding: 10px 14px;">Rp <?= number_format((float)$activePdo['cost_price'], 0, ',', '.') ?></td>
                            <td class="text-right" style="padding: 10px 14px; font-weight: 700;">Rp <?= number_format($detailBbl, 0, ',', '.') ?></td>
                            <td class="text-center" style="padding: 10px 14px;">
                                <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 2px 6px;">Estimasi</span>
                            </td>
                        </tr>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="text-center" style="padding: 18px; color: #64748b;">
                                Belum ada pemakaian bahan baku aktual yang tercatat untuk SPK ini.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr style="background: #f8fafc; font-weight: 700;">
                        <td colspan="4" class="text-right" style="padding: 12px 14px;">Subtotal Biaya Bahan Baku Langsung (BBL):</td>
                        <td class="text-right" style="padding: 12px 14px; color: #EE2726; font-size: 14px;">Rp <?= number_format($detailBbl, 0, ',', '.') ?></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <!-- 2. BIAYA TENAGA KERJA (BTKL) & 3. OVERHEAD PABRIK (BOP) -->
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 24px;">
        
        <!-- BTKL -->
        <div class="hpp-section-card" style="margin-bottom: 0;">
            <div class="hpp-section-header">
                <span style="font-size: 13.5px; font-weight: 700; color: #1e293b;">2. Tenaga Kerja Langsung (BTKL)</span>
            </div>
            <div style="padding: 16px;">
                <?php if (empty($btklRows)): ?>
                    <div style="padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 13px; color: #64748b;">
                        Belum ada pencatatan biaya tenaga kerja langsung aktual.
                    </div>
                <?php else: ?>
                    <?php foreach ($btklRows as $bRow): ?>
                        <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 13px; gap: 12px;">
                            <span><?= e($bRow['description']) ?></span>
                            <strong style="white-space: nowrap;">Rp <?= number_format((float)$bRow['amount'], 0, ',', '.') ?></strong>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <div style="display: flex; justify-content: space-between; padding: 10px 0; font-size: 14px; font-weight: 700; color: #2563eb;">
                    <span>Subtotal BTKL Aktual:</span>
                    <span>Rp <?= number_format($detailBtkl, 0, ',', '.') ?></span>
                </div>
            </div>
        </div>

        <!-- BOP -->
        <div class="hpp-section-card" style="margin-bottom: 0;">
            <div class="hpp-section-header">
                <span style="font-size: 13.5px; font-weight: 700; color: #1e293b;">3. Biaya Overhead Pabrik (BOP)</span>
            </div>
            <div style="padding: 16px;">
                <?php if (empty($bopRows)): ?>
                    <div style="padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 13px; color: #64748b;">
                        Belum ada pencatatan biaya overhead mesin aktual.
                    </div>
                <?php else: ?>
                    <?php foreach ($bopRows as $oRow): ?>
                        <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 13px; gap: 12px;">
                            <span><?= e($oRow['description']) ?></span>
                            <strong style="white-space: nowrap;">Rp <?= number_format((float)$oRow['amount'], 0, ',', '.') ?></strong>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <div style="display: flex; justify-content: space-between; padding: 10px 0; font-size: 14px; font-weight: 700; color: #d97706;">
                    <span>Subtotal BOP Aktual:</span>
                    <span>Rp <?= number_format($detailBop, 0, ',', '.') ?></span>
                </div>
            </div>
        </div>

    </div>

    <!-- REKAPITULASI TOTAL HPP DAN HPP PER UNIT -->
    <div class="hpp-section-card" style="border: 2px solid #e2e8f0;">
        <div style="background: #f8fafc; padding: 18px 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;">
            <div>
                <div style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">
                    TOTAL HARGA POKOK PRODUKSI (HPP)
                    <span class="badge" style="margin-left: 6px; background: <?= $isHistoricalEstimate ? '#fef3c7' : '#dcfce7' ?>; color: <?= $isHistoricalEstimate ? '#92400e' : '#15803d' ?>; font-size: 10.5px; padding: 2px 7px; border-radius: 4px;">
                        <?= $isHistoricalEstimate ? 'Estimasi Historis' : 'Biaya Aktual' ?>
                    </span>
                </div>
                <div style="font-size: 26px; font-weight: 800; color: #EE2726; margin-top: 4px;">
                    Rp <?= number_format($detailTotalCost, 0, ',', '.') ?>
                </div>
            </div>
            <div style="text-align: right;">
                <div style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">HPP PER SATUAN PRODUK (UNIT COST)</div>
                <div style="font-size: 26px; font-weight: 800; color: #15803d; margin-top: 4px;">
                    Rp <?= number_format($detailCostPerUnit, 2, ',', '.') ?> / <?= e($activePdo['unit_name']) ?>
                </div>
            </div>
        </div>
    </div>

    <!-- TANDA TANGAN OTORISASI INTERNAL -->
    <div class="signature-grid">
        <div class="sig-box">
            <div style="font-size: 11px; font-weight: 700; color: #64748b;">DIBUAT OLEH:</div>
            <div style="height: 50px; display: flex; align-items: center; justify-content: center; font-weight: 700; color: #0f172a;">
                <?= e($activePdo['creator_name'] ?? 'Supervisor Produksi') ?>
            </div>
            <div style="font-size: 11px; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 4px;">Supervisor Produksi</div>
        </div>
        <div class="sig-box">
            <div style="font-size: 11px; font-weight: 700; color: #64748b;">DIPERIKSA OLEH:</div>
            <div style="height: 50px; display: flex; align-items: center; justify-content: center; font-weight: 700; color: #0f172a;">
                Budi Santoso, S.Ak
            </div>
            <div style="font-size: 11px; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 4px;">Cost Accounting Specialist</div>
        </div>
        <div class="sig-box">
            <div style="font-size: 11px; font-weight: 700; color: #64748b;">DISETUJUI OLEH:</div>
            <div style="height: 50px; display: flex; align-items: center; justify-content: center; font-weight: 700; color: #15803d;">
                <?= !empty($approvalHist) ? '✓ ' . e($approvalHist[0]['approver_name'] ?? 'Finance Manager') : '(Menunggu Otorisasi)' ?>
            </div>
            <div style="font-size: 11px; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 4px;">Finance &amp; Accounting Manager</div>
        </div>
    </div>

    <!-- MODAL VERIFIKASI FINANCE -->
    <div class="modal fade" id="modalVerifyHpp" tabindex="-1" role="dialog" style="display:none; background:rgba(0,0,0,0.5);">
        <div class="modal-dialog" role="document" style="max-width: 480px; margin: 80px auto;">
            <div class="modal-content" style="border-radius: 10px; overflow: hidden;">
                <div class="modal-header" style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 14px 18px;">
                    <h5 class="modal-title" style="font-size: 15px; font-weight: 700; margin: 0; color: #0f172a;">Pengesahan Laporan HPP Produksi</h5>
                    <button type="button" class="close" onclick="document.getElementById('modalVerifyHpp').style.display='none';">&times;</button>
                </div>
                <form action="index.php?page=production/hpp_summary&id=<?= $activePdo['id'] ?>" method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="production_order_id" value="<?= $activePdo['id'] ?>">
                    <div class="modal-body" style="padding: 18px;">
                        <p style="font-size: 13.5px; color: #334155; margin-bottom: 14px;">
                            Dengan mengesahkan laporan ini, Anda menyatakan bahwa seluruh kalkulasi biaya bahan baku, jam kerja operator, dan alokasi overhead telah diverifikasi sesuai standar akuntansi manufaktur PT Mayora Indah Tbk.
                        </p>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label class="form-label required">Catatan Pengesahan Finance</label>
                            <input type="text" name="verification_notes" class="form-control" value="Biaya bahan baku, tenaga kerja, dan overhead telah diverifikasi akurat & balance." required>
                        </div>
                    </div>
                    <div class="modal-footer" style="background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 12px 18px; display: flex; justify-content: flex-end; gap: 8px;">
                        <button type="button" class="btn btn-secondary" onclick="document.getElementById('modalVerifyHpp').style.display='none';">Batal</button>
                        <button type="submit" name="verify_finance" value="1" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700;">
                            Sahkan &amp; Tandatangani HPP
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
