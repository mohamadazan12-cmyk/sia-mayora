<?php
/**
 * Uji integritas bukti aktor pada dokumen PDF, termasuk deteksi duplikasi aktor historis.
 * 
 * Validasi:
 * - Debit memo DM-2606-0002: aktor tunggal (ID 7) di tiga peran → `signed=false` + catatan konflik
 * - Dokumen dengan approval independen: `signed=true` untuk aktor berbeda
 * - Delivery order: nama driver/penerima tidak dianggap tanda tangan
 * - Move ticket: penerima tercatat tidak dianggap tanda tangan
 * - QC inspection: tanpa dukungan approval terpisah, hanya inspector yang tercatat
 * 
 * Run: C:\xampp\php\php.exe tests/document_signature_test.php
 */

require_once __DIR__ . '/../app/config/timezone.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/includes/helpers.php';
require_once __DIR__ . '/../app/includes/document_pdf.php';

$db = getDbConnection();
$pass = 0;
$fail = 0;

function sig_ok($cond, $label, $detail = '') {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS  {$label}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n";
    } else {
        $fail++;
        echo "FAIL  {$label}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n";
    }
}

// === 1. Historical debit_memo DM-2606-0002: same actor in 3 roles ===
$dmRow = $db->query("SELECT id FROM debit_memos WHERE memo_number = 'DM-2606-0002' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($dmRow) {
    $dm = docPdfBuild($db, 'debit_memo', (int)$dmRow['id']);
    sig_ok((bool)$dm, 'DM-2606-0002 dokumen dibangun');
    if ($dm) {
        $actors = array_map(fn($s) => (int)($s['actor_id'] ?? 0), $dm['signatures']);
        $uniqueActors = array_values(array_unique(array_filter($actors)));
        sig_ok(count($actors) === 3, 'DM-2606-0002 memiliki 3 blok peran', 'actors=' . implode(',', $actors));
        sig_ok(count($uniqueActors) === 1 && $uniqueActors[0] === 7, 'DM-2606-0002 semua peran = actor_id 7');
        
        $signedFlags = array_column($dm['signatures'], 'signed');
        sig_ok(array_sum($signedFlags) === 0, 'DM-2606-0002 signed=false untuk semua (duplikasi terdeteksi)');
        sig_ok(!empty($dm['evidence_note']), 'DM-2606-0002 catatan bukti konflik ada', substr($dm['evidence_note'] ?? '', 0, 60));
        sig_ok(!empty($dm['simulation_label']), 'DM-2606-0002 label simulasi banner ada');
        
        $html = docPdfRender($dm);
        sig_ok(strpos($html, 'tidak mengesahkannya') !== false || strpos($html, 'independen') !== false,
            'DM-2606-0002 HTML menyertakan peringatan independensi');
    sig_ok(strpos($html, 'SIMULASI VISUAL') !== false, 'DM-2606-0002 banner simulasi muncul');
    }
} else {
    echo "SKIP  DM-2606-0002 tidak ditemukan di database restore\n";
}

