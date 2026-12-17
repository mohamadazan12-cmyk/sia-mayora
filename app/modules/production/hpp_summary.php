<?php
/**
 * Modul Produksi: Dashboard HPP & Verifikasi Biaya Manufaktur
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Sesuai Acuan Desain: Dashboard HPP (Produksi).png & Verifikasi Biaya Produksi - Detail PO (Produksi).png
 */

$pageTitle = 'Dashboard Harga Pokok Produksi (HPP)';
$breadcrumbCategory = 'Produksi';

require_once __DIR__ . '/../../includes/hpp_helper.php';
require_once __DIR__ . '/../../includes/document_pdf.php';

$db = getDbConnection();
$user = currentUser();

$selectedPdoId = (int)($_GET['id'] ?? 0);
$isDetailMode = ($selectedPdoId > 0);

// Handle HPP Authorization Workflow POST (Separation of Duties: Finance Submit -> Manager Approve/Reject -> System Post)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (isset($_POST['submit_hpp']) || isset($_POST['approve_hpp']) || isset($_POST['reject_hpp']) || isset($_POST['verify_finance']))) {
    requireCsrf();
    $targetId = (int)($_POST['production_order_id'] ?? 0);
    $actionType = isset($_POST['approve_hpp']) ? 'approve'
        : (isset($_POST['reject_hpp']) ? 'reject'
        : (isset($_POST['submit_hpp']) ? 'submit' : 'legacy_verify'));

    $isFinanceRole = hasRole(['Finance/Treasury', 'finance', 'akuntansi', 'Administrator', 'admin']);
    $isManagerRole = hasRole(['Supervisor/Manajer', 'Supervisor / Manajer', 'manajer', 'manager', 'Administrator', 'admin']);

    if ($actionType === 'legacy_verify') {
        setFlash('error', 'Otorisasi HPP memerlukan pengajuan oleh Finance dan persetujuan terpisah oleh Manager.');
        header('Location: index.php?page=production/hpp_summary&id=' . $targetId);
        exit;
    }

    if ($actionType === 'submit' && !$isFinanceRole) {
        setFlash('error', 'Akses ditolak: Hanya Finance/Akuntansi yang berwenang memeriksa dan mengajukan verifikasi HPP.');
        header('Location: index.php?page=production/hpp_summary&id=' . $targetId);
        exit;
    }

    if (in_array($actionType, ['approve', 'reject'], true) && !$isManagerRole) {
        setFlash('error', 'Akses ditolak: Hanya Manager/Supervisor yang berwenang menyetujui atau menolak otorisasi HPP.');
        header('Location: index.php?page=production/hpp_summary&id=' . $targetId);
        exit;
    }

    try {
        $db->beginTransaction();

        $stmtOrd = $db->prepare("
            SELECT pdo.*, i.name AS product_name, i.cost_price, COALESCE(u.name, 'Unit') AS unit_name,
                   (SELECT COALESCE(SUM(mii.qty * COALESCE(i2.cost_price, 0)), 0)
                    FROM material_issue_items mii
                    JOIN material_issues mi ON mii.material_issue_id = mi.id
                    JOIN items i2 ON mii.item_id = i2.id
                    WHERE mi.production_order_id = pdo.id AND mi.status != 'cancelled'
                      AND i2.code NOT LIKE 'MSN-%' AND i2.code NOT LIKE 'PRT-%') AS clean_mi_bbl,
                   (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'material') AS pc_mat,
                   (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'labor') AS pc_lab,
                   (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'overhead') AS pc_bop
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

        $metrics = hppComputeOrderMetrics($ordRow);
        $elig = hppValidateAuthorizationEligibility($db, $ordRow, $metrics);
        $wf = hppGetApprovalWorkflowState($db, $targetId);

        if ($actionType === 'submit') {
            if (!$elig['eligible']) {
                throw new Exception('HPP tidak memenuhi syarat pengajuan: ' . implode(' ', $elig['reasons']));
            }
            if ($wf['state'] === 'pending') {
                throw new Exception('Pengajuan verifikasi HPP sudah berstatus Menunggu Persetujuan Manager.');
            }
            if ($wf['state'] === 'approved') {
                throw new Exception('HPP SPK ini sudah disetujui dan difinalisasi sebelumnya.');
            }

            $notes = trim((string)($_POST['verification_notes'] ?? ''));
            if ($notes === '') {
                $notes = 'Biaya produksi telah diperiksa dan diajukan oleh Finance untuk otorisasi Manager.';
            }

            $appId = ApprovalService::submit('production_hpp', $targetId, $ordRow['po_number'], $notes, $db);
            $db->prepare("UPDATE approvals SET approved_by = :uid WHERE id = :aid")
               ->execute([':uid' => $user['id'], ':aid' => $appId]);

            logAudit($user['id'], 'submit_hpp_verification', 'production_orders', $targetId, null, json_encode([
                'po_number' => $ordRow['po_number'],
                'total_hpp' => $metrics['cost_total'],
                'notes'     => $notes,
            ]));

            if (class_exists('NotificationService')) {
                NotificationService::create(
                    'manajer',
                    'Pengajuan Otorisasi HPP: ' . $ordRow['po_number'],
                    'Finance mengajukan verifikasi HPP ' . $ordRow['po_number'] . ' sebesar Rp ' . number_format($metrics['cost_total'], 0, ',', '.'),
                    'info',
                    'production',
                    'index.php?page=production/hpp_summary&id=' . $targetId,
                    'production_hpp',
                    $targetId
                );
            }

            $db->commit();
            setFlash('success', "Verifikasi HPP {$ordRow['po_number']} berhasil diajukan ke Manager untuk persetujuan.");
            header('Location: index.php?page=production/hpp_summary&id=' . $targetId);
            exit;
        }

        if ($actionType === 'approve') {
            if ($wf['state'] !== 'pending') {
                throw new Exception('HPP harus diajukan terlebih dahulu oleh Finance sebelum dapat disetujui dan diposting.');
            }
            if ($wf['submitted_by'] !== null && (int)$wf['submitted_by'] === (int)$user['id']) {
                throw new Exception('Pemisahan tugas (SoD): Pengaju verifikasi tidak diperbolehkan menyetujui HPP miliknya sendiri.');
            }
            if (!$elig['eligible']) {
                throw new Exception('HPP tidak memenuhi syarat pengesahan: ' . implode(' ', $elig['reasons']));
            }

            $notes = trim((string)($_POST['approval_notes'] ?? ''));
            if ($notes === '') {
                $notes = 'Disetujui oleh Manager & diposting otomatis ke Buku Besar.';
            }

            ApprovalService::approve('production_hpp', $targetId, $ordRow['po_number'], $user['id'], $notes, $db);

            // Cegah jurnal HPP ganda (pertahankan jurnal operasional material_issue / production_order)
            $stmtDupJ = $db->prepare("
                SELECT COUNT(*) FROM journal_entries
                WHERE ref_type = 'production_hpp' AND ref_id = :id AND status != 'reversed'
            ");
            $stmtDupJ->execute([':id' => $targetId]);
            $alreadyJournaled = (int)$stmtDupJ->fetchColumn() > 0;

            $journalMsg = '';
            if (!$alreadyJournaled) {
                $qtyBasis = $metrics['actual_qty'];
                $finalTotalCost = $metrics['cost_total'];
                $accFinished = JournalService::requireAccountIdByCode(['1-1330', '1340'], $db);
                $accWip      = JournalService::requireAccountIdByCode(['1-1320', '1330', '5-2000', '5200'], $db);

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
                $journalMsg = ' dan Jurnal HPP final telah diposting ke Buku Besar';
            } else {
                $journalMsg = ' (Jurnal HPP sudah tercatat — duplikasi dicegah)';
            }

            logAudit($user['id'], 'approve_hpp', 'production_orders', $targetId, null, json_encode([
                'po_number' => $ordRow['po_number'],
                'total_hpp' => $metrics['cost_total'],
                'notes'     => $notes,
            ]));

            $db->commit();
            setFlash('success', "HPP {$ordRow['po_number']} disetujui oleh Manager{$journalMsg}.");
            header('Location: index.php?page=production/hpp_summary&id=' . $targetId);
            exit;
        }

        if ($actionType === 'reject') {
            if ($wf['state'] !== 'pending') {
                throw new Exception('Hanya pengajuan HPP berstatus Menunggu Persetujuan yang dapat ditolak.');
            }
            if ($wf['submitted_by'] !== null && (int)$wf['submitted_by'] === (int)$user['id']) {
                throw new Exception('Pemisahan tugas (SoD): Pengaju tidak dapat menolak pengajuan miliknya sendiri.');
            }
            $reason = trim((string)($_POST['rejection_reason'] ?? ''));
            if ($reason === '') {
                throw new Exception('Alasan penolakan HPP wajib diisi.');
            }

            ApprovalService::reject('production_hpp', $targetId, $ordRow['po_number'], $user['id'], $reason, $db);
            logAudit($user['id'], 'reject_hpp', 'production_orders', $targetId, null, json_encode([
                'po_number' => $ordRow['po_number'],
                'reason'    => $reason,
            ]));

            if (class_exists('NotificationService')) {
                NotificationService::create(
                    'finance',
                    'HPP Ditolak Manager: ' . $ordRow['po_number'],
                    'Pengajuan HPP ' . $ordRow['po_number'] . ' ditolak: ' . $reason,
                    'warning',
                    'production',
                    'index.php?page=production/hpp_summary&id=' . $targetId,
                    'production_hpp',
                    $targetId
                );
            }

            $db->commit();
            setFlash('warning', "Pengajuan HPP {$ordRow['po_number']} ditolak oleh Manager dan dikembalikan ke Finance.");
            header('Location: index.php?page=production/hpp_summary&id=' . $targetId);
            exit;
        }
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
$filterQ      = trim((string)($_GET['q'] ?? ''));
$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterPeriod = trim((string)($_GET['period'] ?? ''));
$currentPageNum = max(1, (int)($_GET['p'] ?? 1));
$perPage = 15;

$allOrdersForTrend = hppFetchOrdersWithMetrics($db);
$filteredOrders = ($filterQ !== '' || $filterStatus !== '' || $filterPeriod !== '')
    ? hppFetchOrdersWithMetrics($db, ['q' => $filterQ, 'status' => $filterStatus, 'period' => $filterPeriod])
    : $allOrdersForTrend;

$availablePeriods = [];
foreach ($allOrdersForTrend as $o) {
    if (!empty($o['period_ym'])) {
        $availablePeriods[$o['period_ym']] = $o['period_ym'];
    }
}
krsort($availablePeriods);

$totalAccumulatedHpp = 0.0;
$totalHppWithOutput  = 0.0;
$totalProducedUnits  = 0.0;
$totalBBLAll  = 0.0;
$totalBTKLAll = 0.0;
$totalBOPAll  = 0.0;
$totalStdCost = 0.0;
$totalActForVar = 0.0;
$hasStandardBudget = false;
$distinctUnits = [];
$excludedAssetOrdersCount = 0;

foreach ($filteredOrders as $ord) {
    $totalAccumulatedHpp += $ord['cost_total'];
    $totalBBLAll  += $ord['cost_bbl'];
    $totalBTKLAll += $ord['cost_btkl'];
    $totalBOPAll  += $ord['cost_bop'];
    if ($ord['has_actual_output']) {
        $totalProducedUnits += $ord['actual_qty'];
        $totalHppWithOutput += $ord['cost_total'];
        $distinctUnits[$ord['unit_name']] = true;
    }
    if ($ord['standard_total_cost'] !== null) {
        $hasStandardBudget = true;
        $totalStdCost   += $ord['standard_total_cost'];
        $totalActForVar += $ord['cost_total'];
    }
    if ($ord['asset_mi_bbl'] > 0.01) {
        $excludedAssetOrdersCount++;
    }
}

$avgHppPerUnit = $totalProducedUnits > 0 ? round($totalHppWithOutput / $totalProducedUnits, 2) : 0.0;
$pctBBL  = $totalAccumulatedHpp > 0 ? round(($totalBBLAll / $totalAccumulatedHpp) * 100, 1) : 0.0;
$pctBTKL = $totalAccumulatedHpp > 0 ? round(($totalBTKLAll / $totalAccumulatedHpp) * 100, 1) : 0.0;
$pctBOP  = $totalAccumulatedHpp > 0 ? round(($totalBOPAll / $totalAccumulatedHpp) * 100, 1) : 0.0;

$totalVarianceAmt = $hasStandardBudget ? round($totalActForVar - $totalStdCost, 2) : null;
$totalVariancePct = ($hasStandardBudget && $totalStdCost > 0) ? round(($totalVarianceAmt / $totalStdCost) * 100, 1) : null;

$trendSixMonths = hppComputeTrendSixMonths($allOrdersForTrend);

// Pagination
$totalFilteredCount = count($filteredOrders);
$totalPages = max(1, (int)ceil($totalFilteredCount / $perPage));
if ($currentPageNum > $totalPages) $currentPageNum = $totalPages;
$pagedOrders = array_slice($filteredOrders, ($currentPageNum - 1) * $perPage, $perPage);

// ==============================================
// 2. DATA KHUSUS MODE DETAIL PER PO
// ==============================================
$activePdo = null;
$activeMetrics = null;
$materials = [];
$excludedAssetRows = [];
$machineMinutes = 0;
$approvalHist = [];
$detailBbl = 0.0;
$detailBtkl = 0.0;
$detailBop = 0.0;
$detailTotalCost = 0.0;
$detailCostPerUnit = 0.0;
$isHistoricalEstimate = false;

if ($isDetailMode) {
    $stmt = $db->prepare("
        SELECT pdo.*, i.name AS product_name, i.code AS product_code, i.cost_price, COALESCE(u.name, 'Unit') AS unit_name,
               wm.name AS wh_material_name, wo.name AS wh_output_name,
               usr.full_name AS creator_name, b.code AS bom_code,
               (SELECT COALESCE(SUM(mii.qty * COALESCE(i2.cost_price, 0)), 0)
                FROM material_issue_items mii
                JOIN material_issues mi ON mii.material_issue_id = mi.id
                JOIN items i2 ON mii.item_id = i2.id
                WHERE mi.production_order_id = pdo.id AND mi.status != 'cancelled'
                  AND i2.code NOT LIKE 'MSN-%' AND i2.code NOT LIKE 'PRT-%') AS clean_mi_bbl,
               (SELECT COALESCE(SUM(mii.qty * COALESCE(i2.cost_price, 0)), 0)
                FROM material_issue_items mii
                JOIN material_issues mi ON mii.material_issue_id = mi.id
                JOIN items i2 ON mii.item_id = i2.id
                WHERE mi.production_order_id = pdo.id AND mi.status != 'cancelled'
                  AND (i2.code LIKE 'MSN-%' OR i2.code LIKE 'PRT-%')) AS asset_mi_bbl,
               (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'material') AS pc_mat,
               (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'labor') AS pc_lab,
               (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'overhead') AS pc_bop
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
    $activePdo = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($activePdo) {
        $pageTitle = 'Verifikasi Biaya Produksi - ' . $activePdo['po_number'];
        $activeMetrics = hppComputeOrderMetrics($activePdo);
        $detailBbl = $activeMetrics['cost_bbl'];
        $detailBtkl = $activeMetrics['cost_btkl'];
        $detailBop = $activeMetrics['cost_bop'];
        $detailTotalCost = $activeMetrics['cost_total'];
        $detailCostPerUnit = $activeMetrics['cost_per_unit'];
        $isHistoricalEstimate = $activeMetrics['is_historical_estimate'];

        // Rencana material (production_materials) - hanya bahan baku sah (non-aset MSN/PRT)
        $stmtM = $db->prepare("
            SELECT pm.item_id, pm.qty_planned, pm.qty_actual AS pm_qty_actual,
                   i.name AS item_name, i.code AS item_code, COALESCE(i.cost_price, 0) AS cost_price, COALESCE(u.name, 'Unit') AS unit_name
            FROM production_materials pm
            JOIN items i ON pm.item_id = i.id
            LEFT JOIN units u ON pm.unit_id = u.id
            WHERE pm.production_order_id = :id
              AND i.code NOT LIKE 'MSN-%' AND i.code NOT LIKE 'PRT-%'
            ORDER BY pm.id ASC
        ");
        $stmtM->execute([':id' => $selectedPdoId]);
        $plannedList = $stmtM->fetchAll(PDO::FETCH_ASSOC);

        // Pengeluaran material aktual sah (material_issue_items, non-cancelled, non-aset MSN/PRT)
        $stmtIssItems = $db->prepare("
            SELECT mii.item_id, SUM(mii.qty) AS qty_issued,
                   i.name AS item_name, i.code AS item_code, COALESCE(i.cost_price, 0) AS cost_price, COALESCE(u.name, 'Unit') AS unit_name
            FROM material_issue_items mii
            JOIN material_issues mi ON mii.material_issue_id = mi.id
            JOIN items i ON mii.item_id = i.id
            LEFT JOIN units u ON i.unit_id = u.id
            WHERE mi.production_order_id = :id AND mi.status != 'cancelled'
              AND i.code NOT LIKE 'MSN-%' AND i.code NOT LIKE 'PRT-%'
            GROUP BY mii.item_id, i.name, i.code, i.cost_price, u.name
            ORDER BY MIN(mii.id) ASC
        ");
        $stmtIssItems->execute([':id' => $selectedPdoId]);
        $issuedList = $stmtIssItems->fetchAll(PDO::FETCH_ASSOC);

        // Catat item non-material historis (MSN-%, PRT-%) yang dikecualikan untuk transparansi audit
        $stmtExcl = $db->prepare("
            SELECT i.code AS item_code, i.name AS item_name, SUM(mii.qty) AS qty_issued, COALESCE(i.cost_price, 0) AS cost_price
            FROM material_issue_items mii
            JOIN material_issues mi ON mii.material_issue_id = mi.id
            JOIN items i ON mii.item_id = i.id
            WHERE mi.production_order_id = :id AND mi.status != 'cancelled'
              AND (i.code LIKE 'MSN-%' OR i.code LIKE 'PRT-%')
            GROUP BY i.code, i.name, i.cost_price
        ");
        $stmtExcl->execute([':id' => $selectedPdoId]);
        $excludedAssetRows = $stmtExcl->fetchAll(PDO::FETCH_ASSOC);

        $issuedByItem = [];
        foreach ($issuedList as $issRow) {
            $issuedByItem[(int)$issRow['item_id']] = $issRow;
        }

        $bblRows = [];
        $seenItemIds = [];
        $itemizedBblSum = 0.0;
        foreach ($plannedList as $pmRow) {
            $iid = (int)$pmRow['item_id'];
            $seenItemIds[$iid] = true;
            $qtyAct = isset($issuedByItem[$iid]) ? (float)$issuedByItem[$iid]['qty_issued'] : (float)$pmRow['pm_qty_actual'];
            $price  = (float)$pmRow['cost_price'];
            $lineCost = round($qtyAct * $price, 2);
            $itemizedBblSum += $lineCost;
            $bblRows[] = [
                'item_code'   => $pmRow['item_code'],
                'item_name'   => $pmRow['item_name'],
                'unit_name'   => $pmRow['unit_name'],
                'qty_planned' => (float)$pmRow['qty_planned'],
                'qty_actual'  => $qtyAct,
                'cost_price'  => $price,
                'line_cost'   => $lineCost,
                'source_type' => isset($issuedByItem[$iid]) ? 'Material Issue Aktual' : 'Rencana/Pemakaian SPK',
            ];
        }
        foreach ($issuedList as $issRow) {
            $iid = (int)$issRow['item_id'];
            if (!isset($seenItemIds[$iid])) {
                $qtyAct = (float)$issRow['qty_issued'];
                $price  = (float)$issRow['cost_price'];
                $lineCost = round($qtyAct * $price, 2);
                $itemizedBblSum += $lineCost;
                $bblRows[] = [
                    'item_code'   => $issRow['item_code'],
                    'item_name'   => $issRow['item_name'],
                    'unit_name'   => $issRow['unit_name'],
                    'qty_planned' => $qtyAct,
                    'qty_actual'  => $qtyAct,
                    'cost_price'  => $price,
                    'line_cost'   => $lineCost,
                    'source_type' => 'Material Issue Aktual',
                ];
            }
        }

        // Ambil seluruh rincian production_costs (material, labor, overhead)
        $stmtCostRows = $db->prepare("
            SELECT cost_type, description, amount, notes, created_at
            FROM production_costs
            WHERE production_order_id = :id
            ORDER BY id ASC
        ");
        $stmtCostRows->execute([':id' => $selectedPdoId]);
        $matCostRows = [];
        $btklRows = [];
        $bopRows  = [];
        foreach ($stmtCostRows->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
            if ($cRow['cost_type'] === 'material') {
                $matCostRows[] = $cRow;
            } elseif ($cRow['cost_type'] === 'labor') {
                $btklRows[] = $cRow;
            } elseif ($cRow['cost_type'] === 'overhead') {
                $bopRows[] = $cRow;
            }
        }

        // Jika pencatatan akuntansi biaya bahan baku (production_costs) lebih besar dari itemisasi Material Issue,
        // tampilkan selisih pencatatan biaya bahan baku sah agar total rincian BBL 100% cocok dengan Subtotal BBL.
        $matDiff = round($detailBbl - $itemizedBblSum, 2);
        if (!$isHistoricalEstimate && $matDiff > 0.01) {
            $descLabel = !empty($matCostRows)
                ? implode('; ', array_map(fn($r) => $r['description'], $matCostRows))
                : 'Akumulasi Biaya Bahan Baku Langsung (Production Costs)';
            $bblRows[] = [
                'item_code'   => 'PC-MAT',
                'item_name'   => $descLabel . ($itemizedBblSum > 0 ? ' (Selisih atas Material Issue)' : ''),
                'unit_name'   => 'Batch',
                'qty_planned' => 1.0,
                'qty_actual'  => 1.0,
                'cost_price'  => $matDiff,
                'line_cost'   => $matDiff,
                'source_type' => 'Biaya Produksi Aktual',
            ];
        }
        $materials = $bblRows;

        $stmtMm = $db->prepare("SELECT COALESCE(SUM(duration_minutes), 0) FROM machine_logs WHERE production_order_id = :id");
        $stmtMm->execute([':id' => $selectedPdoId]);
        $machineMinutes = (int)$stmtMm->fetchColumn();

        $approvalHist = ApprovalService::getHistory('production_hpp', $selectedPdoId);
        $activeEligibility = hppValidateAuthorizationEligibility($db, $activePdo, $activeMetrics);
        $wfState = hppGetApprovalWorkflowState($db, $selectedPdoId);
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
.hpp-filter-bar {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    padding: 14px 18px;
    background: #ffffff;
    border-bottom: 1px solid #e2e8f0;
}
.hpp-filter-bar .form-control, .hpp-filter-bar select {
    height: 36px;
    font-size: 13px;
}
.hpp-pagination {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 12px 18px;
    background: #f8fafc;
    border-top: 1px solid #e2e8f0;
    flex-wrap: wrap;
    gap: 10px;
    font-size: 12.5px;
}
.hpp-page-links {
    display: flex;
    gap: 4px;
    flex-wrap: wrap;
}
.hpp-page-links a, .hpp-page-links span {
    padding: 5px 10px;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    text-decoration: none;
    color: #334155;
    background: #ffffff;
    font-weight: 600;
}
.hpp-page-links span.active {
    background: #EE2726;
    border-color: #EE2726;
    color: #ffffff;
}
@media print {
    .sidebar, header.top, .page-actions, .hpp-filter-bar, .hpp-pagination, .no-print {
        display: none !important;
    }
    .main {
        margin-left: 0 !important;
        padding: 0 !important;
    }
    .hpp-section-card {
        box-shadow: none !important;
        border: 1px solid #cbd5e1 !important;
        break-inside: avoid;
    }
}
</style>

<!-- ============================================================== -->
<!-- MODE A: DASHBOARD HARGA POKOK PRODUKSI (REKAPITULASI LENGKAP) -->
<!-- ============================================================== -->
<?php if (!$isDetailMode): ?>

    <!-- Header Title (breadcrumb tunggal dari header.php) -->
    <div class="page-header" style="margin-bottom: 20px;">
        <div>
            <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
                Dashboard Harga Pokok Produksi (HPP)
            </h1>
            <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
                Analisis akumulasi biaya manufaktur aktual, varians biaya standar vs aktual, dan kalkulasi unit cost produk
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

    <?php if ($excludedAssetOrdersCount > 0): ?>
        <div class="no-print" style="background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; padding: 10px 14px; border-radius: 8px; font-size: 12.5px; margin-bottom: 16px;">
            <strong>Catatan Audit Data Historis:</strong> Item non-bahan baku berkode aset/mesin (<code>MSN-*</code>/<code>PRT-*</code>) pada <strong><?= $excludedAssetOrdersCount ?></strong> SPK historis dikecualikan dari kalkulasi BBL agar nilai HPP mencerminkan biaya manufaktur aktual (data historis tetap dipertahankan).
        </div>
    <?php endif; ?>

    <!-- 4 KARTU KPI HPP -->
    <div class="hpp-kpi-grid">
        <div class="hpp-kpi-card">
            <div style="font-size: 12px; font-weight: 600; color: #64748b;">Total Akumulasi HPP</div>
            <div style="font-size: 23px; font-weight: 800; color: #0f172a; margin: 6px 0;">
                Rp <?= number_format($totalAccumulatedHpp, 0, ',', '.') ?>
            </div>
            <div style="font-size: 11.5px; color: #64748b; font-weight: 600;">
                BBL + BTKL + BOP (<?= number_format($totalFilteredCount) ?> SPK)
            </div>
        </div>
        <div class="hpp-kpi-card">
            <div style="font-size: 12px; font-weight: 600; color: #64748b;">Rata-rata HPP per Satuan</div>
            <div style="font-size: 23px; font-weight: 800; color: #15803d; margin: 6px 0;">
                <?= $totalProducedUnits > 0 ? 'Rp ' . number_format($avgHppPerUnit, 2, ',', '.') : 'Belum ada output' ?>
            </div>
            <div style="font-size: 11.5px; color: #64748b; font-weight: 600;">
                <?php if (count($distinctUnits) > 1): ?>
                    Multi-satuan (<?= number_format($totalProducedUnits) ?> unit output baik)
                <?php elseif (count($distinctUnits) === 1): ?>
                    Basis <?= number_format($totalProducedUnits) ?> <?= e(array_key_first($distinctUnits)) ?> output baik aktual
                <?php else: ?>
                    Menunggu output baik aktual (anti pembagian nol)
                <?php endif; ?>
            </div>
        </div>
        <div class="hpp-kpi-card">
            <div style="font-size: 12px; font-weight: 600; color: #64748b;">Komposisi BBL vs BTKL &amp; BOP</div>
            <div style="font-size: 23px; font-weight: 800; color: #EE2726; margin: 6px 0;">
                <?= $pctBBL ?>% <span style="font-size: 14px; color: #2563eb; font-weight: 700;">/ <?= round($pctBTKL + $pctBOP, 1) ?>%</span>
            </div>
            <div style="font-size: 11.5px; color: #64748b;">
                BBL Rp <?= number_format($totalBBLAll, 0, ',', '.') ?> &bull; BTKL <?= $pctBTKL ?>% &bull; BOP <?= $pctBOP ?>%
            </div>
        </div>
        <div class="hpp-kpi-card">
            <div style="font-size: 12px; font-weight: 600; color: #64748b;">Varians Biaya Standar vs Aktual</div>
            <?php if ($hasStandardBudget): ?>
                <?php $isOverStd = ($totalVarianceAmt > 0); ?>
                <div style="font-size: 21px; font-weight: 800; color: <?= $isOverStd ? '#b91c1c' : '#15803d' ?>; margin: 6px 0;">
                    <?= $totalVarianceAmt > 0 ? '+' : '' ?>Rp <?= number_format($totalVarianceAmt, 0, ',', '.') ?>
                </div>
                <div style="font-size: 11.5px; color: <?= $isOverStd ? '#b91c1c' : '#15803d' ?>; font-weight: 600;">
                    <?= ($totalVariancePct > 0 ? '+' : '') . $totalVariancePct ?>% vs Standar (Rp <?= number_format($totalStdCost, 0, ',', '.') ?>)
                </div>
            <?php else: ?>
                <div style="font-size: 18px; font-weight: 700; color: #64748b; margin: 8px 0;">Standar Belum Tersedia</div>
                <div style="font-size: 11.5px; color: #64748b;">Tidak ada biaya standar item pada SPK terpilih</div>
            <?php endif; ?>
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

        <!-- Line Chart: Tren Rata-rata HPP Bulanan (6 Bulan Dinamis) -->
        <div class="hpp-section-card">
            <div class="hpp-section-header">
                <h3 style="font-size: 14px; font-weight: 700; color: #1e293b; margin: 0;">
                    Tren HPP Aktual per Unit (6 Bulan Terakhir)
                </h3>
                <span style="font-size: 11px; color: #64748b;">Celah garis = periode tanpa data produksi</span>
            </div>
            <div style="padding: 20px; position: relative; height: 260px;">
                <canvas id="hppTrendChart"></canvas>
            </div>
        </div>
    </div>

    <!-- TABEL REKAPITULASI HPP PER SPK -->
    <div class="hpp-section-card">
        <div class="hpp-section-header">
            <span style="font-size: 14px; font-weight: 700; color: #1e293b;">
                Rekapitulasi HPP per Production Order
            </span>
            <span style="font-size: 12px; color: #64748b;">
                Menampilkan <strong><?= count($pagedOrders) ?></strong> dari <strong><?= $totalFilteredCount ?></strong> SPK Manufaktur
            </span>
        </div>

        <form method="GET" action="index.php" class="hpp-filter-bar no-print">
            <input type="hidden" name="page" value="production/hpp_summary">
            <input type="text" name="q" class="form-control" value="<?= e($filterQ) ?>" placeholder="Cari No. SPK, produk, atau kode..." style="flex: 1 1 220px; min-width: 180px;">
            <select name="status" class="form-control" style="width: auto; min-width: 170px;">
                <option value="">Semua Status</option>
                <option value="completed" <?= $filterStatus === 'completed' ? 'selected' : '' ?>>SPK Selesai</option>
                <option value="waiting_qc" <?= $filterStatus === 'waiting_qc' ? 'selected' : '' ?>>Menunggu QC</option>
                <option value="in_progress" <?= $filterStatus === 'in_progress' ? 'selected' : '' ?>>Dalam Proses</option>
                <option value="verified" <?= $filterStatus === 'verified' ? 'selected' : '' ?>>HPP Diverifikasi</option>
                <option value="unverified" <?= $filterStatus === 'unverified' ? 'selected' : '' ?>>HPP Menunggu Verifikasi</option>
            </select>
            <select name="period" class="form-control" style="width: auto; min-width: 150px;">
                <option value="">Semua Periode</option>
                <?php foreach ($availablePeriods as $ym): ?>
                    <option value="<?= e($ym) ?>" <?= $filterPeriod === $ym ? 'selected' : '' ?>><?= e($ym) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; height: 36px; font-size: 13px; font-weight: 600;">Terapkan</button>
            <?php if ($filterQ !== '' || $filterStatus !== '' || $filterPeriod !== ''): ?>
                <a href="index.php?page=production/hpp_summary" class="btn btn-secondary" style="height: 36px; line-height: 22px; font-size: 13px;">Reset</a>
            <?php endif; ?>
        </form>

        <div class="table-responsive">
            <table class="table table-striped" style="font-size: 13px; margin-bottom: 0;">
                <thead>
                    <tr style="background: #f8fafc;">
                        <th style="padding: 12px 14px;">No. SPK</th>
                        <th style="padding: 12px 14px;">Produk Jadi</th>
                        <th class="text-right" style="padding: 12px 14px;">Output Baik Aktual</th>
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
                    <?php if (empty($pagedOrders)): ?>
                        <tr><td colspan="10" class="text-center text-muted" style="padding: 28px;">Tidak ada data SPK yang sesuai dengan filter.</td></tr>
                    <?php else: ?>
                        <?php foreach ($pagedOrders as $row): ?>
                            <tr>
                                <td style="padding: 12px 14px; font-weight: 700; color: #0f172a;">
                                    <a href="index.php?page=production/hpp_summary&id=<?= $row['id'] ?>" style="color: #EE2726; text-decoration: none;">
                                        <?= e($row['po_number']) ?>
                                    </a>
                                    <div style="font-size: 11px; color: #64748b; font-weight: 500;"><?= e($row['period_ym']) ?></div>
                                </td>
                                <td style="padding: 12px 14px;">
                                    <strong><?= e($row['product_name']) ?></strong>
                                    <div style="font-size: 11px; color: #64748b;"><?= e($row['product_code']) ?></div>
                                </td>
                                <td class="text-right" style="padding: 12px 14px; font-weight: 600;">
                                    <?php if ($row['has_actual_output']): ?>
                                        <?= number_format($row['actual_qty']) ?> <?= e($row['unit_name']) ?>
                                        <div style="font-size: 11px; color: #64748b; font-weight: 400;">Target: <?= number_format($row['target_qty']) ?></div>
                                    <?php else: ?>
                                        <span style="color: #94a3b8;">0 <?= e($row['unit_name']) ?></span>
                                        <div style="font-size: 11px; color: #64748b; font-weight: 400;">Target: <?= number_format($row['target_qty']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right" style="padding: 12px 14px;">
                                    Rp <?= number_format($row['cost_bbl'], 0, ',', '.') ?>
                                    <?php if ($row['is_historical_estimate']): ?>
                                        <div style="font-size: 10.5px; color: #b45309;">Estimasi</div>
                                    <?php endif; ?>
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
                                    <?= $row['has_actual_output'] ? 'Rp ' . number_format($row['cost_per_unit'], 2, ',', '.') : '<span style="color:#94a3b8;font-weight:500;">-</span>' ?>
                                </td>
                                <td class="text-center" style="padding: 12px 14px;">
                                    <?php $dec = $row['latest_approval_decision'] ?? null; ?>
                                    <?php if ($dec === 'approved' || $row['is_verified'] > 0): ?>
                                        <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                            Disetujui
                                        </span>
                                    <?php elseif ($dec === 'pending'): ?>
                                        <span class="badge" style="background: #dbeafe; color: #1d4ed8; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                            Menunggu Manager
                                        </span>
                                    <?php elseif ($dec === 'rejected'): ?>
                                        <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                            Ditolak
                                        </span>
                                    <?php else: ?>
                                        <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                            Belum Diajukan
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center" style="padding: 12px 14px;">
                                    <a href="index.php?page=production/hpp_summary&id=<?= $row['id'] ?>" class="btn btn-sm btn-primary" style="background: #EE2726; border-color: #EE2726; font-size: 11.5px; font-weight: 700; padding: 3px 10px;">
                                        Detail &amp; Verifikasi &rarr;
                                    </a>
                                    <?= docPdfButton('production_hpp', (int)$row['id'], 'PDF A4', 'btn btn-sm btn-outline-secondary') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <?php
            $baseQuery = http_build_query(array_filter([
                'page'   => 'production/hpp_summary',
                'q'      => $filterQ,
                'status' => $filterStatus,
                'period' => $filterPeriod,
            ], fn($v) => $v !== ''));
            ?>
            <div class="hpp-pagination no-print">
                <div>Halaman <strong><?= $currentPageNum ?></strong> dari <strong><?= $totalPages ?></strong> (Total <?= $totalFilteredCount ?> SPK)</div>
                <div class="hpp-page-links">
                    <?php if ($currentPageNum > 1): ?>
                        <a href="index.php?<?= $baseQuery ?>&p=<?= $currentPageNum - 1 ?>">&laquo; Prev</a>
                    <?php endif; ?>
                    <?php
                    $startP = max(1, $currentPageNum - 2);
                    $endP   = min($totalPages, $currentPageNum + 2);
                    for ($pIdx = $startP; $pIdx <= $endP; $pIdx++):
                    ?>
                        <?php if ($pIdx === $currentPageNum): ?>
                            <span class="active"><?= $pIdx ?></span>
                        <?php else: ?>
                            <a href="index.php?<?= $baseQuery ?>&p=<?= $pIdx ?>"><?= $pIdx ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($currentPageNum < $totalPages): ?>
                        <a href="index.php?<?= $baseQuery ?>&p=<?= $currentPageNum + 1 ?>">Next &raquo;</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Chart.js Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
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

        const ctxTrend = document.getElementById('hppTrendChart');
        if (ctxTrend) {
            const trendLabels = <?= json_encode(array_column($trendSixMonths, 'label')) ?>;
            const trendValues = <?= json_encode(array_column($trendSixMonths, 'avg_unit_cost')) ?>;
            const trendCounts = <?= json_encode(array_column($trendSixMonths, 'output_orders')) ?>;
            new Chart(ctxTrend, {
                type: 'line',
                data: {
                    labels: trendLabels,
                    datasets: [{
                        label: 'HPP Rata-rata per Unit (Rp)',
                        data: trendValues,
                        borderColor: '#EE2726',
                        backgroundColor: 'rgba(238, 39, 38, 0.1)',
                        fill: true,
                        tension: 0.3,
                        spanGaps: false,
                        pointRadius: 5
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function(ctx) {
                                    if (ctx.raw === null) return 'Tidak ada data output produksi';
                                    return 'Rp ' + Number(ctx.raw).toLocaleString('id-ID') + ' (' + trendCounts[ctx.dataIndex] + ' SPK)';
                                }
                            }
                        }
                    },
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
    <?php if (!$activePdo): ?>
        <div class="alert alert-warning" style="padding: 18px; border-radius: 8px;">
            Data SPK tidak ditemukan. <a href="index.php?page=production/hpp_summary">Kembali ke Dashboard HPP</a>
        </div>
    <?php else: ?>

    <!-- Header & Actions (breadcrumb tunggal dari header.php) -->
    <div class="page-header" style="margin-bottom: 20px;">
        <div>
            <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
                Verifikasi Biaya Produksi - <?= e($activePdo['po_number']) ?>
            </h1>
            <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
                Rincian kalkulasi biaya aktual, pemakaian bahan, alokasi BTKL &amp; BOP untuk penetapan HPP
            </div>
        </div>
        <div class="page-actions no-print" style="display: flex; gap: 8px; flex-wrap: wrap;">
            <a href="index.php?page=production/hpp_summary" class="btn btn-secondary" style="font-size: 13px; font-weight: 600;">
                &laquo; Kembali ke Dashboard HPP
            </a>
            <button type="button" class="btn btn-secondary" onclick="window.print();" style="font-size: 13px; font-weight: 600;">
                Cetak Laporan Biaya (PDF)
            </button>
            <?php
            $isFinUser = hasRole(['Finance/Treasury', 'finance', 'akuntansi', 'Administrator', 'admin']);
            $isMgrUser = hasRole(['Supervisor/Manajer', 'Supervisor / Manajer', 'manajer', 'manager', 'Administrator', 'admin']);
            $isSelfSubmitter = ($wfState['submitted_by'] !== null && (int)$wfState['submitted_by'] === (int)$user['id']);
            ?>
            <?php if ($isFinUser && in_array($wfState['state'], ['unsubmitted', 'rejected'], true)): ?>
                <?php if ($activeEligibility['eligible']): ?>
                    <button type="button" class="btn btn-primary" onclick="document.getElementById('modalSubmitHpp').style.display='flex';" style="background: #EE2726; border-color: #EE2726; font-size: 13px; font-weight: 700;">
                        Ajukan Verifikasi HPP
                    </button>
                <?php else: ?>
                    <button type="button" class="btn btn-secondary" disabled title="Komponen biaya atau status produksi/QC belum lengkap" style="font-size: 13px; font-weight: 700; opacity: 0.6; cursor: not-allowed;">
                        Ajukan Verifikasi HPP (Belum Memenuhi Syarat)
                    </button>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($isMgrUser && $wfState['state'] === 'pending' && !$isSelfSubmitter): ?>
                <button type="button" class="btn btn-primary" onclick="document.getElementById('modalApproveHpp').style.display='flex';" style="background: #15803d; border-color: #15803d; font-size: 13px; font-weight: 700;">
                    ✓ Setujui &amp; Posting HPP
                </button>
                <button type="button" class="btn btn-danger" onclick="document.getElementById('modalRejectHpp').style.display='flex';" style="font-size: 13px; font-weight: 700;">
                    ✗ Tolak HPP
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$activeEligibility['eligible']): ?>
        <div style="background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 8px; font-size: 12.5px; margin-bottom: 16px;">
            <strong>Pengesahan HPP Diblokir (Syarat Belum Terpenuhi):</strong>
            <ul style="margin: 6px 0 0 18px; padding: 0;">
                <?php foreach ($activeEligibility['reasons'] as $rs): ?>
                    <li><?= e($rs) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (!empty($excludedAssetRows)): ?>
        <div style="background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; padding: 10px 14px; border-radius: 8px; font-size: 12.5px; margin-bottom: 16px;">
            <strong>Audit Data Historis:</strong> Item non-material (aset/mesin) berikut dikecualikan dari kalkulasi BBL HPP:
            <?php foreach ($excludedAssetRows as $ex): ?>
                <code><?= e($ex['item_code']) ?></code> (<?= e($ex['item_name']) ?>, <?= number_format((float)$ex['qty_issued'], 2) ?> unit)
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Panel Info SPK & Status Otorisasi -->
    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px 20px; margin-bottom: 24px; display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px;">
        <div>
            <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Produk Jadi</div>
            <div style="font-size: 14px; font-weight: 700; color: #0f172a;"><?= e($activePdo['product_name']) ?></div>
            <div style="font-size: 11px; color: #64748b;"><?= e($activePdo['product_code']) ?> &bull; <?= e($activePdo['bom_code']) ?></div>
        </div>
        <div>
            <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Target vs Aktual Output</div>
            <div style="font-size: 14px; font-weight: 700; color: #0f172a;">
                Target: <?= number_format($activeMetrics['target_qty']) ?> &nbsp;|&nbsp; Aktual: <?= number_format($activeMetrics['actual_qty']) ?> <?= e($activePdo['unit_name']) ?>
            </div>
            <div style="font-size: 11px; color: <?= $activeMetrics['scrap_qty'] > 0 ? '#b45309' : '#15803d' ?>; font-weight: 600;">
                Scrap: <?= number_format($activeMetrics['scrap_qty']) ?> <?= e($activePdo['unit_name']) ?>
            </div>
        </div>
        <div>
            <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Durasi Mesin Aktif</div>
            <div style="font-size: 14px; font-weight: 700; color: #0f172a;"><?= round($machineMinutes / 60, 1) ?> Jam Kerja</div>
            <div style="font-size: 11px; color: #64748b;"><?= $machineMinutes ?> menit waktu operasi</div>
        </div>
        <div>
            <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; color: #64748b;">Status Otorisasi &amp; PIC</div>
            <div>
                <?php if ($wfState['state'] === 'approved'): ?>
                    <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                        ✓ Disetujui &amp; Diposting
                    </span>
                <?php elseif ($wfState['state'] === 'pending'): ?>
                    <span class="badge" style="background: #dbeafe; color: #1d4ed8; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                        Menunggu Persetujuan Manager
                    </span>
                <?php elseif ($wfState['state'] === 'rejected'): ?>
                    <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                        Ditolak Manager (Revisi)
                    </span>
                <?php else: ?>
                    <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                        Belum Diajukan Finance
                    </span>
                <?php endif; ?>
            </div>
            <div style="font-size: 11px; color: #475569; margin-top: 4px;">
                <?php if ($wfState['state'] === 'approved'): ?>
                    PIC Berikutnya: <strong>Selesai</strong>
                    <?php if ($wfState['journal_number']): ?> &bull; Jurnal: <code><?= e($wfState['journal_number']) ?></code><?php endif; ?>
                <?php elseif ($wfState['state'] === 'pending'): ?>
                    PIC Berikutnya: <strong>Manager / Supervisor</strong>
                    <?= $isSelfSubmitter ? ' <span style="color:#b45309;">(Self-approval diblokir)</span>' : '' ?>
                <?php else: ?>
                    PIC Berikutnya: <strong>Finance / Akuntansi</strong>
                <?php endif; ?>
            </div>
            <?php if ($wfState['submitted_by_name']): ?>
                <div style="font-size: 11px; color: #64748b;">Pemeriksa: <?= e($wfState['submitted_by_name']) ?> (<?= formatDateTime($wfState['submitted_at']) ?>)</div>
            <?php endif; ?>
            <?php if ($wfState['decided_by_name']): ?>
                <div style="font-size: 11px; color: #64748b;"><?= $wfState['state'] === 'rejected' ? 'Penolak' : 'Penyetuju' ?>: <?= e($wfState['decided_by_name']) ?> (<?= formatDateTime($wfState['decided_at']) ?>)</div>
            <?php endif; ?>
            <?php if ($wfState['state'] === 'rejected' && $wfState['decision_notes']): ?>
                <div style="font-size: 11px; color: #b91c1c; margin-top: 2px;">Alasan: <?= e($wfState['decision_notes']) ?></div>
            <?php endif; ?>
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
                        <th class="text-center" style="padding: 10px 14px;">Sumber / Varians</th>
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
                                    <div style="font-size: 10.5px; color: #64748b; margin-top: 2px;"><?= e($m['source_type'] ?? 'Aktual') ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php elseif ($isHistoricalEstimate): ?>
                        <?php $qtyEstBasis = $activeMetrics['has_actual_output'] ? $activeMetrics['actual_qty'] : $activeMetrics['target_qty']; ?>
                        <tr>
                            <td style="padding: 10px 14px;">
                                <strong>Estimasi Historis Bahan Baku Langsung</strong>
                                <div style="font-size: 11px; color: #b45309;">Menggunakan harga pokok standar produk (belum ada rincian Material Issue / Production Cost aktual)</div>
                            </td>
                            <td class="text-right" style="padding: 10px 14px;"><?= number_format($qtyEstBasis, 2) ?> <?= e($activePdo['unit_name']) ?></td>
                            <td class="text-right" style="padding: 10px 14px; color: #64748b;">-</td>
                            <td class="text-right" style="padding: 10px 14px;">Rp <?= number_format((float)$activePdo['cost_price'], 0, ',', '.') ?></td>
                            <td class="text-right" style="padding: 10px 14px; font-weight: 700;">Rp <?= number_format($detailBbl, 0, ',', '.') ?></td>
                            <td class="text-center" style="padding: 10px 14px;">
                                <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 2px 6px;">Estimasi Historis</span>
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
                <div style="font-size: 12px; color: #64748b; margin-top: 4px;">
                    BBL Rp <?= number_format($detailBbl, 0, ',', '.') ?> + BTKL Rp <?= number_format($detailBtkl, 0, ',', '.') ?> + BOP Rp <?= number_format($detailBop, 0, ',', '.') ?>
                </div>
            </div>
            <div>
                <div style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">VARIANS BIAYA STANDAR VS AKTUAL</div>
                <?php if ($activeMetrics['standard_total_cost'] !== null): ?>
                    <?php $isVarOver = ($activeMetrics['variance_amount'] > 0); ?>
                    <div style="font-size: 18px; font-weight: 800; color: <?= $isVarOver ? '#b91c1c' : '#15803d' ?>; margin-top: 4px;">
                        <?= $activeMetrics['variance_amount'] > 0 ? '+' : '' ?>Rp <?= number_format($activeMetrics['variance_amount'], 0, ',', '.') ?>
                        (<?= ($activeMetrics['variance_pct'] > 0 ? '+' : '') . $activeMetrics['variance_pct'] ?>%)
                    </div>
                    <div style="font-size: 12px; color: #64748b;">
                        Standar: Rp <?= number_format($activeMetrics['standard_total_cost'], 0, ',', '.') ?> (@ Rp <?= number_format($activeMetrics['standard_unit_cost'], 0, ',', '.') ?>)
                    </div>
                <?php else: ?>
                    <div style="font-size: 15px; font-weight: 700; color: #64748b; margin-top: 4px;">Standar belum tersedia</div>
                <?php endif; ?>
            </div>
            <div style="text-align: right;">
                <div style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">HPP PER SATUAN PRODUK (UNIT COST)</div>
                <div style="font-size: 26px; font-weight: 800; color: #15803d; margin-top: 4px;">
                    <?php if ($activeMetrics['has_actual_output']): ?>
                        Rp <?= number_format($detailCostPerUnit, 2, ',', '.') ?> / <?= e($activePdo['unit_name']) ?>
                    <?php else: ?>
                        <span style="color: #64748b; font-size: 18px;">Belum ada output baik aktual</span>
                    <?php endif; ?>
                </div>
                <div style="font-size: 12px; color: #64748b; margin-top: 4px;">
                    Basis pembagi: <?= number_format($activeMetrics['actual_qty']) ?> <?= e($activePdo['unit_name']) ?> output baik aktual
                </div>
            </div>
        </div>
    </div>

    <!-- TANDA TANGAN OTORISASI INTERNAL -->
    <div class="signature-grid">
        <div class="sig-box">
            <div style="font-size: 11px; font-weight: 700; color: #64748b;">DIBUAT OLEH (PRODUKSI):</div>
            <?= docPdfModuleSignatureBox((string)($activePdo['creator_name'] ?? ''), !empty($activePdo['creator_name']), 52) ?>
            <div style="font-size: 11px; font-weight: 700; color: #0f172a; margin-bottom: 3px;">
                <?= e($activePdo['creator_name'] ?? 'Supervisor Produksi') ?>
            </div>
            <div style="font-size: 11px; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 4px;">PPIC / Supervisor Produksi</div>
        </div>
        <div class="sig-box">
            <div style="font-size: 11px; font-weight: 700; color: #64748b;">DIPERIKSA &amp; DIAJUKAN OLEH (FINANCE):</div>
            <?= docPdfModuleSignatureBox((string)($wfState['submitted_by_name'] ?? ''), !empty($wfState['submitted_by_name']), 52) ?>
            <div style="font-size: 11px; font-weight: 700; color: #0f172a; margin-bottom: 3px;">
                <?= $wfState['submitted_by_name'] ? e($wfState['submitted_by_name']) : '(Belum Diajukan)' ?>
            </div>
            <div style="font-size: 11px; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 4px;">
                Finance / Cost Accounting<?= $wfState['submitted_at'] ? ' &bull; ' . formatDateTime($wfState['submitted_at']) : '' ?>
            </div>
        </div>
        <div class="sig-box">
            <div style="font-size: 11px; font-weight: 700; color: #64748b;">DISETUJUI OLEH (MANAGER):</div>
            <?= docPdfModuleSignatureBox((string)($wfState['decided_by_name'] ?? ''), ($wfState['state'] ?? '') === 'approved', 52) ?>
            <div style="font-size: 11px; font-weight: 700; margin-bottom: 3px; color: <?= $wfState['state'] === 'approved' ? '#15803d' : ($wfState['state'] === 'rejected' ? '#b91c1c' : '#64748b') ?>;">
                <?php if ($wfState['state'] === 'approved'): ?>
                    ✓ <?= e($wfState['decided_by_name'] ?? 'Manager') ?>
                <?php elseif ($wfState['state'] === 'rejected'): ?>
                    ✗ Ditolak: <?= e($wfState['decided_by_name'] ?? 'Manager') ?>
                <?php else: ?>
                    (Menunggu Otorisasi Manager)
                <?php endif; ?>
            </div>
            <div style="font-size: 11px; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 4px;">
                Manager / Supervisor<?= $wfState['decided_at'] ? ' &bull; ' . formatDateTime($wfState['decided_at']) : '' ?>
            </div>
        </div>
    </div>

    <!-- MODAL PENGAJUAN VERIFIKASI FINANCE -->
    <div id="modalSubmitHpp" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.5); align-items:center; justify-content:center; padding:16px;">
        <div style="background:#fff; border-radius:10px; max-width:480px; width:100%; overflow:hidden; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2);">
            <div style="background:#f8fafc; border-bottom:1px solid #e2e8f0; padding:14px 18px; display:flex; justify-content:space-between; align-items:center;">
                <h5 style="font-size:15px; font-weight:700; margin:0; color:#0f172a;">Ajukan Verifikasi HPP ke Manager</h5>
                <button type="button" onclick="document.getElementById('modalSubmitHpp').style.display='none';" style="background:none; border:none; font-size:20px; cursor:pointer;">&times;</button>
            </div>
            <form action="index.php?page=production/hpp_summary&id=<?= $activePdo['id'] ?>" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="production_order_id" value="<?= $activePdo['id'] ?>">
                <div style="padding:18px;">
                    <p style="font-size:13.5px; color:#334155; margin-bottom:12px;">
                        Pengajuan ini akan meneruskan laporan HPP <strong><?= e($activePdo['po_number']) ?></strong> sebesar <strong>Rp <?= number_format($detailTotalCost, 0, ',', '.') ?></strong> kepada Manager untuk disetujui sebelum jurnal final diposting.
                    </p>
                    <label class="form-label required">Catatan Pemeriksaan Finance</label>
                    <input type="text" name="verification_notes" class="form-control" value="Biaya BBL, BTKL, dan BOP telah diperiksa lengkap dan sesuai." required>
                </div>
                <div style="background:#f8fafc; border-top:1px solid #e2e8f0; padding:12px 18px; display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" class="btn btn-secondary" onclick="document.getElementById('modalSubmitHpp').style.display='none';">Batal</button>
                    <button type="submit" name="submit_hpp" value="1" class="btn btn-primary" style="background:#EE2726; border-color:#EE2726; font-weight:700;">Ajukan Verifikasi</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL PERSETUJUAN MANAGER -->
    <div id="modalApproveHpp" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.5); align-items:center; justify-content:center; padding:16px;">
        <div style="background:#fff; border-radius:10px; max-width:480px; width:100%; overflow:hidden; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2);">
            <div style="background:#f8fafc; border-bottom:1px solid #e2e8f0; padding:14px 18px; display:flex; justify-content:space-between; align-items:center;">
                <h5 style="font-size:15px; font-weight:700; margin:0; color:#0f172a;">Persetujuan &amp; Posting Jurnal HPP</h5>
                <button type="button" onclick="document.getElementById('modalApproveHpp').style.display='none';" style="background:none; border:none; font-size:20px; cursor:pointer;">&times;</button>
            </div>
            <form action="index.php?page=production/hpp_summary&id=<?= $activePdo['id'] ?>" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="production_order_id" value="<?= $activePdo['id'] ?>">
                <div style="padding:18px;">
                    <p style="font-size:13.5px; color:#334155; margin-bottom:12px;">
                        Menyetujui pengajuan ini akan mengesahkan HPP <strong><?= e($activePdo['po_number']) ?></strong> dan memposting jurnal final otomatis ke Buku Besar.
                    </p>
                    <label class="form-label required">Catatan Persetujuan Manager</label>
                    <input type="text" name="approval_notes" class="form-control" value="Disetujui untuk finalisasi HPP dan posting jurnal ke Buku Besar." required>
                </div>
                <div style="background:#f8fafc; border-top:1px solid #e2e8f0; padding:12px 18px; display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" class="btn btn-secondary" onclick="document.getElementById('modalApproveHpp').style.display='none';">Batal</button>
                    <button type="submit" name="approve_hpp" value="1" class="btn btn-primary" style="background:#15803d; border-color:#15803d; font-weight:700;">✓ Setujui &amp; Posting HPP</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL PENOLAKAN MANAGER -->
    <div id="modalRejectHpp" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.5); align-items:center; justify-content:center; padding:16px;">
        <div style="background:#fff; border-radius:10px; max-width:480px; width:100%; overflow:hidden; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2);">
            <div style="background:#fef2f2; border-bottom:1px solid #fecaca; padding:14px 18px; display:flex; justify-content:space-between; align-items:center;">
                <h5 style="font-size:15px; font-weight:700; margin:0; color:#991b1b;">Tolak Pengajuan HPP</h5>
                <button type="button" onclick="document.getElementById('modalRejectHpp').style.display='none';" style="background:none; border:none; font-size:20px; cursor:pointer;">&times;</button>
            </div>
            <form action="index.php?page=production/hpp_summary&id=<?= $activePdo['id'] ?>" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="production_order_id" value="<?= $activePdo['id'] ?>">
                <div style="padding:18px;">
                    <label class="form-label required">Alasan Penolakan (Wajib Diisi)</label>
                    <textarea name="rejection_reason" class="form-control" rows="3" placeholder="Jelaskan koreksi biaya yang diperlukan Finance..." required></textarea>
                </div>
                <div style="background:#f8fafc; border-top:1px solid #e2e8f0; padding:12px 18px; display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" class="btn btn-secondary" onclick="document.getElementById('modalRejectHpp').style.display='none';">Batal</button>
                    <button type="submit" name="reject_hpp" value="1" class="btn btn-danger" style="font-weight:700;">Tolak &amp; Kembalikan ke Finance</button>
                </div>
            </form>
        </div>
    </div>

    <?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
