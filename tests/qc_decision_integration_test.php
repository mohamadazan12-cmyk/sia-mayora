<?php
/**
 * Integrasi Keputusan QC -> Output Produksi, Batch, Stok, dan Notifikasi.
 * Berjalan di dalam transaksi database lalu ROLLBACK, sehingga tidak mengubah data
 * maupun saldo stok historis.
 *
 * Jalankan: C:\xampp\php\php.exe tests/qc_decision_integration_test.php
 */

require_once __DIR__ . '/../app/config/timezone.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/includes/helpers.php';
require_once __DIR__ . '/../app/services/inventory_service.php';
require_once __DIR__ . '/../app/services/qc_service.php';

$db = getDbConnection();
$pass = 0;
$fail = 0;
$results = [];

function ok($cond, $label, $detail = '') {
    global $pass, $fail, $results;
    if ($cond) {
        $pass++;
        $results[] = "PASS  {$label}" . ($detail !== '' ? "  [{$detail}]" : '');
    } else {
        $fail++;
        $results[] = "FAIL  {$label}" . ($detail !== '' ? "  [{$detail}]" : '');
    }
}

// Petugas QC demo
$qcUser = $db->query("
    SELECT u.* FROM users u JOIN roles r ON u.role_id = r.id
    WHERE r.role_code = 'qc' ORDER BY u.id LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if (!$qcUser) {
    fwrite(STDERR, "User QC tidak ditemukan.\n");
    exit(1);
}

// QC pending yang sudah tertaut ke Realisasi Produksi
$qc = $db->query("
    SELECT qc.*, po.id AS out_id, po.qty_good, po.warehouse_id, po.status AS out_status, po.batch_number
    FROM qc_inspections qc
    JOIN production_outputs po ON po.qc_inspection_id = qc.id
    WHERE qc.ref_type = 'production' AND qc.result = 'pending'
    ORDER BY qc.id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

if (!$qc) {
    fwrite(STDERR, "Tidak ada QC pending dengan realisasi produksi untuk diuji.\n");
    exit(1);
}

$pdoId = (int)$qc['ref_id'];
$itemId = (int)$db->query("SELECT product_item_id FROM production_orders WHERE id = {$pdoId}")->fetchColumn();
$stockSql = "SELECT COALESCE(qty_available, 0) FROM stock_balances WHERE item_id = :iid AND warehouse_id = :wid";
$getStock = function () use ($db, $stockSql, $itemId, $qc) {
    $st = $db->prepare($stockSql);
    $st->execute([':iid' => $itemId, ':wid' => (int)$qc['warehouse_id']]);
    return (float)$st->fetchColumn();
};
$getOrder = function () use ($db, $pdoId) {
    return $db->query("SELECT actual_qty, status FROM production_orders WHERE id = {$pdoId}")->fetch(PDO::FETCH_ASSOC);
};
$getOutput = function () use ($db, $qc) {
    return $db->query("SELECT status, qc_inspection_id FROM production_outputs WHERE id = " . (int)$qc['out_id'])->fetch(PDO::FETCH_ASSOC);
};

$beforeStock = $getStock();
$beforeOrder = $getOrder();
$beforeOutput = $getOutput();
$beforeNotif = (int)$db->query("SELECT COUNT(*) FROM notifications WHERE ref_type IN ('qc_release','production_hpp') AND ref_id IN (" . (int)$qc['id'] . "," . $pdoId . ")")->fetchColumn();

// ---------- Skenario 1: PASS di dalam transaksi ----------
$db->beginTransaction();
try {
    $db->prepare("UPDATE qc_inspections SET result = 'pass', findings = 'Uji integrasi otomatis', updated_at = NOW() WHERE id = :id")
       ->execute([':id' => $qc['id']]);

    applyQcDecisionToProduction($db, (int)$qc['id'], 'pass', 'Uji integrasi otomatis', $qcUser);

    $afterStock = $getStock();
    $afterOrder = $getOrder();
    $afterOutput = $getOutput();
    $qtyGood = (float)$qc['qty_good'];

    ok($afterOutput['status'] === 'passed', 'Output produksi berubah menjadi passed', 'status=' . $afterOutput['status']);
    ok(abs(($afterStock - $beforeStock) - $qtyGood) < 0.001, 'Stok barang jadi bertambah sebesar qty_good', "delta=" . ($afterStock - $beforeStock) . " qty_good={$qtyGood}");
    ok(abs(($afterOrder['actual_qty'] - $beforeOrder['actual_qty']) - $qtyGood) < 0.001, 'actual_qty SPK bertambah tepat sekali', "delta=" . ($afterOrder['actual_qty'] - $beforeOrder['actual_qty']));

    $afterNotif = (int)$db->query("SELECT COUNT(*) FROM notifications WHERE ref_type IN ('qc_release','production_hpp') AND ref_id IN (" . (int)$qc['id'] . "," . $pdoId . ")")->fetchColumn();
    ok($afterNotif > $beforeNotif, 'Notifikasi rilis QC & HPP terkirim', "before={$beforeNotif} after={$afterNotif}");

    // Idempotensi: panggil ulang, tidak boleh menambah stok dua kali
    applyQcDecisionToProduction($db, (int)$qc['id'], 'pass', 'Uji integrasi otomatis', $qcUser);
    $afterStock2 = $getStock();
    $afterOrder2 = $getOrder();
    ok(abs($afterStock2 - $afterStock) < 0.001, 'Panggilan ulang tidak menggandakan stok', 'stock2=' . $afterStock2);
    ok(abs($afterOrder2['actual_qty'] - $afterOrder['actual_qty']) < 0.001, 'Panggilan ulang tidak menggandakan actual_qty');
} finally {
    $db->rollBack();
}

$restoredStock = $getStock();
$restoredOrder = $getOrder();
$restoredOutput = $getOutput();
ok(abs($restoredStock - $beforeStock) < 0.001, 'Rollback mengembalikan saldo stok', "stock={$restoredStock}");
ok(abs($restoredOrder['actual_qty'] - $beforeOrder['actual_qty']) < 0.001, 'Rollback mengembalikan actual_qty SPK');
ok($restoredOutput['status'] === $beforeOutput['status'], 'Rollback mengembalikan status output');

// ---------- Skenario 2: auto-link output pending yang belum tertaut ----------
$db->beginTransaction();
try {
    $db->prepare("UPDATE production_outputs SET qc_inspection_id = NULL WHERE id = :id")->execute([':id' => $qc['out_id']]);
    $resolved = resolveQcDecisionOutput($db, (int)$qc['id'], $pdoId);
    ok($resolved !== null && (int)$resolved['id'] === (int)$qc['out_id'], 'Output pending_qc tertaut otomatis saat keputusan QC dibuat');
    $chk = $db->query("SELECT qc_inspection_id FROM production_outputs WHERE id = " . (int)$qc['out_id'])->fetchColumn();
    ok((int)$chk === (int)$qc['id'], 'qc_inspection_id terisi pada output setelah auto-link');
} finally {
    $db->rollBack();
}

// ---------- Skenario 3: pending = tidak ada efek ----------
$db->beginTransaction();
try {
    $stockBeforePending = $getStock();
    applyQcDecisionToProduction($db, (int)$qc['id'], 'pending', 'masih menunggu', $qcUser);
    ok(abs($getStock() - $stockBeforePending) < 0.001, 'Keputusan pending tidak mengubah stok');
} finally {
    $db->rollBack();
}

// ---------- Skenario 4: keputusan tanpa realisasi produksi ditolak jelas ----------
$orphan = $db->query("
    SELECT qc.* FROM qc_inspections qc
    WHERE qc.result = 'pending' AND qc.ref_type = 'production'
      AND NOT EXISTS (SELECT 1 FROM production_outputs po WHERE po.qc_inspection_id = qc.id)
      AND NOT EXISTS (
          SELECT 1 FROM production_outputs po2
          WHERE po2.production_order_id = qc.ref_id AND po2.qc_inspection_id IS NULL AND po2.status = 'pending_qc'
      )
    ORDER BY qc.id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

if ($orphan) {
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE qc_inspections SET result = 'pass' WHERE id = :id")->execute([':id' => $orphan['id']]);
        $threw = false;
        try {
            applyQcDecisionToProduction($db, (int)$orphan['id'], 'pass', 'tanpa output', $qcUser);
        } catch (RuntimeException $e) {
            $threw = strpos($e->getMessage(), 'Realisasi Produksi') !== false;
        }
        ok($threw, 'Keputusan tanpa Realisasi Produksi ditolak dengan pesan jelas', 'qc=' . $orphan['inspection_number']);
    } finally {
        $db->rollBack();
    }
} else {
    $results[] = 'SKIP  Tidak ada QC pending tanpa realisasi produksi untuk skenario penolakan';
}

echo "=== QC DECISION INTEGRATION TEST ===\n";
foreach ($results as $line) {
    echo $line . "\n";
}
echo "\nPASS: {$pass}  FAIL: {$fail}\n";
exit($fail === 0 ? 0 : 1);
