<?php
/**
 * Layanan Karyawan: Pengajuan Cuti & Lembur Saya
 * Karyawan (termasuk HR) hanya dapat mengajukan untuk dirinya sendiri.
 */

date_default_timezone_set('Asia/Jakarta');

$pageTitle = 'Pengajuan Cuti & Lembur Saya';
$breadcrumbCategory = 'Layanan Saya';

$db = getDbConnection();
$user = currentUser();
$myEmpId = currentEmployeeId();

if (!$myEmpId) {
    include __DIR__ . '/../../includes/header.php';
    echo '<div class="alert alert-danger" style="margin:20px;">Akun Anda belum terhubung dengan data karyawan. Hubungi Bagian Umum/IT atau HRD.</div>';
    include __DIR__ . '/../../includes/footer.php';
    exit;
}

$redirect = 'index.php?page=hr_payroll/my_requests';

// Batalkan pengajuan milik sendiri yang masih pending
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_cancel_my_request'])) {
    requireCsrf();
    $reqId = (int)($_POST['request_id'] ?? 0);
    try {
        $stmt = $db->prepare("SELECT id, request_number, status FROM leave_overtime_requests WHERE id = :id AND employee_id = :eid LIMIT 1");
        $stmt->execute([':id' => $reqId, ':eid' => $myEmpId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new Exception('Pengajuan tidak ditemukan atau bukan milik Anda.');
        }
        if ($row['status'] !== 'pending') {
            throw new Exception('Hanya pengajuan berstatus Pending yang dapat dibatalkan.');
        }
        $db->prepare("UPDATE leave_overtime_requests SET status = 'cancelled', decided_by = :uid, decided_at = NOW(), decision_notes = 'Dibatalkan oleh karyawan pemohon', updated_at = NOW(), updated_by = :uid2 WHERE id = :id AND employee_id = :eid")
           ->execute([':uid' => $user['id'], ':uid2' => $user['id'], ':id' => $reqId, ':eid' => $myEmpId]);
        if (class_exists('NotificationService')) {
            NotificationService::resolveNotification('leave_overtime', $reqId);
        }
        logAudit($user['id'], 'cancel_my_leave_overtime_request', 'leave_overtime_requests', $reqId, ['status' => 'pending'], ['status' => 'cancelled', 'reason' => 'cancelled_by_employee']);
        setFlash('success', "Pengajuan {$row['request_number']} berhasil dibatalkan.");
    } catch (Exception $e) {
        setFlash('error', 'Gagal membatalkan pengajuan: ' . $e->getMessage());
    }
    header('Location: ' . $redirect);
    exit;
}

