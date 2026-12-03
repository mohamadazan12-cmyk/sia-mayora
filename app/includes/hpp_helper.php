<?php
/**
 * Helper Tunggal Perhitungan Harga Pokok Produksi (HPP)
 * Menjamin konsistensi 100% antara Dashboard HPP, Detail SPK, Cetak PDF, dan Verifikasi Finance.
 */

if (!function_exists('hppIsAssetOrNonMaterialCode')) {
    function hppIsAssetOrNonMaterialCode($code) {
        $c = strtoupper(trim((string)$code));
        return (strpos($c, 'MSN-') === 0 || strpos($c, 'PRT-') === 0);
    }
}

if (!function_exists('hppComputeOrderMetrics')) {
    /**
     * Hitung metrik HPP tunggal untuk 1 baris production_order.
     * Input $row wajib memiliki: id, target_qty, actual_qty, scrap_qty, cost_price (product standard cost),
     * dan dapat menyertakan pre-aggregated: clean_mi_bbl, pc_mat, pc_lab, pc_bop, asset_mi_bbl.
     */
    function hppComputeOrderMetrics(array $row) {
        $targetQty = round((float)($row['target_qty'] ?? 0), 2);
        $actualQty = round((float)($row['actual_qty'] ?? 0), 2);
        $scrapQty  = round((float)($row['scrap_qty'] ?? 0), 2);
        $stdPrice  = round((float)($row['cost_price'] ?? 0), 2);

        $cleanMiBbl = round((float)($row['clean_mi_bbl'] ?? 0), 2);
        $assetMiBbl = round((float)($row['asset_mi_bbl'] ?? 0), 2);
        $pcMat      = round((float)($row['pc_mat'] ?? 0), 2);
        $pcLab      = round((float)($row['pc_lab'] ?? 0), 2);
        $pcBop      = round((float)($row['pc_bop'] ?? 0), 2);

        $isHistoricalEstimate = false;

        // Prioritas BBL:
        // 1. Jika production_costs (material) > 0, gunakan sebagai nilai akuntansi sah (sesuai jurnal)
        // 2. Jika belum ada production_costs (material) tetapi ada Material Issue bahan baku sah (> 0), gunakan clean_mi_bbl
        // 3. Jika keduanya 0 dan BTKL/BOP juga 0 tetapi produk punya harga standar, fallback ke estimasi historis
        if ($pcMat > 0.001) {
            $bbl = $pcMat;
        } elseif ($cleanMiBbl > 0.001) {
            $bbl = $cleanMiBbl;
        } else {
            $bbl = 0.0;
        }

        $btkl = $pcLab;
        $bop  = $pcBop;

        if ($bbl <= 0.001 && $btkl <= 0.001 && $bop <= 0.001 && $stdPrice > 0) {
            $qtyEstBasis = $actualQty > 0 ? $actualQty : $targetQty;
            if ($qtyEstBasis > 0) {
                $bbl = round($qtyEstBasis * $stdPrice, 2);
                $isHistoricalEstimate = true;
            }
        }

        $totalHpp = round($bbl + $btkl + $bop, 2);

        // Kebijakan unit cost: Total HPP / output baik aktual (cegah pembagian nol)
        $hasActualOutput = ($actualQty > 0.0001);
        $hppPerUnit = $hasActualOutput ? round($totalHpp / $actualQty, 2) : 0.0;

        // Anggaran / Biaya Standar berdasarkan items.cost_price (tanpa angka fiktif)
        $budgetBasisQty = $hasActualOutput ? $actualQty : $targetQty;
        $standardTotalCost = ($stdPrice > 0 && $budgetBasisQty > 0)
            ? round($stdPrice * $budgetBasisQty, 2)
            : null;
        $varianceAmount = ($standardTotalCost !== null)
            ? round($totalHpp - $standardTotalCost, 2)
            : null;
        $variancePct = ($standardTotalCost !== null && $standardTotalCost > 0)
            ? round(($varianceAmount / $standardTotalCost) * 100, 1)
            : null;

        return [
            'target_qty'             => $targetQty,
            'actual_qty'             => $actualQty,
            'scrap_qty'              => $scrapQty,
            'has_actual_output'      => $hasActualOutput,
            'clean_mi_bbl'           => $cleanMiBbl,
            'asset_mi_bbl'           => $assetMiBbl,
            'pc_mat'                 => $pcMat,
            'cost_bbl'               => $bbl,
            'cost_btkl'              => $btkl,
            'cost_bop'               => $bop,
            'cost_total'             => $totalHpp,
            'cost_per_unit'          => $hppPerUnit,
            'is_historical_estimate' => $isHistoricalEstimate,
            'standard_unit_cost'     => $stdPrice > 0 ? $stdPrice : null,
            'standard_total_cost'    => $standardTotalCost,
            'variance_amount'        => $varianceAmount,
            'variance_pct'           => $variancePct,
        ];
    }
}

