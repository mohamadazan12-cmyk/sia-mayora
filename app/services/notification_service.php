<?php
/**
 * Notification Service
 * Sistem Informasi Akuntansi PT Mayora Indah Tbk.
 * Manages notifications for all 9 user roles with persistence,
 * unread badges, instant mark-as-read, per-recipient read tracking,
 * workflow hooks, and reconciliation.
 */

require_once __DIR__ . '/../config/database.php';

class NotificationService {

    private static $reconciled = false;

    /**
     * Normalize role name or code to standard slug
     */
    public static function normalizeRoleCode($role) {
        $r = strtolower(trim((string)$role));
        $map = [
            'admin'                       => 'admin',
            'administrator'               => 'admin',
            'administrator sistem'        => 'admin',
            'purchasing'                  => 'purchasing',
            'pembelian'                   => 'purchasing',
            'petugas pembelian'           => 'purchasing',
            'staf purchasing'             => 'purchasing',
            'ppic'                        => 'ppic',
            'produksi'                    => 'ppic',
            'petugas produksi / ppic'     => 'ppic',
            'ppic & produksi'             => 'ppic',
            'production manager'          => 'ppic',
            'manajer produksi'            => 'ppic',
            'penjualan'                   => 'penjualan',
            'sales'                       => 'penjualan',
            'petugas penjualan / piutang' => 'penjualan',
            'gudang'                      => 'gudang',
            'warehouse'                   => 'gudang',
            'petugas gudang'              => 'gudang',
            'qc'                          => 'qc',
            'qa'                          => 'qc',
            'petugas qc'                  => 'qc',
            'finance'                     => 'finance',
            'keuangan'                    => 'finance',
            'petugas keuangan / finance'  => 'finance',
            'finance/treasury'            => 'finance',
            'hr'                          => 'hr',
            'hrd'                         => 'hr',
            'hr / payroll'                => 'hr',
            'manager'                     => 'manager',
            'manajer'                     => 'manager',
            'supervisor / manajer'        => 'manager',
            'supervisor/manajer'          => 'manager',
            'karyawan'                    => 'karyawan',
            'atasan'                      => 'atasan',
            'atasan langsung'             => 'atasan',
            'payroll'                     => 'payroll',
            'staff payroll'               => 'payroll',
            'akuntansi'                   => 'akuntansi',
            'staff akuntansi'             => 'akuntansi',
            'umum_it'                     => 'umum_it',
            'bagian umum/it'              => 'umum_it',
        ];
        return $map[$r] ?? $r;
    }

    /**
     * Get list of acceptable role aliases for a role
     */
    public static function getRoleAliases($role) {
        $norm = self::normalizeRoleCode($role);
        $aliases = [$norm];
        if ($norm === 'purchasing') {
            $aliases = ['purchasing', 'pembelian', 'Petugas Pembelian'];
        } elseif ($norm === 'ppic') {
            $aliases = ['ppic', 'produksi', 'Petugas Produksi / PPIC', 'Production Manager'];
        } elseif ($norm === 'penjualan') {
            $aliases = ['penjualan', 'sales', 'Petugas Penjualan / Piutang'];
        } elseif ($norm === 'manager') {
            $aliases = ['manager', 'manajer', 'Supervisor / Manajer', 'Supervisor/Manajer'];
        } elseif ($norm === 'admin') {
            $aliases = ['admin', 'administrator', 'Administrator Sistem'];
        } elseif ($norm === 'finance') {
            $aliases = ['finance', 'keuangan', 'Petugas Keuangan / Finance', 'Finance/Treasury'];
        } elseif ($norm === 'hr') {
            $aliases = ['hr', 'hrd', 'HR / Payroll'];
        } elseif ($norm === 'gudang') {
            $aliases = ['gudang', 'warehouse', 'Petugas Gudang'];
        } elseif ($norm === 'qc') {
            $aliases = ['qc', 'qa', 'Petugas QC'];
        } elseif ($norm === 'karyawan') {
            $aliases = ['karyawan', 'Karyawan'];
        } elseif ($norm === 'atasan') {
            $aliases = ['atasan', 'Atasan Langsung'];
        } elseif ($norm === 'payroll') {
            $aliases = ['payroll', 'Staff Payroll'];
        } elseif ($norm === 'akuntansi') {
            $aliases = ['akuntansi', 'Staff Akuntansi'];
        } elseif ($norm === 'umum_it') {
            $aliases = ['umum_it', 'Bagian Umum/IT'];
        }
        return array_values(array_unique($aliases));
    }

