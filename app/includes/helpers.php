<?php
/**
 * General Helper Functions
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

/**
 * Escape string for HTML output
 */
function e($value) {
    if ($value === null) {
        return '';
    }
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * Parse a date or datetime string in Asia/Jakarta without double conversion.
 */
function parseAppDateTime($value, $dateOnly = false) {
    if (empty($value) || $value === '0000-00-00' || $value === '0000-00-00 00:00:00') {
        return null;
    }
    $raw = trim((string)$value);
    $tz = function_exists('getAppTimezone') ? getAppTimezone() : new DateTimeZone('Asia/Jakarta');

    if ($dateOnly && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m)) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', "{$m[1]}-{$m[2]}-{$m[3]}", $tz);
        if ($dt !== false) {
            return $dt;
        }
    }

    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $fmt) {
        $dt = DateTimeImmutable::createFromFormat($fmt, $raw, $tz);
        if ($dt !== false) {
            return $dt;
        }
    }

    try {
        return new DateTimeImmutable($raw, $tz);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Format date for display: DD/MM/YYYY
 */
function formatDate($date) {
    if (empty($date) || $date === '0000-00-00' || $date === '0000-00-00 00:00:00') {
        return '-';
    }
    $dt = parseAppDateTime($date, true);
    if ($dt === null) {
        return e($date);
    }
    return $dt->format('d/m/Y');
}

/**
 * Format date in Indonesian long format: 9 Desember 2026
 */
function formatDateLong($date, $withDay = false) {
    if (empty($date) || $date === '0000-00-00' || $date === '0000-00-00 00:00:00') {
        return '-';
    }
    $dt = parseAppDateTime($date, true);
    if ($dt === null) {
        return e($date);
    }
    $days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    $months = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $formatted = $dt->format('j') . ' ' . ($months[(int)$dt->format('n')] ?? $dt->format('F')) . ' ' . $dt->format('Y');
    if ($withDay) {
        $formatted = ($days[(int)$dt->format('w')] ?? '') . ', ' . $formatted;
    }
    return $formatted;
}

/**
 * Format time in 24-hour format: HH:mm:ss
 */
function formatTime($time) {
    if (empty($time) || $time === '00:00:00') {
        return $time === '00:00:00' ? '00:00:00' : '-';
    }
    $raw = trim((string)$time);
    if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $raw)) {
        return strlen($raw) === 5 ? $raw . ':00' : $raw;
    }
    $dt = parseAppDateTime($raw, false);
    if ($dt === null) {
        return e($time);
    }
    return $dt->format('H:i:s');
}

/**
 * Format date and time for activity timestamps: DD/MM/YYYY HH:mm:ss WIB
 */
function formatDateTime($datetime, $withTimezoneLabel = true) {
    if (empty($datetime) || $datetime === '0000-00-00' || $datetime === '0000-00-00 00:00:00') {
        return '-';
    }
    $dt = parseAppDateTime($datetime, false);
    if ($dt === null) {
        return e($datetime);
    }
    $label = defined('APP_TIMEZONE_LABEL') ? APP_TIMEZONE_LABEL : 'WIB';
    return $dt->format('d/m/Y H:i:s') . ($withTimezoneLabel ? ' ' . $label : '');
}

/**
 * Current operational date/datetime helpers in WIB
 */
function todayWib() {
    return date('Y-m-d');
}

function nowWib() {
    return date('Y-m-d H:i:s');
}

/**
 * Format amount as Indonesian Rupiah (Rp)
 */
function formatRupiah($amount, $withDecimals = false) {
    $val = (float)$amount;
    if ($withDecimals) {
        return 'Rp ' . number_format($val, 2, ',', '.');
    }
    return 'Rp ' . number_format($val, 0, ',', '.');
}

/**
 * Format general number / quantity
 */
function formatNumber($num, $decimals = 2) {
    $val = (float)$num;
    // Trim trailing zeros after decimal if needed
    $formatted = number_format($val, $decimals, ',', '.');
    if ($decimals > 0) {
        $formatted = rtrim(rtrim($formatted, '0'), ',');
    }
    return $formatted;
}

/**
 * Set flash message in session
 */
function setFlash($type, $message) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['flash_' . $type] = $message;
}

/**
 * Get and clear flash message
 */
function getFlash($type) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $key = 'flash_' . $type;
    if (isset($_SESSION[$key])) {
        $msg = $_SESSION[$key];
        unset($_SESSION[$key]);
        return $msg;
    }
    return null;
}

/**
 * Render all pending flash messages
 */
function renderFlashMessages() {
    $types = [
        'success' => 'alert-success',
        'error'   => 'alert-danger',
        'warning' => 'alert-warning',
        'info'    => 'alert-info',
    ];

    $html = '';
    foreach ($types as $type => $cssClass) {
        $msg = getFlash($type);
        if ($msg) {
            $html .= '<div class="alert ' . $cssClass . '">' . e($msg) . '</div>';
        }
    }
    return $html;
}

/**
 * Status translations and CSS badge mappings
 */