// Buat pengajuan baru (employee_id selalu milik akun yang login)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_create_request'])) {
    requireCsrf();

    $reqType   = trim($_POST['request_type'] ?? 'cuti');
    $isPaid    = ($reqType === 'lembur') ? 1 : ((int)($_POST['is_paid'] ?? 1) ? 1 : 0);
    $startDate = trim($_POST['start_date'] ?? '');
    $endDate   = trim($_POST['end_date'] ?? '');
    $hours     = (float)($_POST['hours'] ?? 0);
    $reason    = trim($_POST['reason'] ?? '');

    $isDate = function ($d) {
        $dt = DateTime::createFromFormat('Y-m-d', $d);
        return $dt && $dt->format('Y-m-d') === $d;
    };

    try {
        if (!in_array($reqType, ['cuti', 'izin', 'lembur'], true)) {
            throw new Exception('Jenis pengajuan tidak valid.');
        }
        if (!$isDate($startDate)) {
            throw new Exception('Tanggal mulai tidak valid.');
        }
        if ($reqType === 'lembur' || $endDate === '') {
            $endDate = $startDate;
        }
        if (!$isDate($endDate)) {
            throw new Exception('Tanggal selesai tidak valid.');
        }
        if ($endDate < $startDate) {
            throw new Exception('Tanggal selesai tidak boleh sebelum tanggal mulai.');
        }
        if ($reason === '') {
            throw new Exception('Alasan pengajuan wajib diisi.');
        }

        if ($reqType === 'cuti' || $reqType === 'izin') {
            if ($reqType === 'cuti' && $startDate < date('Y-m-d')) {
                throw new Exception('Tanggal mulai cuti tidak boleh sebelum hari ini.');
            }
            if ($reqType === 'izin' && $startDate < date('Y-m-d', strtotime('-7 days'))) {
                throw new Exception('Izin hanya dapat diajukan untuk 7 hari terakhir sampai ke depan.');
            }
            $days = (int)((strtotime($endDate) - strtotime($startDate)) / 86400) + 1;
            $maxDays = ($reqType === 'cuti') ? 30 : 7;
            if ($days > $maxDays) {
                throw new Exception("Pengajuan {$reqType} maksimal {$maxDays} hari per pengajuan.");
            }

            // Hari yang sudah ada presensi masuk tidak boleh ditimpa cuti/izin
            $stmtAtt = $db->prepare("
                SELECT COUNT(*) FROM attendance_records
                WHERE employee_id = :eid AND attendance_date BETWEEN :s AND :e AND check_in IS NOT NULL
            ");
            $stmtAtt->execute([':eid' => $myEmpId, ':s' => $startDate, ':e' => $endDate]);
            if ((int)$stmtAtt->fetchColumn() > 0) {
                throw new Exception('Anda sudah presensi masuk pada salah satu tanggal tersebut.');
            }
            $hours = 0;
        } else {
            if ($startDate < date('Y-m-d', strtotime('-7 days'))) {
                throw new Exception('Lembur hanya dapat diajukan untuk 7 hari terakhir sampai ke depan.');
            }
            if ($hours < 0.5 || $hours > 12) {
                throw new Exception('Jam lembur harus antara 0,5 sampai 12 jam.');
            }
        }

        // Cegah pengajuan yang bertabrakan
        $stmtOv = $db->prepare("
            SELECT request_number FROM leave_overtime_requests
            WHERE employee_id = :eid AND request_type IN (:t1, :t2) AND status IN ('pending', 'approved')
              AND start_date <= :e AND end_date >= :s
            LIMIT 1
        ");
        // Cuti dan izin saling bertabrakan; lembur hanya dicek terhadap lembur
        $t1 = ($reqType === 'lembur') ? 'lembur' : 'cuti';
        $t2 = ($reqType === 'lembur') ? 'lembur' : 'izin';
        $stmtOv->execute([':eid' => $myEmpId, ':t1' => $t1, ':t2' => $t2, ':e' => $endDate, ':s' => $startDate]);
        $overlap = $stmtOv->fetchColumn();
        if ($overlap) {
            throw new Exception("Sudah ada pengajuan {$overlap} pada tanggal yang sama.");
        }

        // Nomor dokumen (format sama dengan modul HR)
        $prefixMap = ['cuti' => 'CUTI-', 'izin' => 'IZIN-', 'lembur' => 'LMB-'];
        $prefix = $prefixMap[$reqType] . date('Ym', strtotime($startDate));
        $stmtLast = $db->prepare("SELECT request_number FROM leave_overtime_requests WHERE request_number LIKE :pfx ORDER BY id DESC LIMIT 1");
        $stmtLast->execute([':pfx' => $prefix . '-%']);
        $lastReq = $stmtLast->fetchColumn();
        $seq = 1;
        if ($lastReq) {
            $parts = explode('-', $lastReq);
            $seq = (int)end($parts) + 1;
        }
        $reqNumber = sprintf('%s-%04d', $prefix, $seq);

        $db->prepare("
            INSERT INTO leave_overtime_requests
            (request_number, employee_id, request_type, is_paid, start_date, end_date, hours, reason, status, created_by, created_at)
            VALUES (:r_num, :emp_id, :r_type, :is_paid, :s_date, :e_date, :hrs, :reason, 'pending', :uid, NOW())
        ")->execute([
            ':r_num'   => $reqNumber,
            ':emp_id'  => $myEmpId,
            ':r_type'  => $reqType,
            ':is_paid' => $isPaid,
            ':s_date'  => $startDate,
            ':e_date'  => $endDate,
            ':hrs'     => $hours,
            ':reason'  => mb_substr($reason, 0, 500),
            ':uid'     => $user['id'],
        ]);
        $reqId = $db->lastInsertId();

        ApprovalService::submit('leave_overtime', $reqId, $reqNumber, "Pengajuan {$reqType} {$reqNumber}: {$reason}", $db);

        // Kirim notifikasi ke atasan langsung yang terpetakan (atau manager jika belum terpetakan)
        if (class_exists('NotificationService')) {
            $stmtSup = $db->prepare("SELECT e.full_name AS emp_name, sup.user_id AS sup_uid FROM employees e LEFT JOIN employees sup ON e.supervisor_id = sup.id WHERE e.id = :eid LIMIT 1");
            $stmtSup->execute([':eid' => $myEmpId]);
            $supInfo = $stmtSup->fetch();
            $labelType = ($reqType === 'cuti') ? 'Cuti' : ($reqType === 'izin' ? 'Izin' : 'Lembur');
            $empName = $supInfo['emp_name'] ?? $user['full_name'];
            if (!empty($supInfo['sup_uid'])) {
                NotificationService::create([
                    'user_id'   => (int)$supInfo['sup_uid'],
                    'role_code' => null,
                    'title'     => "Pengajuan {$labelType}: {$empName}",
                    'message'   => "Permohonan {$labelType} ({$reqNumber}) dari {$empName} menunggu persetujuan Anda.",
                    'type'      => 'info',
                    'category'  => 'hr',
                    'link'      => 'index.php?page=hr_payroll/leave_overtime',
                    'ref_type'  => 'leave_overtime',
                    'ref_id'    => (int)$reqId,
                ]);
            } else {
                NotificationService::create([
                    'user_id'   => null,
                    'role_code' => 'manager',
                    'title'     => "Pengajuan {$labelType}: {$empName}",
                    'message'   => "Permohonan {$labelType} ({$reqNumber}) dari {$empName} menunggu persetujuan.",
                    'type'      => 'info',
                    'category'  => 'hr',
                    'link'      => 'index.php?page=hr_payroll/leave_overtime',
                    'ref_type'  => 'leave_overtime',
                    'ref_id'    => (int)$reqId,
                ]);
            }
        }

        logAudit($user['id'], 'create_leave_overtime_request', 'leave_overtime_requests', $reqId, null, [
            'request_number' => $reqNumber,
            'type'           => $reqType,
            'is_paid'        => $isPaid,
            'employee_id'    => $myEmpId,
            'source'         => 'self_service',
        ]);

        setFlash('success', "Pengajuan {$reqType} {$reqNumber} berhasil dikirim dan menunggu persetujuan atasan.");
    } catch (Exception $e) {
        setFlash('error', 'Gagal membuat pengajuan: ' . $e->getMessage());
    }

    header('Location: ' . $redirect);
    exit;
}

