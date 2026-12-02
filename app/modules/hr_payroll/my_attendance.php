<?php
/**
 * Layanan Karyawan: Presensi Saya
 * Karyawan mencatat presensi masuk/pulang untuk dirinya sendiri.
 */

date_default_timezone_set('Asia/Jakarta');

$pageTitle = 'Presensi Saya';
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

$today = date('Y-m-d');
$nowTime = date('H:i:s');
$lateAfter = '08:15:00'; // batas toleransi keterlambatan (jam masuk 08:00)
$redirect = 'index.php?page=hr_payroll/my_attendance';

// Catat presensi masuk / pulang (hanya untuk diri sendiri)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = $_POST['action'] ?? '';

    try {
        $stmt = $db->prepare("SELECT * FROM attendance_records WHERE employee_id = :eid AND attendance_date = :d");
        $stmt->execute([':eid' => $myEmpId, ':d' => $today]);
        $todayRec = $stmt->fetch();

        if ($action === 'clock_in') {
            if ($todayRec && in_array($todayRec['status'], ['cuti', 'izin', 'sakit', 'libur', 'alpha'], true)) {
                throw new Exception('Hari ini berstatus ' . $todayRec['status'] . ', presensi masuk tidak diperlukan.');
            }
            if ($todayRec && !empty($todayRec['check_in'])) {
                throw new Exception('Anda sudah presensi masuk hari ini pukul ' . substr($todayRec['check_in'], 0, 5) . '.');
            }

            $status = ($nowTime > $lateAfter) ? 'terlambat' : 'hadir';

            if ($todayRec) {
                $db->prepare("UPDATE attendance_records SET check_in = :ci, status = :st, updated_at = NOW(), updated_by = :uid WHERE id = :id")
                   ->execute([':ci' => $nowTime, ':st' => $status, ':uid' => $user['id'], ':id' => $todayRec['id']]);
                $recId = $todayRec['id'];
            } else {
                $db->prepare("
                    INSERT INTO attendance_records (employee_id, attendance_date, check_in, status, overtime_hours, notes, created_by, created_at)
                    VALUES (:eid, :d, :ci, :st, 0, 'Presensi mandiri', :uid, NOW())
                ")->execute([':eid' => $myEmpId, ':d' => $today, ':ci' => $nowTime, ':st' => $status, ':uid' => $user['id']]);
                $recId = $db->lastInsertId();
            }

            logAudit($user['id'], 'self_clock_in', 'attendance_records', $recId, null, [
                'employee_id' => $myEmpId, 'date' => $today, 'check_in' => $nowTime, 'status' => $status,
            ]);
            setFlash('success', 'Presensi masuk tercatat pukul ' . substr($nowTime, 0, 5) . ($status === 'terlambat' ? ' (terlambat).' : '.'));

        } elseif ($action === 'clock_out') {
            if (!$todayRec || empty($todayRec['check_in'])) {
                throw new Exception('Anda belum presensi masuk hari ini.');
            }
            if (!empty($todayRec['check_out'])) {
                throw new Exception('Anda sudah presensi pulang hari ini pukul ' . substr($todayRec['check_out'], 0, 5) . '.');
            }
            if ($nowTime <= $todayRec['check_in']) {
                throw new Exception('Jam pulang harus setelah jam masuk.');
            }

            $db->prepare("UPDATE attendance_records SET check_out = :co, updated_at = NOW(), updated_by = :uid WHERE id = :id")
               ->execute([':co' => $nowTime, ':uid' => $user['id'], ':id' => $todayRec['id']]);

            logAudit($user['id'], 'self_clock_out', 'attendance_records', $todayRec['id'], null, [
                'employee_id' => $myEmpId, 'date' => $today, 'check_out' => $nowTime,
            ]);
            setFlash('success', 'Presensi pulang tercatat pukul ' . substr($nowTime, 0, 5) . '.');
        } else {
            throw new Exception('Aksi tidak dikenali.');
        }
    } catch (Exception $e) {
        setFlash('error', $e->getMessage());
    }

    header('Location: ' . $redirect);
    exit;
}

// Data hari ini
$stmt = $db->prepare("SELECT * FROM attendance_records WHERE employee_id = :eid AND attendance_date = :d");
$stmt->execute([':eid' => $myEmpId, ':d' => $today]);
$todayRec = $stmt->fetch();

$blockedStatus = $todayRec && in_array($todayRec['status'], ['cuti', 'izin', 'sakit', 'libur', 'alpha'], true);
$canClockIn = !$blockedStatus && (!$todayRec || empty($todayRec['check_in']));
$canClockOut = $todayRec && !empty($todayRec['check_in']) && empty($todayRec['check_out']);

