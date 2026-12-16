<?php
/**
 * Test Suite: Double-Entry Accounting, Inventory Balances, and Financial Integrity
 */

require_once __DIR__ . '/../app/config/database.php';
$db = getDbConnection();

echo "========================================================\n";
echo "FINANCIAL & INVENTORY INTEGRITY AUDIT TEST\n";
echo "========================================================\n\n";

function check($cond, $msg) {
    if (!$cond) {
        echo "  [FAIL] $msg\n";
        return false;
    }
    echo "  [PASS] $msg\n";
    return true;
}

$allPass = true;

// 1. Journal Entries Balance Check
echo "--- 1. Double-Entry General Journal Balance Check ---\n";
$unbalancedEntries = $db->query("
    SELECT je.id, je.entry_number, je.total_debit, je.total_credit,
           COALESCE(SUM(jel.debit), 0) AS line_debit,
           COALESCE(SUM(jel.credit), 0) AS line_credit
    FROM journal_entries je
    LEFT JOIN journal_entry_lines jel ON je.id = jel.journal_entry_id
    GROUP BY je.id
    HAVING ABS(je.total_debit - je.total_credit) > 0.01 
        OR ABS(line_debit - line_credit) > 0.01
        OR ABS(je.total_debit - line_debit) > 0.01
")->fetchAll(PDO::FETCH_ASSOC);

$allPass = check(empty($unbalancedEntries), "Semua voucher jurnal umum seimbang (Debit = Kredit)") && $allPass;
if (!empty($unbalancedEntries)) {
    foreach ($unbalancedEntries as $ue) {
        echo "    Unbalanced: {$ue['entry_number']} (Dr: {$ue['total_debit']}, Cr: {$ue['total_credit']})\n";
    }
}

// 2. Stock Balances Non-Negative Check
echo "\n--- 2. Stock Balances Non-Negative & Integrity Check ---\n";
$negativeStock = $db->query("
    SELECT sb.*, i.code AS item_code, i.name AS item_name, w.name AS wh_name
    FROM stock_balances sb
    JOIN items i ON sb.item_id = i.id
    JOIN warehouses w ON sb.warehouse_id = w.id
    WHERE sb.qty_available < 0 OR sb.qty_reserved < 0
")->fetchAll(PDO::FETCH_ASSOC);

$allPass = check(empty($negativeStock), "Tidak ada saldo stok fisik atau cadangan bernilai negatif") && $allPass;
if (!empty($negativeStock)) {
    foreach ($negativeStock as $ns) {
        echo "    Negative Stock: {$ns['item_name']} at {$ns['wh_name']} (Avail: {$ns['qty_available']}, Res: {$ns['qty_reserved']})\n";
    }
}

// 3. Stock Movements Audit Trail Integrity
echo "\n--- 3. Stock Movements Audit Trail Check ---\n";
$totalMovements = (int)$db->query("SELECT COUNT(*) FROM stock_movements")->fetchColumn();
$orphanMovements = (int)$db->query("
    SELECT COUNT(*) FROM stock_movements sm 
    LEFT JOIN items i ON sm.item_id = i.id 
    LEFT JOIN warehouses w ON sm.warehouse_id = w.id 
    WHERE i.id IS NULL OR w.id IS NULL
")->fetchColumn();

$allPass = check($totalMovements > 0, "Catatan kartu stok mutasi terisi ({$totalMovements} baris)") && $allPass;
$allPass = check($orphanMovements === 0, "Tidak ada mutasi stok tanpa relasi barang/gudang") && $allPass;

// 4. Accounts Payable & Receivable Integrity
echo "\n--- 4. Accounts Payable (AP) & Receivable (AR) Integrity ---\n";
$invWithNegativeBalance = $db->query("
    SELECT COUNT(*) FROM sales_invoices WHERE balance < 0
")->fetchColumn();
$allPass = check((int)$invWithNegativeBalance === 0, "Tidak ada sisa piutang faktur bernilai negatif") && $allPass;

// The 2026-12-03 AP reconciliation preserved these six fully paid invoices
// with an applied return credit. No other negative supplier balance is allowed.
// Values are [payment number, debit memo number, over-credit in cents].
$historicalOverCredits = [
    'INV-SUP-2606-0001' => ['PAY-2606-0001', 'DM-2606-0001', 252000000],
    'INV-SUP-2606-0002' => ['PAY-2606-0002', 'DM-2606-0002', 31050000],
    'INV-SUP-2606-0003' => ['PAY-2606-0003', 'DM-2606-0003', 15200000],
    'INV-SUP-2606-0004' => ['PAY-2606-0004', 'DM-2606-0004', 836000000],
    'INV-SUP-2606-0005' => ['PAY-2606-0005', 'DM-2606-0005', 1577000000],
    'INV-SUP-2606-0006' => ['PAY-2606-0006', 'DM-2606-0006', 125550000],
];
$negativeAp = $db->query("
    SELECT id, invoice_number, supplier_id, total_amount, paid_amount, balance, status
    FROM supplier_invoices WHERE balance < 0 ORDER BY invoice_number
")->fetchAll(PDO::FETCH_ASSOC);
$actualNumbers = array_column($negativeAp, 'invoice_number');
$expectedNumbers = array_keys($historicalOverCredits);
$missingNumbers = array_diff($expectedNumbers, $actualNumbers);
$unexpectedNumbers = array_diff($actualNumbers, $expectedNumbers);
$allPass = check($actualNumbers === $expectedNumbers, 'Set faktur pemasok bersaldo negatif tepat sama dengan set historis (6 faktur)') && $allPass;
foreach ($missingNumbers as $number) {
    echo "    Faktur historis hilang atau tidak lagi bersaldo negatif: $number\n";
}
foreach ($unexpectedNumbers as $number) {
    echo "    Saldo negatif di luar set historis: $number\n";
}

// Convert DECIMAL and numeric audit values to integer cents without accepting absent values as zero.
$cents = static function ($value) {
    return is_numeric($value) ? (int)round((float)$value * 100) : null;
};
$allocationQuery = $db->prepare("
    SELECT sp.id, sp.payment_number, sp.supplier_id, sp.status, sp.amount, spa.allocated_amount,
           (SELECT COUNT(*) FROM supplier_payment_allocations a
            WHERE a.supplier_payment_id = sp.id) AS payment_allocation_count
    FROM supplier_payment_allocations spa
    LEFT JOIN supplier_payments sp ON sp.id = spa.supplier_payment_id
    WHERE spa.supplier_invoice_id = :id AND (sp.status <> 'cancelled' OR sp.id IS NULL)
");
$memoQuery = $db->prepare("
    SELECT id, memo_number, supplier_id, amount
    FROM debit_memos WHERE supplier_invoice_id = :id AND status = 'applied'
");
$auditQuery = $db->prepare("
    SELECT old_values, new_values FROM audit_logs
    WHERE entity_type = 'supplier_invoices' AND entity_id = :id AND action = 'reconcile_ap'
    ORDER BY id DESC LIMIT 1
");
$journalQuery = $db->prepare("
    SELECT je.id, je.ref_id, je.ref_number, je.total_debit, je.total_credit, a.code, jel.debit, jel.credit
    FROM journal_entries je
    LEFT JOIN journal_entry_lines jel ON jel.journal_entry_id = je.id
    LEFT JOIN accounts a ON a.id = jel.account_id
    WHERE je.ref_type = :type AND (je.ref_id = :id OR je.ref_number = :number)
      AND je.status = 'posted'
      AND NOT EXISTS (SELECT 1 FROM journal_entries rev
                      WHERE rev.ref_type = 'reversal' AND rev.ref_id = je.id AND rev.status = 'posted')
    ORDER BY jel.debit DESC
");
$hasPostedJournal = static function ($type, $id, $number, $amount, $debitCode, $creditCode) use ($journalQuery, $cents) {
    $journalQuery->execute([':type' => $type, ':id' => $id, ':number' => $number]);
    $lines = $journalQuery->fetchAll(PDO::FETCH_ASSOC);
    if (count($lines) !== 2 || $lines[0]['id'] !== $lines[1]['id']) {
        return false;
    }
    foreach ($lines as $line) {
        if ((int)$line['ref_id'] !== $id || $line['ref_number'] !== $number ||
            $cents($line['total_debit']) !== $amount || $cents($line['total_credit']) !== $amount) {
            return false;
        }
    }
    return $lines[0]['code'] === $debitCode && $cents($lines[0]['debit']) === $amount && $cents($lines[0]['credit']) === 0
        && $lines[1]['code'] === $creditCode && $cents($lines[1]['debit']) === 0 && $cents($lines[1]['credit']) === $amount;
};

foreach ($negativeAp as $invoice) {
    $number = $invoice['invoice_number'];
    if (!isset($historicalOverCredits[$number])) {
        continue;
    }
    [$paymentNumber, $memoNumber, $overCredit] = $historicalOverCredits[$number];
    $id = (int)$invoice['id'];
    $total = $cents($invoice['total_amount']);
    $paid = $cents($invoice['paid_amount']);
    $balance = $cents($invoice['balance']);

    $allocationQuery->execute([':id' => $id]);
    $allocations = $allocationQuery->fetchAll(PDO::FETCH_ASSOC);
    $payment = $allocations[0] ?? [];
    $allocated = $cents($payment['allocated_amount'] ?? null);
    $validPayment = count($allocations) === 1 && $payment['payment_number'] === $paymentNumber
        && $payment['status'] === 'posted' && (int)$payment['supplier_id'] === (int)$invoice['supplier_id']
        && $allocated > 0 && $allocated === $cents($payment['amount'])
        && (int)$payment['payment_allocation_count'] === 1;
    $allPass = check($validPayment, "$number: alokasi pembayaran posted $paymentNumber utuh dan untuk pemasok yang sama") && $allPass;

    $memoQuery->execute([':id' => $id]);
    $memos = $memoQuery->fetchAll(PDO::FETCH_ASSOC);
    $memo = $memos[0] ?? [];
    $memoAmount = $cents($memo['amount'] ?? null);
    $validMemo = count($memos) === 1 && $memo['memo_number'] === $memoNumber
        && (int)$memo['supplier_id'] === (int)$invoice['supplier_id'] && $memoAmount === $overCredit;
    $allPass = check($validMemo, "$number: nota debit $memoNumber applied dan sesuai nilai kredit historis") && $allPass;

    $matchesBalance = $validPayment && $validMemo && $invoice['status'] === 'paid'
        && $total === $allocated && $paid === $allocated && $balance === -$overCredit
        && $total - $allocated - $memoAmount === $balance;
    $allPass = check($matchesBalance, "$number: saldo {$invoice['balance']} = total faktur - alokasi pembayaran - nota debit") && $allPass;

    // Historical postings use inventory (1310), AP (2100), and Bank BCA (1120).
    $allPass = check($total > 0 && $hasPostedJournal('supplier_invoice', $id, $number, $total, '1310', '2100'),
        "$number: jurnal faktur posted sesuai nilai dan akun") && $allPass;
    $allPass = check($validPayment && $hasPostedJournal('supplier_payment', (int)$payment['id'], $paymentNumber, $allocated, '2100', '1120'),
        "$paymentNumber: jurnal pembayaran posted sesuai nilai dan akun") && $allPass;
    $allPass = check($validMemo && $hasPostedJournal('debit_memo', (int)$memo['id'], $memoNumber, $memoAmount, '2100', '1310'),
        "$memoNumber: jurnal nota debit posted sesuai nilai dan akun") && $allPass;

    $auditQuery->execute([':id' => $id]);
    $audit = $auditQuery->fetch(PDO::FETCH_ASSOC);
    $before = json_decode($audit['old_values'] ?? '', true);
    $after = json_decode($audit['new_values'] ?? '', true);
    $matchesAudit = $matchesBalance && ($before['status'] ?? null) === 'matched'
        && $cents($before['paid_amount'] ?? null) === $paid && $cents($before['balance'] ?? null) === 0
        && ($after['status'] ?? null) === $invoice['status'] && $cents($after['paid_amount'] ?? null) === $paid
        && $cents($after['debit_memo'] ?? null) === $memoAmount && $cents($after['balance'] ?? null) === $balance;
    $allPass = check($matchesAudit, "$number: audit reconcile_ap membuktikan perubahan dari saldo nol ke kredit historis") && $allPass;
}

// 5. Payroll Records Gross/Net Math Check
echo "\n--- 5. Payroll Records Math Check ---\n";
$payrollMath = $db->query("
    SELECT pr.id, pr.employee_id, pr.base_salary, pr.total_earnings, pr.total_deductions, pr.net_salary,
           e.full_name
    FROM payroll_records pr
    JOIN employees e ON pr.employee_id = e.id
    WHERE ABS((pr.total_earnings - pr.total_deductions) - pr.net_salary) > 0.05
")->fetchAll(PDO::FETCH_ASSOC);

$allPass = check(empty($payrollMath), "Perhitungan seluruh rincian slip gaji akurat (Earnings - Deductions = Net)") && $allPass;

echo "\n========================================================\n";
echo "STATUS: " . ($allPass ? "SEMUA AUDIT AKUNTANSI & STOK LULUS 100%!" : "ADA KEGAGALAN AUDIT!") . "\n";
echo "========================================================\n";

if (!$allPass) {
    exit(1);
}