if (!function_exists('hppFetchOrdersWithMetrics')) {
    /**
     * Ambil daftar SPK beserta metrik HPP tunggal.
     */
    function hppFetchOrdersWithMetrics(PDO $db, array $filters = []) {
        $where = ["pdo.status IN ('completed', 'waiting_qc', 'in_progress')"];
        $params = [];

        $search = trim((string)($filters['q'] ?? ''));
        if ($search !== '') {
            $where[] = "(pdo.po_number LIKE :q OR i.name LIKE :q OR i.code LIKE :q)";
            $params[':q'] = "%{$search}%";
        }

        $status = trim((string)($filters['status'] ?? ''));
        if ($status === 'verified') {
            $where[] = "EXISTS (SELECT 1 FROM approvals a WHERE a.entity_type = 'production_hpp' AND a.entity_id = pdo.id AND a.decision = 'approved')";
        } elseif ($status === 'unverified') {
            $where[] = "NOT EXISTS (SELECT 1 FROM approvals a WHERE a.entity_type = 'production_hpp' AND a.entity_id = pdo.id AND a.decision = 'approved')";
        } elseif (in_array($status, ['completed', 'waiting_qc', 'in_progress'], true)) {
            $where[] = "pdo.status = :status";
            $params[':status'] = $status;
        }

        $period = trim((string)($filters['period'] ?? ''));
        if ($period !== '' && preg_match('/^\d{4}-\d{2}$/', $period)) {
            $where[] = "DATE_FORMAT(COALESCE(pdo.actual_end, pdo.planned_end, pdo.created_at), '%Y-%m') = :period";
            $params[':period'] = $period;
        }

        $whereSql = implode(' AND ', $where);
        $sql = "
            SELECT pdo.*, i.name AS product_name, i.code AS product_code, i.cost_price,
                   COALESCE(u.name, 'Unit') AS unit_name,
                   DATE_FORMAT(COALESCE(pdo.actual_end, pdo.planned_end, pdo.created_at), '%Y-%m') AS period_ym,
                   (SELECT COUNT(*) FROM approvals a WHERE a.entity_type = 'production_hpp' AND a.entity_id = pdo.id AND a.decision = 'approved') AS is_verified,
                   (SELECT a2.decision FROM approvals a2 WHERE a2.entity_type = 'production_hpp' AND a2.entity_id = pdo.id ORDER BY a2.id DESC LIMIT 1) AS latest_approval_decision,
                   (SELECT COALESCE(SUM(mii.qty * COALESCE(i2.cost_price, 0)), 0)
                    FROM material_issue_items mii
                    JOIN material_issues mi ON mii.material_issue_id = mi.id
                    JOIN items i2 ON mii.item_id = i2.id
                    WHERE mi.production_order_id = pdo.id AND mi.status != 'cancelled'
                      AND i2.code NOT LIKE 'MSN-%' AND i2.code NOT LIKE 'PRT-%') AS clean_mi_bbl,
                   (SELECT COALESCE(SUM(mii.qty * COALESCE(i2.cost_price, 0)), 0)
                    FROM material_issue_items mii
                    JOIN material_issues mi ON mii.material_issue_id = mi.id
                    JOIN items i2 ON mii.item_id = i2.id
                    WHERE mi.production_order_id = pdo.id AND mi.status != 'cancelled'
                      AND (i2.code LIKE 'MSN-%' OR i2.code LIKE 'PRT-%')) AS asset_mi_bbl,
                   (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'material') AS pc_mat,
                   (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'labor') AS pc_lab,
                   (SELECT COALESCE(SUM(pc.amount), 0) FROM production_costs pc WHERE pc.production_order_id = pdo.id AND pc.cost_type = 'overhead') AS pc_bop
            FROM production_orders pdo
            JOIN items i ON pdo.product_item_id = i.id
            LEFT JOIN units u ON i.unit_id = u.id
            WHERE {$whereSql}
            ORDER BY pdo.id DESC
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $m = hppComputeOrderMetrics($r);
            $r = array_merge($r, $m);
        }
        unset($r);

        return $rows;
    }
}

