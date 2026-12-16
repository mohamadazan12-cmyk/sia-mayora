<?php
/**
 * Modul Produksi: Quality Control (QC) & Pengujian Mutu
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Sesuai Acuan Desain: Quality Control - Antrean QC (Produksi).png
 */

$pageTitle = 'Quality Control & Pengujian Mutu';
$breadcrumbCategory = 'Produksi';

$db = getDbConnection();
$user = currentUser();

$activeTab = $_GET['tab'] ?? 'pending';
if (!in_array($activeTab, ['pending', 'in_process', 'history'], true)) {
    $activeTab = 'pending';
}

// Pemisahan tugas: hasil QC hanya boleh diisi/diputuskan oleh Petugas QC (dan Administrator).
// PPIC hanya boleh menambahkan keterangan pengajuan sendiri selama masih pending.
$canEditQc = hasRole(['Administrator', 'admin', 'qc', 'Quality Control', 'Petugas QC']);
$isProductionManager = !$canEditQc && hasRole(['ppic']);
$canAddSubmissionNote = static function (array $qc) use ($isProductionManager, $user): bool {
    return $isProductionManager && $qc['ref_type'] === 'production' && $qc['result'] === 'pending'
        && (int)$user['id'] > 0 && (int)$qc['created_by'] === (int)$user['id'];
};

require_once __DIR__ . '/../../services/qc_service.php';

// Handle POST: Create, Edit, Delete QC
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $tabRedirect = 'index.php?page=production/qc_inspections&tab=' . urlencode($activeTab);

    $action = $_POST['action'] ?? '';
    if (!$canEditQc && !($isProductionManager && $action === 'submission_note')) {
        setFlash('error', 'Hanya Petugas QC atau Administrator yang boleh mengubah hasil inspeksi. PPIC hanya dapat menambahkan catatan pada pengajuan sendiri.');
        header('Location: ' . $tabRedirect);
        exit;
    }

    $allowedResults = ['pending', 'pass', 'fail', 'conditional'];
    $lockPending = static function (int $id) use ($db): array {
        $db->beginTransaction();
        $stmt = $db->prepare("SELECT * FROM qc_inspections WHERE id = ? AND ref_type = 'production' FOR UPDATE");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row || (int)$row['ref_id'] <= 0) throw new RuntimeException('Inspeksi produksi tidak ditemukan.');
        if ($row['result'] !== 'pending') throw new RuntimeException('Inspeksi sudah final dan terkunci.');
        return $row;
    };

    if ($action === 'submission_note') {
        try {
            $note = $_POST['submission_note'] ?? '';
            if (array_diff(array_keys($_POST), ['csrf_token', 'action', 'qc_id', 'submission_note'])
                || !is_string($note) || trim($note) === '' || strlen($note) > 2000) {
                throw new RuntimeException('Isi hanya catatan pengajuan produksi (maksimal 2000 byte).');
            }
            $qcId = (int)($_POST['qc_id'] ?? 0);
            $oldQc = $lockPending($qcId);
            if (!$canAddSubmissionNote($oldQc)) {
                throw new RuntimeException('Hanya PPIC pembuat pengajuan yang boleh menambah catatan.');
            }
            // Catatan juga dipakai QC; jangan mengganti rekomendasi atau data realisasi yang sudah ada.
            $notes = ($oldQc['notes'] ?? '') . "\n[PPIC #" . (int)$user['id'] . '] ' . trim($note);
            if (strlen($notes) > 65535) throw new RuntimeException('Catatan pengajuan terlalu panjang.');
            $db->prepare('UPDATE qc_inspections SET notes = ?, updated_by = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$notes, $user['id'], $qcId]);
            logAudit($user['id'], 'update', 'qc_inspections', $qcId, ['notes' => $oldQc['notes']], ['notes' => $notes]);
            $db->commit();
            setFlash('success', 'Catatan pengajuan produksi berhasil ditambahkan.');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', $e->getMessage());
        }
        header('Location: ' . $tabRedirect);
        exit;
    }

    if ($action === 'create_qc') {
        $pdoId      = (int)($_POST['production_order_id'] ?? 0);
        $inspDate   = trim($_POST['inspection_date'] ?? date('Y-m-d'));
        $parameters = trim($_POST['parameters'] ?? '');
        $qcResult   = trim($_POST['result'] ?? 'pending');
        $findings   = trim($_POST['findings'] ?? '');
        $notes      = trim($_POST['notes'] ?? '');

        if (!in_array($qcResult, $allowedResults, true)) {
            $qcResult = 'pending';
        }
        if ($pdoId <= 0 || $parameters === '' || ($qcResult !== 'pending' && $findings === '')) {
            setFlash('error', 'Pilih Perintah Produksi (SPK), isi parameter uji lab, dan temuan pemeriksaan.');
            header('Location: ' . $tabRedirect);
            exit;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $inspDate) || $inspDate > date('Y-m-d')) {
            $inspDate = date('Y-m-d');
        }

        try {
            // Validasi operasional SPK: Hanya batch yang memenuhi status operasional yang dapat diuji
            $stmtCheck = $db->prepare("SELECT id, po_number, status FROM production_orders WHERE id = ?");
            $stmtCheck->execute([$pdoId]);
            $checkPdo = $stmtCheck->fetch();
            if (!$checkPdo) {
                throw new Exception('Data Perintah Produksi (SPK) tidak ditemukan.');
            }
            if (!in_array($checkPdo['status'], ['in_progress', 'waiting_qc', 'rework'])) {
                throw new Exception("Inspeksi QC hanya dapat dilakukan pada SPK yang berstatus 'Sedang Berjalan' (in_progress), 'Menunggu QC' (waiting_qc), atau 'Perlu Rework' (rework). Status saat ini: " . $checkPdo['status']);
            }

            $db->beginTransaction();
            $inspNumber = generateDocNumber('QC', 'qc_inspections', 'inspection_number');

            $stmtQc = $db->prepare("
                INSERT INTO qc_inspections 
                (inspection_number, ref_type, ref_id, inspection_date, inspector_id, parameters, result, findings, notes, created_by, created_at)
                VALUES 
                (:inum, 'production', :pdo_id, :idate, :ins_id, :params, :res, :find, :notes, :uid, NOW())
            ");
            $stmtQc->execute([
                ':inum'    => $inspNumber,
                ':pdo_id'  => $pdoId,
                ':idate'   => $inspDate,
                ':ins_id'  => $user['id'],
                ':params'  => $parameters,
                ':res'     => $qcResult,
                ':find'    => $findings,
                ':notes'   => $notes,
                ':uid'     => $user['id'],
            ]);
            $qcId = (int)$db->lastInsertId();

            // Integrasi Workflow Produksi: Hasil QC memengaruhi status SPK, Output, Batch, Move Ticket, Stok & Jurnal
            applyQcDecisionToProduction($db, $qcId, $qcResult, $findings, $user);

            logAudit($user['id'], 'create', 'qc_inspections', $qcId, null, [
                'inspection_number' => $inspNumber,
                'po_id'             => $pdoId,
                'result'            => $qcResult,
            ]);

            $db->commit();
            setFlash('success', "Inspeksi QC {$inspNumber} berhasil dicatat dengan hasil: " . strtoupper($qcResult) . ".");
            header('Location: index.php?page=production/qc_inspections&tab=' . ($qcResult === 'pending' ? 'pending' : 'history'));
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', 'Gagal mencatat inspeksi QC: ' . $e->getMessage());
            header('Location: ' . $tabRedirect);
            exit;
        }
    } elseif ($action === 'edit_qc') {
        $qcId = (int)($_POST['qc_id'] ?? 0);
        $parameters = trim($_POST['parameters'] ?? '');
        $qcResult = trim($_POST['result'] ?? 'pending');
        $findings = trim($_POST['findings'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        $inspDate = trim($_POST['inspection_date'] ?? '');

        if ($qcId <= 0 || $parameters === '' || ($qcResult !== 'pending' && $findings === '')) {
            setFlash('error', 'Parameter pengujian dan temuan wajib diisi.');
            header('Location: ' . $tabRedirect);
            exit;
        }
        if (!in_array($qcResult, $allowedResults, true)) {
            setFlash('error', 'Keputusan hasil uji QC tidak valid.');
            header('Location: ' . $tabRedirect);
            exit;
        }

        try {
            $oldQc = $lockPending($qcId);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $inspDate) || $inspDate > date('Y-m-d')) {
                $inspDate = !empty($oldQc['inspection_date']) ? $oldQc['inspection_date'] : date('Y-m-d');
            }

            $db->prepare("
                UPDATE qc_inspections 
                SET inspection_date = :idate, parameters = :params, result = :res, findings = :find, notes = :notes,
                    updated_at = NOW(), updated_by = :uid
                WHERE id = :id
            ")->execute([
                ':idate'  => $inspDate,
                ':params' => $parameters,
                ':res'    => $qcResult,
                ':find'   => $findings,
                ':notes'  => $notes,
                ':uid'    => $user['id'],
                ':id'     => $qcId,
            ]);

            // Sinkronkan status SPK, Output Karantina, Batch FEFO, Move Ticket, Stok Gudang, & Jurnal HPP
            // Keputusan (pass/fail/conditional) wajib memiliki Realisasi Produksi tertaut.
            if ($qcResult !== 'pending' && $oldQc['ref_type'] === 'production' && !empty($oldQc['ref_id'])) {
                applyQcDecisionToProduction($db, $qcId, $qcResult, $findings, $user);
            }

            logAudit($user['id'], 'update', 'qc_inspections', $qcId, $oldQc, [
                'inspection_date' => $inspDate,
                'result'          => $qcResult,
                'findings'        => $findings,
            ]);

            $db->commit();
            setFlash('success', $qcResult === 'pending'
                ? "Hasil uji QC {$oldQc['inspection_number']} disimpan sebagai PENDING (belum final) dan masih dapat diperbarui."
                : "Inspeksi QC {$oldQc['inspection_number']} telah diputuskan: " . strtoupper($qcResult) . " dan dikunci.");
            header('Location: index.php?page=production/qc_inspections&tab=' . ($qcResult === 'pending' ? 'pending' : 'history'));
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', 'Gagal memperbarui QC: ' . $e->getMessage());
            header('Location: ' . $tabRedirect);
            exit;
        }
    } elseif ($action === 'delete_qc') {
        $qcId = (int)($_POST['qc_id'] ?? 0);
        try {
            $oldQc = $lockPending($qcId);
            $references = function_exists('checkRecordReferences') ? checkRecordReferences('qc_inspections', $qcId) : [];
            if (!empty($references)) {
                throw new Exception('Inspeksi QC masih direferensikan oleh: ' . implode(', ', $references) . '.');
            }

            $db->prepare("DELETE FROM qc_inspections WHERE id = :id")->execute([':id' => $qcId]);
            logAudit($user['id'], 'delete', 'qc_inspections', $qcId, $oldQc, null);
            $db->commit();

            setFlash('success', "Pemeriksaan QC {$oldQc['inspection_number']} berhasil dihapus.");
            header('Location: ' . $tabRedirect);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', 'Gagal menghapus QC: ' . $e->getMessage());
            header('Location: ' . $tabRedirect);
            exit;
        }
    }
}

