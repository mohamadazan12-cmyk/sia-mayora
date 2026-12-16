<?php
/**
 * QC Service
 * Satu sumber logika keputusan Quality Control -> Output Produksi, Batch FEFO,
 * Move Ticket, Stok Gudang Jadi, Scrap, dan Notifikasi HPP.
 *
 * Dipakai oleh:
 *  - app/modules/production/qc_inspections.php (antrean & edit hasil QC)
 *  - app/modules/production/order_detail.php (input hasil QC dari detail SPK)
 *
 * Aturan:
 *  - Keputusan (pass/fail/conditional) WAJIB terhubung ke Realisasi Produksi
 *    (production_outputs). Bila belum tertaut, sistem mencoba menautkan output
 *    'pending_qc' terakhir milik SPK yang sama; bila tetap tidak ada, keputusan
 *    ditolak dengan pesan jelas (tidak boleh sukses semu).
 *  - Fungsi ini tidak melakukan update baris qc_inspections; pemanggil yang
 *    menyimpan parameter/result terlebih dahulu di dalam transaksi.
 */

require_once __DIR__ . '/inventory_service.php';
require_once __DIR__ . '/notification_service.php';

if (!function_exists('resolveQcDecisionOutput')) {
    /**
     * Cari realisasi produksi yang menjadi dasar keputusan QC.
     * Prioritas: output yang sudah tertaut ke QC ini, lalu output pending_qc
     * milik SPK yang sama yang belum tertaut (otomatis ditautkan).
     */
    function resolveQcDecisionOutput(PDO $db, int $qcId, int $pdoId): ?array {
        $stmt = $db->prepare("SELECT * FROM production_outputs WHERE qc_inspection_id = :qcid ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $stmt->execute([':qcid' => $qcId]);
        $out = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($out) {
            if ((int)$out['production_order_id'] !== $pdoId) {
                throw new RuntimeException('Realisasi produksi tertaut bukan milik SPK ini.');
            }
            return $out;
        }

        $stmt2 = $db->prepare("
            SELECT * FROM production_outputs
            WHERE production_order_id = :pdo_id
              AND qc_inspection_id IS NULL
              AND status = 'pending_qc'
            ORDER BY id DESC
            LIMIT 1 FOR UPDATE
        ");
        $stmt2->execute([':pdo_id' => $pdoId]);
        $out = $stmt2->fetch(PDO::FETCH_ASSOC);
        if ($out) {
            $db->prepare("UPDATE production_outputs SET qc_inspection_id = :qcid, updated_at = NOW() WHERE id = :id")
               ->execute([':qcid' => $qcId, ':id' => $out['id']]);
            $out['qc_inspection_id'] = $qcId;
            return $out;
        }

        return null;
    }
}

if (!function_exists('applyQcDecisionToProduction')) {
    /**
     * Integrasi Keputusan QC ke Output Produksi, Batch FEFO, Move Ticket, Stok Gudang, & Jurnal HPP
     */
    function applyQcDecisionToProduction(PDO $db, int $qcId, string $qcResult, string $findings, array $user): void {
        if ($qcResult === 'pending') {
            return;
        }

        $stmtQc = $db->prepare("SELECT * FROM qc_inspections WHERE id = :id");
        $stmtQc->execute([':id' => $qcId]);
        $qc = $stmtQc->fetch(PDO::FETCH_ASSOC);
        if (!$qc || $qc['ref_type'] !== 'production' || empty($qc['ref_id'])) {
            return;
        }

        $pdoId = (int)$qc['ref_id'];
        $stmtPdo = $db->prepare("
            SELECT pdo.*, i.name AS product_name, i.cost_price, u.name AS unit_name
            FROM production_orders pdo
            JOIN items i ON pdo.product_item_id = i.id
            LEFT JOIN units u ON i.unit_id = u.id
            WHERE pdo.id = :id
        ");
        $stmtPdo->execute([':id' => $pdoId]);
        $pdo = $stmtPdo->fetch(PDO::FETCH_ASSOC);
        if (!$pdo) {
            throw new RuntimeException('SPK untuk inspeksi ini tidak ditemukan.');
        }

        // Realisasi produksi wajib ada agar stok/batch benar-benar terpengaruh
        $out = resolveQcDecisionOutput($db, $qcId, $pdoId);

        if ($qcResult === 'pass') {
            if ($out && $out['status'] === 'passed') {
                // Pass sudah pernah diproses. Jangan menggandakan stok/realisasi.
                return;
            }
            if ($out && $out['status'] !== 'passed') {
                $qtyGood = (float)$out['qty_good'];
                $db->prepare("UPDATE production_outputs SET status = 'passed', updated_at = NOW() WHERE id = :id")
                   ->execute([':id' => $out['id']]);

                if (!empty($out['batch_number'])) {
                    $db->prepare("
                        UPDATE product_batches
                        SET status = 'passed', qc_inspection_id = :qcid, notes = CONCAT(COALESCE(notes, ''), ' | Rilis QC Pass')
                        WHERE production_order_id = :pdo_id AND batch_number = :bnum
                    ")->execute([
                        ':qcid'   => $qcId,
                        ':pdo_id' => $pdoId,
                        ':bnum'   => $out['batch_number'],
                    ]);
                }

                $db->prepare("
                    UPDATE move_tickets
                    SET status = 'received', received_by = :uid
                    WHERE production_order_id = :pdo_id AND status = 'in_transit'
                ")->execute([
                    ':uid'    => $user['id'],
                    ':pdo_id' => $pdoId,
                ]);

                if ($qtyGood > 0) {
                    InventoryService::addStock(
                        (int)$pdo['product_item_id'],
                        (int)$out['warehouse_id'],
                        $qtyGood,
                        'production_output',
                        (int)$out['id'],
                        $pdo['po_number'],
                        "Rilis QC {$qc['inspection_number']} - Batch {$out['batch_number']}",
                        $user['id'],
                        $db
                    );
                }

                $newActual = (float)$pdo['actual_qty'] + $qtyGood;
                $newOrderStatus = ($newActual >= (float)$pdo['target_qty']) ? 'completed' : 'in_progress';
                $db->prepare("
                    UPDATE production_orders
                    SET actual_qty = :act, status = :status,
                        actual_end = IF(:status2 = 'completed', CURDATE(), actual_end),
                        updated_at = NOW(), updated_by = :uid
                    WHERE id = :id
                ")->execute([
                    ':act'     => $newActual,
                    ':status'  => $newOrderStatus,
                    ':status2' => $newOrderStatus,
                    ':uid'     => $user['id'],
                    ':id'      => $pdoId,
                ]);

                // Notifikasi: Gudang/PPIC (rilis batch) & Finance/Manager (verifikasi biaya HPP)
                if (class_exists('NotificationService')) {
                    foreach (['gudang', 'ppic'] as $targetRole) {
                        NotificationService::create([
                            'user_id'   => null,
                            'role_code' => $targetRole,
                            'title'     => "Batch Rilis QC LOLOS (PASS): {$pdo['po_number']}",
                            'message'   => "Batch {$out['batch_number']} ({$pdo['product_name']}) LOLOS (PASS) QC ({$qc['inspection_number']}) dan resmi masuk stok gudang barang jadi.",
                            'type'      => 'success',
                            'category'  => 'qc',
                            'link'      => "index.php?page=production/order_detail&id={$pdoId}",
                            'ref_type'  => 'qc_release',
                            'ref_id'    => $qcId,
                        ]);
                    }
                    foreach (['finance', 'manajer'] as $finRole) {
                        NotificationService::create([
                            'user_id'   => null,
                            'role_code' => $finRole,
                            'title'     => "Verifikasi Biaya & Jurnal HPP Diperlukan: {$pdo['po_number']}",
                            'message'   => "Batch {$out['batch_number']} ({$pdo['product_name']}) LOLOS (PASS) QC ({$qc['inspection_number']}). Silakan verifikasi biaya aktual dan finalisasi jurnal HPP.",
                            'type'      => 'info',
                            'category'  => 'hpp',
                            'link'      => "index.php?page=production/hpp_summary&id={$pdoId}",
                            'ref_type'  => 'production_hpp',
                            'ref_id'    => $pdoId,
                        ]);
                    }
                }
            } elseif (!$out) {
                throw new RuntimeException(
                    "Inspeksi {$qc['inspection_number']} belum terhubung ke Realisasi Produksi untuk SPK {$pdo['po_number']}. "
                    . "Catat Realisasi Produksi (output batch) terlebih dahulu agar hasil QC dapat merilis stok barang jadi."
                );
            }
        } elseif ($qcResult === 'fail') {
            if (!$out) {
                throw new RuntimeException(
                    "Inspeksi {$qc['inspection_number']} belum terhubung ke Realisasi Produksi untuk SPK {$pdo['po_number']}. "
                    . "Catat Realisasi Produksi (output batch) terlebih dahulu sebelum menyatakan hasil QC ditolak."
                );
            }

            if ($out['status'] !== 'failed') {
                $db->prepare("UPDATE production_outputs SET status = 'failed', updated_at = NOW() WHERE id = :id")
                   ->execute([':id' => $out['id']]);
                if (!empty($out['batch_number'])) {
                    $db->prepare("UPDATE product_batches SET status = 'failed' WHERE production_order_id = :pdo_id AND batch_number = :bnum")
                       ->execute([':pdo_id' => $pdoId, ':bnum' => $out['batch_number']]);
                }
                $db->prepare("UPDATE move_tickets SET status = 'rejected' WHERE production_order_id = :pdo_id AND status = 'in_transit'")
                   ->execute([':pdo_id' => $pdoId]);

                $qtyFail = (float)$out['qty_good'];
                if ($qtyFail > 0) {
                    $db->prepare("
                        INSERT INTO scrap_records (production_order_id, production_output_id, item_id, qty, reason, scrap_date, created_by, created_at)
                        VALUES (:pdo_id, :out_id, :item_id, :qty, :reason, CURDATE(), :uid, NOW())
                    ")->execute([
                        ':pdo_id'  => $pdoId,
                        ':out_id'  => $out['id'],
                        ':item_id' => $pdo['product_item_id'],
                        ':qty'     => $qtyFail,
                        ':reason'  => "Ditolak QC ({$qc['inspection_number']}): " . ($findings ?: 'Tidak memenuhi standar mutu'),
                        ':uid'     => $user['id'],
                    ]);
                    $db->prepare("UPDATE production_orders SET scrap_qty = scrap_qty + :q WHERE id = :id")
                       ->execute([':q' => $qtyFail, ':id' => $pdoId]);
                }
            }
            $db->prepare("UPDATE production_orders SET status = 'rework', notes = CONCAT_WS(' | Ditolak QC: ', notes, :reason), updated_at = NOW(), updated_by = :uid WHERE id = :id")
               ->execute([':reason' => $findings ?: 'Hasil uji QC ditolak', ':uid' => $user['id'], ':id' => $pdoId]);

            if (class_exists('NotificationService')) {
                NotificationService::create([
                    'user_id'   => null,
                    'role_code' => 'ppic',
                    'title'     => "Batch Ditolak QC: {$pdo['po_number']}",
                    'message'   => "Inspeksi {$qc['inspection_number']} menyatakan batch DITOLAK (Fail). Tindak lanjuti di lantai produksi.",
                    'type'      => 'danger',
                    'category'  => 'qc',
                    'link'      => "index.php?page=production/order_detail&id={$pdoId}",
                    'ref_type'  => 'qc_reject',
                    'ref_id'    => $qcId,
                ]);
            }
        } elseif ($qcResult === 'conditional') {
            if (!$out) {
                throw new RuntimeException(
                    "Inspeksi {$qc['inspection_number']} belum terhubung ke Realisasi Produksi untuk SPK {$pdo['po_number']}. "
                    . "Catat Realisasi Produksi (output batch) terlebih dahulu sebelum meminta rework."
                );
            }

            $db->prepare("UPDATE production_outputs SET status = 'rework', updated_at = NOW() WHERE id = :id")
               ->execute([':id' => $out['id']]);
            if (!empty($out['batch_number'])) {
                $db->prepare("UPDATE product_batches SET status = 'rework' WHERE production_order_id = :pdo_id AND batch_number = :bnum")
                   ->execute([':pdo_id' => $pdoId, ':bnum' => $out['batch_number']]);
            }
            $db->prepare("UPDATE move_tickets SET status = 'rejected' WHERE production_order_id = :pdo_id AND status = 'in_transit'")
               ->execute([':pdo_id' => $pdoId]);

            $db->prepare("UPDATE production_orders SET status = 'rework', notes = CONCAT_WS(' | Rework QC: ', notes, :reason), updated_at = NOW(), updated_by = :uid WHERE id = :id")
               ->execute([':reason' => $findings ?: 'Perlu pengerjaan ulang (rework)', ':uid' => $user['id'], ':id' => $pdoId]);

            if (class_exists('NotificationService')) {
                NotificationService::create([
                    'user_id'   => null,
                    'role_code' => 'ppic',
                    'title'     => "Batch Perlu Rework: {$pdo['po_number']}",
                    'message'   => "Inspeksi {$qc['inspection_number']} meminta REWORK sebelum batch dapat dirilis.",
                    'type'      => 'warning',
                    'category'  => 'qc',
                    'link'      => "index.php?page=production/order_detail&id={$pdoId}",
                    'ref_type'  => 'qc_rework',
                    'ref_id'    => $qcId,
                ]);
            }
        }
    }
}