if (!function_exists('hppComputeTrendSixMonths')) {
    /**
     * Hitung tren rata-rata HPP per unit untuk 6 bulan terakhir berdasarkan tanggal sistem.
     * Membedakan periode tanpa data (avg_unit_cost = null) dengan biaya nol (avg_unit_cost = 0).
     */
    function hppComputeTrendSixMonths(array $allOrders, ?string $referenceDate = null) {
        $monthNames = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
            7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
        ];
        $baseTs = $referenceDate ? strtotime($referenceDate) : time();
        $firstOfMonth = strtotime(date('Y-m-01', $baseTs));

        $buckets = [];
        for ($i = 5; $i >= 0; $i--) {
            $ts = strtotime("-{$i} months", $firstOfMonth);
            $ym = date('Y-m', $ts);
            $mNum = (int)date('n', $ts);
            $yNum = date('Y', $ts);
            $buckets[$ym] = [
                'ym'            => $ym,
                'label'         => ($monthNames[$mNum] ?? date('M', $ts)) . ' ' . $yNum,
                'order_count'   => 0,
                'output_orders' => 0,
                'good_qty'      => 0.0,
                'total_hpp'     => 0.0,
                'avg_unit_cost' => null, // null = tidak ada data; 0 = ada output tapi biaya nol
                'has_data'      => false,
            ];
        }

        foreach ($allOrders as $ord) {
            $ym = $ord['period_ym'] ?? '';
            if (!isset($buckets[$ym])) {
                continue;
            }
            $buckets[$ym]['order_count']++;
            if (!empty($ord['has_actual_output']) && (float)$ord['actual_qty'] > 0) {
                $buckets[$ym]['output_orders']++;
                $buckets[$ym]['good_qty'] += (float)$ord['actual_qty'];
                $buckets[$ym]['total_hpp'] += (float)$ord['cost_total'];
            }
        }

        foreach ($buckets as &$b) {
            if ($b['output_orders'] > 0 && $b['good_qty'] > 0) {
                $b['has_data'] = true;
                $b['avg_unit_cost'] = round($b['total_hpp'] / $b['good_qty'], 2);
            }
        }
        unset($b);

        return array_values($buckets);
    }
}

if (!function_exists('hppValidateAuthorizationEligibility')) {
    /**
     * Validasi kelayakan otorisasi HPP:
     * - Status produksi harus 'completed' dan output baik aktual > 0
     * - Tidak ada kegagalan QC (jika ada catatan QC, harus lulus / pass)
     * - Komponen biaya BBL, BTKL, BOP lengkap (> 0) dan bukan sekadar estimasi historis
     * - Total HPP = BBL + BTKL + BOP
     */
    function hppValidateAuthorizationEligibility(PDO $db, array $pdoRow, array $metrics) {
        $reasons = [];
        $pdoId = (int)($pdoRow['id'] ?? 0);

        if (($pdoRow['status'] ?? '') !== 'completed') {
            $reasons[] = 'Status produksi SPK belum selesai (completed).';
        }
        if (empty($metrics['has_actual_output']) || (float)($metrics['actual_qty'] ?? 0) <= 0) {
            $reasons[] = 'Output baik aktual produksi masih 0.';
        }

        // Cek QC Inspections jika ada pada SPK / output produksi terkait
        $stmtQc = $db->prepare("
            SELECT result FROM qc_inspections
            WHERE (ref_type = 'production' AND ref_id = :pid1)
               OR (ref_type = 'production' AND ref_id IN (SELECT id FROM production_outputs WHERE production_order_id = :pid2))
        ");
        $stmtQc->execute([':pid1' => $pdoId, ':pid2' => $pdoId]);
        $qcResults = $stmtQc->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($qcResults)) {
            $hasPass = false;
            $hasFail = false;
            foreach ($qcResults as $res) {
                if (in_array($res, ['pass', 'conditional'], true)) $hasPass = true;
                if ($res === 'fail') $hasFail = true;
            }
            if ($hasFail && !$hasPass) {
                $reasons[] = 'Hasil inspeksi QC menyatakan FAIL.';
            } elseif (!$hasPass) {
                $reasons[] = 'Inspeksi QC masih berstatus pending.';
            }
        }

        if ((float)$metrics['cost_bbl'] <= 0) {
            $reasons[] = 'Komponen Biaya Bahan Baku Langsung (BBL) belum lengkap (Rp 0).';
        }
        if ((float)$metrics['cost_btkl'] <= 0) {
            $reasons[] = 'Komponen Biaya Tenaga Kerja Langsung (BTKL) belum lengkap (Rp 0).';
        }
        if ((float)$metrics['cost_bop'] <= 0) {
            $reasons[] = 'Komponen Biaya Overhead Pabrik (BOP) belum lengkap (Rp 0).';
        }
        if (!empty($metrics['is_historical_estimate'])) {
            $reasons[] = 'Biaya masih berupa estimasi historis, belum didukung transaksi biaya aktual.';
        }

        $sumParts = round((float)$metrics['cost_bbl'] + (float)$metrics['cost_btkl'] + (float)$metrics['cost_bop'], 2);
        if (abs($sumParts - (float)$metrics['cost_total']) > 0.01 || (float)$metrics['cost_total'] <= 0) {
            $reasons[] = 'Total HPP tidak sesuai dengan penjumlahan BBL + BTKL + BOP.';
        }

        return [
            'eligible' => empty($reasons),
            'reasons'  => $reasons,
        ];
    }
}