    /**
     * Send notification to a specific user or role
     *
     * @param array $data [
     *   'user_id'    => ?int,
     *   'role_code'  => ?string,
     *   'title'      => string,
     *   'message'    => string,
     *   'type'       => string ('info'|'warning'|'success'|'danger'),
     *   'category'   => string ('procurement'|'production'|'qc'|'inventory'|'finance'|'hr'|'system'),
     *   'link'       => ?string,
     *   'ref_type'   => ?string,
     *   'ref_id'     => ?int
     * ]
     * @return int|false Notification ID
     */
    public static function create($data) {
        $pdo = getDbConnection();

        $userId = !empty($data['user_id']) ? (int)$data['user_id'] : null;
        $rawRole = !empty($data['role_code']) ? trim($data['role_code']) : null;
        $roleCode = $rawRole ? self::normalizeRoleCode($rawRole) : null;
        $title = trim($data['title'] ?? 'Pemberitahuan Sistem');
        $message = trim($data['message'] ?? '');
        $type = in_array($data['type'] ?? '', ['info', 'warning', 'success', 'danger']) ? $data['type'] : 'info';
        $category = trim($data['category'] ?? 'system');
        $link = !empty($data['link']) ? trim($data['link']) : null;
        $refType = !empty($data['ref_type']) ? trim($data['ref_type']) : null;
        $refId = !empty($data['ref_id']) ? (int)$data['ref_id'] : null;

        // Prevent duplicate spam: check if identical notification exists within the last 5 minutes
        if ($refType && $refId) {
            $checkSql = "SELECT id FROM notifications 
                WHERE ref_type = ? AND ref_id = ? AND is_read = 0
                AND created_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)";
            $params = [$refType, $refId];

            if ($userId !== null) {
                $checkSql .= " AND user_id = ?";
                $params[] = $userId;
            } elseif ($roleCode !== null) {
                $checkSql .= " AND user_id IS NULL AND role_code = ?";
                $params[] = $roleCode;
            }

            $checkSql .= " LIMIT 1";
            $checkStmt = $pdo->prepare($checkSql);
            $checkStmt->execute($params);
            if ($checkStmt->fetch()) {
                return false; // Skip duplicate notification
            }
        }

        $stmt = $pdo->prepare("INSERT INTO notifications 
            (user_id, role_code, title, message, type, category, link, ref_type, ref_id, is_read, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NOW())");
        
        $stmt->execute([
            $userId,
            $roleCode,
            $title,
            $message,
            $type,
            $category,
            $link,
            $refType,
            $refId
        ]);

        return (int)$pdo->lastInsertId();
    }

    /**
     * Get unread notification count for a user and their role
     */
    public static function getUnreadCount($user) {
        if (empty($user)) return 0;

        if (!self::$reconciled) {
            self::$reconciled = true;
            try {
                self::reconcilePendingTransactions();
            } catch (Exception $e) {}
        }

        $pdo = getDbConnection();

        $userId = (int)($user['id'] ?? 0);
        $roleSource = !empty($user['role_code']) ? $user['role_code'] : ($user['role_name'] ?? '');
        $roleCode = self::normalizeRoleCode($roleSource);
        $roleAliases = self::getRoleAliases($roleCode);

        $inClause = "'" . implode("','", array_map('addslashes', $roleAliases)) . "'";

        // Check if notification_reads table exists
        $hasReadsTable = true;
        try {
            $pdo->query("SELECT 1 FROM notification_reads LIMIT 1");
        } catch (Exception $e) {
            $hasReadsTable = false;
        }

        if ($hasReadsTable) {
            $sql = "SELECT COUNT(*) FROM notifications n
                    LEFT JOIN notification_reads nr ON n.id = nr.notification_id AND nr.user_id = ?
                    WHERE n.is_read = 0 AND nr.id IS NULL
                    AND (
                        (n.user_id = ?)
                        OR
                        (n.user_id IS NULL AND n.role_code IN ($inClause))
                    )";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$userId, $userId]);
            return (int)$stmt->fetchColumn();
        } else {
            $sql = "SELECT COUNT(*) FROM notifications 
                    WHERE is_read = 0 
                    AND (user_id = ? OR (user_id IS NULL AND role_code IN ($inClause)))";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$userId]);
            return (int)$stmt->fetchColumn();
        }
    }