function getStatusBadge($status) {
    $statusMap = [
        // Umum
        'draft'               => ['label' => 'Draf', 'class' => 'badge-secondary'],
        'pending'             => ['label' => 'Menunggu Persetujuan', 'class' => 'badge-warning'],
        'pending_approval'    => ['label' => 'Menunggu Persetujuan', 'class' => 'badge-warning'],
        'approved'            => ['label' => 'Disetujui', 'class' => 'badge-success'],
        'rejected'            => ['label' => 'Ditolak', 'class' => 'badge-danger'],
        'revision'            => ['label' => 'Revisi', 'class' => 'badge-warning'],
        'completed'           => ['label' => 'Selesai', 'class' => 'badge-success'],
        'cancelled'           => ['label' => 'Dibatalkan', 'class' => 'badge-secondary'],
        'active'              => ['label' => 'Aktif', 'class' => 'badge-success'],
        'inactive'            => ['label' => 'Nonaktif', 'class' => 'badge-secondary'],

        // Penjualan & Penerimaan
        'confirmed'           => ['label' => 'Dikonfirmasi', 'class' => 'badge-info'],
        'picking'             => ['label' => 'Picking', 'class' => 'badge-info'],
        'packed'              => ['label' => 'Packed', 'class' => 'badge-info'],
        'shipped'             => ['label' => 'Dikirim', 'class' => 'badge-primary'],
        'delivered'           => ['label' => 'Terkirim', 'class' => 'badge-success'],
        'issued'              => ['label' => 'Diterbitkan', 'class' => 'badge-info'],
        'partially_paid'      => ['label' => 'Lunas Sebagian', 'class' => 'badge-warning'],
        'paid'                => ['label' => 'Lunas', 'class' => 'badge-success'],
        'overdue'             => ['label' => 'Jatuh Tempo', 'class' => 'badge-danger'],
        'verified'            => ['label' => 'Terverifikasi', 'class' => 'badge-info'],
        'posted'              => ['label' => 'Diposting', 'class' => 'badge-success'],
        'processed'           => ['label' => 'Diproses', 'class' => 'badge-info'],
        'applied'             => ['label' => 'Diterapkan', 'class' => 'badge-success'],

        // Produksi
        'waiting_material'    => ['label' => 'Menunggu Bahan', 'class' => 'badge-warning'],
        'in_progress'         => ['label' => 'Berjalan', 'class' => 'badge-primary'],
        'waiting_qc'          => ['label' => 'Menunggu QC', 'class' => 'badge-warning'],
        'rework'              => ['label' => 'Rework', 'class' => 'badge-warning'],
        'pass'                => ['label' => 'Lulus QC', 'class' => 'badge-success'],
        'fail'                => ['label' => 'Tidak Lulus', 'class' => 'badge-danger'],
        'conditional'         => ['label' => 'Lulus Bersyarat', 'class' => 'badge-warning'],

        // Pengadaan / Pengeluaran
        'ordered'             => ['label' => 'Dipesan', 'class' => 'badge-info'],
        'partially_received'  => ['label' => 'Diterima Sebagian', 'class' => 'badge-warning'],
        'received'            => ['label' => 'Diterima', 'class' => 'badge-success'],
        'inspecting'          => ['label' => 'Inspeksi QC', 'class' => 'badge-warning'],
        'accepted'            => ['label' => 'Diterima Penuh', 'class' => 'badge-success'],
        'partially_accepted'  => ['label' => 'Diterima Sebagian', 'class' => 'badge-warning'],
        'matched'             => ['label' => 'Cocok (Matched)', 'class' => 'badge-success'],
        'qty_discrepancy'     => ['label' => 'Selisih Kuantitas', 'class' => 'badge-danger'],
        'price_discrepancy'   => ['label' => 'Selisih Harga', 'class' => 'badge-danger'],
        'both_discrepancy'    => ['label' => 'Selisih Qty & Harga', 'class' => 'badge-danger'],
        'disputed'            => ['label' => 'Sengketa', 'class' => 'badge-danger'],

        // SDM & Payroll
        'hadir'               => ['label' => 'Hadir', 'class' => 'badge-success'],
        'terlambat'           => ['label' => 'Terlambat', 'class' => 'badge-warning'],
        'izin'                => ['label' => 'Izin', 'class' => 'badge-info'],
        'sakit'               => ['label' => 'Sakit', 'class' => 'badge-info'],
        'alpha'               => ['label' => 'Alpha', 'class' => 'badge-danger'],
        'cuti'                => ['label' => 'Cuti', 'class' => 'badge-primary'],
        'libur'               => ['label' => 'Libur', 'class' => 'badge-secondary'],
        'belum_absen'         => ['label' => 'Belum Presensi', 'class' => 'badge-secondary'],
        'calculating'         => ['label' => 'Kalkulasi', 'class' => 'badge-info'],
        'review'              => ['label' => 'Review HR', 'class' => 'badge-warning'],
        'pending_finance'     => ['label' => 'Menunggu Finance', 'class' => 'badge-warning'],
        'transferred'         => ['label' => 'Ditransfer', 'class' => 'badge-success'],
        'closed'              => ['label' => 'Ditutup', 'class' => 'badge-secondary'],

        // Jurnal Akuntansi & Kredit
        'reversed'            => ['label' => 'Dibalik (Reversed)', 'class' => 'badge-danger'],
        'normal'              => ['label' => 'Normal', 'class' => 'badge-success'],
        'blocked'             => ['label' => 'Diblokir', 'class' => 'badge-danger'],
        'resigned'            => ['label' => 'Resign', 'class' => 'badge-secondary'],
    ];

    $info = $statusMap[$status] ?? ['label' => ucfirst(str_replace('_', ' ', $status)), 'class' => 'badge-secondary'];
    return '<span class="badge ' . $info['class'] . '">' . e($info['label']) . '</span>';
}

