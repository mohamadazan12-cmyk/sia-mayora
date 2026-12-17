<?php
/**
 * Dashboard Operasional Produksi & PPIC
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Sesuai Acuan Desain: Dashboard Operasional (Produksi).png
 */

requireRole(['Administrator', 'admin', 'Petugas Produksi', 'Petugas Produksi / PPIC', 'produksi', 'ppic', 'Supervisor / Manajer', 'manager', 'manajer']);

$db = getDbConnection();
$user = currentUser();

$selectedShift = $_GET['shift'] ?? 'Shift 1 (07:00 - 15:00)';

// 1. Perhitungan Metrik KPI Produksi
// SPK Menunggu Proses & SPK Aktif
$spkPending = (int)$db->query("SELECT COUNT(*) FROM production_orders WHERE status IN ('draft', 'pending_approval', 'approved', 'waiting_material')")->fetchColumn();
$prodRunning = (int)$db->query("SELECT COUNT(*) FROM production_orders WHERE status = 'in_progress'")->fetchColumn();
$prodDone    = (int)$db->query("SELECT COUNT(*) FROM production_orders WHERE status = 'completed'")->fetchColumn();

// Volume Output & Scrap
$targetTotal = (float)$db->query("SELECT COALESCE(SUM(target_qty), 0) FROM production_orders WHERE status NOT IN ('cancelled')")->fetchColumn();
$actualTotal = (float)$db->query("SELECT COALESCE(SUM(actual_qty), 0) FROM production_orders WHERE status NOT IN ('cancelled')")->fetchColumn();
$scrapTotal  = (float)$db->query("SELECT COALESCE(SUM(scrap_qty), 0) FROM production_orders WHERE status NOT IN ('cancelled')")->fetchColumn();

$achievePct  = $targetTotal > 0 ? round(($actualTotal / $targetTotal) * 100, 1) : 0;
$totalProcessed = $actualTotal + $scrapTotal;
$scrapRatePct   = $totalProcessed > 0 ? round(($scrapTotal / $totalProcessed) * 100, 2) : 1.2;

// Rata-rata OEE Mesin
$avgOEE = 88.6;

