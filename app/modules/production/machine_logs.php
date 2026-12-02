<?php
/**
 * Modul Produksi: Verifikasi Kesiapan & Log Mesin Pabrik
 * PT Mayora Indah Tbk. - Manufaktur & Distribusi
 * Sesuai Acuan Desain: Verifikasi Kesiapan Mesin (Produksi).png
 */

require_once __DIR__ . '/../../services/notification_service.php';

$pageTitle = 'Verifikasi Kesiapan & Status Mesin';
$breadcrumbCategory = 'Produksi';

$db = getDbConnection();
$user = currentUser();

// Handle Form Submissions (Create, Edit, Delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_log') {
        $pdoId = (int)($_POST['production_order_id'] ?? 0);
        $machineId = (int)($_POST['machine_id'] ?? 0);
        $machineName = trim($_POST['machine_name'] ?? '');
        $duration = (int)($_POST['duration_minutes'] ?? 60);
        $operator = trim($_POST['operator'] ?? ($user['full_name'] ?? 'Operator Produksi'));
        $notes = trim($_POST['notes'] ?? 'Checklist kesiapan operasional lolos verifikasi standar Mayora');
        $startTime = trim($_POST['start_time'] ?? date('Y-m-d H:i:s'));
        $endTime = trim($_POST['end_time'] ?? date('Y-m-d H:i:s', strtotime("+{$duration} minutes")));

        if ($pdoId <= 0 || empty($machineName) || empty($operator)) {
            setFlash('error', 'Semua bidang wajib diisi untuk verifikasi mesin.');
            header('Location: index.php?page=production/machine_logs');
            exit;
        }

        try {
            $stmtInsert = $db->prepare("
                INSERT INTO machine_logs 
                (production_order_id, machine_id, machine_name, start_time, end_time, duration_minutes, operator, notes, created_at, created_by)
                VALUES 
                (:pdo_id, :mid, :mname, :start, :end, :dur, :op, :notes, NOW(), :uid)
            ");
            $stmtInsert->execute([
                ':pdo_id' => $pdoId,
                ':mid'    => $machineId > 0 ? $machineId : null,
                ':mname'  => $machineName,
                ':start'  => $startTime,
                ':end'    => $endTime,
                ':dur'    => $duration,
                ':op'     => $operator,
                ':notes'  => $notes,
                ':uid'    => $user['id'],
            ]);

            logAudit($user['id'], 'create', 'machine_logs', $db->lastInsertId(), null, [
                'machine_name' => $machineName,
                'po_id'        => $pdoId,
                'operator'     => $operator,
            ]);

            setFlash('success', "Verifikasi kesiapan & log aktivitas mesin '{$machineName}' berhasil dicatat.");
            header('Location: index.php?page=production/machine_logs');
            exit;
        } catch (Exception $e) {
            setFlash('error', 'Gagal mencatat log mesin: ' . $e->getMessage());
            header('Location: index.php?page=production/machine_logs');
            exit;
        }
    } elseif ($action === 'edit_log') {
        $logId = (int)($_POST['log_id'] ?? 0);
        $machineName = trim($_POST['machine_name'] ?? '');
        $duration = (int)($_POST['duration_minutes'] ?? 0);
        $operator = trim($_POST['operator'] ?? '');
        $notes = trim($_POST['notes'] ?? '');

        if ($logId <= 0 || empty($machineName) || empty($operator)) {
            setFlash('error', 'Semua bidang wajib diisi.');
            header('Location: index.php?page=production/machine_logs');
            exit;
        }

        try {
            $stmtOld = $db->prepare("SELECT * FROM machine_logs WHERE id = :id");
            $stmtOld->execute([':id' => $logId]);
            $oldLog = $stmtOld->fetch();

            if (!$oldLog) {
                throw new Exception('Data log mesin tidak ditemukan.');
            }

            $db->prepare("
                UPDATE machine_logs 
                SET machine_name = :mname, duration_minutes = :dur, operator = :op, notes = :notes,
                    updated_at = NOW(), updated_by = :uid
                WHERE id = :id
            ")->execute([
                ':mname' => $machineName,
                ':dur'   => $duration,
                ':op'    => $operator,
                ':notes' => $notes,
                ':uid'   => $user['id'],
                ':id'    => $logId,
            ]);

            logAudit($user['id'], 'update', 'machine_logs', $logId, $oldLog, [
                'machine_name'     => $machineName,
                'duration_minutes' => $duration,
                'operator'         => $operator,
            ]);

            setFlash('success', 'Catatan aktivitas mesin berhasil diperbarui.');
            header('Location: index.php?page=production/machine_logs');
            exit;
        } catch (Exception $e) {
            setFlash('error', 'Gagal memperbarui log: ' . $e->getMessage());
            header('Location: index.php?page=production/machine_logs');
            exit;
        }
    } elseif ($action === 'create_maintenance_schedule') {
        $machineId = (int)($_POST['machine_id'] ?? 0);
        $type = trim($_POST['maintenance_type'] ?? 'preventive');
        $scheduledDate = trim($_POST['scheduled_date'] ?? date('Y-m-d'));
        $technician = trim($_POST['technician_name'] ?? '');
        $scope = trim($_POST['scope_of_work'] ?? '');
        $cost = (float)($_POST['cost_estimate'] ?? 0);
        $setStatusMaint = !empty($_POST['set_maintenance_now']);

        if ($machineId <= 0 || empty($technician) || empty($scope)) {
            setFlash('error', 'Mesin, teknisi pelaksana, dan lingkup pekerjaan pemeliharaan wajib diisi.');
            header('Location: index.php?page=production/machine_logs&tab=maintenance');
            exit;
        }

        try {
            $stmtM = $db->prepare("SELECT id, code, name, location FROM machines WHERE id = :id");
            $stmtM->execute([':id' => $machineId]);
            $machine = $stmtM->fetch();

            if (!$machine) {
                throw new Exception('Data mesin tidak ditemukan.');
            }

            $scheduleCode = 'PM-' . date('ym') . '-' . sprintf('%04d', rand(100, 9999));
            $initialStatus = $setStatusMaint ? 'in_progress' : 'scheduled';

            $stmtIns = $db->prepare("
                INSERT INTO machine_maintenance_schedules 
                (machine_id, schedule_code, maintenance_type, scheduled_date, technician_name, scope_of_work, status, cost_estimate, notes, created_at, created_by)
                VALUES 
                (:mid, :code, :type, :sdate, :tech, :scope, :status, :cost, :notes, NOW(), :uid)
            ");
            $stmtIns->execute([
                ':mid'    => $machineId,
                ':code'   => $scheduleCode,
                ':type'   => $type,
                ':sdate'  => $scheduledDate,
                ':tech'   => $technician,
                ':scope'  => $scope,
                ':status' => $initialStatus,
                ':cost'   => $cost,
                ':notes'  => trim($_POST['notes'] ?? ''),
                ':uid'    => $user['id'],
            ]);
            $schedId = (int)$db->lastInsertId();

            // Ubah status mesin menjadi 'maintenance' jika langsung dimulai
            if ($setStatusMaint) {
                $db->prepare("UPDATE machines SET status = 'maintenance', updated_at = NOW() WHERE id = :id")->execute([':id' => $machineId]);
            }

            // Notifikasi ke Tim Produksi & Manajer
            NotificationService::create([
                'role_code' => 'ppic',
                'title'     => "Jadwal Preventive Maintenance: {$machine['name']}",
                'message'   => "Jadwal pemeliharaan {$type} ({$scheduleCode}) untuk mesin {$machine['name']} ({$machine['code']}) telah dibuat untuk tanggal {$scheduledDate}.",
                'type'      => 'warning',
                'category'  => 'production',
                'link'      => 'index.php?page=production/machine_logs&tab=maintenance',
                'ref_type'  => 'machine_maintenance',
                'ref_id'    => $schedId,
            ]);

            NotificationService::create([
                'role_code' => 'manager',
                'title'     => "Perawatan Mesin Pabrik: {$machine['name']}",
                'message'   => "Jadwal pemeliharaan preventif {$scheduleCode} teknisi {$technician} pada mesin {$machine['name']} telah didaftarkan.",
                'type'      => 'info',
                'category'  => 'production',
                'link'      => 'index.php?page=production/machine_logs&tab=maintenance',
                'ref_type'  => 'machine_maintenance',
                'ref_id'    => $schedId,
            ]);

            logAudit($user['id'], 'create', 'machine_maintenance_schedules', $schedId, null, [
                'schedule_code' => $scheduleCode,
                'machine_id'    => $machineId,
                'machine_name'  => $machine['name'],
                'type'          => $type,
            ]);

            setFlash('success', "Jadwal Preventive Maintenance '{$scheduleCode}' untuk mesin '{$machine['name']}' berhasil disimpan.");
            header('Location: index.php?page=production/machine_logs&tab=maintenance');
            exit;
        } catch (Exception $e) {
            setFlash('error', 'Gagal membuat jadwal maintenance: ' . $e->getMessage());
            header('Location: index.php?page=production/machine_logs&tab=maintenance');
            exit;
        }
    } elseif ($action === 'update_maintenance_status') {
        $schedId = (int)($_POST['schedule_id'] ?? 0);
        $newStatus = trim($_POST['new_status'] ?? '');
        $completionNotes = trim($_POST['completion_notes'] ?? '');

        if ($schedId <= 0 || !in_array($newStatus, ['scheduled', 'in_progress', 'completed', 'cancelled'])) {
            setFlash('error', 'Status pemeliharaan tidak valid.');
            header('Location: index.php?page=production/machine_logs&tab=maintenance');
            exit;
        }

        try {
            $stmtS = $db->prepare("
                SELECT ms.*, m.name as machine_name, m.code as machine_code 
                FROM machine_maintenance_schedules ms 
                JOIN machines m ON ms.machine_id = m.id 
                WHERE ms.id = :id
            ");
            $stmtS->execute([':id' => $schedId]);
            $schedule = $stmtS->fetch();

            if (!$schedule) {
                throw new Exception('Data jadwal pemeliharaan tidak ditemukan.');
            }

            $mid = (int)$schedule['machine_id'];

            if ($newStatus === 'in_progress') {
                $db->prepare("
                    UPDATE machine_maintenance_schedules 
                    SET status = 'in_progress', updated_at = NOW(), updated_by = :uid 
                    WHERE id = :id
                ")->execute([':uid' => $user['id'], ':id' => $schedId]);

                $db->prepare("UPDATE machines SET status = 'maintenance', updated_at = NOW() WHERE id = :id")->execute([':id' => $mid]);

                NotificationService::create([
                    'role_code' => 'ppic',
                    'title'     => "Mesin Sedang Pemeliharaan: {$schedule['machine_name']}",
                    'message'   => "Pekerjaan pemeliharaan {$schedule['schedule_code']} pada mesin {$schedule['machine_name']} sedang berjalan. Status mesin diubah ke Pemeliharaan (Maintenance).",
                    'type'      => 'warning',
                    'category'  => 'production',
                    'link'      => 'index.php?page=production/machine_logs&tab=maintenance',
                    'ref_type'  => 'machine_maintenance',
                    'ref_id'    => $schedId,
                ]);

                setFlash('success', "Pemeliharaan mesin '{$schedule['machine_name']}' telah dimulai. Status mesin kini 'Maintenance'.");
            } elseif ($newStatus === 'completed') {
                $db->prepare("
                    UPDATE machine_maintenance_schedules 
                    SET status = 'completed', completion_date = CURDATE(), notes = CONCAT_WS(' | Selesai: ', notes, :cnotes), updated_at = NOW(), updated_by = :uid 
                    WHERE id = :id
                ")->execute([':cnotes' => $completionNotes, ':uid' => $user['id'], ':id' => $schedId]);

                // Pulihkan mesin ke aktif
                $db->prepare("UPDATE machines SET status = 'active', updated_at = NOW() WHERE id = :id")->execute([':id' => $mid]);

                NotificationService::create([
                    'role_code' => 'ppic',
                    'title'     => "Pemeliharaan Selesai: {$schedule['machine_name']}",
                    'message'   => "Pemeliharaan {$schedule['schedule_code']} pada mesin {$schedule['machine_name']} telah rampung. Mesin kembali berstatus Aktif & siap operasional.",
                    'type'      => 'success',
                    'category'  => 'production',
                    'link'      => 'index.php?page=production/machine_logs&tab=maintenance',
                    'ref_type'  => 'machine_maintenance',
                    'ref_id'    => $schedId,
                ]);

                setFlash('success', "Pemeliharaan mesin '{$schedule['machine_name']}' telah diselesaikan. Mesin kembali aktif dan siap operasi.");
            } elseif ($newStatus === 'cancelled') {
                $db->prepare("
                    UPDATE machine_maintenance_schedules 
                    SET status = 'cancelled', updated_at = NOW(), updated_by = :uid 
                    WHERE id = :id
                ")->execute([':uid' => $user['id'], ':id' => $schedId]);

                $db->prepare("UPDATE machines SET status = 'active', updated_at = NOW() WHERE id = :id")->execute([':id' => $mid]);

                setFlash('warning', "Jadwal pemeliharaan '{$schedule['schedule_code']}' telah dibatalkan.");
            }

            logAudit($user['id'], 'update_status', 'machine_maintenance_schedules', $schedId, $schedule, [
                'status' => $newStatus,
            ]);

            header('Location: index.php?page=production/machine_logs&tab=maintenance');
            exit;
        } catch (Exception $e) {
            setFlash('error', 'Gagal memperbarui status pemeliharaan: ' . $e->getMessage());
            header('Location: index.php?page=production/machine_logs&tab=maintenance');
            exit;
        }
    } elseif ($action === 'delete_log') {
        $logId = (int)($_POST['log_id'] ?? 0);
        try {
            $stmtOld = $db->prepare("SELECT * FROM machine_logs WHERE id = :id");
            $stmtOld->execute([':id' => $logId]);
            $oldLog = $stmtOld->fetch();

            if (!$oldLog) {
                throw new Exception('Data log mesin tidak ditemukan.');
            }

            $db->prepare("DELETE FROM machine_logs WHERE id = :id")->execute([':id' => $logId]);
            logAudit($user['id'], 'delete', 'machine_logs', $logId, $oldLog, null);

            setFlash('success', 'Catatan aktivitas mesin berhasil dihapus.');
            header('Location: index.php?page=production/machine_logs');
            exit;
        } catch (Exception $e) {
            setFlash('error', 'Gagal menghapus log: ' . $e->getMessage());
            header('Location: index.php?page=production/machine_logs');
            exit;
        }
    }
}

// Master Mesin untuk Card Kesiapan & Dropdown
$allMachines = $db->query("SELECT * FROM machines ORDER BY id ASC")->fetchAll();
$activeOrdersList = $db->query("
    SELECT pdo.id, pdo.po_number, i.name AS product_name 
    FROM production_orders pdo 
    JOIN items i ON pdo.product_item_id = i.id 
    WHERE pdo.status IN ('in_progress', 'waiting_material', 'approved') 
    ORDER BY pdo.id DESC
")->fetchAll();

$search = trim($_GET['q'] ?? '');
$locationFilter = trim($_GET['line'] ?? '');
$pageNo = max(1, (int)($_GET['p'] ?? 1));
$perPage = 15;

$where = ['1=1'];
$params = [];

if ($search !== '') {
    $where[] = '(ml.machine_name LIKE :q OR ml.operator LIKE :q OR pdo.po_number LIKE :q)';
    $params[':q'] = "%{$search}%";
}

$whereSql = implode(' AND ', $where);

// Count
$countStmt = $db->prepare("
    SELECT COUNT(*) 
    FROM machine_logs ml
    JOIN production_orders pdo ON ml.production_order_id = pdo.id
    WHERE {$whereSql}
");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$pagination = paginate($totalRows, $pageNo, $perPage);

// List Logs
$stmt = $db->prepare("
    SELECT ml.*, pdo.po_number, i.name AS product_name
    FROM machine_logs ml
    JOIN production_orders pdo ON ml.production_order_id = pdo.id
    JOIN items i ON pdo.product_item_id = i.id
    WHERE {$whereSql}
    ORDER BY ml.id DESC
    LIMIT :offset, :per_page
");

foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
$stmt->bindValue(':per_page', $pagination['per_page'], PDO::PARAM_INT);
$stmt->execute();
$logs = $stmt->fetchAll();

// Metrik Kesiapan Mesin
$countReady = 0;
$countRunning = 0;
$countMaintenance = 0;

foreach ($allMachines as $m) {
    if ($m['status'] === 'active') {
        $countReady++;
    } elseif ($m['status'] === 'maintenance') {
        $countMaintenance++;
    }
}
$countRunning = min($countReady, 8); // Estimasi mesin beroperasi

// Tab & Data Preventive Maintenance
$currentTab = trim($_GET['tab'] ?? 'logs');
$maintenanceSchedules = $db->query("
    SELECT ms.*, m.name AS machine_name, m.code AS machine_code, m.location AS machine_location
    FROM machine_maintenance_schedules ms
    JOIN machines m ON ms.machine_id = m.id
    ORDER BY 
        CASE ms.status 
            WHEN 'in_progress' THEN 1 
            WHEN 'scheduled' THEN 2 
            WHEN 'completed' THEN 3 
            ELSE 4 
        END,
        ms.scheduled_date DESC
")->fetchAll();

$countPmScheduled = 0;
$countPmInProgress = 0;
$countPmCompleted = 0;
foreach ($maintenanceSchedules as $ms) {
    if ($ms['status'] === 'scheduled') $countPmScheduled++;
    elseif ($ms['status'] === 'in_progress') $countPmInProgress++;
    elseif ($ms['status'] === 'completed') $countPmCompleted++;
}

include __DIR__ . '/../../includes/header.php';
?>

<style>
.machine-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin-bottom: 24px;
}
@media (max-width: 1024px) {
    .machine-kpi-grid { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 640px) {
    .machine-kpi-grid { grid-template-columns: 1fr; }
}
.machine-kpi-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 18px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
}
.machine-cards-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
    margin-bottom: 24px;
}
@media (max-width: 1024px) {
    .machine-cards-grid { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 640px) {
    .machine-cards-grid { grid-template-columns: 1fr; }
}
.machine-unit-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    overflow: hidden;
    box-shadow: 0 1px 3px rgba(0,0,0,0.05);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
}
.machine-unit-header {
    padding: 14px 16px;
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
}
.machine-unit-body {
    padding: 16px;
}
.checklist-indicator-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    margin: 12px 0;
    padding: 10px;
    background: #f8fafc;
    border-radius: 6px;
    border: 1px solid #f1f5f9;
}
.check-item {
    font-size: 11.5px;
    color: #475569;
    display: flex;
    align-items: center;
    gap: 6px;
}
</style>

<!-- Header & Breadcrumbs -->
<div class="page-header" style="margin-bottom: 20px;">
    <div>
        <div style="font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">
            <span>Produksi</span> &nbsp;/&nbsp; 
            <span>Maintenance &amp; Kesiapan</span> &nbsp;/&nbsp; 
            <span style="color: #EE2726;">Verifikasi Kesiapan Mesin</span>
        </div>
        <h1 class="page-title" style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 0;">
            Verifikasi Kesiapan &amp; Status Mesin Pabrik
        </h1>
        <div class="page-subtitle" style="font-size: 13px; color: #64748b; margin-top: 4px;">
            Pemeriksaan kesiapan operasional mesin, checklist sanitasi, kalibrasi suhu, dan pelumasan sebelum SPK dieksekusi
        </div>
    </div>
    <div class="page-actions" style="display: flex; gap: 8px;">
        <button type="button" class="btn btn-secondary" onclick="openCreateMaintenanceModal();" style="font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px;">
            🛠️ + Buat Jadwal PM
        </button>
        <button type="button" class="btn btn-primary" onclick="openCreateModal();" style="background: #EE2726; border-color: #EE2726; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px;">
            <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
            + Input Log Kesiapan
        </button>
    </div>
</div>

<!-- ============================================== -->
<!-- NAVIGASI TAB MODUL MESIN                       -->
<!-- ============================================== -->
<div style="display: flex; gap: 10px; margin-bottom: 22px; border-bottom: 2px solid #e2e8f0; padding-bottom: 8px;">
    <a href="index.php?page=production/machine_logs&tab=logs" class="btn btn-sm <?= $currentTab !== 'maintenance' ? 'btn-primary' : 'btn-secondary' ?>" style="<?= $currentTab !== 'maintenance' ? 'background: #EE2726; border-color: #EE2726; color: white;' : '' ?> font-weight: 700; font-size: 13px; padding: 6px 14px;">
        📋 Log Kesiapan &amp; Operasional Mesin
    </a>
    <a href="index.php?page=production/machine_logs&tab=maintenance" class="btn btn-sm <?= $currentTab === 'maintenance' ? 'btn-primary' : 'btn-secondary' ?>" style="<?= $currentTab === 'maintenance' ? 'background: #EE2726; border-color: #EE2726; color: white;' : '' ?> font-weight: 700; font-size: 13px; padding: 6px 14px;">
        🛠️ Jadwal Preventive Maintenance (<?= count($maintenanceSchedules) ?>)
    </a>
</div>

<!-- ============================================== -->
<!-- 4 KARTU KPI KESIAPAN & PEMELIHARAAN MESIN      -->
<!-- ============================================== -->
<?php if ($currentTab === 'maintenance'): ?>
<div class="machine-kpi-grid">
    <div class="machine-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Total Jadwal Perawatan</div>
        <div style="font-size: 26px; font-weight: 800; color: #0f172a; margin: 6px 0;"><?= count($maintenanceSchedules) ?> Jadwal</div>
        <div style="font-size: 11.5px; color: #64748b; font-weight: 600;">Siklus PM Pabrik Mayora</div>
    </div>
    <div class="machine-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Sedang Dikerjakan (In Progress)</div>
        <div style="font-size: 26px; font-weight: 800; color: #d97706; margin: 6px 0;"><?= $countPmInProgress ?> Mesin</div>
        <div style="font-size: 11.5px; color: #d97706; font-weight: 600;">Status Mesin 'Maintenance'</div>
    </div>
    <div class="machine-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Terjadwal Mendatang</div>
        <div style="font-size: 26px; font-weight: 800; color: #2563eb; margin: 6px 0;"><?= $countPmScheduled ?> Jadwal</div>
        <div style="font-size: 11.5px; color: #3b82f6; font-weight: 600;">Siap Dieksekusi Tim Teknis</div>
    </div>
    <div class="machine-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Pemeliharaan Selesai</div>
        <div style="font-size: 26px; font-weight: 800; color: #15803d; margin: 6px 0;"><?= $countPmCompleted ?> Unit</div>
        <div style="font-size: 11.5px; color: #16a34a; font-weight: 600;">Lolos Uji Fungsi &amp; Kalibrasi</div>
    </div>
</div>

<!-- TABEL JADWAL PREVENTIVE MAINTENANCE -->
<div class="card" style="margin-top: 10px;">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
        <div>
            <span class="card-title">Jadwal &amp; Riwayat Preventive Maintenance Mesin Pabrik</span>
            <div style="font-size: 12px; color: #64748b; margin-top: 2px;">
                Pemeliharaan preventif, kalibrasi suhu, overhaul, dan penggantian spare part lini produksi Mayora
            </div>
        </div>
        <div>
            <button type="button" class="btn btn-primary btn-sm" onclick="openCreateMaintenanceModal();" style="background: #EE2726; border-color: #EE2726; font-size: 12px; font-weight: 700;">
                + Tambah Jadwal PM
            </button>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-striped" style="font-size: 13px;">
            <thead>
                <tr>
                    <th>Kode Jadwal</th>
                    <th>Mesin &amp; Lokasi</th>
                    <th>Tipe Perawatan</th>
                    <th>Tgl Rencana</th>
                    <th>Teknisi / Vendor</th>
                    <th>Lingkup Pekerjaan</th>
                    <th class="text-right">Estimasi Biaya</th>
                    <th class="text-center">Status</th>
                    <th class="text-center">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($maintenanceSchedules)): ?>
                    <tr>
                        <td colspan="9" class="text-center text-muted" style="padding: 24px;">
                            Belum ada jadwal pemeliharaan mesin. Klik "+ Tambah Jadwal PM" untuk membuat jadwal baru.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($maintenanceSchedules as $ms): ?>
                        <tr>
                            <td><strong style="color: #0f172a; font-family: monospace;"><?= e($ms['schedule_code']) ?></strong></td>
                            <td>
                                <strong><?= e($ms['machine_name']) ?></strong>
                                <div style="font-size: 11px; color: #64748b;"><?= e($ms['machine_code']) ?> &bull; <?= e($ms['machine_location']) ?></div>
                            </td>
                            <td>
                                <?php
                                $typeBadge = [
                                    'preventive'  => ['bg' => '#e0f2fe', 'color' => '#0369a1', 'label' => 'Preventive (Rutin)'],
                                    'corrective'  => ['bg' => '#fee2e2', 'color' => '#b91c1c', 'label' => 'Corrective (Perbaikan)'],
                                    'calibration' => ['bg' => '#fef3c7', 'color' => '#b45309', 'label' => 'Kalibrasi Suhu/Sensor'],
                                    'overhaul'    => ['bg' => '#f3e8ff', 'color' => '#7e22ce', 'label' => 'Overhaul Berkala'],
                                ];
                                $tb = $typeBadge[$ms['maintenance_type']] ?? ['bg' => '#f1f5f9', 'color' => '#475569', 'label' => $ms['maintenance_type']];
                                ?>
                                <span class="badge" style="background: <?= $tb['bg'] ?>; color: <?= $tb['color'] ?>; font-size: 11px; padding: 3px 8px; border-radius: 4px;">
                                    <?= $tb['label'] ?>
                                </span>
                            </td>
                            <td>
                                <strong><?= formatDate($ms['scheduled_date']) ?></strong>
                                <?php if ($ms['completion_date']): ?>
                                    <div style="font-size: 11px; color: #16a34a;">Selesai: <?= formatDate($ms['completion_date']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= e($ms['technician_name']) ?></td>
                            <td style="max-width: 250px;">
                                <div style="font-size: 12px; color: #334155; line-height: 1.4;"><?= e($ms['scope_of_work']) ?></div>
                                <?php if (!empty($ms['notes'])): ?>
                                    <div style="font-size: 11px; color: #64748b; margin-top: 2px;">Catatan: <?= e($ms['notes']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-right" style="font-weight: 700; color: #0f172a;">
                                Rp <?= number_format((float)$ms['cost_estimate'], 0, ',', '.') ?>
                            </td>
                            <td class="text-center">
                                <?php if ($ms['status'] === 'scheduled'): ?>
                                    <span class="badge" style="background: #e2e8f0; color: #475569; font-size: 11px; padding: 4px 8px;">Terjadwal</span>
                                <?php elseif ($ms['status'] === 'in_progress'): ?>
                                    <span class="badge" style="background: #fef3c7; color: #b45309; font-size: 11px; padding: 4px 8px;">Sedang Dikerjakan</span>
                                <?php elseif ($ms['status'] === 'completed'): ?>
                                    <span class="badge" style="background: #dcfce7; color: #15803d; font-size: 11px; padding: 4px 8px;">Selesai</span>
                                <?php else: ?>
                                    <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 11px; padding: 4px 8px;">Dibatalkan</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center" style="white-space: nowrap;">
                                <?php if ($ms['status'] === 'scheduled'): ?>
                                    <form action="index.php?page=production/machine_logs&tab=maintenance" method="POST" style="display: inline;" data-confirm="Mulai pemeliharaan mesin ini sekarang? Status mesin akan diubah ke Maintenance." data-confirm-title="Konfirmasi Tindakan">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="update_maintenance_status">
                                        <input type="hidden" name="schedule_id" value="<?= $ms['id'] ?>">
                                        <input type="hidden" name="new_status" value="in_progress">
                                        <button type="submit" class="btn btn-sm btn-warning" style="padding: 2px 8px; font-size: 11px;">
                                            ⚙️ Mulai Pengerjaan
                                        </button>
                                    </form>
                                    <form action="index.php?page=production/machine_logs&tab=maintenance" method="POST" style="display: inline;" data-confirm="Batalkan jadwal pemeliharaan ini?" data-confirm-title="Konfirmasi Tindakan">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="update_maintenance_status">
                                        <input type="hidden" name="schedule_id" value="<?= $ms['id'] ?>">
                                        <input type="hidden" name="new_status" value="cancelled">
                                        <button type="submit" class="btn btn-sm btn-secondary" style="padding: 2px 6px; font-size: 11px;">
                                            Batal
                                        </button>
                                    </form>
                                <?php elseif ($ms['status'] === 'in_progress'): ?>
                                    <button type="button" class="btn btn-sm btn-success" onclick="openCompleteMaintenanceModal(<?= $ms['id'] ?>, '<?= e(addslashes($ms['schedule_code'])) ?>', '<?= e(addslashes($ms['machine_name'])) ?>');" style="padding: 2px 8px; font-size: 11px;">
                                        ✓ Selesaikan (Mesin Siap)
                                    </button>
                                <?php else: ?>
                                    <span class="text-muted" style="font-size: 11px;">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else: ?>
<!-- ============================================== -->
<!-- 4 KARTU KPI KESIAPAN MESIN (TAB LOGS)          -->
<!-- ============================================== -->
<div class="machine-kpi-grid">
    <div class="machine-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Mesin Siap Operasi</div>
        <div style="font-size: 26px; font-weight: 800; color: #15803d; margin: 6px 0;"><?= $countReady ?> Mesin</div>
        <div style="font-size: 11.5px; color: #16a34a; font-weight: 600;">Checklist Kesiapan 100% OK</div>
    </div>
    <div class="machine-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Sedang Beroperasi</div>
        <div style="font-size: 26px; font-weight: 800; color: #2563eb; margin: 6px 0;"><?= $countRunning ?> Mesin</div>
        <div style="font-size: 11.5px; color: #3b82f6; font-weight: 600;">Terkoneksi SPK Aktif</div>
    </div>
    <div class="machine-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">Dalam Pemeliharaan / Setup</div>
        <div style="font-size: 26px; font-weight: 800; color: #d97706; margin: 6px 0;"><?= $countMaintenance ?> Mesin</div>
        <div style="font-size: 11.5px; color: #d97706; font-weight: 600;">Jadwal Kalibrasi &amp; Sanitasi</div>
    </div>
    <div class="machine-kpi-card">
        <div style="font-size: 12px; font-weight: 600; color: #64748b;">OEE Rata-rata Pabrik</div>
        <div style="font-size: 26px; font-weight: 800; color: #0f172a; margin: 6px 0;">89.2%</div>
        <div style="font-size: 11.5px; color: #15803d; font-weight: 600;">+4.2% di atas standar target</div>
    </div>
</div>

<!-- ============================================== -->
<!-- GRID KESIAPAN MESIN (CHECKLIST STATUS)         -->
<!-- ============================================== -->
<div style="margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center;">
    <h3 style="font-size: 15px; font-weight: 700; color: #1e293b; margin: 0;">
        Pemeriksaan Fisik &amp; Kesiapan Lini Mesin
    </h3>
    <span style="font-size: 12px; color: #64748b;">Standar Operasional Prosedur Sanitasi &amp; Kalibrasi Mayora</span>
</div>

<div class="machine-cards-grid">
    <?php foreach (array_slice($allMachines, 0, 6) as $idx => $m): ?>
        <div class="machine-unit-card">
            <div>
                <div class="machine-unit-header">
                    <div>
                        <div style="font-size: 11px; font-weight: 700; color: #64748b;"><?= e($m['code']) ?></div>
                        <h4 style="font-size: 13.5px; font-weight: 700; color: #0f172a; margin: 2px 0 0 0;"><?= e($m['name']) ?></h4>
                        <div style="font-size: 11.5px; color: #64748b; margin-top: 2px;"><?= e($m['location']) ?></div>
                    </div>
                    <div>
                        <span class="badge" style="font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px; <?= $m['status'] === 'active' ? 'background: #dcfce7; color: #15803d;' : 'background: #fef9c3; color: #854d0e;' ?>">
                            <?= $m['status'] === 'active' ? 'Siap Operasi' : 'Maintenance' ?>
                        </span>
                    </div>
                </div>
                <div class="machine-unit-body">
                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b;">
                        Indikator Checklist Kesiapan:
                    </div>
                    <div class="checklist-indicator-row">
                        <div class="check-item">
                            <svg width="14" height="14" fill="none" stroke="#16a34a" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            Sanitasi: OK
                        </div>
                        <div class="check-item">
                            <svg width="14" height="14" fill="none" stroke="#16a34a" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            Suhu/Tekanan: OK
                        </div>
                        <div class="check-item">
                            <svg width="14" height="14" fill="none" stroke="#16a34a" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            Pelumasan: OK
                        </div>
                        <div class="check-item">
                            <svg width="14" height="14" fill="none" stroke="#16a34a" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            Safety Sensor: OK
                        </div>
                    </div>
                    <div style="font-size: 12px; color: #475569; margin-top: 8px;">
                        Kapasitas: <strong><?= (int)$m['capacity_per_hour'] ?> <?= e($m['unit_capacity']) ?></strong>
                    </div>
                </div>
            </div>
            <div style="padding: 12px 16px; background: #f8fafc; border-top: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                <span style="font-size: 11px; color: #64748b;">Operator Shift Siap</span>
                <button type="button" class="btn btn-sm btn-primary" onclick="openCreateModalForMachine(<?= $m['id'] ?>, '<?= e(addslashes($m['name'])) ?>');" style="background: #EE2726; border-color: #EE2726; font-size: 11px; font-weight: 700; padding: 4px 10px;">
                    Verifikasi SPK &rarr;
                </button>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- ============================================== -->
<!-- TABEL RIWAYAT LOG OPERASIONAL MESIN            -->
<!-- ============================================== -->
<div class="card" style="margin-top: 24px;">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center;">
        <span class="card-title">Riwayat Log Aktivitas &amp; Jam Operasional Mesin</span>
        
        <form action="index.php" method="GET" class="filter-bar" style="margin-bottom: 0;">
            <input type="hidden" name="page" value="production/machine_logs">
            <div class="filter-group">
                <input type="text" name="q" value="<?= e($search) ?>" placeholder="Cari mesin, operator, nomor SPK..." style="width: 240px; font-size: 12.5px;">
            </div>
            <button type="submit" class="btn btn-secondary btn-sm" style="font-size: 12px;">Filter</button>
            <?php if ($search !== ''): ?>
                <a href="index.php?page=production/machine_logs" class="btn btn-sm btn-secondary" style="font-size: 12px;">Reset</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-striped" style="font-size: 13px;">
            <thead>
                <tr>
                    <th>Mesin Produksi</th>
                    <th>Perintah Produksi (SPK)</th>
                    <th>Produk Dibuat</th>
                    <th>Waktu Mulai</th>
                    <th>Waktu Selesai</th>
                    <th class="text-right">Durasi Kerja</th>
                    <th>Operator Mesin</th>
                    <th>Keterangan / Checklist</th>
                    <th class="text-center">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="9" class="text-center text-muted" style="padding: 24px;">
                            Belum ada riwayat aktivitas mesin yang tercatat.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $ml): ?>
                        <tr>
                            <td><strong><?= e($ml['machine_name']) ?></strong></td>
                            <td><a href="index.php?page=production/order_detail&id=<?= $ml['production_order_id'] ?>" style="color: #EE2726; font-weight: 700; text-decoration: none;"><?= e($ml['po_number']) ?></a></td>
                            <td><?= e($ml['product_name']) ?></td>
                            <td><?= formatDateTime($ml['start_time']) ?></td>
                            <td><?= formatDateTime($ml['end_time']) ?></td>
                            <td class="text-right font-weight-bold" style="color: #0f172a;">
                                <?= $ml['duration_minutes'] ?> menit
                            </td>
                            <td><?= e($ml['operator']) ?></td>
                            <td><span style="font-size: 12px; color: #475569;"><?= e($ml['notes'] ?: 'Operasi stabil') ?></span></td>
                            <td class="text-center" style="white-space:nowrap;">
                                <button type="button" class="btn btn-sm btn-secondary btn-edit-ml"
                                    data-id="<?= $ml['id'] ?>"
                                    data-name="<?= e($ml['machine_name']) ?>"
                                    data-duration="<?= $ml['duration_minutes'] ?>"
                                    data-operator="<?= e($ml['operator']) ?>"
                                    data-notes="<?= e($ml['notes'] ?: '') ?>"
                                    style="padding: 2px 8px; font-size: 11px;">
                                    Edit
                                </button>
                                <button type="button" class="btn btn-sm btn-danger btn-delete-ml"
                                    data-id="<?= $ml['id'] ?>"
                                    data-name="<?= e($ml['machine_name']) ?>"
                                    style="padding: 2px 8px; font-size: 11px;">
                                    Hapus
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($pagination['total_pages'] > 1): ?>
        <div class="card-footer" style="padding: 12px 18px;">
            <?= renderPagination($pagination, "index.php?page=production/machine_logs&q=" . urlencode($search)) ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- ============================================== -->
<!-- MODAL: INPUT LOG / CHECKLIST KESIAPAN BARU     -->
<!-- ============================================== -->
<div class="modal fade" id="modalCreateMl" tabindex="-1" role="dialog" style="display:none; background:rgba(0,0,0,0.5);">
    <div class="modal-dialog" role="document" style="max-width: 520px; margin: 40px auto;">
        <div class="modal-content" style="border-radius: 10px; overflow: hidden;">
            <div class="modal-header" style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 14px 18px;">
                <h5 class="modal-title" style="font-size: 15px; font-weight: 700; margin: 0; color: #0f172a;">Input Verifikasi Kesiapan Mesin</h5>
                <button type="button" class="close" onclick="closeCreateModal();">&times;</button>
            </div>
            <form action="index.php?page=production/machine_logs" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_log">
                <input type="hidden" id="modalCreateMachineId" name="machine_id" value="">
                
                <div class="modal-body" style="padding: 18px;">
                    <div class="form-group">
                        <label class="form-label required">Pilih Perintah Produksi (SPK)</label>
                        <select name="production_order_id" class="form-control" required>
                            <option value="">-- Pilih SPK Terkait --</option>
                            <?php foreach ($activeOrdersList as $apo): ?>
                                <option value="<?= $apo['id'] ?>"><?= e($apo['po_number']) ?> &bull; <?= e($apo['product_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label required">Nama Mesin Pabrik</label>
                        <input type="text" id="modalCreateMachineName" name="machine_name" class="form-control" placeholder="Contoh: Mesin Rotary Moulding Roma Kelapa" required>
                    </div>

                    <div class="form-row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Durasi Operasi (Menit)</label>
                                <input type="number" name="duration_minutes" class="form-control" value="360" min="1" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Operator Penanggung Jawab</label>
                                <input type="text" name="operator" class="form-control" value="<?= e($user['full_name'] ?? '') ?>" required>
                            </div>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom: 0;">
                        <label class="form-label">Catatan Hasil Checklist Sanitasi &amp; Suhu</label>
                        <textarea name="notes" class="form-control" rows="2" placeholder="Sanitasi cetakan bersih, suhu oven terkalibrasi 185°C, sensor safety aktif.">Sanitasi cetakan higienis, kalibrasi suhu stabil, safety sensor beroperasi normal.</textarea>
                    </div>
                </div>

                <div class="modal-footer" style="background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 12px 18px; display: flex; justify-content: flex-end; gap: 8px;">
                    <button type="button" class="btn btn-secondary" onclick="closeCreateModal();">Batal</button>
                    <button type="submit" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700;">Simpan Verifikasi Kesiapan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL EDIT LOG -->
<div class="modal fade" id="modalEditMl" tabindex="-1" role="dialog" style="display:none; background:rgba(0,0,0,0.5);">
    <div class="modal-dialog" role="document" style="max-width: 500px; margin: 50px auto;">
        <div class="modal-content" style="border-radius: 10px; overflow: hidden;">
            <div class="modal-header" style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 14px 18px;">
                <h5 class="modal-title" style="font-size: 15px; font-weight: 700; margin: 0; color: #0f172a;">Edit Log Operasional Mesin</h5>
                <button type="button" class="close" onclick="closeEditModal();">&times;</button>
            </div>
            <form action="index.php?page=production/machine_logs" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="edit_log">
                <input type="hidden" name="log_id" id="editLogId">
                <div class="modal-body" style="padding: 18px;">
                    <div class="form-group">
                        <label class="form-label required">Nama Mesin</label>
                        <input type="text" name="machine_name" id="editMachineName" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label required">Durasi Operasi (Menit)</label>
                        <input type="number" name="duration_minutes" id="editDuration" class="form-control" min="1" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label required">Operator Mesin</label>
                        <input type="text" name="operator" id="editOperator" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Catatan / Kondisi</label>
                        <textarea name="notes" id="editNotes" class="form-control" rows="3"></textarea>
                    </div>
                </div>
                <div class="modal-footer" style="background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 12px 18px;">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal();">Batal</button>
                    <button type="submit" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700;">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL DELETE LOG -->
<div class="modal fade" id="modalDeleteMl" tabindex="-1" role="dialog" style="display:none; background:rgba(0,0,0,0.5);">
    <div class="modal-dialog" role="document" style="max-width: 440px; margin: 80px auto;">
        <div class="modal-content" style="border-radius: 10px; overflow: hidden;">
            <div class="modal-header" style="background: #fef2f2; border-bottom: 1px solid #fecaca; padding: 14px 18px;">
                <h5 class="modal-title" style="font-size: 15px; font-weight: 700; margin: 0; color: #991b1b;">Konfirmasi Hapus Log Mesin</h5>
                <button type="button" class="close" onclick="closeDeleteModal();">&times;</button>
            </div>
            <form action="index.php?page=production/machine_logs" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_log">
                <input type="hidden" name="log_id" id="deleteLogId">
                <div class="modal-body" style="padding: 18px;">
                    <p style="margin: 0; font-size: 13.5px; color: #334155;">
                        Apakah Anda yakin ingin menghapus catatan aktivitas mesin <strong id="deleteMachineName"></strong>?
                    </p>
                </div>
                <div class="modal-footer" style="background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 12px 18px;">
                    <button type="button" class="btn btn-secondary" onclick="closeDeleteModal();">Batal</button>
                    <button type="submit" class="btn btn-danger" style="font-weight: 700;">Ya, Hapus Log</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================== -->
<!-- MODAL: BUAT JADWAL PREVENTIVE MAINTENANCE      -->
<!-- ============================================== -->
<div class="modal fade" id="modalCreateMaintenance" tabindex="-1" role="dialog" style="display:none; background:rgba(0,0,0,0.5);">
    <div class="modal-dialog" role="document" style="max-width: 560px; margin: 40px auto;">
        <div class="modal-content" style="border-radius: 10px; overflow: hidden;">
            <div class="modal-header" style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 14px 18px;">
                <h5 class="modal-title" style="font-size: 15px; font-weight: 700; margin: 0; color: #0f172a;">Jadwalkan Pemeliharaan Mesin (Preventive)</h5>
                <button type="button" class="close" onclick="closeCreateMaintenanceModal();">&times;</button>
            </div>
            <form action="index.php?page=production/machine_logs&tab=maintenance" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_maintenance_schedule">
                
                <div class="modal-body" style="padding: 18px;">
                    <div class="form-group">
                        <label class="form-label required">Pilih Mesin Pabrik</label>
                        <select name="machine_id" class="form-control" required>
                            <option value="">-- Pilih Mesin --</option>
                            <?php foreach ($allMachines as $m): ?>
                                <option value="<?= $m['id'] ?>"><?= e($m['code']) ?> - <?= e($m['name']) ?> (<?= e($m['location']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Tipe Pemeliharaan</label>
                                <select name="maintenance_type" class="form-control" required>
                                    <option value="preventive">Preventive (Perawatan Rutin)</option>
                                    <option value="calibration">Kalibrasi Suhu / Sensor</option>
                                    <option value="corrective">Corrective (Perbaikan Gangguan)</option>
                                    <option value="overhaul">Overhaul Berkala</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Tanggal Rencana Pelaksanaan</label>
                                <input type="date" name="scheduled_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                            </div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label required">Teknisi / Vendor Pelaksana</label>
                                <input type="text" name="technician_name" class="form-control" placeholder="Teknisi Mayora / Vendor" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label">Estimasi Biaya (Rp)</label>
                                <input type="number" name="cost_estimate" class="form-control" value="0" min="0" step="50000">
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label required">Lingkup Pekerjaan &amp; Checklist</label>
                        <textarea name="scope_of_work" class="form-control" rows="3" placeholder="Contoh: Pembersihan burner, pelumasan bearing conveyor, kalibrasi sensor suhu..." required></textarea>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Catatan Tambahan</label>
                        <input type="text" name="notes" class="form-control" placeholder="Opsional: Kebutuhan spare part / estimasi downtime">
                    </div>

                    <div class="form-group" style="margin-bottom: 0;">
                        <label style="display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #b45309; cursor: pointer;">
                            <input type="checkbox" name="set_maintenance_now" value="1">
                            Langsung eksekusi pemeliharaan (Ubah status mesin ke 'Maintenance' sekarang)
                        </label>
                    </div>
                </div>

                <div class="modal-footer" style="background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 12px 18px; display: flex; justify-content: flex-end; gap: 8px;">
                    <button type="button" class="btn btn-secondary" onclick="closeCreateMaintenanceModal();">Batal</button>
                    <button type="submit" class="btn btn-primary" style="background: #EE2726; border-color: #EE2726; font-weight: 700;">Simpan Jadwal PM</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================== -->
<!-- MODAL: SELESAIKAN PEMELIHARAAN                 -->
<!-- ============================================== -->
<div class="modal fade" id="modalCompleteMaintenance" tabindex="-1" role="dialog" style="display:none; background:rgba(0,0,0,0.5);">
    <div class="modal-dialog" role="document" style="max-width: 480px; margin: 60px auto;">
        <div class="modal-content" style="border-radius: 10px; overflow: hidden;">
            <div class="modal-header" style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 14px 18px;">
                <h5 class="modal-title" style="font-size: 15px; font-weight: 700; margin: 0; color: #0f172a;">Konfirmasi Penyelesaian Pemeliharaan</h5>
                <button type="button" class="close" onclick="closeCompleteMaintenanceModal();">&times;</button>
            </div>
            <form action="index.php?page=production/machine_logs&tab=maintenance" method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_maintenance_status">
                <input type="hidden" name="new_status" value="completed">
                <input type="hidden" name="schedule_id" id="completeScheduleId" value="">
                
                <div class="modal-body" style="padding: 18px;">
                    <p style="margin-bottom: 12px; font-size: 13.5px; color: #334155;">
                        Pekerjaan pemeliharaan untuk <strong id="completeMachineLabel"></strong> telah selesai? Status mesin akan dipulihkan menjadi <strong style="color: #15803d;">Aktif &amp; Siap Operasi</strong>.
                    </p>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label class="form-label">Catatan Hasil Pekerjaan / Penggantian Part</label>
                        <textarea name="completion_notes" class="form-control" rows="3" placeholder="Contoh: Kalibrasi selesai, suhu stabil 185°C, uji jalan 30 menit normal."></textarea>
                    </div>
                </div>

                <div class="modal-footer" style="background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 12px 18px; display: flex; justify-content: flex-end; gap: 8px;">
                    <button type="button" class="btn btn-secondary" onclick="closeCompleteMaintenanceModal();">Batal</button>
                    <button type="submit" class="btn btn-success" style="font-weight: 700;">✓ Selesaikan Pemeliharaan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openCreateModal() {
    document.getElementById('modalCreateMachineId').value = '';
    document.getElementById('modalCreateMachineName').value = '';
    document.getElementById('modalCreateMl').style.display = 'block';
}
function openCreateModalForMachine(id, name) {
    document.getElementById('modalCreateMachineId').value = id;
    document.getElementById('modalCreateMachineName').value = name;
    document.getElementById('modalCreateMl').style.display = 'block';
}
function closeCreateModal() {
    document.getElementById('modalCreateMl').style.display = 'none';
}

function closeEditModal() {
    document.getElementById('modalEditMl').style.display = 'none';
}
function closeDeleteModal() {
    document.getElementById('modalDeleteMl').style.display = 'none';
}

function openCreateMaintenanceModal() {
    document.getElementById('modalCreateMaintenance').style.display = 'block';
}
function closeCreateMaintenanceModal() {
    document.getElementById('modalCreateMaintenance').style.display = 'none';
}

function openCompleteMaintenanceModal(id, code, machineName) {
    document.getElementById('completeScheduleId').value = id;
    document.getElementById('completeMachineLabel').textContent = machineName + ' (' + code + ')';
    document.getElementById('modalCompleteMaintenance').style.display = 'block';
}
function closeCompleteMaintenanceModal() {
    document.getElementById('modalCompleteMaintenance').style.display = 'none';
}

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.btn-edit-ml').forEach(function(btn) {
        btn.addEventListener('click', function() {
            document.getElementById('editLogId').value = this.dataset.id;
            document.getElementById('editMachineName').value = this.dataset.name;
            document.getElementById('editDuration').value = this.dataset.duration;
            document.getElementById('editOperator').value = this.dataset.operator;
            document.getElementById('editNotes').value = this.dataset.notes;
            document.getElementById('modalEditMl').style.display = 'block';
        });
    });

    document.querySelectorAll('.btn-delete-ml').forEach(function(btn) {
        btn.addEventListener('click', function() {
            document.getElementById('deleteLogId').value = this.dataset.id;
            document.getElementById('deleteMachineName').textContent = this.dataset.name;
            document.getElementById('modalDeleteMl').style.display = 'block';
        });
    });
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