// SPK List untuk dropdown: hanya SPK operasional yang berhak diuji QC
$spkList = $db->query("
    SELECT pdo.id, pdo.po_number, pdo.status, i.name AS product_name, i.code AS product_code 
    FROM production_orders pdo 
    JOIN items i ON pdo.product_item_id = i.id 
    WHERE pdo.status IN ('in_progress', 'waiting_qc', 'rework')
    ORDER BY pdo.id DESC
")->fetchAll();

// Batch Aktif di Lantai Produksi (In-Process Floor Monitoring)
$activeBatches = $db->query("
    SELECT pdo.id, pdo.po_number, pdo.status, pdo.target_qty, pdo.actual_qty, pdo.planned_start, pdo.planned_end,
           i.name AS product_name, i.code AS product_code,
           (SELECT COUNT(*) FROM qc_inspections WHERE ref_type = 'production' AND ref_id = pdo.id) AS qc_count,
           (SELECT result FROM qc_inspections WHERE ref_type = 'production' AND ref_id = pdo.id ORDER BY id DESC LIMIT 1) AS last_qc_result
    FROM production_orders pdo
    JOIN items i ON pdo.product_item_id = i.id
    WHERE pdo.status = 'in_progress'
    ORDER BY pdo.id DESC
")->fetchAll();

$search = trim($_GET['q'] ?? '');
$result = trim($_GET['result'] ?? '');
$pageNo = max(1, (int)($_GET['p'] ?? 1));
$perPage = 15;

$where = ["qc.ref_type = 'production'"];
$params = [];

if ($result !== '') {
    $where[] = 'qc.result = :result';
    $params[':result'] = $result;
} else {
    if ($activeTab === 'pending') {
        $where[] = "qc.result = 'pending'";
    } elseif ($activeTab === 'in_process') {
        $where[] = "pdo.status = 'in_progress'";
    } elseif ($activeTab === 'history') {
        $where[] = "qc.result IN ('pass', 'fail', 'conditional')";
    }
}

if ($search !== '') {
    $where[] = '(qc.inspection_number LIKE :q1 OR pdo.po_number LIKE :q2 OR i.name LIKE :q3 OR qc.findings LIKE :q4)';
    $params[':q1'] = "%{$search}%";
    $params[':q2'] = "%{$search}%";
    $params[':q3'] = "%{$search}%";
    $params[':q4'] = "%{$search}%";
}

$whereSql = implode(' AND ', $where);

// Count
$countStmt = $db->prepare("
    SELECT COUNT(*) 
    FROM qc_inspections qc
    JOIN production_orders pdo ON (qc.ref_type = 'production' AND qc.ref_id = pdo.id)
    JOIN items i ON pdo.product_item_id = i.id
    WHERE {$whereSql}
");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$pagination = paginate($totalRows, $pageNo, $perPage);

// List
$stmt = $db->prepare("
    SELECT qc.*, pdo.po_number, i.name AS product_name, i.code AS product_code, u.full_name AS inspector_name,
           (SELECT po.id FROM production_outputs po WHERE po.qc_inspection_id = qc.id ORDER BY po.id DESC LIMIT 1) AS output_id,
           (SELECT po.batch_number FROM production_outputs po WHERE po.qc_inspection_id = qc.id ORDER BY po.id DESC LIMIT 1) AS output_batch,
           (SELECT po2.id FROM production_outputs po2 WHERE po2.production_order_id = pdo.id AND po2.qc_inspection_id IS NULL AND po2.status = 'pending_qc' ORDER BY po2.id DESC LIMIT 1) AS fallback_output_id,
           (SELECT po2.batch_number FROM production_outputs po2 WHERE po2.production_order_id = pdo.id AND po2.qc_inspection_id IS NULL AND po2.status = 'pending_qc' ORDER BY po2.id DESC LIMIT 1) AS fallback_output_batch
    FROM qc_inspections qc
    JOIN production_orders pdo ON (qc.ref_type = 'production' AND qc.ref_id = pdo.id)
    JOIN items i ON pdo.product_item_id = i.id
    LEFT JOIN users u ON qc.inspector_id = u.id
    WHERE {$whereSql}
    ORDER BY qc.id DESC
    LIMIT :offset, :per_page
");

foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
$stmt->bindValue(':per_page', $pagination['per_page'], PDO::PARAM_INT);
$stmt->execute();
$inspections = $stmt->fetchAll();

// Metrik KPI QC (diselaraskan dengan join tabel daftar agar angka = baris yang tampil)
$countBase = "FROM qc_inspections qc
    JOIN production_orders pdo ON (qc.ref_type = 'production' AND qc.ref_id = pdo.id)
    JOIN items i ON pdo.product_item_id = i.id
    WHERE qc.ref_type = 'production'";
$countPendingQc = (int)$db->query("SELECT COUNT(*) {$countBase} AND qc.result = 'pending'")->fetchColumn();
$countPassQc    = (int)$db->query("SELECT COUNT(*) {$countBase} AND qc.result = 'pass'")->fetchColumn();
$countFailQc    = (int)$db->query("SELECT COUNT(*) {$countBase} AND qc.result IN ('fail', 'conditional')")->fetchColumn();
$totalQc        = $countPassQc + $countFailQc;
$passRate       = $totalQc > 0 ? round(($countPassQc / $totalQc) * 100, 1) : 0;

require_once __DIR__ . '/../../includes/document_pdf.php';
include __DIR__ . '/../../includes/header.php';
?>

<style>
.qc-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin-bottom: 24px;
}
@media (max-width: 1024px) {
    .qc-kpi-grid { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 640px) {
    .qc-kpi-grid { grid-template-columns: 1fr; }
}
.qc-kpi-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 18px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
}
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
</style>

<!-- Header & Breadcrumbs -->
<div class="page-header" style="margin-bottom: 18px;">
    <div>
        <div style="font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">
            <span>Quality Control</span> &nbsp;/&nbsp; 
            <span>Inspeksi Produksi</span> &nbsp;/&nbsp; 
            <span style="color: #EE2726;">Pengujian Mutu Lab</span>
        </div>
        <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
            Quality Control &amp; Pengujian Mutu
        </h1>
        <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
            Pemeriksaan standar mutu bahan masuk, in-process checking, dan pengujian laboratorium produk jadi sebelum rilis ke gudang
        </div>
    </div>
    <div class="page-actions" style="display: flex; gap: 8px;">
        <button type="button" class="btn btn-secondary" onclick="openStandardParamsModal();" style="font-size: 13px; font-weight: 600;">
            Parameter Uji Lab
        </button>
        <?php if ($canEditQc): ?>
        <button type="button" class="btn btn-primary" onclick="openCreateQcModal();" style="background: #EE2726; border-color: #EE2726; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px;">
            <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
            Form Inspeksi Mutu Baru
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- ============================================== -->
<!-- 4 KARTU KPI QUALITY CONTROL                    -->
<!-- ============================================== -->
<div class="qc-kpi-grid">
    <div class="qc-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Menunggu Uji QC</div>
        <div style="font-size: 26px; font-weight: 800; color: #d97706; margin: 6px 0;"><?= $countPendingQc ?> Batch</div>
        <div style="font-size: 11.5px; color: #d97706; font-weight: 600;">Antrean Pengujian Lab</div>
    </div>
    <div class="qc-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Lolos Uji (Pass Rate)</div>
        <div style="font-size: 26px; font-weight: 800; color: #15803d; margin: 6px 0;"><?= $passRate ?>%</div>
        <div style="font-size: 11.5px; color: #16a34a; font-weight: 600;">Memenuhi Standar Mutu SNI</div>
    </div>
    <div class="qc-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Perlu Rework / Karantina</div>
        <div style="font-size: 26px; font-weight: 800; color: #dc2626; margin: 6px 0;"><?= $countFailQc ?> Batch</div>
        <div style="font-size: 11.5px; color: #dc2626; font-weight: 600;">Koreksi Parameter Mesin</div>
    </div>
    <div class="qc-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Total Riwayat Uji QC</div>
        <div style="font-size: 26px; font-weight: 800; color: #0f172a; margin: 6px 0;"><?= $totalQc ?> Batch</div>
        <div style="font-size: 11.5px; color: #16a34a; font-weight: 600;"><?= $countPassQc ?> Lolos &bull; <?= $countFailQc ?> Ditolak/Rework</div>
    </div>
</div>

<!-- Tab Navigation Bar -->
<div class="tab-nav-container">
    <a href="index.php?page=production/qc_inspections&tab=pending" class="tab-nav-item <?= $activeTab === 'pending' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        Antrean Inspeksi (Pending)
        <span style="font-size: 11px; background: #fee2e2; color: #991b1b; padding: 2px 7px; border-radius: 9999px;">
            <?= $countPendingQc ?>
        </span>
    </a>
    <a href="index.php?page=production/qc_inspections&tab=in_process" class="tab-nav-item <?= $activeTab === 'in_process' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
        In-Process QC (Lantai Produksi)
    </a>
    <a href="index.php?page=production/qc_inspections&tab=history" class="tab-nav-item <?= $activeTab === 'history' ? 'active' : '' ?>">
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        Riwayat &amp; Sertifikasi Rilis (Passed / Reject)
    </a>
</div>

<!-- Filter Bar -->
<form action="index.php" method="GET" class="filter-bar" style="margin-bottom: 20px;">
    <input type="hidden" name="page" value="production/qc_inspections">
    <input type="hidden" name="tab" value="<?= e($activeTab) ?>">
    
    <div class="filter-group">
        <input type="text" name="q" value="<?= e($search) ?>" placeholder="Cari nomor QC, SPK, produk, temuan lab..." style="min-width: 280px; font-size: 13px;">
    </div>
    <div class="filter-group">
        <select name="result" style="font-size: 13px; min-width: 240px;">
            <option value="">-- Semua Hasil Keputusan QC --</option>
            <option value="pass" <?= $result === 'pass' ? 'selected' : '' ?>>LOLOS (PASS)</option>
            <option value="fail" <?= $result === 'fail' ? 'selected' : '' ?>>DITOLAK (FAIL)</option>
            <option value="conditional" <?= $result === 'conditional' ? 'selected' : '' ?>>REWORK (BERSYARAT)</option>
            <option value="pending" <?= $result === 'pending' ? 'selected' : '' ?>>MENUNGGU UJI (PENDING)</option>
        </select>
    </div>
    <button type="submit" class="btn btn-secondary btn-sm" style="font-size: 12.5px;">Filter</button>
    <?php if ($search !== '' || $result !== ''): ?>
        <a href="index.php?page=production/qc_inspections&tab=<?= e($activeTab) ?>" class="btn btn-sm btn-secondary" style="font-size: 12.5px;">Reset</a>
    <?php endif; ?>
</form>

<?php if ($activeTab === 'in_process'): ?>
    <!-- PANEL MONITORING IN-PROCESS QC LANTAI PRODUKSI -->
    <div class="card mb-4" style="border-radius: 10px; border-left: 4px solid #EE2726; margin-bottom: 24px;">
        <div class="card-header" style="background: #ffffff; padding: 14px 18px; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0;">
            <div>
                <h3 class="card-title" style="font-size: 14.5px; font-weight: 700; color: #0f172a; margin: 0;">
                    🏭 Status Lini Produksi Aktif (In-Process Control)
                </h3>
                <div style="font-size: 12px; color: #64748b; margin-top: 2px;">
                    Pengujian mutu berkala langsung di jalur mesin (suhu oven, kadar air adonan, kerapatan seal) saat proses pabrikasi berjalan
                </div>
            </div>
            <?php if ($canEditQc): ?>
            <button type="button" class="btn btn-sm btn-primary" onclick="openCreateQcModal();" style="background: #EE2726; border-color: #EE2726; font-size: 12px; font-weight: 700;">
                + Uji Mutu In-Process Baru
            </button>
            <?php endif; ?>
        </div>
        <div class="table-responsive">
            <table class="table" style="font-size: 12.5px; margin-bottom: 0;">
                <thead style="background: #f8fafc;">
                    <tr>
                        <th style="padding: 10px 14px;">No. SPK Produksi</th>
                        <th style="padding: 10px 14px;">Produk Diproduksi</th>
                        <th style="padding: 10px 14px;">Target Batch</th>
                        <th style="padding: 10px 14px;">Status Lini</th>
                        <th style="padding: 10px 14px;" class="text-center">Jml Uji QC</th>
                        <th style="padding: 10px 14px;" class="text-center">Uji Mutu Terakhir</th>
                        <th style="padding: 10px 14px;" class="text-center">Aksi Petugas QC</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($activeBatches)): ?>
                        <tr>
                            <td colspan="7" class="text-center text-muted" style="padding: 20px;">
                                Tidak ada batch produksi yang sedang berjalan di lini pabrikasi saat ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($activeBatches as $ab): ?>
                            <tr>
                                <td style="padding: 10px 14px; font-weight: 700;">
                                    <a href="index.php?page=production/order_detail&id=<?= $ab['id'] ?>" style="color: #EE2726; text-decoration: none;">
                                        <?= e($ab['po_number']) ?>
                                    </a>
                                </td>
                                <td style="padding: 10px 14px;">
                                    <strong><?= e($ab['product_name']) ?></strong>
                                    <span style="font-size: 11px; color: #64748b;">(<?= e($ab['product_code']) ?>)</span>
                                </td>
                                <td style="padding: 10px 14px;">
                                    <?= number_format($ab['target_qty'], 0, ',', '.') ?> unit
                                </td>
                                <td style="padding: 10px 14px;">
                                    <span class="badge" style="background: #dbeafe; color: #1e40af; font-size: 11px; font-weight: 700; padding: 2px 7px; border-radius: 4px;">
                                        In-Progress (Mesin Aktif)
                                    </span>
                                </td>
                                <td style="padding: 10px 14px;" class="text-center">
                                    <span style="font-weight: 700; color: #334155;"><?= (int)$ab['qc_count'] ?> kali</span>
                                </td>
                                <td style="padding: 10px 14px;" class="text-center">
                                    <?php if ($ab['last_qc_result'] === 'pass'): ?>
                                        <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 700; padding: 2px 7px;">LOLOS (PASS)</span>
                                    <?php elseif ($ab['last_qc_result'] === 'fail'): ?>
                                        <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 11px; font-weight: 700; padding: 2px 7px;">DITOLAK (FAIL)</span>
                                    <?php elseif ($ab['last_qc_result'] === 'conditional'): ?>
                                        <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 2px 7px;">REWORK</span>
                                    <?php else: ?>
                                        <span class="badge" style="background: #f1f5f9; color: #64748b; font-size: 11px; font-weight: 600; padding: 2px 7px;">Belum Diuji</span>
                                    <?php endif; ?>
                                </td>
                                <td style="padding: 10px 14px;" class="text-center">
                                    <?php if ($canEditQc): ?>
                                    <button type="button" class="btn btn-sm btn-primary" onclick="openCreateQcModal(<?= $ab['id'] ?>);" style="background: #EE2726; border-color: #EE2726; font-size: 11px; padding: 3px 10px; font-weight: 700;">
                                        Uji In-Process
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
<?php endif; ?>

<!-- Tabel Hasil & Antrean Inspeksi QC -->
<div class="card" style="border-radius: 10px; overflow: visible;">
    <div class="table-responsive">
        <table class="table table-striped" style="font-size: 13px;">
            <thead>
                <tr style="background: #f8fafc;">
                    <th style="padding: 12px 14px;">No. Inspeksi QC</th>
                    <th style="padding: 12px 14px;">Tanggal Uji</th>
                    <th style="padding: 12px 14px;">Ref. SPK Produksi</th>
                    <th style="padding: 12px 14px;">Produk Diuji</th>
                    <th style="padding: 12px 14px;">Petugas QC</th>
                    <th style="padding: 12px 14px;">Parameter Kunci Pengujian</th>
                    <th class="text-center" style="padding: 12px 14px;">Hasil Keputusan</th>
                    <th class="text-center" style="padding: 12px 14px;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($inspections)): ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted" style="padding: 28px;">
                            Tidak ada data inspeksi kualitas pada kategori ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($inspections as $qc): ?>
                        <tr>
                            <td style="padding: 12px 14px; font-weight: 700; color: #0f172a;">
                                <?= e($qc['inspection_number']) ?>
                            </td>
                            <td style="padding: 12px 14px;"><?= formatDate($qc['inspection_date']) ?></td>
                            <td style="padding: 12px 14px;">
                                <a href="index.php?page=production/order_detail&id=<?= $qc['ref_id'] ?>" style="color: #EE2726; font-weight: 700; text-decoration: none;">
                                    <?= e($qc['po_number']) ?>
                                </a>
                            </td>
                            <td style="padding: 12px 14px;">
                                <strong><?= e($qc['product_name']) ?></strong>
                                <div style="font-size: 11px; color: #64748b;"><?= e($qc['product_code']) ?></div>
                            </td>
                            <td style="padding: 12px 14px;"><?= e($qc['inspector_name'] ?: 'Tim QC Lab') ?></td>
                            <td style="padding: 12px 14px; max-width: 280px;">
                                <span style="font-size: 12px; color: #334155; line-height: 1.4; display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                    <?= e($qc['parameters'] ?: 'Kadar air, rasa, seal kemasan') ?>
                                </span>
                                <div style="font-size: 11px; color: #64748b;"><?= e($qc['findings'] ?: 'Memenuhi batas toleransi') ?></div>
                            </td>
                            <td class="text-center" style="padding: 12px 14px;">
                                <?php if ($qc['result'] === 'pass'): ?>
                                    <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                        LOLOS (PASS)
                                    </span>
                                <?php elseif ($qc['result'] === 'fail'): ?>
                                    <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                        DITOLAK (FAIL)
                                    </span>
                                <?php elseif ($qc['result'] === 'conditional'): ?>
                                    <span class="badge" style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                        REWORK
                                    </span>
                                <?php else: ?>
                                    <span class="badge" style="background: #f1f5f9; color: #475569; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px;">
                                        MENUNGGU UJI
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center" style="white-space:nowrap; padding: 12px 14px;">
                                <div class="btn-group" style="display:inline-flex; gap:4px; align-items:center;">
                                    <button type="button" class="btn btn-sm btn-secondary btn-detail-qc"
                                        data-id="<?= (int)$qc['id'] ?>"
                                        data-num="<?= e($qc['inspection_number']) ?>"
                                        data-po="<?= e($qc['po_number']) ?>"
                                        data-prod="<?= e($qc['product_name']) ?>"
                                        data-date="<?= formatDate($qc['inspection_date']) ?>"
                                        data-inspector="<?= e($qc['inspector_name'] ?: 'Tim QC Lab') ?>"
                                        data-params="<?= e($qc['parameters'] ?: '-') ?>"
                                        data-findings="<?= e($qc['findings'] ?: '-') ?>"
                                        data-notes="<?= e($qc['notes'] ?: '-') ?>"
                                        data-result="<?= e($qc['result']) ?>"
                                        style="font-size: 11px; padding: 3px 8px;">
                                        Detail
                                    </button>
                                    <?php if ($canEditQc && $qc['result'] === 'pending'): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary btn-edit-qc"
                                        data-id="<?= $qc['id'] ?>"
                                        data-num="<?= e($qc['inspection_number']) ?>"
                                        data-po="<?= e($qc['po_number']) ?>"
                                        data-prod="<?= e($qc['product_name']) ?>"
                                        data-date="<?= e($qc['inspection_date']) ?>"
                                        data-params="<?= e($qc['parameters'] ?: '') ?>"
                                        data-res="<?= e($qc['result']) ?>"
                                        data-find="<?= e($qc['findings'] ?: '') ?>"
                                        data-notes="<?= e($qc['notes'] ?: '') ?>"
                                        data-out="<?= e($qc['output_id'] ?? '') ?>"
                                        data-outbatch="<?= e($qc['output_batch'] ?? '') ?>"
                                        data-fallbackout="<?= e($qc['fallback_output_id'] ?? '') ?>"
                                        data-fallbackbatch="<?= e($qc['fallback_output_batch'] ?? '') ?>"
                                        style="font-size: 11px; padding: 3px 8px;">
                                        Edit
                                    </button>
                                    <?php elseif ($canAddSubmissionNote($qc)): ?>
                                    <button type="button" class="btn btn-sm btn-secondary btn-submission-note"
                                        data-id="<?= (int)$qc['id'] ?>" data-num="<?= e($qc['inspection_number']) ?>">Catatan Pengajuan</button>
                                    <?php elseif ($qc['result'] !== 'pending'): ?>
                                    <span class="badge" title="Hasil QC sudah final dan terkunci" style="background:#f1f5f9;color:#475569;font-size:10.5px;font-weight:700;padding:3px 8px;border-radius:4px;">TERKUNCI</span>
                                    <?php endif; ?>
                                    <?php if ($qc['result'] === 'pass'): ?>
                                    <?= docPdfButton('qc_inspection', (int)$qc['id'], 'Cetak Sertifikat A4', 'btn btn-sm btn-outline-success') ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($pagination['total_pages'] > 1): ?>
        <div class="card-footer" style="padding: 12px 18px;">
            <?= renderPagination($pagination, "index.php?page=production/qc_inspections&tab=" . urlencode($activeTab) . "&q=" . urlencode($search) . "&result=" . urlencode($result)) ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($isProductionManager): ?>
<div class="modal modal-backdrop" id="modalSubmissionNote" style="display:none;">
    <div class="modal-dialog"><div class="modal-content">
        <form method="POST" id="formSubmissionNote">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="submission_note">
            <input type="hidden" name="qc_id">
            <div class="modal-header"><h5 class="modal-title">Pengajuan <span id="submissionNum"></span></h5></div>
            <div class="modal-body">
                <label for="submissionNote">Tambahan informasi produksi (tidak mengubah hasil QC)</label>
                <textarea class="form-control" id="submissionNote" name="submission_note" required maxlength="2000"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalSubmissionNote')">Batal</button>
                <button type="submit" class="btn btn-primary">Tambah Catatan</button>
            </div>
        </form>
    </div></div>
</div>
<?php elseif ($canEditQc): ?>
<!-- MODAL CREATE INSPEKSI QC (CENTERED OVERLAY)              -->
<!-- ======================================================== -->
<div class="modal modal-backdrop" id="modalCreateQc" style="display:none;">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Form Pengujian Mutu (QC) Baru</h5>
                <button type="button" class="modal-close" onclick="closeCreateQcModal();" title="Tutup">&times;</button>
            </div>
            <form action="index.php?page=production/qc_inspections&tab=<?= e($activeTab) ?>" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_qc">
                
                <div class="modal-body">
                    <div class="form-group mb-3">
                        <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Pilih Perintah Produksi (SPK) Operasional</label>
                        <select name="production_order_id" id="qcSelectPdo" class="form-control" required style="font-size: 13px;">
                            <option value="">-- Pilih SPK Siap Uji (In-Progress / Menunggu QC / Rework) --</option>
                            <?php foreach ($spkList as $spk): ?>
                                <option value="<?= $spk['id'] ?>">
                                    <?= e($spk['po_number']) ?> &bull; <?= e($spk['product_name']) ?> (Status: <?= e($spk['status']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div style="font-size: 11.5px; color: #64748b; margin-top: 4px;">
                            Hanya SPK yang sedang diproduksi atau berstatus operasional yang dapat dilakukan pengujian mutu lab.
                        </div>
                    </div>

                    <div class="form-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px;">
                        <div class="form-group mb-0">
                            <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Tanggal Pengambilan Sampel</label>
                            <input type="date" name="inspection_date" class="form-control" value="<?= date('Y-m-d') ?>" required style="font-size: 13px;">
                        </div>
                        <div class="form-group mb-0">
                            <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Keputusan Hasil Uji</label>
                            <select name="result" class="form-control" required style="font-size: 13px;">
                                <option value="pass" selected>LOLOS (PASS) &rarr; Siap Rilis ke Gudang</option>
                                <option value="conditional">REWORK (BERSYARAT) &rarr; Perlu Penyesuaian</option>
                                <option value="fail">DITOLAK (FAIL) &rarr; Karantina / Afkir</option>
                                <option value="pending">Menunggu Hasil Uji Mikro (Pending)</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Parameter Uji Lab (Fisik, Kimia, CCP, Sensori)</label>
                        <textarea name="parameters" class="form-control" rows="2" style="font-size: 12.5px;" placeholder="Kadar Air: 2.4% (Standar <3.0%), Uji Organoleptik: Rasa Gurih Normal, Seal Leakage: 0%, Berat: 300.2g" required>Kadar Air: 2.4% (Standar <3.0%), Uji Organoleptik: Rasa Gurih & Aroma Kelapa Alami, Seal Leakage: 0%, Berat: 300.2g</textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label" style="font-weight: 700; font-size: 12.5px;">Temuan Analisis Laboratorium</label>
                        <input type="text" name="findings" class="form-control" style="font-size: 12.5px;" value="Seluruh parameter uji fisika dan organoleptik berada di dalam batas spesifikasi BPOM & SNI.">
                    </div>

                    <div class="form-group mb-0">
                        <label class="form-label" style="font-weight: 700; font-size: 12.5px;">Catatan Rekomendasi Rilis</label>
                        <input type="text" name="notes" class="form-control" style="font-size: 12.5px;" value="Batch dinyatakan layak dikemas dan diserahterimakan ke gudang barang jadi.">
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeCreateQcModal();">Batal</button>
                    <button type="submit" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700;">Simpan Hasil Inspeksi</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ======================================================== -->
<?php if ($canEditQc): ?>
<!-- MODAL EDIT INSPEKSI QC (CENTERED OVERLAY)                -->
<!-- ======================================================== -->
<div class="modal modal-backdrop" id="modalEditQc" style="display:none;">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Edit Hasil Uji Mutu QC: <span id="editQcNum" style="color: #EE2726;"></span></h5>
                <button type="button" class="modal-close" onclick="closeEditQcModal();" title="Tutup">&times;</button>
            </div>
            <form action="index.php?page=production/qc_inspections&tab=<?= e($activeTab) ?>" method="POST" id="formEditQc">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="edit_qc">
                <input type="hidden" name="qc_id" id="editQcId" value="">
                
                <div class="modal-body">
                    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px 14px; margin-bottom: 14px; font-size: 12.5px; display: flex; gap: 20px; flex-wrap: wrap;">
                        <div><strong>Ref. SPK:</strong> <span id="editQcPo"></span></div>
                        <div><strong>Produk:</strong> <span id="editQcProd"></span></div>
                        <div><strong>Realisasi Produksi:</strong> <span id="editQcOutput">-</span></div>
                    </div>

                    <div id="editQcOutputNote" style="display:none; margin-bottom:14px; padding:10px 12px; background:#fffbeb; border:1px solid #fde68a; border-radius:6px; font-size:12px; color:#92400e;">
                        <strong>Perhatian:</strong> Inspeksi ini belum memiliki Realisasi Produksi (output batch). Hasil uji masih dapat disimpan sebagai <strong>PENDING</strong>, tetapi keputusan final (Pass/Fail/Rework) akan ditolak sampai Realisasi Produksi dicatat.
                    </div>

                    <div class="form-row">
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Tanggal Inspeksi</label>
                                <input type="date" name="inspection_date" id="editQcDate" class="form-control" max="<?= e(date('Y-m-d')) ?>" required style="font-size: 13px;">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Keputusan Hasil Uji</label>
                                <select name="result" id="editQcResult" class="form-control" required style="font-size: 13px;">
                                    <option value="pending">Menunggu Hasil Uji (Pending) &rarr; Belum Final</option>
                                    <option value="pass">LOLOS (PASS) &rarr; Siap Rilis ke Gudang</option>
                                    <option value="conditional">REWORK (BERSYARAT) &rarr; Perlu Penyesuaian</option>
                                    <option value="fail">DITOLAK (FAIL) &rarr; Karantina / Afkir</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label required" style="font-weight: 700; font-size: 12.5px;">Parameter Pengujian Mutu</label>
                        <textarea name="parameters" id="editQcParams" class="form-control" rows="2" style="font-size: 12.5px;" required></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label" for="editQcFindings">Temuan Analisis Lab (wajib untuk keputusan final)</label>
                        <textarea name="findings" id="editQcFindings" class="form-control" rows="2"></textarea>
                    </div>

                    <div class="form-group mb-0">
                        <label class="form-label" style="font-weight: 700; font-size: 12.5px;">Catatan / Rekomendasi Rilis</label>
                        <textarea name="notes" id="editQcNotes" class="form-control" rows="2"></textarea>
                    </div>
                    <div style="margin-top:12px; font-size:11.5px; color:#64748b;">
                        Keputusan Pass/Fail/Rework bersifat final: data hasil QC akan terkunci dan tidak dapat diubah lagi setelah disimpan.
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditQcModal();">Batal</button>
                    <button type="submit" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700;">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ======================================================== -->
<?php endif; ?>

<!-- MODAL DETAIL LAB QC - accessible to all roles -->
<!-- MODAL DETAIL LAB QC (CENTERED OVERLAY)                   -->
<!-- ======================================================== -->
<div class="modal modal-backdrop" id="modalDetailQc" style="display:none;">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    Sertifikat Analisis Uji Lab: <span id="detailQcNum" style="color: #EE2726;"></span>
                </h5>
                <button type="button" class="modal-close" onclick="closeDetailQcModal();" title="Tutup">&times;</button>
            </div>
            <div class="modal-body" style="font-size: 13px;">
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 12px; margin-bottom: 16px; display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
                    <div><strong>Perintah Produksi:</strong> <span id="detailQcPo"></span></div>
                    <div><strong>Tanggal Uji:</strong> <span id="detailQcDate"></span></div>
                    <div><strong>Produk Diuji:</strong> <span id="detailQcProd"></span></div>
                    <div><strong>Petugas QC:</strong> <span id="detailQcInspector"></span></div>
                    <div style="grid-column: 1 / -1;"><strong>Status Keputusan:</strong> <span id="detailQcResultBadge" class="badge"></span></div>
                </div>

                <div style="margin-bottom: 12px;">
                    <label style="font-weight: 700; color: #1e293b; margin-bottom: 4px; display: block;">Parameter Pengujian Lab (Lengkap):</label>
                    <div id="detailQcParams" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px; line-height: 1.6; white-space: pre-wrap; word-break: break-word;"></div>
                </div>

                <div style="margin-bottom: 12px;">
                    <label style="font-weight: 700; color: #1e293b; margin-bottom: 4px; display: block;">Temuan Lab:</label>
                    <div id="detailQcFindings" style="color: #475569; white-space: pre-wrap; word-break: break-word;"></div>
                </div>

                <div>
                    <label style="font-weight: 700; color: #1e293b; margin-bottom: 4px; display: block;">Catatan / Rekomendasi Rilis:</label>
                    <div id="detailQcNotes" style="color: #475569; white-space: pre-wrap; word-break: break-word;"></div>
                </div>
            </div>
            <div class="modal-footer" style="justify-content: space-between;">
                <a class="btn btn-secondary" id="detailQcPdfLink" href="#" target="_blank" rel="noopener" style="font-size:12px;">Cetak Sertifikat A4</a>
                <button type="button" class="btn btn-secondary" onclick="closeDetailQcModal();" style="font-size: 12px;">Tutup</button>
            </div>
        </div>
    </div>
</div>

<!-- ======================================================== -->
<?php endif; ?>
<?php if ($canEditQc): ?>
<!-- MODAL STANDAR PARAMETER LAB (CENTERED OVERLAY)           -->
<!-- ======================================================== -->
<div class="modal modal-backdrop" id="modalStandardParams" style="display:none;">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Parameter Standar Uji Mutu Mayora (QA/QC)</h5>
                <button type="button" class="modal-close" onclick="closeStandardParamsModal();" title="Tutup">&times;</button>
            </div>
            <div class="modal-body" style="font-size: 13px;">
                <table class="table table-bordered" style="margin-bottom: 0;">
                    <thead style="background: #f8fafc;">
                        <tr>
                            <th>Kategori Produk</th>
                            <th>Parameter Kunci</th>
                            <th>Nilai Ambang Standar</th>
                            <th>Metode Uji</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong>Biskuit &amp; Cookies</strong></td>
                            <td>Kadar Air (Moisture)<br>FFA (Asam Lemak Bebas)</td>
                            <td>Maks. 3.0%<br>Maks. 0.2%</td>
                            <td>Oven Gravimetri<br>Titrasi Kimia</td>
                        </tr>
                        <tr>
                            <td><strong>Wafer &amp; Chocolate</strong></td>
                            <td>Water Activity (aw)<br>Viskositas Pasta</td>
                            <td>Maks. 0.35<br>3500 - 4500 cP</td>
                            <td>HygroLab Sensor<br>Viskometer</td>
                        </tr>
                        <tr>
                            <td><strong>Kopi Torabika</strong></td>
                            <td>Kadar Kafein<br>Kelarutan Air Dingin</td>
                            <td>Min. 2.0%<br>100% Bebas Ampas</td>
                            <td>HPLC Chromatography<br>Refraktometer</td>
                        </tr>
                        <tr>
                            <td><strong>Permen Kopiko</strong></td>
                            <td>Kadar Gula Reduksi<br>Kekerasan Tekstur</td>
                            <td>12 - 16%<br>Penetrasi Standar</td>
                            <td>Luff Schoorl<br>Texture Analyzer</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeStandardParamsModal();">Tutup</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
function openCreateQcModal(pdoId) {
    const modal = document.getElementById('modalCreateQc');
    if (pdoId) {
        const select = document.getElementById('qcSelectPdo');
        if (select) select.value = pdoId;
    }
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active', 'show');
        document.body.style.overflow = 'hidden';
    }
}

function closeCreateQcModal() {
    const modal = document.getElementById('modalCreateQc');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active', 'show');
        document.body.style.overflow = '';
    }
}

function openDetailQcModal() {
    const modal = document.getElementById('modalDetailQc');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active', 'show');
        document.body.style.overflow = 'hidden';
    }
}

function closeDetailQcModal() {
    const modal = document.getElementById('modalDetailQc');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active', 'show');
        document.body.style.overflow = '';
    }
}

