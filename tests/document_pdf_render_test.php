<?php
/**
 * Uji mesin cetak dokumen A4: seluruh jenis dokumen dibangun dari data nyata
 * lalu diperiksa kelengkapan (nomor, tanggal, baris, tanda tangan).
 *
 * Jalankan: C:\xampp\php\php.exe tests/document_pdf_render_test.php
 */

require_once __DIR__ . '/../app/config/timezone.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/includes/helpers.php';
require_once __DIR__ . '/../app/includes/document_pdf.php';

$db = getDbConnection();
$pass = 0;
$fail = 0;
$skip = 0;

function t_ok($cond, $label, $detail = '') {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS  {$label}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n";
    } else {
        $fail++;
        echo "FAIL  {$label}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n";
    }
}

// Ambil satu ID contoh untuk setiap jenis dokumen
$sampleSource = [
    'sales_order'          => ['sales_orders', 'so_number'],
    'delivery_order'       => ['delivery_orders', 'do_number'],
    'sales_invoice'        => ['sales_invoices', 'invoice_number'],
    'customer_receipt'     => ['customer_receipts', 'receipt_number'],
    'credit_note'          => ['credit_notes', 'cn_number'],
    'purchase_requisition' => ['purchase_requisitions', 'pr_number'],
    'purchase_order'       => ['purchase_orders', 'po_number'],
    'goods_receipt'        => ['goods_receipts', 'gr_number'],
    'supplier_invoice'     => ['supplier_invoices', 'invoice_number'],
    'supplier_payment'     => ['supplier_payments', 'payment_number'],
    'debit_memo'           => ['debit_memos', 'memo_number'],
    'production_order'     => ['production_orders', 'po_number'],
    'material_requisition' => ['material_requisitions', 'requisition_number'],
    'material_issue'       => ['material_issues', 'issue_number'],
    'production_output'    => ['production_outputs', 'batch_number'],
    'move_ticket'          => ['move_tickets', 'ticket_number'],
    'qc_inspection'        => ['qc_inspections', 'inspection_number'],
    'production_hpp'       => ['production_orders', 'po_number'],
    'leave_overtime'       => ['leave_overtime_requests', 'request_number'],
    'payroll_period'       => ['payroll_periods', 'period_code'],
    'payroll_record'       => ['payroll_records', 'id'],
    'payslip'              => ['payslips', 'slip_number'],
    'employee_mutation'    => ['employee_mutations', 'id'],
    'employee_termination' => ['employee_terminations', 'letter_number'],
];

$types = docPdfTypes();
$covered = array_keys($sampleSource);
$missingTypes = array_diff(array_keys($types), $covered);
t_ok(empty($missingTypes), 'Semua jenis dokumen di registry punya uji cetak', implode(', ', $missingTypes));

// Jenis dokumen yang butuh baris rincian: pilih ID yang benar-benar punya item
$preferWithItems = [
    'sales_order'          => "SELECT so.id FROM sales_orders so JOIN sales_order_items x ON x.sales_order_id = so.id ORDER BY so.id DESC LIMIT 1",
    'sales_invoice'        => "SELECT si.id FROM sales_invoices si JOIN sales_invoice_items x ON x.sales_invoice_id = si.id ORDER BY si.id DESC LIMIT 1",
    'customer_receipt'     => "SELECT cr.id FROM customer_receipts cr JOIN customer_receipt_allocations x ON x.customer_receipt_id = cr.id ORDER BY cr.id DESC LIMIT 1",
    'purchase_requisition' => "SELECT pr.id FROM purchase_requisitions pr JOIN purchase_requisition_items x ON x.purchase_requisition_id = pr.id ORDER BY pr.id DESC LIMIT 1",
    'purchase_order'       => "SELECT po.id FROM purchase_orders po JOIN purchase_order_items x ON x.purchase_order_id = po.id ORDER BY po.id DESC LIMIT 1",
    'goods_receipt'        => "SELECT gr.id FROM goods_receipts gr JOIN goods_receipt_items x ON x.goods_receipt_id = gr.id ORDER BY gr.id DESC LIMIT 1",
    'supplier_payment'     => "SELECT sp.id FROM supplier_payments sp JOIN supplier_payment_allocations x ON x.supplier_payment_id = sp.id ORDER BY sp.id DESC LIMIT 1",
    'production_order'     => "SELECT pdo.id FROM production_orders pdo JOIN production_materials x ON x.production_order_id = pdo.id ORDER BY pdo.id DESC LIMIT 1",
    'material_issue'       => "SELECT mi.id FROM material_issues mi JOIN material_issue_items x ON x.material_issue_id = mi.id ORDER BY mi.id DESC LIMIT 1",
];

