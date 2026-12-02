<?php
/**
 * Read-Only Audit Data Historis & Dummy Data Siklus Penerimaan/Penjualan (Bagian N)
 */
require_once __DIR__ . '/../app/config/database.php';
$pdo = getDbConnection();

echo "=== AUDIT DATA HISTORIS SIKLUS PENERIMAAN/PENJUALAN ===\n\n";

// 1. DO tanpa detail item
$q1 = $pdo->query("
    SELECT do.id, do.do_number, do.status, do.do_date, do.sales_order_id, so.so_number, c.name AS customer_name
    FROM delivery_orders do
    LEFT JOIN delivery_order_items doi ON doi.delivery_order_id = do.id
    LEFT JOIN sales_orders so ON do.sales_order_id = so.id
    LEFT JOIN customers c ON so.customer_id = c.id
    GROUP BY do.id
    HAVING COUNT(doi.id) = 0
    ORDER BY do.id DESC
")->fetchAll(PDO::FETCH_ASSOC);
echo "1. DO tanpa detail item: " . count($q1) . "\n";
foreach (array_slice($q1, 0, 15) as $r) {
    echo "   - ID={$r['id']} | {$r['do_number']} | status={$r['status']} | date={$r['do_date']} | SO={$r['so_number']} | {$r['customer_name']}\n";
}

// 2. DO dengan pelanggan berbeda dari SO (cek via sales_invoices atau recipient_name vs so.customer_id)
$q2 = $pdo->query("
    SELECT do.id AS do_id, do.do_number, do.recipient_name,
           so.id AS so_id, so.so_number, c_so.name AS so_cust,
           si.id AS inv_id, si.invoice_number, c_inv.name AS inv_cust,
           do.status AS do_status, so.status AS so_status
    FROM delivery_orders do
    JOIN sales_orders so ON do.sales_order_id = so.id
    LEFT JOIN customers c_so ON so.customer_id = c_so.id
    LEFT JOIN sales_invoices si ON si.delivery_order_id = do.id
    LEFT JOIN customers c_inv ON si.customer_id = c_inv.id
    WHERE (si.customer_id IS NOT NULL AND si.customer_id != so.customer_id)
       OR (do.recipient_name IS NOT NULL AND do.recipient_name != '' AND c_so.name IS NOT NULL AND do.recipient_name != c_so.name AND do.recipient_name NOT LIKE CONCAT('%', SUBSTRING_INDEX(c_so.name, ' ', 2), '%'))
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n2. DO dengan pelanggan/penerima berbeda dari SO: " . count($q2) . "\n";
foreach (array_slice($q2, 0, 15) as $r) {
    echo "   - DO #{$r['do_id']} {$r['do_number']} ({$r['do_status']}, recipient='{$r['recipient_name']}') vs SO #{$r['so_id']} {$r['so_number']} ({$r['so_status']}, cust='{$r['so_cust']}') | INV={$r['invoice_number']} ({$r['inv_cust']})\n";
}

// 3. DO dari SO yang belum disetujui
$q3 = $pdo->query("
    SELECT do.id AS do_id, do.do_number, do.status AS do_status, so.id AS so_id, so.so_number, so.status AS so_status, c.name AS cust_name
    FROM delivery_orders do
    JOIN sales_orders so ON do.sales_order_id = so.id
    LEFT JOIN customers c ON so.customer_id = c.id
    WHERE so.status IN ('draft', 'pending_approval', 'pending_credit_override', 'cancelled', 'rejected')
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n3. DO dari SO yang belum disetujui/ditolak: " . count($q3) . "\n";
foreach ($q3 as $r) {
    echo "   - DO #{$r['do_id']} {$r['do_number']} ({$r['do_status']}) <- SO #{$r['so_id']} {$r['so_number']} ({$r['so_status']}) | {$r['cust_name']}\n";
}

// 4. Transaksi aktual yang bertanggal masa depan (> CURDATE())
$checks4 = [
    'sales_orders'     => "SELECT id, so_number AS num, so_date AS dt, status FROM sales_orders WHERE so_date > CURDATE()",
    'delivery_orders'  => "SELECT id, do_number AS num, do_date AS dt, status FROM delivery_orders WHERE do_date > CURDATE() AND status IN ('shipped','delivered')",
    'sales_invoices'   => "SELECT id, invoice_number AS num, invoice_date AS dt, status FROM sales_invoices WHERE invoice_date > CURDATE()",
    'customer_receipts'=> "SELECT id, receipt_number AS num, receipt_date AS dt, status FROM customer_receipts WHERE receipt_date > CURDATE()",
    'customer_returns' => "SELECT id, return_number AS num, return_date AS dt, status FROM customer_returns WHERE return_date > CURDATE()",
];
echo "\n4. Transaksi aktual bertanggal masa depan (> CURDATE()):\n";
foreach ($checks4 as $tbl => $sql) {
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    echo "   - {$tbl}: " . count($rows) . "\n";
    foreach (array_slice($rows, 0, 5) as $r) {
        echo "     * #{$r['id']} {$r['num']} | dt={$r['dt']} | {$r['status']}\n";
    }
}

// 5. Faktur dari DO kosong
$q5 = $pdo->query("
    SELECT si.id, si.invoice_number, si.delivery_order_id, do.do_number, si.total_amount, si.status
    FROM sales_invoices si
    JOIN delivery_orders do ON si.delivery_order_id = do.id
    LEFT JOIN delivery_order_items doi ON doi.delivery_order_id = do.id
    GROUP BY si.id
    HAVING COUNT(doi.id) = 0
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n5. Faktur dari DO kosong: " . count($q5) . "\n";
foreach (array_slice($q5, 0, 10) as $r) {
    echo "   - INV #{$r['id']} {$r['invoice_number']} | DO={$r['do_number']} | total={$r['total_amount']} | {$r['status']}\n";
}

// 6. Faktur lunas/dibayar sebelum tanggal terbit
$q6 = $pdo->query("
    SELECT si.id, si.invoice_number, si.invoice_date, MIN(cr.receipt_date) AS first_receipt_date
    FROM sales_invoices si
    JOIN customer_receipt_allocations cra ON cra.sales_invoice_id = si.id
    JOIN customer_receipts cr ON cr.id = cra.customer_receipt_id
    GROUP BY si.id
    HAVING first_receipt_date < si.invoice_date
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n6. Faktur dengan penerimaan kas sebelum tanggal terbit faktur: " . count($q6) . "\n";
foreach (array_slice($q6, 0, 10) as $r) {
    echo "   - INV #{$r['id']} {$r['invoice_number']} | inv_date={$r['invoice_date']} | receipt_date={$r['first_receipt_date']}\n";
}

// 7. Penerimaan kas transfer tanpa referensi bank
$q7 = $pdo->query("
    SELECT id, receipt_number, receipt_date, payment_method, bank_name, bank_ref, total_amount
    FROM customer_receipts
    WHERE payment_method = 'transfer' AND (COALESCE(TRIM(bank_name), '') = '' OR COALESCE(TRIM(bank_ref), '') = '')
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n7. Penerimaan kas transfer tanpa bank/referensi: " . count($q7) . "\n";
foreach (array_slice($q7, 0, 10) as $r) {
    echo "   - REC #{$r['id']} {$r['receipt_number']} | dt={$r['receipt_date']} | bank='{$r['bank_name']}' | ref='{$r['bank_ref']}' | amt={$r['total_amount']}\n";
}

// 8. Retur tanpa faktur asal
$q8 = $pdo->query("
    SELECT id, return_number, sales_invoice_id, return_date, total_amount, status
    FROM customer_returns
    WHERE sales_invoice_id IS NULL OR sales_invoice_id = 0
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n8. Retur tanpa faktur asal: " . count($q8) . "\n";
foreach (array_slice($q8, 0, 10) as $r) {
    echo "   - RET #{$r['id']} {$r['return_number']} | dt={$r['return_date']} | amt={$r['total_amount']} | {$r['status']}\n";
}

// 9. Harga retur tidak sesuai satuan / investigasi 12 unit Beng-Beng Dus 12x20 = Rp60.000
$q9 = $pdo->query("
    SELECT sr.id, sr.return_number, sr.sales_invoice_id, sr.total_amount, sr.status,
           sri.item_id, i.code, i.name, sri.qty, sri.unit_price, sri.subtotal,
           i.selling_price
    FROM customer_returns sr
    JOIN customer_return_items sri ON sri.customer_return_id = sr.id
    JOIN items i ON sri.item_id = i.id
    WHERE (i.selling_price > 0 AND ABS(sri.unit_price - i.selling_price) > (i.selling_price * 0.3))
       OR sr.total_amount = 60000
       OR i.name LIKE '%Beng%'
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n9. Retur dengan deviasi harga jual / Beng-Beng: " . count($q9) . "\n";
foreach (array_slice($q9, 0, 15) as $r) {
    echo "   - RET #{$r['id']} {$r['return_number']} | {$r['code']} {$r['name']} | qty={$r['qty']} | ret_price={$r['unit_price']} | item_sell={$r['selling_price']} | sub={$r['subtotal']}\n";
}

// 10. Kredit pelanggan vs piutang aktual
$q10 = $pdo->query("
    SELECT c.id, c.code, c.name, c.credit_limit, c.credit_used,
           COALESCE((SELECT SUM(si.balance) FROM sales_invoices si WHERE si.customer_id = c.id AND si.status NOT IN ('cancelled','draft')), 0) AS ar_outstanding,
           COALESCE((SELECT SUM(so.total_amount) FROM sales_orders so WHERE so.customer_id = c.id AND so.status IN ('approved','in_delivery','partial') AND NOT EXISTS (SELECT 1 FROM sales_invoices si2 WHERE si2.sales_order_id = so.id AND si2.status != 'cancelled')), 0) AS unbilled_so
    FROM customers c
    WHERE c.is_active = 1
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n10. Kredit pelanggan vs piutang + SO aktif belum ditagih:\n";
foreach ($q10 as $r) {
    $calcUsed = (float)$r['ar_outstanding'] + (float)$r['unbilled_so'];
    if ($calcUsed > 0 || (float)$r['credit_used'] > 0 || (float)$r['credit_limit'] > 0) {
        $mismatch = abs((float)$r['credit_used'] - $calcUsed) > 1 ? ' [MISMATCH]' : '';
        echo "   - {$r['code']} {$r['name']} | limit={$r['credit_limit']} | db_credit_used={$r['credit_used']} | AR={$r['ar_outstanding']} | SO_unbilled={$r['unbilled_so']} | calc_used={$calcUsed}{$mismatch}\n";
    }
}

// 11. Barang jadi berada di gudang bahan baku
$q11 = $pdo->query("
    SELECT sb.id, i.code, i.name, c.type AS item_type, w.id AS wh_id, w.code AS wh_code, w.name AS wh_name, w.type AS wh_type, sb.qty_available
    FROM stock_balances sb
    JOIN items i ON sb.item_id = i.id
    JOIN item_categories c ON i.category_id = c.id
    JOIN warehouses w ON sb.warehouse_id = w.id
    WHERE ((c.type = 'barang_jadi' AND w.type = 'bahan_baku')
       OR (c.type = 'bahan_baku' AND w.type = 'barang_jadi'))
      AND sb.qty_available > 0
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n11. Salah lokasi barang (Barang Jadi di Gudang Bahan Baku atau sebaliknya): " . count($q11) . "\n";
foreach ($q11 as $r) {
    echo "   - {$r['code']} {$r['name']} ({$r['item_type']}) @ {$r['wh_code']} {$r['wh_name']} ({$r['wh_type']}) | qty={$r['qty_available']}\n";
}

// 12. Lot dengan kategori atau prefix ganda/salah
$q12 = $pdo->query("
    SELECT pb.id, pb.batch_number, i.code, i.name, c.type AS item_type, pb.status, pb.current_qty
    FROM product_batches pb
    JOIN items i ON pb.item_id = i.id
    JOIN item_categories c ON i.category_id = c.id
    WHERE pb.batch_number LIKE 'LOT-FG-FG-%'
       OR (pb.batch_number LIKE 'LOT-FG-%' AND c.type != 'barang_jadi')
       OR (pb.batch_number LIKE 'LOT-RM-%' AND c.type != 'bahan_baku')
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n12. Lot dengan prefix ganda/salah kategori: " . count($q12) . "\n";
foreach (array_slice($q12, 0, 15) as $r) {
    echo "   - Batch #{$r['id']} {$r['batch_number']} | {$r['code']} ({$r['item_type']}) | {$r['status']} | qty={$r['current_qty']}\n";
}

// 13. Jurnal tidak seimbang & saldo stok vs mutasi
$q13j = $pdo->query("
    SELECT je.id, je.entry_number, ROUND(SUM(jl.debit), 2) AS d, ROUND(SUM(jl.credit), 2) AS c
    FROM journal_entries je
    JOIN journal_entry_lines jl ON jl.journal_entry_id = je.id
    GROUP BY je.id
    HAVING ABS(d - c) > 0.01
")->fetchAll(PDO::FETCH_ASSOC);
echo "\n13a. Jurnal tidak seimbang: " . count($q13j) . "\n";

$q13inv = $pdo->query("
    SELECT COUNT(*) FROM sales_invoices si
    WHERE si.status IN ('issued','partial','paid')
      AND NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.ref_type = 'sales_invoice' AND je.ref_id = si.id)
")->fetchColumn();
echo "13b. Faktur penjualan tanpa jurnal: {$q13inv}\n";

$q13rec = $pdo->query("
    SELECT COUNT(*) FROM customer_receipts cr
    WHERE NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.ref_type = 'customer_receipt' AND je.ref_id = cr.id)
")->fetchColumn();
echo "13c. Penerimaan kas tanpa jurnal: {$q13rec}\n";

// Cek juga DO-2611-0128 dan SO-2611-0128 secara spesifik
echo "\n--- INVESTIGASI KHUSUS: DO-2611-0128 & SO-2611-0128 ---\n";
$specDo = $pdo->query("SELECT do.*, so.so_number, so.customer_id AS so_cust_id, c.name AS so_cust_name FROM delivery_orders do LEFT JOIN sales_orders so ON do.sales_order_id=so.id LEFT JOIN customers c ON so.customer_id=c.id WHERE do.do_number='DO-2611-0128'")->fetchAll(PDO::FETCH_ASSOC);
$specSo = $pdo->query("SELECT so.*, c.name AS cust_name FROM sales_orders so LEFT JOIN customers c ON so.customer_id=c.id WHERE so.so_number='SO-2611-0128'")->fetchAll(PDO::FETCH_ASSOC);
echo "DO-2611-0128: " . json_encode($specDo) . "\n";
echo "SO-2611-0128: " . json_encode($specSo) . "\n";