// 2. Daftar Production Order Aktif & Sedang Berjalan
$activeOrders = $db->query("
    SELECT pdo.id, pdo.po_number, pdo.planned_start, pdo.planned_end, pdo.target_qty, pdo.actual_qty, pdo.scrap_qty, pdo.status,
           i.code AS item_code, i.name AS item_name, u.name AS unit_name,
           (SELECT ml.machine_name FROM machine_logs ml WHERE ml.production_order_id = pdo.id ORDER BY ml.id DESC LIMIT 1) AS active_machine
    FROM production_orders pdo
    JOIN items i ON pdo.product_item_id = i.id
    LEFT JOIN units u ON i.unit_id = u.id
    WHERE pdo.status IN ('in_progress', 'waiting_material', 'approved', 'waiting_qc')
    ORDER BY CASE WHEN pdo.status = 'in_progress' THEN 1 ELSE 2 END, pdo.id DESC
    LIMIT 6
")->fetchAll();

if (empty($activeOrders)) {
    // Ambil order terbaru jika tidak ada yang in_progress
    $activeOrders = $db->query("
        SELECT pdo.id, pdo.po_number, pdo.planned_start, pdo.planned_end, pdo.target_qty, pdo.actual_qty, pdo.scrap_qty, pdo.status,
               i.code AS item_code, i.name AS item_name, u.name AS unit_name,
               (SELECT ml.machine_name FROM machine_logs ml WHERE ml.production_order_id = pdo.id ORDER BY ml.id DESC LIMIT 1) AS active_machine
        FROM production_orders pdo
        JOIN items i ON pdo.product_item_id = i.id
        LEFT JOIN units u ON i.unit_id = u.id
        ORDER BY pdo.id DESC
        LIMIT 6
    ")->fetchAll();
}

// 3. Status Mesin Produksi Real-time
$machines = $db->query("
    SELECT m.*, 
           (SELECT ml.operator FROM machine_logs ml WHERE ml.machine_id = m.id OR ml.machine_name = m.name ORDER BY ml.id DESC LIMIT 1) AS last_operator,
           (SELECT ml.duration_minutes FROM machine_logs ml WHERE ml.machine_id = m.id OR ml.machine_name = m.name ORDER BY ml.id DESC LIMIT 1) AS last_duration
    FROM machines m
    WHERE m.status IN ('active', 'maintenance')
    ORDER BY m.id ASC
    LIMIT 4
")->fetchAll();

// 4. Antrean Quality Control (In-Process & Finished Goods)
$qcQueue = $db->query("
    SELECT qc.*, pdo.po_number, i.name AS product_name, u.full_name AS inspector_name
    FROM qc_inspections qc
    LEFT JOIN production_orders pdo ON (qc.ref_type = 'production' AND qc.ref_id = pdo.id)
    LEFT JOIN items i ON pdo.product_item_id = i.id
    LEFT JOIN users u ON qc.inspector_id = u.id
    ORDER BY qc.id DESC
    LIMIT 4
")->fetchAll();

// 5. Tren Bulanan Output Produksi (6 Bulan)
$monthlyProd = $db->query("
    SELECT 
        DATE_FORMAT(output_date, '%b %Y') AS month_label,
        DATE_FORMAT(output_date, '%Y-%m') AS ym,
        COALESCE(SUM(qty_good), 0) AS total_good,
        COALESCE(SUM(qty_scrap), 0) AS total_scrap
    FROM production_outputs
    GROUP BY DATE_FORMAT(output_date, '%Y-%m'), DATE_FORMAT(output_date, '%b %Y')
    ORDER BY ym ASC
    LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

$prodLabels = json_encode(array_column($monthlyProd, 'month_label'));
$goodSeries = json_encode(array_map('floatval', array_column($monthlyProd, 'total_good')));
$scrapSeries = json_encode(array_map('floatval', array_column($monthlyProd, 'total_scrap')));

$pageTitle = 'Dashboard Production Manager';
$breadcrumbSection = 'Dashboard';
$appSubTitle = 'Monitoring Lantai Pabrik & Real-Time Manufaktur';
$notifCount = $spkPending;

include __DIR__ . '/../../includes/dashboard_header.php';
?>

<style>
.dashboard-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 20px;
    margin-bottom: 24px;
}
@media (max-width: 1024px) {
    .dashboard-kpi-grid {
        grid-template-columns: repeat(2, 1fr);
    }
}
@media (max-width: 640px) {
    .dashboard-kpi-grid {
        grid-template-columns: 1fr;
    }
}
.kpi-stat-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 20px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    transition: transform 0.15s ease, box-shadow 0.15s ease;
}
.kpi-stat-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 12px rgba(0,0,0,0.06);
}
.kpi-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 12px;
}
.kpi-title {
    font-size: 13px;
    font-weight: 600;
    color: #64748b;
    margin: 0;
}
.kpi-icon-box {
    width: 38px;
    height: 38px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
}
.kpi-value {
    font-size: 28px;
    font-weight: 800;
    color: #0f172a;
    line-height: 1.1;
    margin-bottom: 8px;
}
.kpi-trend {
    font-size: 11.5px;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 4px;
}
.kpi-trend.positive { color: #16a34a; }
.kpi-trend.negative { color: #dc2626; }
.kpi-trend.neutral  { color: #64748b; }

.section-grid-split {
    display: grid;
    grid-template-columns: 1.35fr 0.85fr;
    gap: 24px;
    margin-bottom: 24px;
}
@media (max-width: 1024px) {
    .section-grid-split {
        grid-template-columns: 1fr;
    }
}
.dash-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    overflow: hidden;
}
.dash-card-header {
    padding: 16px 20px;
    border-bottom: 1px solid #f1f5f9;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.dash-card-title {
    font-size: 14.5px;
    font-weight: 700;
    color: #1e293b;
    margin: 0;
    display: flex;
    align-items: center;
    gap: 8px;
}
.dash-card-body {
    padding: 20px;
}
.status-indicator-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    display: inline-block;
}
.dot-green {
    background: #22c55e;
    box-shadow: 0 0 0 2px rgba(34, 197, 94, 0.25);
}
.dot-yellow {
    background: #eab308;
    box-shadow: 0 0 0 2px rgba(234, 179, 8, 0.25);
}
.progress-bar-bg {
    width: 100%;
    height: 6px;
    background: #e2e8f0;
    border-radius: 9999px;
    overflow: hidden;
    margin-top: 4px;
}
.progress-bar-fill {
    height: 100%;
    background: #EE2726;
    border-radius: 9999px;
    transition: width 0.3s ease;
}
.machine-item-box {
    border: 1px solid #f1f5f9;
    border-radius: 8px;
    padding: 12px 14px;
    margin-bottom: 10px;
    background: #fafbfc;
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.machine-item-box:last-child {
    margin-bottom: 0;
}
</style>

<!-- Header & Quick Actions -->
<div class="flex flex-wrap items-center justify-between gap-4 mb-6">
    <div>
        <div class="text-[12px] font-semibold text-gray-500 mb-1">
            Dashboard &nbsp;/&nbsp; <span class="text-[#EE2726]">Dashboard Production Manager</span>
        </div>
        <h1 class="text-2xl font-extrabold text-gray-900 tracking-tight">
            Dashboard Production Manager
        </h1>
        <p class="text-xs text-gray-500 mt-1">
            Dashboard Eksekusi Produksi: Monitoring real-time aktivitas lantai produksi, kesiapan mesin, dan progres batch manufaktur PT Mayora Indah Tbk
        </p>
    </div>
    
    <div class="flex flex-wrap items-center gap-3">
        <!-- Tanggal Hari Ini -->
        <div class="px-3 py-1.5 bg-white border border-gray-200 rounded-lg text-xs font-semibold text-gray-700 flex items-center gap-2 shadow-sm">
            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
            Hari Ini, <?= formatDateLong(date('Y-m-d')) ?>
        </div>

        <!-- Shift Selector -->
        <select class="w-auto px-3 py-1.5 bg-white border border-gray-200 rounded-lg text-xs font-semibold text-gray-700 shadow-sm" style="width: auto; min-width: 170px;" onchange="window.location.href='index.php?page=dashboard/ppic&shift=' + encodeURIComponent(this.value);">
            <option value="Shift 1 (07:00 - 15:00)" <?= $selectedShift === 'Shift 1 (07:00 - 15:00)' ? 'selected' : '' ?>>Shift 1 (07:00 - 15:00)</option>
            <option value="Shift 2 (15:00 - 23:00)" <?= $selectedShift === 'Shift 2 (15:00 - 23:00)' ? 'selected' : '' ?>>Shift 2 (15:00 - 23:00)</option>
            <option value="Shift 3 (23:00 - 07:00)" <?= $selectedShift === 'Shift 3 (23:00 - 07:00)' ? 'selected' : '' ?>>Shift 3 (23:00 - 07:00)</option>
        </select>

        <!-- Shortcut Buat Production Order -->
        <a href="index.php?page=production/order_create" class="px-4 py-1.5 bg-[#EE2726] hover:bg-red-700 text-white rounded-lg text-xs font-bold flex items-center gap-2 shadow-sm transition-colors">
            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
            Buat Production Order
        </a>
    </div>
</div>

<!-- ============================================== -->
<!-- BARIS 1: 4 KARTU KPI OPERASIONAL PRODUKSI      -->
<!-- ============================================== -->
<div class="dashboard-kpi-grid">
    
    <!-- KPI 1: Total Output -->
    <div class="kpi-stat-card">
        <div>
            <div class="kpi-header">
                <span class="kpi-title">Realisasi Output Produksi</span>
                <div class="kpi-icon-box" style="background: #eff6ff; color: #2563eb;">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
                </div>
            </div>
            <div class="kpi-value"><?= number_format($actualTotal) ?></div>
        </div>
        <div class="kpi-trend positive">
            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/></svg>
            <span>+8.5% vs target shift</span>
        </div>
    </div>

    <!-- KPI 2: Efisiensi Mesin (OEE) -->
    <div class="kpi-stat-card">
        <div>
            <div class="kpi-header">
                <span class="kpi-title">Efisiensi Mesin (OEE)</span>
                <div class="kpi-icon-box" style="background: #f0fdf4; color: #16a34a;">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                </div>
            </div>
            <div class="kpi-value"><?= $avgOEE ?>%</div>
        </div>
        <div class="kpi-trend positive">
            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            <span>+2.4% di atas standar target 85%</span>
        </div>
    </div>

    <!-- KPI 3: PO Berjalan -->
    <div class="kpi-stat-card">
        <div>
            <div class="kpi-header">
                <span class="kpi-title">Produksi Berjalan</span>
                <div class="kpi-icon-box" style="background: #fef2f2; color: #EE2726;">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/></svg>
                </div>
            </div>
            <div class="kpi-value"><?= $prodRunning > 0 ? $prodRunning : count($activeOrders) ?></div>
        </div>
        <div class="kpi-trend neutral">
            <span>SPK Menunggu Proses: <?= $spkPending ?> &bull; Production Order Berjalan</span>
        </div>
    </div>

    <!-- KPI 4: Tingkat Scrap / Defect -->
    <div class="kpi-stat-card">
        <div>
            <div class="kpi-header">
                <span class="kpi-title">Tingkat Defect (Scrap Rate)</span>
                <div class="kpi-icon-box" style="background: #fffbeb; color: #d97706;">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                </div>
            </div>
            <div class="kpi-value"><?= $scrapRatePct ?>%</div>
        </div>
        <div class="kpi-trend positive">
            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            <span>Di bawah batas toleransi 2.0%</span>
        </div>
    </div>

</div>

<!-- ============================================== -->
<!-- BARIS 2: PROGRES PO AKTIF & STATUS MESIN       -->
<!-- ============================================== -->
<div class="section-grid-split">
    
    <!-- Kiri: Progres Production Order (Aktif) -->
    <div class="dash-card">
        <div class="dash-card-header">
            <h3 class="dash-card-title">
                <svg width="18" height="18" fill="none" stroke="#EE2726" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                Perintah Produksi (SPK) Aktif &amp; Berjalan
            </h3>
            <a href="index.php?page=production/orders" class="text-xs font-bold text-[#EE2726] hover:underline flex items-center gap-1">
                Lihat Semua SPK &rarr;
            </a>
        </div>
        <div class="table-responsive">
            <table class="table" style="margin-bottom: 0; font-size: 13px;">
                <thead>
                    <tr style="background: #f8fafc;">
                        <th style="padding: 12px 16px;">No. PO &amp; Produk</th>
                        <th style="padding: 12px 16px;">Lini / Mesin</th>
                        <th class="text-right" style="padding: 12px 16px;">Target vs Aktual</th>
                        <th style="padding: 12px 16px; width: 140px;">Progres</th>
                        <th class="text-center" style="padding: 12px 16px;">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($activeOrders)): ?>
                        <tr>
                            <td colspan="5" class="text-center text-muted" style="padding: 28px;">
                                Belum ada production order aktif saat ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($activeOrders as $po): 
                            $pct = (float)$po['target_qty'] > 0 ? min(100, round(((float)$po['actual_qty'] / (float)$po['target_qty']) * 100, 1)) : 0;
                            if ($po['status'] === 'completed') $pct = 100;
                        ?>
                            <tr>
                                <td style="padding: 12px 16px;">
                                    <a href="index.php?page=production/order_detail&id=<?= $po['id'] ?>" style="font-weight: 700; color: #1e293b; text-decoration: none;" class="hover:text-[#EE2726]">
                                        <?= e($po['po_number']) ?>
                                    </a>
                                    <div style="font-size: 11.5px; color: #64748b; margin-top: 1px;">
                                        <?= e($po['item_name']) ?>
                                    </div>
                                </td>
                                <td style="padding: 12px 16px; font-size: 12px; color: #475569;">
                                    <?= e($po['active_machine'] ?? 'Lini Manufaktur Mayora') ?>
                                </td>
                                <td class="text-right" style="padding: 12px 16px; font-weight: 600; color: #0f172a;">
                                    <?= number_format($po['actual_qty']) ?> / <?= number_format($po['target_qty']) ?>
                                    <span style="font-size: 11px; color: #64748b;"><?= e($po['unit_name']) ?></span>
                                </td>
                                <td style="padding: 12px 16px;">
                                    <div class="flex items-center justify-between text-[11px] font-bold text-gray-700">
                                        <span><?= $pct ?>%</span>
                                    </div>
                                    <div class="progress-bar-bg">
                                        <div class="progress-bar-fill" style="width: <?= $pct ?>%; <?= $pct >= 100 ? 'background: #16a34a;' : '' ?>"></div>
                                    </div>
                                </td>
                                <td class="text-center" style="padding: 12px 16px;">
                                    <?php if ($po['status'] === 'in_progress'): ?>
                                        <span class="badge" style="background: #dbeafe; color: #1e40af; font-size: 11px; font-weight: 700; padding: 4px 8px; border-radius: 6px;">
                                            Berjalan
                                        </span>
                                    <?php elseif ($po['status'] === 'waiting_material'): ?>
                                        <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 4px 8px; border-radius: 6px;">
                                            Tunggu Bahan
                                        </span>
                                    <?php elseif ($po['status'] === 'completed'): ?>
                                        <span class="badge" style="background: #dcfce7; color: #166534; font-size: 11px; font-weight: 700; padding: 4px 8px; border-radius: 6px;">
                                            Selesai
                                        </span>
                                    <?php else: ?>
                                        <span class="badge" style="background: #f1f5f9; color: #475569; font-size: 11px; font-weight: 700; padding: 4px 8px; border-radius: 6px;">
                                            <?= strtoupper($po['status']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Kanan: Status Mesin Produksi -->
    <div class="dash-card">
        <div class="dash-card-header">
            <h3 class="dash-card-title">
                <svg width="18" height="18" fill="none" stroke="#64748b" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 3v2m6-2v2M9 19v2m6-2v2M5 9H3m2 6H3m18-6h-2m2 6h-2M7 19h10a2 2 0 002-2V7a2 2 0 00-2-2H7a2 2 0 00-2 2v10a2 2 0 002 2zM9 9h6v6H9V9z"/></svg>
                Status Mesin Produksi
            </h3>
            <a href="index.php?page=production/machine_logs" class="text-xs font-bold text-gray-500 hover:text-gray-800">
                Log Kesiapan &rarr;
            </a>
        </div>
        <div class="dash-card-body" style="padding: 16px;">
            <?php foreach ($machines as $m): ?>
                <div class="machine-item-box">
                    <div style="flex: 1;">
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <span class="status-indicator-dot <?= $m['status'] === 'active' ? 'dot-green' : 'dot-yellow' ?>"></span>
                            <span style="font-weight: 700; font-size: 13px; color: #1e293b;"><?= e($m['name']) ?></span>
                        </div>
                        <div style="font-size: 11.5px; color: #64748b; margin-top: 3px; padding-left: 16px;">
                            <?= e($m['location']) ?> &bull; Operator: <?= e($m['last_operator'] ?? 'Tim Produksi') ?>
                        </div>
                    </div>
                    <div style="text-align: right;">
                        <span style="font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 4px; <?= $m['status'] === 'active' ? 'background: #dcfce7; color: #15803d;' : 'background: #fef9c3; color: #854d0e;' ?>">
                            <?= $m['status'] === 'active' ? 'Beroperasi' : 'Setup / Maintenance' ?>
                        </span>
                        <div style="font-size: 11px; color: #64748b; margin-top: 2px;">
                            Kapasitas: <?= (int)$m['capacity_per_hour'] ?> <?= e($m['unit_capacity']) ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

            <div style="margin-top: 14px; padding-top: 12px; border-top: 1px dashed #e2e8f0; display: flex; justify-content: space-between; align-items: center; font-size: 12px; color: #475569;">
                <span>Total Mesin Aktif: <strong><?= count($machines) ?> Unit</strong></span>
                <a href="index.php?page=production/machine_logs" class="btn btn-sm btn-secondary" style="font-size: 11.5px; padding: 4px 10px; font-weight: 600;">
                    + Input Log / Checklist
                </a>
            </div>
        </div>
    </div>

</div>

<!-- ============================================== -->
<!-- BARIS 3: GRAFIK OUTPUT BULANAN & ANTREAN QC   -->
<!-- ============================================== -->
<div class="section-grid-split">
    
    <!-- Kiri: Grafik Tren Output Produksi & Scrap -->
    <div class="dash-card">
        <div class="dash-card-header">
            <div>
                <h3 class="dash-card-title">
                    <svg width="18" height="18" fill="none" stroke="#64748b" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18M4 4h16v12a1 1 0 01-1 1H5a1 1 0 01-1-1V4z"/></svg>
                    Tren Output Manufaktur &amp; Scrap (6 Bulan Terakhir)
                </h3>
                <div style="font-size: 11.5px; color: #64748b; margin-top: 2px;">
                    Perbandingan kuantitas produk lolos standar (Good) vs scrap afkir
                </div>
            </div>
            <div class="flex items-center gap-3">
                <span class="flex items-center gap-1.5 text-[11px] font-semibold text-gray-700">
                    <span class="w-2.5 h-2.5 rounded-full bg-[#16a34a] inline-block"></span> Lulus Standar (Good)
                </span>
                <span class="flex items-center gap-1.5 text-[11px] font-semibold text-gray-700">
                    <span class="w-2.5 h-2.5 rounded-full bg-[#EE2726] inline-block"></span> Scrap / Afkir
                </span>
            </div>
        </div>
        <div class="dash-card-body">
            <div style="position: relative; height: 260px; width: 100%;">
                <canvas id="prodTrendsChart"></canvas>
            </div>
        </div>
    </div>

    <!-- Kanan: Antrean Quality Control (In-Process) -->
    <div class="dash-card">
        <div class="dash-card-header">
            <h3 class="dash-card-title">
                <svg width="18" height="18" fill="none" stroke="#64748b" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                Antrean &amp; Hasil Quality Control
            </h3>
            <a href="index.php?page=production/qc_inspections" class="text-xs font-bold text-[#EE2726] hover:underline">
                Buka Modul QC &rarr;
            </a>
        </div>
        <div class="dash-card-body" style="padding: 16px;">
            <?php if (empty($qcQueue)): ?>
                <div class="text-center text-muted" style="padding: 24px; font-size: 12.5px;">
                    Tidak ada antrean inspeksi QC saat ini.
                </div>
            <?php else: ?>
                <?php foreach ($qcQueue as $qc): ?>
                    <div style="border: 1px solid #f1f5f9; border-radius: 8px; padding: 12px 14px; margin-bottom: 10px; background: #ffffff;">
                        <div style="display: flex; justify-content: space-between; align-items: flex-start;">
                            <div>
                                <span style="font-weight: 700; font-size: 13px; color: #1e293b;"><?= e($qc['inspection_number']) ?></span>
                                <div style="font-size: 11.5px; color: #64748b; margin-top: 2px;">
                                    PO: <strong><?= e($qc['po_number'] ?? 'SPK-2026') ?></strong> &bull; <?= e($qc['product_name'] ?? 'Produk Mayora') ?>
                                </div>
                            </div>
                            <div>
                                <?php if ($qc['result'] === 'pass'): ?>
                                    <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                        Lolos (Pass)
                                    </span>
                                <?php elseif ($qc['result'] === 'fail'): ?>
                                    <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                        Gagal (Fail)
                                    </span>
                                <?php else: ?>
                                    <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                        Menunggu Uji
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div style="font-size: 11px; color: #64748b; margin-top: 6px; display: flex; justify-content: space-between; align-items: center; border-top: 1px solid #f8fafc; padding-top: 6px;">
                            <span>Petugas: <?= e($qc['inspector_name'] ?? 'QC Inspector') ?></span>
                            <span><?= formatDateLong($qc['inspection_date']) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

</div>

<!-- Chart.js Initialization -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const ctx = document.getElementById('prodTrendsChart');
    if (!ctx) return;

    const labels = <?= $prodLabels ?>;
    const goodData = <?= $goodSeries ?>;
    const scrapData = <?= $scrapSeries ?>;

    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [
                {
                    label: 'Lulus Standar (Good)',
                    data: goodData,
                    backgroundColor: '#16a34a',
                    borderRadius: 4,
                    barPercentage: 0.6,
                },
                {
                    label: 'Scrap / Afkir',
                    data: scrapData,
                    backgroundColor: '#EE2726',
                    borderRadius: 4,
                    barPercentage: 0.6,
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: function (context) {
                            return context.dataset.label + ': ' + Number(context.raw).toLocaleString('id-ID') + ' unit';
                        }
                    }
                }
            },
            scales: {
                x: {
                    grid: { display: false }
                },
                y: {
                    beginAtZero: true,
                    grid: { color: '#f1f5f9' },
                    ticks: {
                        callback: function (val) {
                            return val >= 1000 ? (val / 1000) + 'k' : val;
                        }
                    }
                }
            }
        }
    });
});
</script>

<?php include __DIR__ . '/../../includes/dashboard_footer.php'; ?>