/**
 * Alias for getStatusBadge to ensure compatibility across modules
 */
function statusBadge($status) {
    return getStatusBadge($status);
}

/**
 * Generate unique document sequence number
 * E.g. PR-202610-0001
 */
function generateDocNumber($prefix, $tableName, $columnName) {
    $db = getDbConnection();
    $yearMonth = date('Ym');
    $pattern = $prefix . '-' . $yearMonth . '-%';

    $stmt = $db->prepare("SELECT {$columnName} FROM {$tableName} WHERE {$columnName} LIKE :pattern ORDER BY CAST(SUBSTRING_INDEX({$columnName}, '-', -1) AS UNSIGNED) DESC, id DESC LIMIT 1");
    $stmt->execute([':pattern' => $pattern]);
    $lastNum = $stmt->fetchColumn();

    if ($lastNum) {
        $parts = explode('-', $lastNum);
        $seq = (int)end($parts) + 1;
    } else {
        $seq = 1;
    }

    return sprintf('%s-%s-%04d', $prefix, $yearMonth, $seq);
}

/**
 * Konfigurasi tarif PPN standar (default 11% = 0.11)
 */
function getPpnRate() {
    if (defined('TAX_PPN_RATE')) {
        return (float)TAX_PPN_RATE;
    }
    return 0.11;
}

/**
 * Hitung kredit terpakai pelanggan secara dinamis:
 * = Saldo Piutang Belum Lunas + Komitmen SO Aktif yang Belum Ditagihkan (cegah double count)
 */