// Rekap bulan ini
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');
$stmt = $db->prepare("
    SELECT status, COUNT(*) AS c, COALESCE(SUM(overtime_hours), 0) AS ot
    FROM attendance_records
    WHERE employee_id = :eid AND attendance_date BETWEEN :s AND :e
    GROUP BY status
");
$stmt->execute([':eid' => $myEmpId, ':s' => $monthStart, ':e' => $monthEnd]);
$recap = ['hadir' => 0, 'terlambat' => 0, 'izin' => 0, 'sakit' => 0, 'cuti' => 0, 'alpha' => 0, 'libur' => 0];
$overtimeTotal = 0.0;
foreach ($stmt->fetchAll() as $r) {
    if (isset($recap[$r['status']])) {
        $recap[$r['status']] = (int)$r['c'];
    }
    $overtimeTotal += (float)$r['ot'];
}

// Riwayat presensi
$stmt = $db->prepare("
    SELECT attendance_date, check_in, check_out, status, overtime_hours
    FROM attendance_records
    WHERE employee_id = :eid
    ORDER BY attendance_date DESC
    LIMIT 15
");
$stmt->execute([':eid' => $myEmpId]);
$history = $stmt->fetchAll();

$dayNames = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
$monthNames = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
$todayLabel = $dayNames[(int)date('w')] . ', ' . date('j') . ' ' . $monthNames[(int)date('n')] . ' ' . date('Y');

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Presensi Saya</h1>
        <div class="page-subtitle">Layanan Saya &bull; Catat jam masuk dan pulang Anda sendiri</div>
    </div>
</div>

<div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap:16px; margin-bottom:16px;">
    <div class="card">
        <div class="card-body">
            <div class="text-muted" style="font-size:13px;"><?= e($todayLabel) ?></div>
            <div id="my-clock" style="font-size:44px; font-weight:700; line-height:1.2;"><?= date('H:i') ?></div>
            <div class="text-muted" style="font-size:12px; margin-bottom:12px;">
                <?php if ($todayRec && !empty($todayRec['check_in'])): ?>
                    Masuk <?= e(substr($todayRec['check_in'], 0, 5)) ?>
                    <?php if (!empty($todayRec['check_out'])): ?> &bull; Pulang <?= e(substr($todayRec['check_out'], 0, 5)) ?><?php endif; ?>
                <?php elseif ($blockedStatus): ?>
                    Hari ini berstatus <strong><?= e($todayRec['status']) ?></strong>
                <?php else: ?>
                    Belum presensi hari ini
                <?php endif; ?>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <form method="POST" action="index.php?page=hr_payroll/my_attendance">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="clock_in">
                    <button type="submit" class="btn btn-primary" <?= $canClockIn ? '' : 'disabled style="opacity:.5; cursor:not-allowed;"' ?>>Presensi Masuk</button>
                </form>
                <form method="POST" action="index.php?page=hr_payroll/my_attendance">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="clock_out">
                    <button type="submit" class="btn btn-secondary" style="color:#374151;<?= $canClockOut ? '' : ' opacity:.5; cursor:not-allowed;' ?>" <?= $canClockOut ? '' : 'disabled' ?>>Presensi Pulang</button>
                </form>
            </div>
            <div class="text-muted" style="font-size:11px; margin-top:10px;">Masuk setelah 08:15 dicatat terlambat. Jam lembur hanya tercatat lewat pengajuan lembur yang disetujui.</div>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="text-muted" style="font-size:13px; margin-bottom:8px;">Rekap Bulan Ini (<?= e($monthNames[(int)date('n')] . ' ' . date('Y')) ?>)</div>
            <div style="display:grid; grid-template-columns: repeat(3, 1fr); gap:10px;">
                <div><div class="text-muted" style="font-size:12px;">Hadir</div><div style="font-size:22px; font-weight:700;"><?= $recap['hadir'] + $recap['terlambat'] ?> hari</div></div>
                <div><div class="text-muted" style="font-size:12px;">Terlambat</div><div style="font-size:22px; font-weight:700;"><?= $recap['terlambat'] ?> hari</div></div>
                <div><div class="text-muted" style="font-size:12px;">Izin/Sakit/Cuti</div><div style="font-size:22px; font-weight:700;"><?= $recap['izin'] + $recap['sakit'] + $recap['cuti'] ?> hari</div></div>
                <div><div class="text-muted" style="font-size:12px;">Alpha</div><div style="font-size:22px; font-weight:700;"><?= $recap['alpha'] ?> hari</div></div>
                <div><div class="text-muted" style="font-size:12px;">Lembur</div><div style="font-size:22px; font-weight:700;"><?= rtrim(rtrim(number_format($overtimeTotal, 1, ',', '.'), '0'), ',') ?: '0' ?> jam</div></div>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><h2 class="card-title">Riwayat Presensi</h2></div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr><th>Tanggal</th><th>Masuk</th><th>Pulang</th><th>Status</th><th class="text-right">Lembur (jam)</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($history)): ?>
                        <tr><td colspan="5" class="text-center" style="padding:24px; color:#64748b;">Belum ada riwayat presensi.</td></tr>
                    <?php else: ?>
                        <?php foreach ($history as $h): ?>
                            <tr>
                                <td><?= formatDate($h['attendance_date']) ?></td>
                                <td><?= $h['check_in'] ? e(substr($h['check_in'], 0, 5)) : '-' ?></td>
                                <td><?= $h['check_out'] ? e(substr($h['check_out'], 0, 5)) : '-' ?></td>
                                <td><?= statusBadge($h['status']) ?></td>
                                <td class="text-right"><?= (float)$h['overtime_hours'] > 0 ? e((string)(float)$h['overtime_hours']) : '-' ?></td>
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
    var offset = <?= (int)(time() * 1000) ?> - Date.now();
    var el = document.getElementById('my-clock');
    function tick() {
        var d = new Date(Date.now() + offset);
        el.textContent = d.toLocaleTimeString('id-ID', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', hour12: false }).replace('.', ':');
    }
    tick();
    setInterval(tick, 1000);
})();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
