<?php
/**
 * Layanan Karyawan: Slip Gaji Saya
 * Hanya menampilkan slip milik sendiri dari periode yang sudah disetujui.
 */

$pageTitle = 'Slip Gaji Saya';
$breadcrumbCategory = 'Layanan Saya';

$db = getDbConnection();
$user = currentUser();
require_once __DIR__ . '/../../includes/document_pdf.php';
$myEmpId = currentEmployeeId();

if (!$myEmpId) {
    include __DIR__ . '/../../includes/header.php';
    echo '<div class="alert alert-danger" style="margin:20px;">Akun Anda belum terhubung dengan data karyawan. Hubungi Bagian Umum/IT atau HRD.</div>';
    include __DIR__ . '/../../includes/footer.php';
    exit;
}

$monthNames = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

// Daftar slip milik sendiri (hanya periode yang sudah disetujui)
$stmt = $db->prepare("
    SELECT ps.id, ps.slip_number, ps.generated_at, ps.payroll_record_id,
           pp.period_code, pp.period_month, pp.period_year
    FROM payslips ps
    JOIN payroll_periods pp ON ps.payroll_period_id = pp.id
    WHERE ps.employee_id = :eid AND pp.status IN ('approved', 'transferred', 'closed')
    ORDER BY pp.period_year DESC, pp.period_month DESC
");
$stmt->execute([':eid' => $myEmpId]);
$slips = $stmt->fetchAll();

$selectedSlipId = (int)($_GET['slip_id'] ?? 0);
$slip = null;
foreach ($slips as $s) {
    if ((int)$s['id'] === $selectedSlipId) {
        $slip = $s;
        break;
    }
}
if (!$slip && !empty($slips)) {
    $slip = $slips[0];
}

$emp = null;
$record = null;
$earnings = [];
$deductions = [];

if ($slip) {
    $stmt = $db->prepare("
        SELECT e.code, e.full_name, e.bank_name, e.bank_account, d.name AS department_name, p.name AS position_name
        FROM employees e
        JOIN departments d ON e.department_id = d.id
        JOIN positions p ON e.position_id = p.id
        WHERE e.id = :eid
    ");
    $stmt->execute([':eid' => $myEmpId]);
    $emp = $stmt->fetch();

    $stmt = $db->prepare("SELECT * FROM payroll_records WHERE id = :rid AND employee_id = :eid");
    $stmt->execute([':rid' => $slip['payroll_record_id'], ':eid' => $myEmpId]);
    $record = $stmt->fetch();

    if ($record) {
        $stmt = $db->prepare("
            SELECT prc.component_type, prc.amount, prc.notes, pc.name
            FROM payroll_record_components prc
            JOIN payroll_components pc ON prc.payroll_component_id = pc.id
            WHERE prc.payroll_record_id = :rid
            ORDER BY pc.sort_order ASC, pc.id ASC
        ");
        $stmt->execute([':rid' => $record['id']]);
        foreach ($stmt->fetchAll() as $c) {
            if ($c['component_type'] === 'penghasilan') {
                $earnings[] = $c;
            } else {
                $deductions[] = $c;
            }
        }
    }
}

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Slip Gaji Saya</h1>
        <div class="page-subtitle">Layanan Saya &bull; Slip tampil setelah gaji periode disetujui dan diterbitkan</div>
    </div>
</div>

<?php if (empty($slips)): ?>
    <div class="card">
        <div class="card-body text-center" style="padding:40px; color:#64748b;">
            Belum ada slip gaji yang diterbitkan untuk Anda.
        </div>
    </div>
<?php elseif ($slip && $record && $emp): ?>
    <div class="card mb-4 no-print">
        <div class="card-body" style="display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap;">
            <form method="GET" action="index.php" style="flex:1; min-width:220px;">
                <input type="hidden" name="page" value="hr_payroll/my_payslip">
                <label style="font-size:12px;">Periode</label>
                <select name="slip_id" onchange="this.form.submit()">
                    <?php foreach ($slips as $s): ?>
                        <option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === (int)$slip['id'] ? 'selected' : '' ?>>
                            <?= e($monthNames[(int)$s['period_month']] . ' ' . $s['period_year']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?= docPdfButton('payslip', (int)$slip['id'], 'Cetak Slip A4', 'btn btn-primary') ?>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div style="font-weight:700; font-size:16px;">SLIP GAJI - <?= e($emp['full_name']) ?> (<?= e($emp['code']) ?>)</div>
            <div class="text-muted" style="font-size:13px; margin-bottom:4px;">
                <?= e($emp['position_name']) ?> &bull; <?= e($emp['department_name']) ?>
            </div>
            <div class="text-muted" style="font-size:12px; margin-bottom:12px;">
                No. Slip <?= e($slip['slip_number']) ?> &bull; Periode <?= e($monthNames[(int)$slip['period_month']] . ' ' . $slip['period_year']) ?>
                <?php if ($emp['bank_name']): ?> &bull; <?= e($emp['bank_name']) ?> <?= e($emp['bank_account'] ?? '') ?><?php endif; ?>
            </div>
            <div style="display:flex; flex-wrap:wrap; gap:12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px 12px; font-size:11.5px; color:#334155; margin-bottom:16px;">
                <span>Hadir: <strong><?= (int)($record['days_present'] ?? 0) ?> hr</strong></span>
                <span>Terlambat: <strong><?= (int)($record['days_late'] ?? 0) ?> hr</strong></span>
                <span>Sakit: <strong><?= (int)($record['days_sick'] ?? 0) ?> hr</strong></span>
                <span>Cuti Berbayar: <strong><?= (int)($record['days_leave_paid'] ?? 0) ?> hr</strong></span>
                <span>Cuti Tdk Berbayar: <strong><?= (int)($record['days_leave_unpaid'] ?? 0) ?> hr</strong></span>
                <span>Alpha: <strong><?= (int)($record['days_alpha'] ?? 0) ?> hr</strong></span>
                <span>Lembur: <strong><?= (float)($record['approved_overtime_hours'] ?? 0) ?> jam</strong></span>
            </div>

            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:20px;">
                <div style="min-width:0;">
                    <div style="font-weight:700; margin-bottom:6px;">Penerimaan</div>
                    <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th>Komponen</th><th class="text-right">Jumlah (Rp)</th></tr></thead>
                        <tbody>
                            <?php foreach ($earnings as $c): ?>
                                <tr><td><?= e($c['name']) ?></td><td class="text-right"><?= formatRupiah((float)$c['amount']) ?></td></tr>
                            <?php endforeach; ?>
                            <tr style="font-weight:700;"><td>Gaji Bruto</td><td class="text-right"><?= formatRupiah((float)$record['total_earnings']) ?></td></tr>
                        </tbody>
                    </table>
                    </div>
                </div>
                <div style="min-width:0;">
                    <div style="font-weight:700; margin-bottom:6px;">Potongan</div>
                    <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th>Komponen</th><th class="text-right">Jumlah (Rp)</th></tr></thead>
                        <tbody>
                            <?php foreach ($deductions as $c): ?>
                                <tr><td><?= e($c['name']) ?></td><td class="text-right"><?= formatRupiah((float)$c['amount']) ?></td></tr>
                            <?php endforeach; ?>
                            <tr style="font-weight:700;"><td>Total Potongan</td><td class="text-right"><?= formatRupiah((float)$record['total_deductions']) ?></td></tr>
                            <tr style="font-weight:700; color:#16a34a;"><td>Gaji Bersih</td><td class="text-right"><?= formatRupiah((float)$record['net_salary']) ?></td></tr>
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php else: ?>
    <div class="alert alert-danger">Data slip tidak ditemukan.</div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