    /**
     * Get recent notifications for topbar dropdown
     */
    public static function getRecent($user, $limit = 5) {
        if (empty($user)) return [];
        $pdo = getDbConnection();

        $userId = (int)($user['id'] ?? 0);
        $roleSource = !empty($user['role_code']) ? $user['role_code'] : ($user['role_name'] ?? '');
        $roleCode = self::normalizeRoleCode($roleSource);
        $roleAliases = self::getRoleAliases($roleCode);

        $inClause = "'" . implode("','", array_map('addslashes', $roleAliases)) . "'";

        $hasReadsTable = true;
        try {
            $pdo->query("SELECT 1 FROM notification_reads LIMIT 1");
        } catch (Exception $e) {
            $hasReadsTable = false;
        }

        if ($hasReadsTable) {
            $sql = "SELECT n.*, 
                    CASE 
                        WHEN n.user_id = ? THEN n.is_read
                        ELSE (CASE WHEN nr.id IS NOT NULL THEN 1 ELSE n.is_read END)
                    END AS user_is_read
                    FROM notifications n
                    LEFT JOIN notification_reads nr ON n.id = nr.notification_id AND nr.user_id = ?
                    WHERE (
                        (n.user_id = ?)
                        OR
                        (n.user_id IS NULL AND n.role_code IN ($inClause))
                    )
                    ORDER BY user_is_read ASC, n.created_at DESC 
                    LIMIT " . (int)$limit;
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$userId, $userId, $userId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['is_read'] = (int)$r['user_is_read'];
            }
            return $rows;
        } else {
            $sql = "SELECT * FROM notifications 
                    WHERE (user_id = ? OR (user_id IS NULL AND role_code IN ($inClause)))
                    ORDER BY is_read ASC, created_at DESC 
                    LIMIT " . (int)$limit;
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$userId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    /**
     * Mark a single notification as read
     */
    public static function markAsRead($notificationId, $user) {
        $pdo = getDbConnection();
        $userId = (int)($user['id'] ?? 0);

        try {
            $stmt = $pdo->prepare("INSERT INTO notification_reads (notification_id, user_id, read_at) 
                VALUES (?, ?, NOW()) 
                ON DUPLICATE KEY UPDATE read_at = NOW()");
            $stmt->execute([(int)$notificationId, $userId]);
        } catch (Exception $e) {
            // Table might not exist or fallback
        }

        // If personal notification, update base table as well
        $stmtBase = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND user_id = ?");
        $stmtBase->execute([(int)$notificationId, $userId]);

        return true;
    }

    /**
     * Mark all notifications as read for current user/role
     */
    public static function markAllAsRead($user) {
        $pdo = getDbConnection();
        $userId = (int)($user['id'] ?? 0);
        $roleSource = !empty($user['role_code']) ? $user['role_code'] : ($user['role_name'] ?? '');
        $roleCode = self::normalizeRoleCode($roleSource);
        $roleAliases = self::getRoleAliases($roleCode);

        $inClause = "'" . implode("','", array_map('addslashes', $roleAliases)) . "'";

        try {
            // Insert reads for all currently unread notifications visible to this user
            $pdo->prepare("
                INSERT IGNORE INTO notification_reads (notification_id, user_id, read_at)
                SELECT n.id, :uid, NOW()
                FROM notifications n
                LEFT JOIN notification_reads nr ON n.id = nr.notification_id AND nr.user_id = :uid2
                WHERE n.is_read = 0 AND nr.id IS NULL
                AND (
                    (n.user_id = :uid3)
                    OR
                    (n.user_id IS NULL AND n.role_code IN ($inClause))
                )
            ")->execute([':uid' => $userId, ':uid2' => $userId, ':uid3' => $userId]);
        } catch (Exception $e) {
            // Fallback
        }

        // Also mark personal notifications as read directly
        $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE is_read = 0 AND user_id = ?")
            ->execute([$userId]);

        return true;
    }

    /**
     * Auto-resolve/mark read notifications when an underlying transaction is completed/approved/rejected
     */
    public static function resolveNotification($refType, $refId) {
        if (empty($refType) || empty($refId)) return;
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE ref_type = ? AND ref_id = ? AND is_read = 0");
        $stmt->execute([$refType, (int)$refId]);
    }

    /**
     * Idempotently reconcile pending operational transactions into the notifications table
     * @return int Number of newly created reconciled notifications
     */
    public static function reconcilePendingTransactions() {
        $pdo = getDbConnection();
        $createdCount = 0;

        // 1. Employee Mutations with status 'Menunggu'
        $muts = $pdo->query("
            SELECT m.id, m.mutation_type, m.sk_number, m.effective_date, e.full_name as emp_name
            FROM employee_mutations m
            JOIN employees e ON m.employee_id = e.id
            WHERE m.status = 'Menunggu'
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($muts as $m) {
            $chk = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'employee_mutation' AND ref_id = ? LIMIT 1");
            $chk->execute([$m['id']]);
            if (!$chk->fetch()) {
                self::create([
                    'user_id'   => null,
                    'role_code' => 'manager',
                    'title'     => "Usulan Mutasi {$m['mutation_type']}: {$m['emp_name']}",
                    'message'   => "Pengajuan mutasi {$m['mutation_type']} untuk {$m['emp_name']} ({$m['sk_number']}) menunggu persetujuan Manajer.",
                    'type'      => 'warning',
                    'category'  => 'hr',
                    'link'      => 'index.php?page=hr_payroll/mutations',
                    'ref_type'  => 'employee_mutation',
                    'ref_id'    => (int)$m['id'],
                ]);
                $createdCount++;
            }
        }

        // 2. Employee Trainings with status 'Menunggu'
        $trainings = $pdo->query("
            SELECT t.id, t.training_code, t.training_name, t.budget, e.full_name as emp_name
            FROM employee_trainings t
            JOIN employees e ON t.employee_id = e.id
            WHERE t.status = 'Menunggu'
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($trainings as $t) {
            $chk = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'employee_training' AND ref_id = ? LIMIT 1");
            $chk->execute([$t['id']]);
            if (!$chk->fetch()) {
                self::create([
                    'user_id'   => null,
                    'role_code' => 'manager',
                    'title'     => "Pengajuan Pelatihan: {$t['training_name']}",
                    'message'   => "Pengajuan program pelatihan {$t['training_code']} ({$t['training_name']}) untuk {$t['emp_name']} menunggu persetujuan Manajer.",
                    'type'      => 'info',
                    'category'  => 'hr',
                    'link'      => 'index.php?page=hr_payroll/trainings',
                    'ref_type'  => 'employee_training',
                    'ref_id'    => (int)$t['id'],
                ]);
                $createdCount++;
            }
        }

        // 3. Employee Terminations with status 'Menunggu Persetujuan'
        $terms = $pdo->query("
            SELECT t.id, t.letter_number, t.termination_type, e.full_name as emp_name
            FROM employee_terminations t
            JOIN employees e ON t.employee_id = e.id
            WHERE t.status = 'Menunggu Persetujuan'
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($terms as $term) {
            $chk = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'employee_termination' AND ref_id = ? LIMIT 1");
            $chk->execute([$term['id']]);
            if (!$chk->fetch()) {
                self::create([
                    'user_id'   => null,
                    'role_code' => 'manager',
                    'title'     => "Pengajuan Hak Akhir: {$term['emp_name']}",
                    'message'   => "Berkas pengajuan hak akhir ({$term['letter_number']}) karyawan {$term['emp_name']} ({$term['termination_type']}) menunggu otorisasi Manajer.",
                    'type'      => 'danger',
                    'category'  => 'hr',
                    'link'      => 'index.php?page=hr_payroll/terminations',
                    'ref_type'  => 'employee_termination',
                    'ref_id'    => (int)$term['id'],
                ]);
                $createdCount++;
            }
        }

        // 4. Leave / Overtime Requests with status 'pending'
        $lvs = $pdo->query("
            SELECT lo.id, lo.request_number, lo.request_type, e.full_name as emp_name,
                   sup.user_id AS supervisor_user_id
            FROM leave_overtime_requests lo
            JOIN employees e ON lo.employee_id = e.id
            LEFT JOIN employees sup ON e.supervisor_id = sup.id
            WHERE lo.status = 'pending'
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($lvs as $lv) {
            $labelType = ($lv['request_type'] === 'leave' || $lv['request_type'] === 'cuti')
                ? 'Cuti'
                : ($lv['request_type'] === 'izin' ? 'Izin' : 'Lembur');

            // Notify assigned supervisor user if mapped, otherwise manager
            if (!empty($lv['supervisor_user_id'])) {
                $chkSup = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'leave_overtime' AND ref_id = ? AND user_id = ? LIMIT 1");
                $chkSup->execute([$lv['id'], (int)$lv['supervisor_user_id']]);
                if (!$chkSup->fetch()) {
                    self::create([
                        'user_id'   => (int)$lv['supervisor_user_id'],
                        'role_code' => null,
                        'title'     => "Pengajuan {$labelType}: {$lv['emp_name']}",
                        'message'   => "Permohonan {$labelType} ({$lv['request_number']}) dari {$lv['emp_name']} menunggu persetujuan Atasan Langsung.",
                        'type'      => 'info',
                        'category'  => 'hr',
                        'link'      => 'index.php?page=hr_payroll/leave_overtime',
                        'ref_type'  => 'leave_overtime',
                        'ref_id'    => (int)$lv['id'],
                    ]);
                    $createdCount++;
                }
            } else {
                $chkMgr = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'leave_overtime' AND ref_id = ? AND role_code = 'manager' LIMIT 1");
                $chkMgr->execute([$lv['id']]);
                if (!$chkMgr->fetch()) {
                    self::create([
                        'user_id'   => null,
                        'role_code' => 'manager',
                        'title'     => "Pengajuan {$labelType}: {$lv['emp_name']}",
                        'message'   => "Permohonan {$labelType} ({$lv['request_number']}) dari {$lv['emp_name']} menunggu persetujuan.",
                        'type'      => 'info',
                        'category'  => 'hr',
                        'link'      => 'index.php?page=hr_payroll/leave_overtime',
                        'ref_type'  => 'leave_overtime',
                        'ref_id'    => (int)$lv['id'],
                    ]);
                    $createdCount++;
                }
            }

            // HR notification for monitoring
            $chkHr = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'leave_overtime' AND ref_id = ? AND role_code = 'hr' LIMIT 1");
            $chkHr->execute([$lv['id']]);
            if (!$chkHr->fetch()) {
                self::create([
                    'user_id'   => null,
                    'role_code' => 'hr',
                    'title'     => "Pemantauan {$labelType}: {$lv['emp_name']}",
                    'message'   => "Permohonan {$labelType} ({$lv['request_number']}) dari {$lv['emp_name']} sedang menunggu persetujuan atasan.",
                    'type'      => 'info',
                    'category'  => 'hr',
                    'link'      => 'index.php?page=hr_payroll/leave_overtime',
                    'ref_type'  => 'leave_overtime',
                    'ref_id'    => (int)$lv['id'],
                ]);
                $createdCount++;
            }
        }

        // 5. Purchase Requisitions pending approval
        $prs = $pdo->query("
            SELECT pr.id, pr.pr_number, pr.total_estimated, u.full_name as requester_name
            FROM purchase_requisitions pr
            LEFT JOIN users u ON pr.requested_by = u.id
            WHERE pr.status = 'pending_approval'
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($prs as $pr) {
            $chk = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'purchase_requisition' AND ref_id = ? AND role_code = 'manager' LIMIT 1");
            $chk->execute([$pr['id']]);
            if (!$chk->fetch()) {
                self::create([
                    'user_id'   => null,
                    'role_code' => 'manager',
                    'title'     => "Pengajuan PR: {$pr['pr_number']}",
                    'message'   => "Permohonan pembelian {$pr['pr_number']} menunggu persetujuan Manajer.",
                    'type'      => 'warning',
                    'category'  => 'procurement',
                    'link'      => 'index.php?page=expenditure_procurement/pr_detail&id=' . (int)$pr['id'],
                    'ref_type'  => 'purchase_requisition',
                    'ref_id'    => (int)$pr['id'],
                ]);
                $createdCount++;
            }
        }

        // 6. Production Orders with pending action
        $pos = $pdo->query("
            SELECT po.id, po.po_number, po.status, i.name as product_name
            FROM production_orders po
            LEFT JOIN items i ON po.product_item_id = i.id
            WHERE po.status IN ('pending_approval', 'draft', 'waiting_material')
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($pos as $po) {
            $targetRole = ($po['status'] === 'pending_approval') ? 'manager' : 'ppic';
            $chk = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'production_order' AND ref_id = ? AND role_code = ? LIMIT 1");
            $chk->execute([$po['id'], $targetRole]);
            if (!$chk->fetch()) {
                $statusLabel = [
                    'pending_approval' => 'Menunggu Persetujuan Manajer',
                    'draft'            => 'Draft Siap Diproses',
                    'waiting_material' => 'Menunggu Pengeluaran Bahan Baku',
                ][$po['status']] ?? $po['status'];

                $notifType = ($po['status'] === 'pending_approval') ? 'warning' : 'info';

                self::create([
                    'user_id'   => null,
                    'role_code' => $targetRole,
                    'title'     => "Perintah Kerja: {$po['po_number']}",
                    'message'   => "SPK {$po['po_number']} ({$po['product_name']}) berstatus {$statusLabel}.",
                    'type'      => $notifType,
                    'category'  => 'production',
                    'link'      => 'index.php?page=production/order_detail&id=' . (int)$po['id'],
                    'ref_type'  => 'production_order',
                    'ref_id'    => (int)$po['id'],
                ]);
                $createdCount++;
            }
        }

        // 7. QC Inspections pending
        $qcs = $pdo->query("
            SELECT id, inspection_number, ref_type, ref_id
            FROM qc_inspections
            WHERE result = 'pending'
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($qcs as $qc) {
            $chk = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'qc_inspection' AND ref_id = ? AND role_code = 'qc' LIMIT 1");
            $chk->execute([$qc['id']]);
            if (!$chk->fetch()) {
                self::create([
                    'user_id'   => null,
                    'role_code' => 'qc',
                    'title'     => "Pemeriksaan Mutu: {$qc['inspection_number']}",
                    'message'   => "Inspeksi QC {$qc['inspection_number']} menunggu pengujian dan verifikasi laboratorium.",
                    'type'      => 'warning',
                    'category'  => 'qc',
                    'link'      => 'index.php?page=production/qc_inspections',
                    'ref_type'  => 'qc_inspection',
                    'ref_id'    => (int)$qc['id'],
                ]);
                $createdCount++;
            }
        }

        // 8. Sales Orders pending
        $sos = $pdo->query("
            SELECT so.id, so.so_number, so.status, c.name as customer_name
            FROM sales_orders so
            LEFT JOIN customers c ON so.customer_id = c.id
            WHERE so.status IN ('draft', 'pending_approval')
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($sos as $so) {
            $targetRole = ($so['status'] === 'pending_approval') ? 'manager' : 'penjualan';
            $chk = $pdo->prepare("SELECT id FROM notifications WHERE ref_type = 'sales_order' AND ref_id = ? AND role_code = ? LIMIT 1");
            $chk->execute([$so['id'], $targetRole]);
            if (!$chk->fetch()) {
                $statusLabel = ($so['status'] === 'pending_approval') ? 'Menunggu Persetujuan Manajer' : 'Draft Pesanan Siap Diproses';
                $notifType = ($so['status'] === 'pending_approval') ? 'warning' : 'info';

                self::create([
                    'user_id'   => null,
                    'role_code' => $targetRole,
                    'title'     => "Pesanan Penjualan: {$so['so_number']}",
                    'message'   => "SO {$so['so_number']} ({$so['customer_name']}) berstatus {$statusLabel}.",
                    'type'      => $notifType,
                    'category'  => 'sales',
                    'link'      => 'index.php?page=receiving_sales/sales_order_detail&id=' . (int)$so['id'],
                    'ref_type'  => 'sales_order',
                    'ref_id'    => (int)$so['id'],
                ]);
                $createdCount++;
            }
        }

        return $createdCount;
    }
}