function getCustomerCreditUsed($customerId, $db = null) {
    if (!$db) {
        $db = getDbConnection();
    }
    $customerId = (int)$customerId;
    if ($customerId <= 0) {
        return 0.0;
    }

    $stmtAr = $db->prepare("
        SELECT COALESCE(SUM(balance), 0)
        FROM sales_invoices
        WHERE customer_id = :cid AND status NOT IN ('cancelled', 'draft') AND balance > 0
    ");
    $stmtAr->execute([':cid' => $customerId]);
    $arBalance = (float)$stmtAr->fetchColumn();

    $stmtSo = $db->prepare("
        SELECT COALESCE(SUM(so.total_amount), 0)
        FROM sales_orders so
        WHERE so.customer_id = :cid
          AND so.status IN ('approved', 'picking', 'shipped', 'in_delivery', 'partial')
          AND NOT EXISTS (
              SELECT 1 FROM sales_invoices si
              WHERE si.sales_order_id = so.id AND si.status != 'cancelled'
          )
    ");
    $stmtSo->execute([':cid' => $customerId]);
    $unbilledSo = (float)$stmtSo->fetchColumn();

    return round($arBalance + $unbilledSo, 2);
}

/**
 * Sinkronkan kolom customers.credit_used dengan perhitungan dinamis
 */
function syncCustomerCreditUsed($customerId, $db = null) {
    if (!$db) {
        $db = getDbConnection();
    }
    $used = getCustomerCreditUsed($customerId, $db);
    $stmt = $db->prepare("UPDATE customers SET credit_used = :used WHERE id = :cid");
    $stmt->execute([':used' => $used, ':cid' => (int)$customerId]);
    return $used;
}

/**
 * Generator nomor Lot/Batch standar tanpa prefix ganda
 * Format: LOT-FG-YYYYMMDD-XXXX atau LOT-RM-YYYYMMDD-XXXX
 */
function generateLotNumber($itemType = 'barang_jadi', $date = null, $db = null) {
    if (!$db) {
        $db = getDbConnection();
    }
    $dateStr = $date ? date('Ymd', strtotime($date)) : date('Ymd');
    $catCode = ($itemType === 'barang_jadi') ? 'FG' : 'RM';
    $prefix = "LOT-{$catCode}-{$dateStr}";

    $stmt = $db->prepare("
        SELECT batch_number
        FROM product_batches
        WHERE batch_number LIKE :pfx
        ORDER BY CAST(SUBSTRING_INDEX(batch_number, '-', -1) AS UNSIGNED) DESC, id DESC
        LIMIT 1
    ");
    $stmt->execute([':pfx' => $prefix . '-%']);
    $last = $stmt->fetchColumn();

    $seq = 1;
    if ($last) {
        $parts = explode('-', $last);
        $seq = (int)end($parts) + 1;
    }
    return sprintf('%s-%04d', $prefix, $seq);
}

/**
 * Cek apakah dua akun pengguna adalah aktor yang sama atau merujuk ke karyawan yang sama
 * (untuk penegakan Segregation of Duties tanpa bypass Administrator)
 */
function isSameActorOrEmployee($actorUserId, $currentUserId, $db = null) {
    $actorUserId = (int)$actorUserId;
    $currentUserId = (int)$currentUserId;
    if ($actorUserId <= 0 || $currentUserId <= 0) {
        return false;
    }
    if ($actorUserId === $currentUserId) {
        return true;
    }
    if (!$db) {
        $db = getDbConnection();
    }
    // Cek kesamaan karyawan pada tabel employees (jika kedua akun terhubung ke identitas karyawan yang sama)
    $stmt = $db->prepare("
        SELECT e1.id AS emp1, e2.id AS emp2, u1.email AS email1, u2.email AS email2
        FROM users u1
        JOIN users u2 ON u2.id = :uid2
        LEFT JOIN employees e1 ON e1.user_id = u1.id
        LEFT JOIN employees e2 ON e2.user_id = u2.id
        WHERE u1.id = :uid1
        LIMIT 1
    ");
    $stmt->execute([':uid1' => $actorUserId, ':uid2' => $currentUserId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return false;
    }
    if (!empty($row['emp1']) && !empty($row['emp2']) && (int)$row['emp1'] === (int)$row['emp2']) {
        return true;
    }
    if (!empty($row['email1']) && !empty($row['email2']) && strcasecmp(trim($row['email1']), trim($row['email2'])) === 0) {
        return true;
    }
    return false;
}

/**
 * Calculate simple pagination parameters
 */
function paginate($totalRows, $currentPage = 1, $perPage = 15) {
    $totalPages = (int)ceil($totalRows / $perPage);
    $currentPage = max(1, min($currentPage, max(1, $totalPages)));
    $offset = ($currentPage - 1) * $perPage;

    return [
        'total_rows'   => $totalRows,
        'per_page'     => $perPage,
        'current_page' => $currentPage,
        'total_pages'  => $totalPages,
        'offset'       => $offset,
    ];
}

/**
 * Render pagination controls HTML (Pure HTML, no JS)
 */
function renderPagination($pagination, $baseUrl) {
    if ($pagination['total_pages'] <= 1) {
        return '';
    }

    $current = $pagination['current_page'];
    $total = $pagination['total_pages'];

    $html = '<div class="pagination-wrapper">';
    $html .= '<div class="pagination">';
    
    // First & Previous
    if ($current > 1) {
        $html .= '<a href="' . $baseUrl . '&p=1" class="page-link" title="Halaman Pertama">&laquo; Pertama</a>';
        $html .= '<a href="' . $baseUrl . '&p=' . ($current - 1) . '" class="page-link" title="Halaman Sebelumnya">&lsaquo; Sebelumnya</a>';
    } else {
        $html .= '<span class="page-link disabled">&laquo; Pertama</span>';
        $html .= '<span class="page-link disabled">&lsaquo; Sebelumnya</span>';
    }

    // Number links (window of 5)
    $start = max(1, $current - 2);
    $end = min($total, $current + 2);

    for ($i = $start; $i <= $end; $i++) {
        if ($i === $current) {
            $html .= '<span class="page-link active">' . $i . '</span>';
        } else {
            $html .= '<a href="' . $baseUrl . '&p=' . $i . '" class="page-link">' . $i . '</a>';
        }
    }

    // Next & Last
    if ($current < $total) {
        $html .= '<a href="' . $baseUrl . '&p=' . ($current + 1) . '" class="page-link" title="Halaman Berikutnya">Berikutnya &rsaquo;</a>';
        $html .= '<a href="' . $baseUrl . '&p=' . $total . '" class="page-link" title="Halaman Terakhir">Terakhir &raquo;</a>';
    } else {
        $html .= '<span class="page-link disabled">Berikutnya &rsaquo;</span>';
        $html .= '<span class="page-link disabled">Terakhir &raquo;</span>';
    }

    $html .= '</div>';
    $html .= '<div class="page-info">Halaman ' . $current . ' dari ' . $total . ' &bull; Total ' . number_format($pagination['total_rows'], 0, ',', '.') . ' data</div>';
    $html .= '</div>';

    return $html;
}

/**
 * Clean and validate decimal/float input
 */
function parseDecimal($value, $default = 0.0) {
    if ($value === null || $value === '') {
        return $default;
    }
    if (is_int($value) || is_float($value)) {
        return (float)$value;
    }
    $str = trim((string)$value);
    $str = preg_replace('/[^\d.,\-]/', '', $str);
    if ($str === '' || $str === '-') {
        return $default;
    }
    $hasDot = strpos($str, '.') !== false;
    $hasComma = strpos($str, ',') !== false;

    if ($hasDot && $hasComma) {
        // Format campuran (misal 1.500.000,50 -> 1500000.50)
        $lastDot = strrpos($str, '.');
        $lastComma = strrpos($str, ',');
        if ($lastComma > $lastDot) {
            $clean = str_replace('.', '', $str);
            $clean = str_replace(',', '.', $clean);
        } else {
            $clean = str_replace(',', '', $str);
        }
    } elseif ($hasDot) {
        // Format ribuan Indonesia murni (misal 1.500.000 atau 500.000) vs desimal (1500.50 / 0.25)
        if (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $str)) {
            $clean = str_replace('.', '', $str);
        } else {
            $clean = $str;
        }
    } elseif ($hasComma) {
        if (preg_match('/^-?\d{1,3}(,\d{3})+$/', $str)) {
            $clean = str_replace(',', '', $str);
        } else {
            $clean = str_replace(',', '.', $str);
        }
    } else {
        $clean = $str;
    }
    return is_numeric($clean) ? (float)$clean : $default;
}

/**
 * Check if a database record is referenced by any dependent foreign keys.
 * Returns an array of human-readable references, or empty array if safe.
 */
function checkRecordReferences($tableName, $id, $pdo = null) {
    if ($pdo === null) {
        $pdo = getDbConnection();
    }
    $references = [];
    $id = (int)$id;

    switch ($tableName) {
        case 'suppliers':
            $checks = [
                ['table' => 'purchase_orders', 'col' => 'supplier_id', 'label' => 'Pesanan Pembelian (PO)'],
                ['table' => 'goods_receipts', 'col' => 'supplier_id', 'label' => 'Penerimaan Barang (GR)'],
                ['table' => 'supplier_invoices', 'col' => 'supplier_id', 'label' => 'Faktur Pemasok'],
                ['table' => 'payment_requests', 'col' => 'supplier_id', 'label' => 'Permintaan Pembayaran'],
                ['table' => 'supplier_payments', 'col' => 'supplier_id', 'label' => 'Pembayaran Pemasok'],
                ['table' => 'supplier_returns', 'col' => 'supplier_id', 'label' => 'Retur Pembelian'],
                ['table' => 'ap_vouchers', 'col' => 'supplier_id', 'label' => 'Voucher AP'],
            ];
            break;

        case 'customers':
            $checks = [
                ['table' => 'sales_orders', 'col' => 'customer_id', 'label' => 'Sales Order (SO)'],
                ['table' => 'sales_invoices', 'col' => 'customer_id', 'label' => 'Faktur Penjualan'],
                ['table' => 'customer_receipts', 'col' => 'customer_id', 'label' => 'Penerimaan Kas Pelanggan'],
                ['table' => 'customer_returns', 'col' => 'customer_id', 'label' => 'Retur Penjualan'],
                ['table' => 'credit_notes', 'col' => 'customer_id', 'label' => 'Nota Kredit'],
                ['table' => 'customer_orders', 'col' => 'customer_id', 'label' => 'Pesanan Pelanggan'],
            ];
            break;

        case 'items':
            $checks = [
                ['table' => 'stock_movements', 'col' => 'item_id', 'label' => 'Riwayat Mutasi Stok'],
                ['table' => 'purchase_requisition_items', 'col' => 'item_id', 'label' => 'Item Permintaan Pembelian (PR)'],
                ['table' => 'purchase_order_items', 'col' => 'item_id', 'label' => 'Item Pesanan Pembelian (PO)'],
                ['table' => 'goods_receipt_items', 'col' => 'item_id', 'label' => 'Item Penerimaan Barang (GR)'],
                ['table' => 'sales_order_items', 'col' => 'item_id', 'label' => 'Item Sales Order (SO)'],
                ['table' => 'delivery_order_items', 'col' => 'item_id', 'label' => 'Item Surat Jalan (DO)'],
                ['table' => 'sales_invoice_items', 'col' => 'item_id', 'label' => 'Item Faktur Penjualan'],
                ['table' => 'boms', 'col' => 'product_item_id', 'label' => 'Formula BOM Produk Jadi'],
                ['table' => 'bom_items', 'col' => 'item_id', 'label' => 'Komponen Bahan BOM'],
                ['table' => 'production_orders', 'col' => 'product_item_id', 'label' => 'SPK Perintah Produksi'],
                ['table' => 'material_issue_items', 'col' => 'item_id', 'label' => 'Pengeluaran Bahan Baku'],
                ['table' => 'scrap_records', 'col' => 'item_id', 'label' => 'Catatan Produk Rusak / Scrap'],
            ];
            break;

        case 'warehouses':
            $checks = [
                ['table' => 'stock_balances', 'col' => 'warehouse_id', 'cond' => 'qty_available > 0 OR qty_reserved > 0', 'label' => 'Saldo Fisik Persediaan Aktif'],
                ['table' => 'stock_movements', 'col' => 'warehouse_id', 'label' => 'Riwayat Mutasi Stok'],
                ['table' => 'goods_receipts', 'col' => 'warehouse_id', 'label' => 'Penerimaan Barang (GR)'],
                ['table' => 'delivery_orders', 'col' => 'warehouse_id', 'label' => 'Pengiriman Surat Jalan (DO)'],
                ['table' => 'production_orders', 'col' => 'warehouse_output_id', 'label' => 'SPK Gudang Output'],
                ['table' => 'material_issues', 'col' => 'warehouse_id', 'label' => 'Pengeluaran Bahan Baku'],
            ];
            break;

        case 'boms':
            $checks = [
                ['table' => 'production_orders', 'col' => 'bom_id', 'label' => 'Perintah Kerja Produksi (SPK)'],
            ];
            break;

        case 'accounts':
            $checks = [
                ['table' => 'journal_entry_lines', 'col' => 'account_id', 'label' => 'Baris Jurnal Buku Besar'],
                ['table' => 'accounts', 'col' => 'parent_id', 'label' => 'Sub-Akun Buku Besar Terkait'],
                ['table' => 'account_mappings', 'col' => 'debit_account_id', 'label' => 'Pemetaan Akun Debit Otomatis'],
                ['table' => 'account_mappings', 'col' => 'credit_account_id', 'label' => 'Pemetaan Akun Kredit Otomatis'],
            ];
            break;

        case 'employees':
            $checks = [
                ['table' => 'payroll_records', 'col' => 'employee_id', 'label' => 'Riwayat Penggajian (Payroll)'],
                ['table' => 'attendance_records', 'col' => 'employee_id', 'label' => 'Catatan Presensi Harian'],
                ['table' => 'leave_overtime_requests', 'col' => 'employee_id', 'label' => 'Pengajuan Cuti / Lembur'],
                ['table' => 'payslips', 'col' => 'employee_id', 'label' => 'Slip Gaji Diterbitkan'],
                ['table' => 'employee_mutations', 'col' => 'employee_id', 'label' => 'Catatan Mutasi / Promosi'],
                ['table' => 'employee_trainings', 'col' => 'employee_id', 'label' => 'Program Pelatihan Karyawan'],
                ['table' => 'employee_terminations', 'col' => 'employee_id', 'label' => 'Berkas Hak Akhir / Terminasi'],
            ];
            break;

        case 'departments':
            $checks = [
                ['table' => 'employees', 'col' => 'department_id', 'label' => 'Data Karyawan Terkait'],
                ['table' => 'positions', 'col' => 'department_id', 'label' => 'Jabatan di Bawah Departemen'],
                ['table' => 'purchase_requisitions', 'col' => 'department_id', 'label' => 'Pengajuan PR Departemen'],
            ];
            break;

        case 'positions':
            $checks = [
                ['table' => 'employees', 'col' => 'position_id', 'label' => 'Data Karyawan Aktif Memegang Jabatan'],
            ];
            break;

        case 'units':
            $checks = [
                ['table' => 'items', 'col' => 'unit_id', 'label' => 'Master Barang / Material Menggunakan Satuan Ini'],
            ];
            break;

        case 'purchase_requisitions':
            $checks = [
                ['table' => 'purchase_orders', 'col' => 'purchase_requisition_id', 'label' => 'Purchase Order (PO) Terkait'],
            ];
            break;

        case 'purchase_orders':
            $checks = [
                ['table' => 'goods_receipts', 'col' => 'purchase_order_id', 'label' => 'Penerimaan Barang (GR) Terkait'],
                ['table' => 'supplier_invoices', 'col' => 'purchase_order_id', 'label' => 'Faktur Pemasok Terkait'],
            ];
            break;

        case 'sales_orders':
            $checks = [
                ['table' => 'delivery_orders', 'col' => 'sales_order_id', 'label' => 'Surat Jalan / DO Terkait'],
                ['table' => 'sales_invoices', 'col' => 'sales_order_id', 'label' => 'Faktur Penjualan Terkait'],
            ];
            break;

        case 'production_orders':
            $checks = [
                ['table' => 'material_issues', 'col' => 'production_order_id', 'cond' => "status != 'cancelled'", 'label' => 'Bukti Pengeluaran Bahan (MI) Aktif'],
                ['table' => 'production_outputs', 'col' => 'production_order_id', 'label' => 'Hasil Output Produksi'],
                ['table' => 'qc_inspections', 'col' => 'ref_id', 'cond' => "ref_type = 'production'", 'label' => 'Inspeksi QC Produksi'],
                ['table' => 'scrap_records', 'col' => 'production_order_id', 'label' => 'Catatan Scrap Produksi'],
            ];
            break;

        case 'goods_receipts':
            $checks = [
                ['table' => 'supplier_invoices', 'col' => 'goods_receipt_id', 'cond' => "status != 'cancelled'", 'label' => 'Faktur Tagihan Pemasok Aktif'],
                ['table' => 'supplier_returns', 'col' => 'goods_receipt_id', 'cond' => "status != 'cancelled'", 'label' => 'Retur Pembelian Terkait'],
            ];
            break;

        case 'supplier_invoices':
            $checks = [
                ['table' => 'supplier_payment_allocations', 'col' => 'supplier_invoice_id', 'label' => 'Alokasi Pembayaran Kas/Bank'],
                ['table' => 'credit_notes', 'col' => 'sales_invoice_id', 'label' => 'Nota Kredit Terkait'],
            ];
            break;

        case 'delivery_orders':
            $checks = [
                ['table' => 'sales_invoices', 'col' => 'delivery_order_id', 'cond' => "status != 'cancelled'", 'label' => 'Faktur Penjualan Terkait'],
            ];
            break;

        case 'sales_invoices':
            $checks = [
                ['table' => 'customer_receipt_allocations', 'col' => 'sales_invoice_id', 'label' => 'Alokasi Penerimaan Kas Pelanggan'],
                ['table' => 'customer_returns', 'col' => 'sales_invoice_id', 'cond' => "status != 'cancelled'", 'label' => 'Retur Penjualan Aktif'],
                ['table' => 'credit_notes', 'col' => 'sales_invoice_id', 'label' => 'Nota Kredit Terkait'],
            ];
            break;

        case 'qc_inspections':
            $checks = [
                ['table' => 'production_outputs', 'col' => 'qc_inspection_id', 'label' => 'Hasil Output Produksi'],
                ['table' => 'goods_receipt_items', 'col' => 'qc_inspection_id', 'label' => 'Item Penerimaan Barang (GR)'],
            ];
            break;

        case 'payroll_periods':
            $checks = [
                ['table' => 'payroll_records', 'col' => 'payroll_period_id', 'cond' => "status IN ('verified', 'approved', 'transferred')", 'label' => 'Catatan Penggajian Telah Disetujui / Ditransfer'],
            ];
            break;

        default:
            $checks = [];
            break;
    }

    foreach ($checks as $chk) {
        $sql = "SELECT COUNT(*) FROM `{$chk['table']}` WHERE `{$chk['col']}` = :id";
        if (!empty($chk['cond'])) {
            $sql .= " AND ({$chk['cond']})";
        }
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':id' => $id]);
            $cnt = (int)$stmt->fetchColumn();
            if ($cnt > 0) {
                $references[] = "{$cnt} {$chk['label']}";
            }
        } catch (Exception $ex) {
            // Table might not exist or other issue, ignore
        }
    }

    return $references;
}

/**
 * Mendapatkan inisial 2 huruf dari nama pengguna untuk avatar bulat
 */
function getUserInitials($name) {
    if (empty($name)) {
        return 'MY';
    }
    $words = preg_split('/\s+/', trim((string)$name));
    if (count($words) >= 2) {
        return strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
    }
    return strtoupper(mb_substr((string)$name, 0, 2));
}

/**
 * Format tanggal ringkas (alias formatDate)
 */
function tgl($date) {
    return formatDate($date);
}

/**
 * Memotong teks panjang dengan ellipsis secara aman UTF-8
 */
function truncate($text, $length = 50, $suffix = '...') {
    $text = trim((string)$text);
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($text, 'UTF-8') <= $length) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, $length, 'UTF-8')) . $suffix;
    }
    if (strlen($text) <= $length) {
        return $text;
    }
    return rtrim(substr($text, 0, $length)) . $suffix;
}

