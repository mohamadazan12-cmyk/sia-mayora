<?php
/**
 * Dashboard Karyawan (dasbor pribadi)
 * Dipakai oleh role: karyawan, atasan, payroll, akuntansi, umum_it
 */

$pageTitle = 'Dashboard';
$breadcrumbCategory = 'Layanan Saya';

$db = getDbConnection();
$user = currentUser();
$myEmpId = currentEmployeeId();

$monthNames = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

$hadir = 0;
$workDays = 0;
$overtime = 0.0;
$latestSlip = null;
$todayRec = null;
$recent = [];

if ($myEmpId) {
    $monthStart = date('Y-m-01');
    $monthEnd = date('Y-m-t');

    // Hari kerja bulan ini (Senin-Jumat)
    for ($d = strtotime($monthStart); $d <= strtotime($monthEnd); $d += 86400) {
        if ((int)date('N', $d) <= 5) {
            $workDays++;
        }
    }

    $stmt = $db->prepare("
        SELECT SUM(CASE WHEN status IN ('hadir', 'terlambat') THEN 1 ELSE 0 END) AS hadir,
               COALESCE(SUM(overtime_hours), 0) AS ot
        FROM attendance_records
        WHERE employee_id = :eid AND attendance_date BETWEEN :s AND :e
    ");
    $stmt->execute([':eid' => $myEmpId, ':s' => $monthStart, ':e' => $monthEnd]);
    $row = $stmt->fetch();
    $hadir = (int)($row['hadir'] ?? 0);
    $overtime = (float)($row['ot'] ?? 0);

    $stmt = $db->prepare("SELECT * FROM attendance_records WHERE employee_id = :eid AND attendance_date = :d");
    $stmt->execute([':eid' => $myEmpId, ':d' => date('Y-m-d')]);
    $todayRec = $stmt->fetch();

    $stmt = $db->prepare("
        SELECT pp.period_month, pp.period_year, pr.net_salary
        FROM payslips ps
        JOIN payroll_periods pp ON ps.payroll_period_id = pp.id
        JOIN payroll_records pr ON ps.payroll_record_id = pr.id
        WHERE ps.employee_id = :eid AND pp.status IN ('approved', 'transferred', 'closed')
        ORDER BY pp.period_year DESC, pp.period_month DESC
        LIMIT 1
    ");
    $stmt->execute([':eid' => $myEmpId]);
    $latestSlip = $stmt->fetch();

    $stmt = $db->prepare("
        SELECT request_number, request_type, start_date, status
        FROM leave_overtime_requests
        WHERE employee_id = :eid
        ORDER BY id DESC
        LIMIT 5
    ");
    $stmt->execute([':eid' => $myEmpId]);
    $recent = $stmt->fetchAll();
}

$blockedStatus = $todayRec && in_array($todayRec['status'], ['cuti', 'izin', 'sakit', 'libur', 'alpha'], true);
$canClockIn = $myEmpId && !$blockedStatus && (!$todayRec || empty($todayRec['check_in']));
$canClockOut = $myEmpId && $todayRec && !empty($todayRec['check_in']) && empty($todayRec['check_out']);

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Dashboard <?= e($user['role_name'] ?? '') ?></h1>
        <div class="page-subtitle">Selamat datang, <?= e($user['full_name']) ?></div>
    </div>
</div>

<?php if (!$myEmpId): ?>
    <div class="alert alert-danger">Akun Anda belum terhubung dengan data karyawan. Hubungi Bagian Umum/IT atau HRD.</div>
<?php else: ?>
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:16px; margin-bottom:16px;">
        <div class="card"><div class="card-body">
            <div class="text-muted" style="font-size:13px;">Hadir <?= e($monthNames[(int)date('n')] . ' ' . date('Y')) ?></div>
            <div style="font-size:24px; font-weight:700;"><?= $hadir ?> dari <?= $workDays ?> hari</div>
        </div></div>
        <div class="card"><div class="card-body">
            <div class="text-muted" style="font-size:13px;">Jam lembur bulan ini</div>
            <div style="font-size:24px; font-weight:700;"><?= rtrim(rtrim(number_format($overtime, 1, ',', '.'), '0'), ',') ?: '0' ?> jam</div>
        </div></div>
        <div class="card"><div class="card-body">
            <div class="text-muted" style="font-size:13px;">
                Gaji bersih <?= $latestSlip ? e($monthNames[(int)$latestSlip['period_month']]) : '' ?>
            </div>
            <div style="font-size:24px; font-weight:700;"><?= $latestSlip ? formatRupiah((float)$latestSlip['net_salary']) : '-' ?></div>
        </div></div>
        <div class="card"><div class="card-body">
            <div class="text-muted" style="font-size:13px;">Slip gaji</div>
            <div style="font-size:24px; font-weight:700;">
                <?php if ($latestSlip): ?><a href="index.php?page=hr_payroll/my_payslip">Terbit</a><?php else: ?>Belum terbit<?php endif; ?>
            </div>
        </div></div>
    </div>

    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap:16px;">
        <div class="card">
            <div class="card-header"><h2 class="card-title">Presensi</h2></div>
            <div class="card-body">
                <div class="text-muted" style="font-size:13px; margin-bottom:10px;">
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
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="card-title">Pengajuan Terakhir</h2></div>
            <div class="card-body" style="padding:0;">
                <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Jenis</th><th>Tanggal</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php if (empty($recent)): ?>
                            <tr><td colspan="3" class="text-center" style="padding:20px; color:#64748b;">Belum ada pengajuan.</td></tr>
                        <?php else: ?>
                            <?php foreach ($recent as $r): ?>
                                <tr>
                                    <td><?= e(['cuti' => 'Cuti', 'izin' => 'Izin', 'lembur' => 'Lembur'][$r['request_type']] ?? $r['request_type']) ?></td>
                                    <td><?= formatDate($r['start_date']) ?></td>
                                    <td><?= statusBadge($r['status']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