if (!function_exists('hppGetApprovalWorkflowState')) {
    /**
     * Ambil state workflow otorisasi HPP (unsubmitted / pending / approved / rejected),
     * identitas pemeriksa (Finance), penyetuju/penolak (Manager), waktu, dan jurnal final.
     */
    function hppGetApprovalWorkflowState(PDO $db, int $pdoId) {
        $stmt = $db->prepare("
            SELECT a.*, u.full_name AS actor_name
            FROM approvals a
            LEFT JOIN users u ON a.approved_by = u.id
            WHERE a.entity_type = 'production_hpp' AND a.entity_id = :id
            ORDER BY a.id ASC
        ");
        $stmt->execute([':id' => $pdoId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $state = 'unsubmitted';
        $submittedBy = null;
        $submittedByName = null;
        $submittedAt = null;
        $submitNotes = null;
        $decidedBy = null;
        $decidedByName = null;
        $decidedAt = null;
        $decisionNotes = null;

        foreach ($rows as $r) {
            if ($r['decision'] === 'pending') {
                $state = 'pending';
                $submittedBy = $r['approved_by'] ? (int)$r['approved_by'] : null;
                $submittedByName = $r['actor_name'] ?: null;
                $submittedAt = $r['created_at'];
                $submitNotes = $r['reason'];
                $decidedBy = null;
                $decidedByName = null;
                $decidedAt = null;
                $decisionNotes = null;
            } elseif ($r['decision'] === 'approved') {
                $state = 'approved';
                $decidedBy = $r['approved_by'] ? (int)$r['approved_by'] : null;
                $decidedByName = $r['actor_name'] ?: null;
                $decidedAt = $r['decided_at'] ?: $r['created_at'];
                $decisionNotes = $r['reason'];
            } elseif ($r['decision'] === 'rejected') {
                $state = 'rejected';
                $decidedBy = $r['approved_by'] ? (int)$r['approved_by'] : null;
                $decidedByName = $r['actor_name'] ?: null;
                $decidedAt = $r['decided_at'] ?: $r['created_at'];
                $decisionNotes = $r['reason'];
            }
        }

        // Fallback audit_logs untuk submitted_by jika approval lama tidak mengisi approved_by saat pending
        if ($submittedBy === null && $state !== 'unsubmitted') {
            $stmtSub = $db->prepare("
                SELECT al.user_id, al.created_at, u.full_name
                FROM audit_logs al
                LEFT JOIN users u ON al.user_id = u.id
                WHERE al.action = 'submit_hpp_verification' AND al.entity_type = 'production_orders' AND al.entity_id = :id
                ORDER BY al.id DESC LIMIT 1
            ");
            $stmtSub->execute([':id' => $pdoId]);
            if ($sub = $stmtSub->fetch(PDO::FETCH_ASSOC)) {
                $submittedBy = (int)$sub['user_id'];
                $submittedByName = $sub['full_name'];
                $submittedAt = $submittedAt ?: $sub['created_at'];
            }
        }

        $stmtJ = $db->prepare("
            SELECT id, entry_number, status, posted_at
            FROM journal_entries
            WHERE ref_type = 'production_hpp' AND ref_id = :id AND status != 'reversed'
            ORDER BY id DESC LIMIT 1
        ");
        $stmtJ->execute([':id' => $pdoId]);
        $jRow = $stmtJ->fetch(PDO::FETCH_ASSOC);

        return [
            'state'             => $state,
            'submitted_by'      => $submittedBy,
            'submitted_by_name' => $submittedByName,
            'submitted_at'      => $submittedAt,
            'submit_notes'      => $submitNotes,
            'decided_by'        => $decidedBy,
            'decided_by_name'   => $decidedByName,
            'decided_at'        => $decidedAt,
            'decision_notes'    => $decisionNotes,
            'journal_id'        => $jRow ? (int)$jRow['id'] : null,
            'journal_number'    => $jRow ? $jRow['entry_number'] : null,
        ];
    }
}


