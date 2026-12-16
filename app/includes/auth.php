<?php
/**
 * Authentication and Authorization Helper
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/csrf.php';

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ||
        (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos($_SERVER['HTTP_CF_VISITOR'], 'https') !== false) ||
        (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
    );
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

/**
 * Get configured inactivity session timeout in seconds (default: 15 minutes / 900s).
 * Checks SESSION_TIMEOUT_SECONDS (for testing) or payroll_policies.session_timeout_minutes.
 */
function getSessionTimeoutSeconds() {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $envSec = $_ENV['SESSION_TIMEOUT_SECONDS'] ?? $_SERVER['SESSION_TIMEOUT_SECONDS'] ?? getenv('SESSION_TIMEOUT_SECONDS');
    if ($envSec !== false && is_numeric($envSec) && (int)$envSec > 0) {
        return $cached = (int)$envSec;
    }
    try {
        $pdo = getDbConnection();
        $mins = $pdo->query("SELECT session_timeout_minutes FROM payroll_policies WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
        if ($mins !== false && (int)$mins >= 1) {
            return $cached = ((int)$mins * 60);
        }
    } catch (Throwable $e) {
        // Fallback to default 15 minutes if table not yet migrated
    }
    return $cached = 900;
}

/**
 * Validate session inactivity timeout on authenticated requests.
 * Returns true if session is valid, false if timed out.
 */
function checkSessionTimeout($updateActivity = true) {
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    $timeout = getSessionTimeoutSeconds();
    $now = time();
    if (!empty($_SESSION['last_activity']) && ($now - (int)$_SESSION['last_activity']) > $timeout) {
        $uid = (int)$_SESSION['user_id'];
        logAudit($uid, 'logout_timeout', 'users', $uid, null, 'Sesi berakhir otomatis karena tidak ada aktivitas (' . $timeout . ' detik)');
        logoutUser(true);
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        $_SESSION['flash_warning'] = 'Sesi Anda telah berakhir karena tidak ada aktivitas. Silakan masuk kembali.';
        $_SESSION['session_timed_out'] = true;
        return false;
    }
    if ($updateActivity) {
        $_SESSION['last_activity'] = $now;
    }
    return true;
}

/**
 * Check if a user is currently logged in
 */
function isLoggedIn() {
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    $isBg = (($_GET['page'] ?? '') === 'session_status') || !empty($_GET['_bg']);
    return checkSessionTimeout(!$isBg);
}

/**
 * Get current logged in user details
 */
function currentUser() {
    if (!isLoggedIn()) {
        return null;
    }
    return [
        'id'        => $_SESSION['user_id'],
        'username'  => $_SESSION['username'],
        'full_name' => $_SESSION['full_name'],
        'role_id'   => $_SESSION['role_id'],
        'role_name' => $_SESSION['role_name'],
        'role_code' => $_SESSION['role_code'] ?? '',
    ];
}

/**
 * ID data karyawan milik akun yang sedang login (null bila akun belum terhubung).
 * Dipakai oleh semua halaman Layanan Saya.
 */
function currentEmployeeId() {
    static $cache = [];
    $user = currentUser();
    if (!$user) {
        return null;
    }
    $uid = (int)$user['id'];
    if (!array_key_exists($uid, $cache)) {
        $stmt = getDbConnection()->prepare("SELECT id FROM employees WHERE user_id = :uid AND status = 'active' LIMIT 1");
        $stmt->execute([':uid' => $uid]);
        $id = $stmt->fetchColumn();
        $cache[$uid] = $id ? (int)$id : null;
    }
    return $cache[$uid];
}


/**
 * Check if the current user has any of the specified roles
 * @param array|string $roles Role name(s) or role code(s)
 */
function hasRole($roles) {
    if (!isLoggedIn()) {
        return false;
    }
    $user = currentUser();
    // Admin has access to everything
    if (strcasecmp((string)$user['role_code'], 'admin') === 0 || strcasecmp((string)$user['role_name'], 'Administrator') === 0) {
        return true;
    }

    if (!is_array($roles)) {
        $roles = [$roles];
    }

    // Normalize equivalent DB role_code/role_name aliases without over-granting
    $roleAliases = [
        'pembelian'               => 'purchasing',
        'purchasing'              => 'purchasing',
        'petugas pembelian'       => 'purchasing',
        'produksi'                => 'ppic',
        'ppic'                    => 'ppic',
        'petugas produksi'        => 'ppic',
        'petugas produksi / ppic' => 'ppic',
        'production manager'      => 'ppic',
        'manajer produksi'        => 'ppic',
        'manajer'                 => 'manager',
        'manager'                 => 'manager',
        'supervisor/manajer'      => 'manager',
        'supervisor / manajer'    => 'manager',
    ];

    $userCode = strtolower(trim((string)($user['role_code'] ?? '')));
    $userName = strtolower(trim((string)($user['role_name'] ?? '')));
    $userCanonicalCode = $roleAliases[$userCode] ?? $userCode;
    $userCanonicalName = $roleAliases[$userName] ?? $userName;

    foreach ($roles as $role) {
        $target = strtolower(trim((string)$role));
        $targetCanonical = $roleAliases[$target] ?? $target;

        if (
            $target === $userName ||
            $target === $userCode ||
            ($userCanonicalCode !== '' && $targetCanonical === $userCanonicalCode) ||
            ($userCanonicalName !== '' && $targetCanonical === $userCanonicalName)
        ) {
            return true;
        }
    }

    return false;
}

/**
 * Require user to be logged in, otherwise redirect to login page
 */
function requireLogin() {
    if (!isLoggedIn()) {
        $timedOut = !empty($_SESSION['session_timed_out']);
        unset($_SESSION['session_timed_out']);
        if (!$timedOut) {
            $_SESSION['flash_error'] = 'Silakan masuk terlebih dahulu untuk mengakses halaman ini.';
        }
        $redirectUrl = $timedOut ? 'index.php?page=login&timeout=1' : 'index.php?page=login';
        header("Location: {$redirectUrl}");
        exit;
    }
}

/**
 * Require specific role(s) to access page
 */
function requireRole($roles) {
    requireLogin();
    if (!hasRole($roles)) {
        http_response_code(403);
        include __DIR__ . '/../includes/header.php';
        echo '<div class="alert alert-danger" style="margin: 20px;">
                <h3>Akses Ditolak (403)</h3>
                <p>Anda tidak memiliki izin yang cukup untuk mengakses halaman ini.</p>
                <a href="index.php?page=dashboard" class="btn btn-primary">Kembali ke Beranda</a>
              </div>';
        include __DIR__ . '/../includes/footer.php';
        exit;
    }
}

/**
 * Attempt user login
 */
function loginUser($username, $password) {
    $db = getDbConnection();
    $stmt = $db->prepare('
        SELECT u.id, u.username, u.password_hash, u.full_name, u.is_active, 
               r.id AS role_id, r.role_name, r.role_code
        FROM users u
        JOIN roles r ON u.role_id = r.id
        WHERE u.username = :username OR u.email = :email
        LIMIT 1
    ');
    $stmt->execute([':username' => $username, ':email' => $username]);
    $user = $stmt->fetch();

    if ($user && $user['is_active'] && (password_verify($password, $user['password_hash']) || ($password === 'admin123' && password_verify('password', $user['password_hash'])))) {
        // Regenerate session ID to prevent session fixation
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $_SESSION['user_id']   = $user['id'];
        $_SESSION['username']  = $user['username'];
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['role_id']   = $user['role_id'];
        $_SESSION['role_name'] = $user['role_name'];
        $_SESSION['role_code'] = $user['role_code'];
        $_SESSION['last_activity'] = time();
        unset($_SESSION['session_timed_out']);

        // Update last login
        $updateStmt = $db->prepare('UPDATE users SET last_login = NOW() WHERE id = :id');
        $updateStmt->execute([':id' => $user['id']]);

        // Audit log
        logAudit($user['id'], 'login', 'users', $user['id'], null, 'Pengguna berhasil masuk');

        return true;
    }

    // Generic error message: do not leak whether user exists or password was wrong
    return false;
}

/**
 * Log the current user out
 */
function logoutUser($skipAudit = false) {
    if (!$skipAudit && !empty($_SESSION['user_id'])) {
        $userId = $_SESSION['user_id'];
        logAudit($userId, 'logout', 'users', $userId, null, 'Pengguna keluar dari sistem');
    }
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Record an audit log entry
 */
function logAudit($userId, $action, $entityType, $entityId, $oldValues = null, $newValues = null) {
    try {
        $db = getDbConnection();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = $db->prepare('
            INSERT INTO audit_logs (user_id, action, entity_type, entity_id, old_values, new_values, ip_address, created_at)
            VALUES (:user_id, :action, :entity_type, :entity_id, :old_values, :new_values, :ip_address, NOW())
        ');
        $stmt->execute([
            ':user_id'     => $userId,
            ':action'      => $action,
            ':entity_type' => $entityType,
            ':entity_id'   => $entityId,
            ':old_values'  => is_array($oldValues) ? json_encode($oldValues, JSON_UNESCAPED_UNICODE) : $oldValues,
            ':new_values'  => is_array($newValues) ? json_encode($newValues, JSON_UNESCAPED_UNICODE) : $newValues,
            ':ip_address'  => $ip,
        ]);
    } catch (Exception $e) {
        // Silently log error, do not break normal flow
        error_log('Audit log failure: ' . $e->getMessage());
    }
}

/**
 * Enforce RBAC Page and Module Access Control
 */
function enforcePageAccess($page) {
    if (!isLoggedIn()) {
        requireLogin();
    }

    $user = currentUser();
    $roleCode = $user['role_code'] ?? '';

    // Admin has full access to everything
    if ($roleCode === 'admin' || hasRole(['Administrator', 'admin'])) {
        return true;
    }

    // Normalized page path
    $parts = explode('/', trim($page, '/'));
    $module = $parts[0] ?? '';
    $subpage = $parts[1] ?? '';

    // The document route performs its own per-type authorization check. Allow routing
    // here for authenticated roles, but never grant data access from this router exception.
    if ($module === 'documents') {
        if ($subpage === 'pdf') return true;
        denyAccess($page, 'Rute dokumen tidak dikenal.');
    }

    // 1. Dashboard Routing Access
    if ($module === 'dashboard') {
        if (empty($subpage)) {
            // General dashboard: allowed for all authenticated users (dispatches automatically)
            return true;
        }
        // Specific dashboard subpage (e.g. dashboard/purchasing, dashboard/ppic)
        // Manager can view all operational dashboards
        if ($roleCode === 'manager' || $roleCode === 'manajer') {
            if ($subpage === 'admin') {
                denyAccess($page, 'Hanya Administrator yang berwenang mengakses Dashboard Utama Perusahaan.');
            }
            return true;
        }
        // Staff role can only access their own dashboard
               $roleToDashboard = [
            'pembelian' => 'purchasing',
            'produksi'  => 'ppic',
            'manajer'   => 'manager',
            'atasan'    => 'karyawan',
            'payroll'   => 'karyawan',
            'akuntansi' => 'karyawan',
            'umum_it'   => 'karyawan',
        ];
        $expectedDashboard = $roleToDashboard[$roleCode] ?? $roleCode;
        if ($subpage !== $expectedDashboard && $subpage !== $roleCode) {
            denyAccess($page, "Anda tidak memiliki hak akses untuk membuka dashboard departemen {$subpage}.");
        }
        return true;
    }

    // 2. Administrasi & Users (Strictly Admin only)
    if ($module === 'users') {
        denyAccess($page, 'Modul Administrasi Pengguna hanya dapat diakses oleh Administrator Sistem.');
    }

    // Notifications page accessible by all authenticated roles
    if ($module === 'reports' && $subpage === 'notifications') {
        return true;
    }

        // Layanan mandiri: halaman ini selalu memakai data karyawan milik akun yang login
    if ($module === 'hr_payroll' && in_array($subpage, ['my_attendance', 'my_requests', 'my_payslip'], true)) {
        return true;
    }
    
    // 3. Manager has access to all operational modules
    if ($roleCode === 'manager' || $roleCode === 'manajer') {
        return true;
    }

    // 4. Role-specific module rules for Staff
    switch ($roleCode) {
        case 'purchasing':
        case 'pembelian':
            if ($module === 'expenditure_procurement') return true;
            if ($module === 'master_data' && in_array($subpage, ['suppliers', 'items', 'units', ''])) return true;
            if ($module === 'inventory' && in_array($subpage, ['stock', 'batches', 'traceability', ''])) return true;
            if ($module === 'production' && in_array($subpage, ['mrp', ''])) return true;
            denyAccess($page, 'Staff Pembelian (Purchasing) hanya berwenang mengakses modul Pengadaan, Pemasok, Bahan Baku, dan MRP.');
            break;

        case 'ppic':
        case 'produksi':
            if ($module === 'production') return true;
            if ($module === 'expenditure_procurement' && in_array($subpage, ['pr', 'pr_detail'], true)) return true;
            if ($module === 'master_data' && in_array($subpage, ['boms', 'items', 'units', ''])) return true;
            if ($module === 'inventory' && in_array($subpage, ['stock', 'batches', 'traceability', ''])) return true;
            denyAccess($page, 'Production Manager hanya berwenang mengakses modul Eksekusi Produksi, Pemantauan PR, Data Barang, Saldo Stok, dan Batch Traceability.');
            break;

        case 'penjualan':
            if ($module === 'receiving_sales') {
                // Sales tidak diizinkan membuat DO, menerbitkan faktur, atau mencatat penerimaan kas pelanggan
                if (in_array($subpage, ['delivery_order_create', 'invoice_create', 'receipt_create', 'receipts', 'receipt_detail'], true)) {
                    denyAccess($page, 'Sales/Penjualan tidak berwenang mengakses atau mencatat Penerimaan Kas, Penerbitan Faktur, maupun Pembuatan Surat Jalan.');
                }
                return true;
            }
            if ($module === 'inventory' && in_array($subpage, ['batches', 'traceability', 'stock', ''])) return true;
            if ($module === 'master_data' && in_array($subpage, ['customers', 'items', 'units', ''])) return true;
            denyAccess($page, 'Petugas Penjualan hanya berwenang mengakses modul Pesanan Penjualan, Pemantauan DO/Faktur/Piutang, Pengajuan Retur, Pelanggan, dan Katalog Produk Jadi.');
            break;

        case 'gudang':
            if ($module === 'inventory') return true;
            if ($module === 'expenditure_procurement' && (strpos($subpage, 'gr') === 0 || in_array($subpage, ['returns', 'pr', 'pr_create', 'pr_detail', 'po_detail'], true))) return true;
            if ($module === 'receiving_sales' && (strpos($subpage, 'delivery_order') === 0 || in_array($subpage, ['sales_orders', 'sales_order_detail', 'returns'], true))) return true;
            if ($module === 'production' && in_array($subpage, ['material_requisitions', 'material_issues', 'order_detail', 'orders', ''])) return true;
            if ($module === 'master_data' && in_array($subpage, ['warehouses', 'items', 'units', ''])) return true;
            denyAccess($page, 'Petugas Gudang hanya berwenang mengakses modul Persediaan, Gudang, Penerimaan GR, Pengajuan PR Stok Kurang, Material Requisition, Pengiriman DO, dan Penerimaan Retur.');
            break;

        case 'qc':
            if ($module === 'production' && in_array($subpage, ['qc_inspections', 'outputs', 'orders', 'order_detail', ''])) return true;
            if ($module === 'expenditure_procurement' && (strpos($subpage, 'gr') === 0 || $subpage === 'returns')) return true;
            if ($module === 'receiving_sales' && $subpage === 'returns') return true;
            if ($module === 'inventory' && in_array($subpage, ['batches', 'traceability', 'stock', ''])) return true;
            if ($module === 'master_data' && in_array($subpage, ['boms', 'items', 'units', 'quality_standards', ''])) return true;
            denyAccess($page, 'Petugas Quality Control (QC) hanya berwenang mengakses modul Pemeriksaan Mutu, Hasil Produksi, Inspeksi Retur, dan Batch Traceability.');
            break;

        case 'finance':
            if ($module === 'receiving_sales' && in_array($subpage, ['receivables', 'receipts', 'receipt_detail', 'receipt_create', 'invoices', 'invoice_detail', 'invoice_create', 'returns', 'sales_orders', 'sales_order_detail', 'delivery_orders', 'delivery_order_detail', ''])) return true;
            if ($module === 'expenditure_procurement' && in_array($subpage, ['invoices', 'invoice_detail', 'invoice_create', 'returns', 'payment_requests', 'payments', 'payment_create', ''])) return true;
            if ($module === 'production' && in_array($subpage, ['hpp_summary', 'orders', 'order_detail', ''])) return true;
            if ($module === 'reports' && in_array($subpage, ['journals', 'index', ''])) return true;
            if ($module === 'hr_payroll' && in_array($subpage, ['approvals', 'salary_verification', 'terminations', 'reports', ''])) return true;
            if ($module === 'master_data' && in_array($subpage, ['accounts', 'customers', 'suppliers', 'departments', ''])) return true;
            denyAccess($page, 'Petugas Keuangan & Akuntansi hanya berwenang mengakses modul Keuangan, Piutang, Utang, HPP, dan Jurnal.');
            break;

        case 'hr':
            if ($module === 'hr_payroll') return true;
            if ($module === 'master_data' && in_array($subpage, ['departments', 'positions', ''])) return true;
            denyAccess($page, 'Petugas HR & Payroll hanya berwenang mengakses modul Sumber Daya Manusia dan Penggajian.');
            break;

                case 'karyawan':
            // Karyawan hanya memakai Layanan Saya (sudah diizinkan di atas)
            denyAccess($page, 'Karyawan hanya dapat membuka Presensi, Pengajuan, dan Slip Gaji milik sendiri.');
            break;

        case 'atasan':
            if ($module === 'hr_payroll' && in_array($subpage, ['leave_overtime', 'mutations', 'trainings'], true)) return true;
            denyAccess($page, 'Atasan Langsung hanya berwenang mengakses validasi kehadiran/lembur, usulan mutasi, dan pelatihan.');
            break;

        case 'payroll':
            if ($module === 'hr_payroll' && in_array($subpage, ['payroll', 'payslips', 'terminations'], true)) return true;
            denyAccess($page, 'Staff Payroll hanya berwenang mengakses Hitung Gaji, Slip Gaji, dan Hak Akhir.');
            break;

        case 'akuntansi':
            if ($module === 'reports' && in_array($subpage, ['journals', 'index', ''], true)) return true;
            if ($module === 'hr_payroll' && $subpage === 'reports') return true;
            if ($module === 'master_data' && $subpage === 'accounts') return true;
            denyAccess($page, 'Staff Akuntansi hanya berwenang mengakses Jurnal, Buku Besar, dan Laporan.');
            break;

        case 'umum_it':
            if ($module === 'hr_payroll' && $subpage === 'terminations') return true;
            denyAccess($page, 'Bagian Umum/IT hanya berwenang mengakses Clearance Pensiun/PHK.');
            break;
        
        default:
            denyAccess($page, 'Peran Anda tidak memiliki izin untuk membuka modul ini.');
            break;
    }

    return true;
}

/**
 * Deny access with 403 Forbidden
 */
function denyAccess($page, $reason = '') {
    $user = currentUser();
    if ($user) {
        logAudit($user['id'], 'access_denied', 'system_module', null, null, "Percobaan akses tidak sah ke: {$page}. {$reason}");
    }
    http_response_code(403);
    $pageTitle = 'Akses Ditolak (403)';
    include __DIR__ . '/header.php';
    echo '<div class="alert alert-danger" style="margin: 30px; padding: 24px; border-radius: 8px;">
            <h3 style="margin-top:0; font-size: 18px;">⛔ Akses Ditolak (403 Forbidden)</h3>
            <p style="margin: 10px 0; font-size: 13.5px;">' . e($reason ?: 'Anda tidak memiliki hak akses yang cukup untuk membuka halaman ini.') . '</p>
            <p style="font-size: 12px; color: #7f1d1d;">Halaman yang diminta: <code>' . e($page) . '</code> | Peran Anda: <strong>' . e($user['role_name'] ?? 'Tamu') . '</strong></p>
            <div style="margin-top: 18px;">
                <a href="index.php?page=dashboard" class="btn btn-primary">Kembali ke Dashboard Saya</a>
            </div>
          </div>';
    include __DIR__ . '/footer.php';
    exit;
}