/**
 * Menghitung jumlah notifikasi unread sesuai peran dan pengguna saat ini
 */
function getSystemNotificationCount($user = null) {
    if (!$user) {
        $user = currentUser();
    }
    if (!$user) {
        return 0;
    }

    try {
        if (!class_exists('NotificationService')) {
            require_once __DIR__ . '/../services/notification_service.php';
        }
        return NotificationService::getUnreadCount($user);
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Informasi status workflow, role penanggung jawab berikutnya, dan tindakan selanjutnya.
 */
function getWorkflowStepInfo($docType, $status) {
    $map = [
        'purchase_requisition' => [
            'draft'            => ['next_role' => 'Pemohon (Gudang / Purchasing)', 'next_action' => 'Lengkapi item dan ajukan PR untuk persetujuan Manajer'],
            'revision'         => ['next_role' => 'Pemohon (Gudang / Purchasing)', 'next_action' => 'Perbaiki PR sesuai catatan revisi lalu ajukan ulang'],
            'pending_approval' => ['next_role' => 'Supervisor / Manajer', 'next_action' => 'Tinjau kebutuhan pengadaan lalu Setujui, Revisi, atau Tolak PR'],
            'approved'         => ['next_role' => 'Petugas Pembelian (Purchasing)', 'next_action' => 'Proses PR yang disetujui menjadi Purchase Order (PO)'],
            'ordered'          => ['next_role' => 'Petugas Gudang', 'next_action' => 'Pantau pengiriman vendor dan lakukan Penerimaan Barang (GR)'],
            'rejected'         => ['next_role' => '-', 'next_action' => 'PR ditolak; buat PR baru jika kebutuhan masih berlaku'],
            'cancelled'        => ['next_role' => '-', 'next_action' => 'Dokumen PR dibatalkan'],
        ],
        'purchase_order' => [
            'draft'            => ['next_role' => 'Petugas Pembelian (Purchasing)', 'next_action' => 'Lengkapi vendor & item lalu ajukan PO'],
            'pending_approval' => ['next_role' => 'Supervisor / Manajer', 'next_action' => 'Setujui atau tolak Purchase Order'],
            'approved'         => ['next_role' => 'Petugas Gudang', 'next_action' => 'Terima barang dari pemasok melalui Penerimaan Barang (GR)'],
            'sent'             => ['next_role' => 'Petugas Gudang', 'next_action' => 'Terima barang dari pemasok melalui Penerimaan Barang (GR)'],
            'partially_received' => ['next_role' => 'Petugas Gudang', 'next_action' => 'Lanjutkan penerimaan sisa barang (GR)'],
            'received'         => ['next_role' => 'Finance / Treasury', 'next_action' => 'Verifikasi faktur pemasok dan proses pelunasan'],
            'cancelled'        => ['next_role' => '-', 'next_action' => 'PO dibatalkan'],
        ],
        'material_requisition' => [
            'draft'     => ['next_role' => 'Production Manager', 'next_action' => 'Ajukan permintaan bahan (MR) ke Gudang'],
            'submitted' => ['next_role' => 'Petugas Gudang', 'next_action' => 'Periksa stok & keluarkan bahan baku (atau ajukan PR jika stok kurang)'],
            'approved'  => ['next_role' => 'Petugas Gudang', 'next_action' => 'Keluarkan bahan baku dari gudang ke lantai produksi'],
            'issued'    => ['next_role' => 'Production Manager', 'next_action' => 'Jalankan produksi dan catat realisasi hasil produksi'],
            'cancelled' => ['next_role' => '-', 'next_action' => 'MR dibatalkan'],
        ],
        'production_order' => [
            'draft'            => ['next_role' => 'Production Manager', 'next_action' => 'Finalisasi rencana bahan & mesin lalu terbitkan SPK'],
            'pending_approval' => ['next_role' => 'Supervisor / Manajer', 'next_action' => 'Setujui atau tolak Perintah Kerja Produksi (SPK)'],
            'approved'         => ['next_role' => 'Production Manager & Petugas Gudang', 'next_action' => 'Ajukan MR / proses Pengeluaran Bahan Baku dari gudang'],
            'waiting_material' => ['next_role' => 'Petugas Gudang & Purchasing', 'next_action' => 'Ajukan PR pengadaan bahan kurang, terima barang (GR), lalu keluarkan bahan'],
            'in_progress'      => ['next_role' => 'Production Manager', 'next_action' => 'Catat aktivitas mesin & realisasi output produksi'],
            'waiting_qc'       => ['next_role' => 'Petugas QC', 'next_action' => 'Lakukan inspeksi mutu (Pass / Rework / Reject)'],
            'rework'           => ['next_role' => 'Production Manager', 'next_action' => 'Lakukan pengerjaan ulang dan catat ulang realisasi'],
            'completed'        => ['next_role' => 'Finance / Akuntansi', 'next_action' => 'Verifikasi & tutup HPP produksi pada Laporan Produksi & HPP'],
            'cancelled'        => ['next_role' => '-', 'next_action' => 'SPK dibatalkan'],
        ],
        'sales_order' => [
            'draft'            => ['next_role' => 'Petugas Penjualan', 'next_action' => 'Lengkapi pesanan lalu ajukan / terbitkan Sales Order'],
            'pending_approval' => ['next_role' => 'Supervisor / Manajer', 'next_action' => 'Setujui atau tolak Sales Order / Credit Override'],
            'approved'         => ['next_role' => 'Petugas Gudang', 'next_action' => 'Siapkan barang & terbitkan Surat Jalan (DO)'],
            'picking'          => ['next_role' => 'Petugas Gudang', 'next_action' => 'Selesaikan picking & kirim barang melalui Surat Jalan (DO)'],
            'packed'           => ['next_role' => 'Petugas Gudang', 'next_action' => 'Kirim barang & konfirmasi Surat Jalan (DO)'],
            'shipped'          => ['next_role' => 'Finance / Treasury', 'next_action' => 'Terbitkan Faktur Penjualan & pantau piutang'],
            'completed'        => ['next_role' => 'Finance / Treasury', 'next_action' => 'Terbitkan Faktur & catat pelunasan pelanggan jika belum lunas'],
            'cancelled'        => ['next_role' => '-', 'next_action' => 'Sales Order dibatalkan'],
        ],
    ];

    $statusKey = strtolower(trim((string)$status));
    if (isset($map[$docType][$statusKey])) {
        return $map[$docType][$statusKey];
    }
    return ['next_role' => '-', 'next_action' => 'Pantau status dokumen'];
}

function renderWorkflowBanner($docType, $status, $extraNote = '') {
    $info = getWorkflowStepInfo($docType, $status);
    $badge = getStatusBadge($status);
    $noteHtml = $extraNote !== '' ? '<div style="font-size:12px; color:#475569; margin-top:4px;">' . e($extraNote) . '</div>' : '';
    return '
    <div class="card" style="margin-bottom: 16px; border-left: 4px solid #2563eb; background: #f8fafc;">
        <div class="card-body" style="padding: 12px 16px; display: flex; flex-wrap: wrap; gap: 16px; align-items: center; justify-content: space-between;">
            <div>
                <div style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 700;">Status Transaksi</div>
                <div style="margin-top: 3px;">' . $badge . '</div>
            </div>
            <div>
                <div style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 700;">Penanggung Jawab Berikutnya</div>
                <div style="margin-top: 3px; font-weight: 700; color: #1e293b;">' . e($info['next_role']) . '</div>
            </div>
            <div style="flex: 1; min-width: 240px;">
                <div style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 700;">Tindakan Selanjutnya</div>
                <div style="margin-top: 3px; font-size: 13px; color: #0f172a; font-weight: 600;">' . e($info['next_action']) . '</div>
                ' . $noteHtml . '
            </div>
        </div>
    </div>';
}