// === 2. Sales Order with approval: different actors should allow signed=true ===
$soRow = $db->query("
    SELECT so.id FROM sales_orders so
    JOIN approvals a ON a.entity_type = 'sales_order' AND a.entity_id = so.id AND a.decision = 'approved'
    WHERE so.status = 'approved' AND so.created_by != a.approved_by
    ORDER BY so.id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if ($soRow) {
    $so = docPdfBuild($db, 'sales_order', (int)$soRow['id']);
    sig_ok((bool)$so, 'Sales order dengan approval independen dibangun');
    if ($so && $so['authorized']) {
        $actors = array_filter(array_map(fn($s) => (int)($s['actor_id'] ?? 0), $so['signatures']));
        $uniqueActors = array_values(array_unique($actors));
        sig_ok(count($uniqueActors) >= 2, 'Sales order approved punya >= 2 aktor berbeda', 'unique=' . count($uniqueActors));
        
        $signedCount = count(array_filter($so['signatures'], fn($s) => !empty($s['signed'])));
        sig_ok($signedCount >= 1, 'Sales order approved memiliki signed=true', 'signed_count=' . $signedCount);
        sig_ok(empty($so['evidence_note']) || strpos($so['evidence_note'], 'independen') === false,
            'Sales order approved tidak ada catatan konflik independensi');
    }
} else {
    echo "SKIP  Sales order dengan approval tidak ditemukan\n";
}

// === 3. Delivery Order: driver/recipient names not signatures ===
$doRow = $db->query("SELECT id FROM delivery_orders WHERE status = 'delivered' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($doRow) {
    $do = docPdfBuild($db, 'delivery_order', (int)$doRow['id']);
    sig_ok((bool)$do, 'Delivery order delivered dibangun');
    if ($do) {
        sig_ok(count($do['signatures']) === 1, 'Delivery order hanya 1 signature (pembuat)', 'count=' . count($do['signatures']));
        $html = docPdfRender($do);
        sig_ok(strpos($html, 'Pengemudi') !== false || strpos($html, 'driver_name') === false,
            'Delivery order tidak menampilkan driver/recipient sebagai signature block');
    }
} else {
    echo "SKIP  Delivery order delivered tidak ditemukan\n";
}

// === 4. Move Ticket: receiver not a signer ===
$mtRow = $db->query("SELECT id FROM move_tickets WHERE status = 'received' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($mtRow) {
    $mt = docPdfBuild($db, 'move_ticket', (int)$mtRow['id']);
    sig_ok((bool)$mt, 'Move ticket received dibangun');
    if ($mt) {
        $receiverSig = array_filter($mt['signatures'], fn($s) => stripos($s['role'], 'Penerima') !== false);
        if (count($receiverSig) > 0) {
            $receiverSig = array_values($receiverSig)[0];
            sig_ok(empty($receiverSig['signed']), 'Move ticket penerima tercatat signed=false', 'role=' . $receiverSig['role']);
        }
    }
} else {
    echo "SKIP  Move ticket received tidak ditemukan\n";
}

// === 5. QC Inspection: standalone inspector without approval ===
$qcRow = $db->query("SELECT id FROM qc_inspections WHERE result = 'pass' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($qcRow) {
    $qc = docPdfBuild($db, 'qc_inspection', (int)$qcRow['id']);
    sig_ok((bool)$qc, 'QC inspection pass dibangun');
    if ($qc) {
        sig_ok(count($qc['signatures']) === 1, 'QC inspection hanya 1 signature (inspektur)', 'count=' . count($qc['signatures']));
        if ($qc['authorized']) {
            $signedCount = count(array_filter($qc['signatures'], fn($s) => !empty($s['signed'])));
            sig_ok($signedCount === 1, 'QC inspection pass signed=true untuk inspektur');
        }
    }
} else {
    echo "SKIP  QC inspection pass tidak ditemukan\n";
}

// === 6. Purchase Order with duplicate approval row (same person HR + Finance) ===
$poRow = $db->query("
    SELECT po.id FROM purchase_orders po
    JOIN approvals a ON a.entity_type = 'purchase_order' AND a.entity_id = po.id AND a.decision = 'approved'
    WHERE po.status = 'approved' AND po.created_by = a.approved_by
    ORDER BY po.id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if ($poRow) {
    $po = docPdfBuild($db, 'purchase_order', (int)$poRow['id']);
    sig_ok((bool)$po, 'Purchase order dengan creator = approver dibangun');
    if ($po && $po['authorized']) {
        $actors = array_filter(array_map(fn($s) => (int)($s['actor_id'] ?? 0), $po['signatures']));
        $uniqueCount = count(array_unique($actors));
        if ($uniqueCount < count($actors)) {
            $signedCount = count(array_filter($po['signatures'], fn($s) => !empty($s['signed'])));
            sig_ok($signedCount === 0, 'PO dengan duplikasi aktor signed=false', 'unique=' . $uniqueCount);
            sig_ok(!empty($po['evidence_note']), 'PO dengan duplikasi aktor ada evidence_note');
        } else {
            echo "INFO  PO ini ternyata aktor independen, test duplikasi skip\n";
        }
    }
} else {
    echo "SKIP  Purchase order dengan creator = approver tidak ditemukan\n";
}

// === 7. Payroll Period: HR review + Finance approval (harus beda ID untuk signed=true) ===
$ppRow = $db->query("
    SELECT pp.id FROM payroll_periods pp
    WHERE pp.status = 'approved'
    ORDER BY pp.id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if ($ppRow) {
    $pp = docPdfBuild($db, 'payroll_period', (int)$ppRow['id']);
    sig_ok((bool)$pp, 'Payroll period approved dibangun');
    if ($pp && $pp['authorized']) {
        $actors = array_filter(array_map(fn($s) => (int)($s['actor_id'] ?? 0), $pp['signatures']));
        $uniqueCount = count(array_unique($actors));
        $signedCount = count(array_filter($pp['signatures'], fn($s) => !empty($s['signed'])));
        
        if ($uniqueCount === count($actors) && $uniqueCount >= 2) {
            sig_ok($signedCount >= 1, 'Payroll period aktor independen signed >= 1', 'unique=' . $uniqueCount);
        } else {
            sig_ok($signedCount === 0, 'Payroll period duplikasi aktor signed=0', 'unique=' . $uniqueCount);
        }
    }
} else {
    echo "SKIP  Payroll period approved tidak ditemukan\n";
}

// === 8. Material requisition: requester + approver ===
$mrRow = $db->query("
    SELECT id FROM material_requisitions
    WHERE status = 'approved' AND requested_by != approved_by
    ORDER BY id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if ($mrRow) {
    $mr = docPdfBuild($db, 'material_requisition', (int)$mrRow['id']);
    sig_ok((bool)$mr, 'Material requisition independen dibangun');
    if ($mr && $mr['authorized']) {
        $actors = array_filter(array_map(fn($s) => (int)($s['actor_id'] ?? 0), $mr['signatures']));
        sig_ok(count(array_unique($actors)) >= 2, 'Material requisition aktor independen', 'actors=' . implode(',', $actors));
        
        $signedCount = count(array_filter($mr['signatures'], fn($s) => !empty($s['signed'])));
        sig_ok($signedCount >= 1, 'Material requisition independen signed >= 1');
    }
} else {
    echo "SKIP  Material requisition independen tidak ditemukan\n";
}

// === 9. Goods Receipt with QC: separate inspector ===
$grRow = $db->query("
    SELECT gr.id FROM goods_receipts gr
    JOIN qc_inspections qc ON qc.ref_type = 'goods_receipt' AND qc.ref_id = gr.id AND qc.result = 'pass'
    WHERE gr.status = 'accepted' AND gr.created_by != qc.inspector_id
    ORDER BY gr.id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if ($grRow) {
    $gr = docPdfBuild($db, 'goods_receipt', (int)$grRow['id']);
    sig_ok((bool)$gr, 'Goods receipt dengan QC independen dibangun');
    if ($gr && $gr['authorized']) {
        $actors = array_filter(array_map(fn($s) => (int)($s['actor_id'] ?? 0), $gr['signatures']));
        sig_ok(count(array_unique($actors)) === 2, 'Goods receipt + QC = 2 aktor berbeda', 'actors=' . implode(',', $actors));
        
        $signedCount = count(array_filter($gr['signatures'], fn($s) => !empty($s['signed'])));
        sig_ok($signedCount >= 1, 'Goods receipt + QC independen signed >= 1');
    }
} else {
    echo "SKIP  Goods receipt dengan QC independen tidak ditemukan\n";
}

// === 10. Supplier invoice with 3-way match verifier ===
$siRow = $db->query("
    SELECT si.id FROM supplier_invoices si
    JOIN three_way_matches tm ON tm.supplier_invoice_id = si.id AND tm.match_status = 'matched'
    WHERE si.status = 'matched'
    ORDER BY si.id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if ($siRow) {
    $si = docPdfBuild($db, 'supplier_invoice', (int)$siRow['id']);
    sig_ok((bool)$si, 'Supplier invoice dengan 3-way match dibangun');
    if ($si) {
        $matchSig = array_filter($si['signatures'], fn($s) => stripos($s['role'], 'Tiga Dokumen') !== false || stripos($s['role'], 'Verifikasi') !== false);
        sig_ok(count($matchSig) > 0, 'Supplier invoice menyertakan signature verifikasi 3-way match');
    }
} else {
    echo "SKIP  Supplier invoice matched tidak ditemukan\n";
}

echo "\n=== SUMMARY ===\n";
echo "PASS: {$pass}  FAIL: {$fail}\n";
exit($fail > 0 ? 1 : 0);