function openEditQcModal(btn) {
    const modal = document.getElementById('modalEditQc');
    if (!modal) return;
    document.getElementById('editQcId').value = btn.dataset.id;
    document.getElementById('editQcNum').textContent = btn.dataset.num;
    document.getElementById('editQcPo').textContent = btn.dataset.po;
    document.getElementById('editQcProd').textContent = btn.dataset.prod;
    document.getElementById('editQcDate').value = btn.dataset.date || '';
    document.getElementById('editQcResult').value = btn.dataset.res || 'pending';
    document.getElementById('editQcParams').value = btn.dataset.params;
    document.getElementById('editQcFindings').value = btn.dataset.find;
    document.getElementById('editQcFindings').required = false;
    document.getElementById('editQcNotes').value = btn.dataset.notes;

    const outLabel = document.getElementById('editQcOutput');
    const outNote = document.getElementById('editQcOutputNote');
    const outBatch = btn.dataset.outbatch || '';
    const fbBatch = btn.dataset.fallbackbatch || '';
    const hasOut = !!(btn.dataset.out || btn.dataset.fallbackout);
    if (outLabel) {
        if (outBatch) {
            outLabel.textContent = 'Batch ' + outBatch;
        } else if (fbBatch) {
            outLabel.textContent = 'Batch ' + fbBatch + ' (akan ditautkan otomatis)';
        } else {
            outLabel.textContent = 'Belum tertaut';
        }
    }
    if (outNote) outNote.style.display = hasOut ? 'none' : 'block';

    const form = document.getElementById('formEditQc');
    if (form) form.dataset.confirmed = '';

    modal.style.display = 'flex';
    modal.classList.add('active', 'show');
    document.body.style.overflow = 'hidden';
}