// Riwayat pengajuan milik sendiri
$stmt = $db->prepare("
    SELECT lot.id, lot.request_number, lot.request_type, lot.is_paid, lot.start_date, lot.end_date, lot.hours,
           lot.reason, lot.status, lot.decision_notes, lot.decided_at, lot.hr_verified_at
    FROM leave_overtime_requests lot
    WHERE lot.employee_id = :eid
    ORDER BY lot.id DESC
    LIMIT 50
");
$stmt->execute([':eid' => $myEmpId]);
$requests = $stmt->fetchAll();

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Pengajuan Cuti &amp; Lembur Saya</h1>
        <div class="page-subtitle">Layanan Saya &bull; Pengajuan Anda diteruskan ke atasan untuk divalidasi</div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="POST" action="index.php?page=hr_payroll/my_requests">
            <?= csrfField() ?>
            <input type="hidden" name="action_create_request" value="1">
            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:15px;">
                <div class="form-group">
                    <label>Jenis Pengajuan *</label>
                    <select name="request_type" id="req-type" required>
                        <option value="cuti">Cuti</option>
                        <option value="izin">Izin</option>
                        <option value="lembur">Lembur</option>
                    </select>
                </div>
                <div class="form-group" id="paid-wrap">
                    <label>Kategori Pembayaran</label>
                    <select name="is_paid" id="req-paid">
                        <option value="1">Berbayar (Cuti Tahunan / Izin Resmi)</option>
                        <option value="0">Tidak Berbayar (Potong Gaji Harian)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Tanggal Mulai *</label>
                    <input type="date" name="start_date" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="form-group" id="end-wrap">
                    <label>Tanggal Selesai</label>
                    <input type="date" name="end_date" value="<?= date('Y-m-d') ?>">
                </div>
                <div class="form-group" id="hours-wrap" style="display:none;">
                    <label>Jam Lembur *</label>
                    <input type="number" step="0.5" min="0.5" max="12" name="hours" value="2">
                </div>
                <div class="form-group" style="grid-column: 1 / -1;">
                    <label>Alasan *</label>
                    <input type="text" name="reason" maxlength="500" required placeholder="Misal: Keperluan keluarga / Penyelesaian target produksi">
                </div>
            </div>
            <div style="display:flex; justify-content:flex-end;">
                <button type="submit" class="btn btn-primary">Ajukan</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><h2 class="card-title">Riwayat Pengajuan</h2></div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr><th>No. Pengajuan</th><th>Jenis</th><th>Tanggal</th><th>Jam</th><th>Alasan</th><th>Status</th><th>Verifikasi HRD</th><th>Catatan Atasan</th><th>Aksi</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($requests)): ?>
                        <tr><td colspan="9" class="text-center" style="padding:24px; color:#64748b;">Belum ada pengajuan.</td></tr>
                    <?php else: ?>
                        <?php foreach ($requests as $r): ?>
                            <tr>
                                <td><strong><?= e($r['request_number']) ?></strong></td>
                                <td>
                                    <?= e(['cuti' => 'Cuti', 'izin' => 'Izin', 'lembur' => 'Lembur'][$r['request_type']] ?? $r['request_type']) ?>
                                    <?php if ($r['request_type'] !== 'lembur'): ?>
                                        <div style="font-size:10px; color:<?= !empty($r['is_paid']) ? '#15803d' : '#b45309' ?>;">
                                            <?= !empty($r['is_paid']) ? 'Berbayar' : 'Tidak Berbayar' ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= formatDate($r['start_date']) ?>
                                    <?php if ($r['end_date'] !== $r['start_date']): ?> &ndash; <?= formatDate($r['end_date']) ?><?php endif; ?>
                                </td>
                                <td><?= $r['request_type'] === 'lembur' ? e((string)(float)$r['hours']) . ' jam' : '-' ?></td>
                                <td><?= e($r['reason']) ?></td>
                                <td><?= statusBadge($r['status']) ?></td>
                                <td>
                                    <?php if (!empty($r['hr_verified_at'])): ?>
                                        <span class="badge" style="background:#dcfce7; color:#15803d;">Terverifikasi</span>
                                    <?php elseif ($r['status'] === 'approved'): ?>
                                        <span class="badge" style="background:#fef3c7; color:#b45309;">Menunggu HRD</span>
                                    <?php else: ?>
                                        <span style="color:#94a3b8;">-</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= $r['decision_notes'] ? e($r['decision_notes']) : '-' ?></td>
                                <td>
                                    <?php if ($r['status'] === 'pending'): ?>
                                        <form method="POST" action="index.php?page=hr_payroll/my_requests" data-confirm="Batalkan pengajuan <?= e($r['request_number']) ?>?" data-confirm-title="Konfirmasi Tindakan" style="display:inline;">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action_cancel_my_request" value="1">
                                            <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-danger">Batalkan</button>
                                        </form>
                                    <?php else: ?>
                                        <span style="color:#94a3b8;">-</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
(function () {
    var type = document.getElementById('req-type');
    var hoursWrap = document.getElementById('hours-wrap');
    var endWrap = document.getElementById('end-wrap');
    var paidWrap = document.getElementById('paid-wrap');
    function sync() {
        var lembur = type.value === 'lembur';
        hoursWrap.style.display = lembur ? '' : 'none';
        endWrap.style.display = lembur ? 'none' : '';
        if (paidWrap) paidWrap.style.display = lembur ? 'none' : '';
    }
    type.addEventListener('change', sync);
    sync();
})();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