foreach ($sampleSource as $type => $src) {
    list($table, $col) = $src;
    $id = null;
    try {
        if (isset($preferWithItems[$type])) {
            $id = $db->query($preferWithItems[$type])->fetchColumn();
        }
        if (!$id) {
            $id = $db->query("SELECT id FROM `{$table}` ORDER BY id DESC LIMIT 1")->fetchColumn();
        }
    } catch (Throwable $e) {
        t_ok(false, "Data contoh {$type}", 'query gagal: ' . $e->getMessage());
        continue;
    }
    if (!$id) {
        $skip++;
        echo "SKIP  {$type}: tabel {$table} belum memiliki data\n";
        continue;
    }

    try {
        $doc = docPdfBuild($db, $type, (int)$id);
    } catch (Throwable $e) {
        t_ok(false, "Build dokumen {$type}", get_class($e) . ': ' . $e->getMessage());
        continue;
    }
    if (!$doc) {
        t_ok(false, "Build dokumen {$type}", 'mengembalikan null untuk id=' . $id);
        continue;
    }

    $html = docPdfRender($doc, 'index.php?page=dashboard');
    $hasNumber = !empty($doc['number']) && $doc['number'] !== '-';
    $hasTitle = !empty($doc['title']);
    $hasMeta = count($doc['meta']) > 0;
    $hasSig = count($doc['signatures']) >= 1;
    $renderOk = strlen($html) > 4000
        && strpos($html, '@page { size: A4') !== false
        && strpos($html, 'PT MAYORA INDAH Tbk.') !== false
        && strpos($html, 'name="viewport"') !== false
        && substr_count($html, '<table') >= 2;

    $sigNames = array_map(function ($s) { return $s['role'] . '=' . $s['name']; }, $doc['signatures']);
    t_ok(
        $hasNumber && $hasTitle && $hasMeta && $hasSig && $renderOk,
        "Render A4 {$type}",
        ($hasNumber ? 'no=' . $doc['number'] : 'TANPA NOMOR')
        . ' rows=' . count($doc['rows'])
        . ' sig=' . count($doc['signatures'])
        . ' ' . ($doc['authorized'] ? 'OTORITATIF' : 'DRAF')
    );
    if (isset($preferWithItems[$type])) {
        t_ok(count($doc['rows']) > 0, "Dokumen {$type} memiliki baris rincian", 'rows=' . count($doc['rows']));
    }

    // Dokumen belum otoritatif harus memuat watermark DRAF
    if (!$doc['authorized']) {
        t_ok(strpos($html, 'class="watermark"') !== false, "Watermark DRAF pada {$type}");
    }
    // Label simulasi visual harus muncul untuk dokumen otoritatif dengan signed > 0
    $hasSimLabel = strpos($html, 'SIMULASI VISUAL — BUKAN TANDA TANGAN') !== false;
    $signedCount = 0;
    foreach ($doc['signatures'] as $s) { if (!empty($s['signed'])) $signedCount++; }
    t_ok($hasSimLabel === ($signedCount > 0), "Label simulasi visual konsisten pada {$type}", 'signed=' . $signedCount);
    t_ok(strpos($html, 'Tanda Tangan Demo') === false, "String lama 'Tanda Tangan Demo' tidak muncul pada {$type}");
}

// XSS: nilai berbahaya harus ter-escape
$fake = [
    'type' => 'test', 'title' => 'JUDUL <script>alert(1)</script>', 'subtitle' => 'sub',
    'number' => 'X-1"><script>alert(2)</script>', 'date' => date('Y-m-d'), 'status' => 'approved',
    'meta' => [['label' => 'Uji', 'value' => '<img src=x onerror=alert(3)>']],
    'columns' => [['label' => 'A']],
    'rows' => [['<b>cell</b>']],
    'totals' => [['label' => 'T', 'value' => '<script>x</script>', 'strong' => true]],
    'notes' => '<script>y</script>', 'signatures' => [], 'extra_sections' => [], 'authorized' => true,
];
$html = docPdfRender($fake);
t_ok(
    strpos($html, '<script>alert(1)') === false
    && strpos($html, '<script>alert(2)') === false
    && strpos($html, '<img src=x onerror=alert(3)>') === false
    && strpos($html, '<b>cell</b>') === false
    && strpos($html, '&lt;script&gt;') !== false,
    'Escape HTML pada judul/nomor/meta/nilai'
);

// Status otoritatif DRAF
t_ok(docPdfIsAuthorized('draft') === false, 'Status draft tidak otoritatif');
t_ok(docPdfIsAuthorized('approved') === true, 'Status approved otoritatif');
t_ok(docPdfIsAuthorized('') === false, 'Status kosong tidak otoritatif');

echo "\nPASS: {$pass}  FAIL: {$fail}  SKIP: {$skip}\n";
exit($fail === 0 ? 0 : 1);