function closeEditQcModal() {
    const modal = document.getElementById('modalEditQc');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active', 'show');
        document.body.style.overflow = '';
    }
}

function openStandardParamsModal() {
    const modal = document.getElementById('modalStandardParams');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active', 'show');
        document.body.style.overflow = 'hidden';
    }
}

function closeStandardParamsModal() {
    const modal = document.getElementById('modalStandardParams');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active', 'show');
        document.body.style.overflow = '';
    }
}

document.addEventListener('DOMContentLoaded', function() {
    // Helper populate detail modal
    function populateDetailQcModal(btn) {
        document.getElementById('detailQcNum').textContent = btn.dataset.num;
        document.getElementById('detailQcPo').textContent = btn.dataset.po;
        document.getElementById('detailQcDate').textContent = btn.dataset.date;
        document.getElementById('detailQcProd').textContent = btn.dataset.prod;
        document.getElementById('detailQcInspector').textContent = btn.dataset.inspector;
        document.getElementById('detailQcParams').textContent = btn.dataset.params;
        document.getElementById('detailQcFindings').textContent = btn.dataset.findings;
        document.getElementById('detailQcNotes').textContent = btn.dataset.notes;
        const pdfLink = document.getElementById('detailQcPdfLink');
        if (pdfLink && btn.dataset.id) {
            pdfLink.href = 'index.php?page=documents/pdf&type=qc_inspection&id=' + encodeURIComponent(btn.dataset.id);
            pdfLink.style.display = (btn.dataset.result === 'pass') ? 'inline-block' : 'none';
        }

        const badge = document.getElementById('detailQcResultBadge');
        if (badge) {
            const res = btn.dataset.result || 'pending';
            if (res === 'pass') {
                badge.textContent = 'LOLOS (PASS)';
                badge.style.background = '#dcfce7';
                badge.style.color = '#15803d';
            } else if (res === 'fail') {
                badge.textContent = 'DITOLAK (FAIL)';
                badge.style.background = '#fee2e2';
                badge.style.color = '#b91c1c';
            } else if (res === 'conditional') {
                badge.textContent = 'REWORK (BERSYARAT)';
                badge.style.background = '#fef3c7';
                badge.style.color = '#92400e';
            } else {
                badge.textContent = 'MENUNGGU UJI (PENDING)';
                badge.style.background = '#f1f5f9';
                badge.style.color = '#475569';
            }
        }
    }

    // Detail QC buttons
    document.querySelectorAll('.btn-detail-qc').forEach(function(btn) {
        btn.addEventListener('click', function() {
            populateDetailQcModal(this);
            openDetailQcModal();
        });
    });

    document.querySelectorAll('.btn-submission-note').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const form = document.getElementById('formSubmissionNote');
            form.reset();
            form.elements.qc_id.value = btn.dataset.id;
            document.getElementById('submissionNum').textContent = btn.dataset.num;
            openModal('modalSubmissionNote');
        });
    });

    document.querySelectorAll('#modalCreateQc, #modalEditQc').forEach(function(modal) {
        const result = modal.querySelector('[name="result"]');
        const findings = modal.querySelector('[name="findings"]');
        function syncRequired() { findings.required = result.value !== 'pending'; }
        result.addEventListener('change', syncRequired);
        syncRequired();
    });

    // Edit QC buttons
    document.querySelectorAll('.btn-edit-qc').forEach(function(btn) {
        btn.addEventListener('click', function() {
            openEditQcModal(this);
        });
    });

    // Konfirmasi sebelum keputusan QC final (mengunci data + sinkronisasi stok/batch)
    var editQcForm = document.getElementById('formEditQc');
    if (editQcForm) {
        editQcForm.addEventListener('submit', function(e) {
            if (editQcForm.dataset.confirmed === '1') return;
            var resEl = document.getElementById('editQcResult');
            var res = resEl ? resEl.value : 'pending';
            if (res === 'pending') return;
            e.preventDefault();
            var labels = { pass: 'LOLOS (PASS)', fail: 'DITOLAK (FAIL)', conditional: 'REWORK' };
            var msg = 'Hasil uji akan diputuskan ' + (labels[res] || res.toUpperCase()) + ' dan data QC dikunci permanen. Stok barang jadi, batch FEFO, dan status SPK akan disinkronkan otomatis.';
            var proceed = function() {
                editQcForm.dataset.confirmed = '1';
                if (editQcForm.requestSubmit) { editQcForm.requestSubmit(); } else { editQcForm.submit(); }
            };
            if (typeof window.siaConfirm === 'function') {
                window.siaConfirm({ title: 'Kunci Hasil QC?', message: msg, variant: 'warning', confirmText: 'Ya, Kunci Hasil' })
                    .then(function(ok) { if (ok) proceed(); });
            } else if (window.confirm(msg)) {
                proceed();
            }
        });
    }

    // Close on backdrop click
    document.querySelectorAll('.modal, .modal-backdrop').forEach(function(m) {
        m.addEventListener('click', function(e) {
            if (e.target === m) {
                m.style.display = 'none';
                m.classList.remove('active', 'show');
                document.body.style.overflow = '';
            }
        });
    });

    // Close on Escape key
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            closeCreateQcModal();
            closeEditQcModal();
            closeDetailQcModal();
            closeStandardParamsModal();
        }
    });
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
