<?php
/**
 * Internal Accounting and Journal Service
 * Handles balanced double-entry journal entries, automatic postings, and reversals.
 * Sistem Informasi Operasional Manufaktur dan Distribusi
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

class JournalService {

    /**
     * Create and validate a balanced double-entry journal entry
     * $lines is an array of ['account_id' => int, 'description' => string, 'debit' => float, 'credit' => float]
     */
    public static function createEntry($entryDate, $refType, $refId, $refNumber, $description, array $lines, $userId, $autoPost = true, $pdo = null) {
        if (empty($lines)) {
            throw new InvalidArgumentException('Baris jurnal tidak boleh kosong.');
        }

        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($lines as $line) {
            $totalDebit += (float)($line['debit'] ?? 0);
            $totalCredit += (float)($line['credit'] ?? 0);
        }

        // Check if balanced (allow small roundoff difference <= 0.01)
        if (abs($totalDebit - $totalCredit) > 0.01) {
            throw new Exception("Jurnal tidak seimbang! Total Debit (" . number_format($totalDebit, 2) . ") harus sama dengan Total Kredit (" . number_format($totalCredit, 2) . ").");
        }

        $localTransaction = false;
        if ($pdo === null) {
            $pdo = getDbConnection();
            $pdo->beginTransaction();
            $localTransaction = true;
        }

        try {
            // Generate entry number
            $yearMonth = date('Ym', strtotime($entryDate));
            $prefix = 'JV-' . $yearMonth;
            $stmtLast = $pdo->prepare("SELECT entry_number FROM journal_entries WHERE entry_number LIKE :pfx ORDER BY CAST(SUBSTRING_INDEX(entry_number, '-', -1) AS UNSIGNED) DESC LIMIT 1");
            $stmtLast->execute([':pfx' => $prefix . '-%']);
            $lastNum = $stmtLast->fetchColumn();
            $seq = 1;
            if ($lastNum) {
                $parts = explode('-', $lastNum);
                $seq = (int)end($parts) + 1;
            }
            $entryNumber = sprintf('%s-%04d', $prefix, $seq);

            $status = $autoPost ? 'posted' : 'draft';
            $postedAt = $autoPost ? date('Y-m-d H:i:s') : null;
            $postedBy = $autoPost ? $userId : null;

            // Insert Header
            $stmtHeader = $pdo->prepare('
                INSERT INTO journal_entries 
                (entry_number, entry_date, ref_type, ref_id, ref_number, description, total_debit, total_credit, status, posted_by, posted_at, created_at, created_by)
                VALUES 
                (:entry_number, :entry_date, :ref_type, :ref_id, :ref_number, :description, :total_debit, :total_credit, :status, :posted_by, :posted_at, NOW(), :created_by)
            ');
            $stmtHeader->execute([
                ':entry_number' => $entryNumber,
                ':entry_date'   => $entryDate,
                ':ref_type'     => $refType,
                ':ref_id'       => $refId,
                ':ref_number'   => $refNumber,
                ':description'  => $description,
                ':total_debit'  => $totalDebit,
                ':total_credit' => $totalCredit,
                ':status'       => $status,
                ':posted_by'    => $postedBy,
                ':posted_at'    => $postedAt,
                ':created_by'   => $userId,
            ]);
            $journalId = $pdo->lastInsertId();

            // Insert Lines
            $stmtLine = $pdo->prepare('
                INSERT INTO journal_entry_lines 
                (journal_entry_id, account_id, description, debit, credit)
                VALUES 
                (:journal_entry_id, :account_id, :description, :debit, :credit)
            ');

            foreach ($lines as $line) {
                $stmtLine->execute([
                    ':journal_entry_id' => $journalId,
                    ':account_id'       => $line['account_id'],
                    ':description'      => $line['description'] ?? $description,
                    ':debit'            => (float)($line['debit'] ?? 0),
                    ':credit'           => (float)($line['credit'] ?? 0),
                ]);
            }

            logAudit($userId, 'create_journal', 'journal_entries', $journalId, null, [
                'entry_number' => $entryNumber,
                'total'        => $totalDebit,
                'status'       => $status,
            ]);

            if ($localTransaction) {
                $pdo->commit();
            }

            return $journalId;
        } catch (Exception $e) {
            if ($localTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Reverse a posted journal entry (reversal voucher)
     */
    public static function reverseEntry($journalEntryId, $reason, $userId, $pdo = null) {
        $localTransaction = false;
        if ($pdo === null) {
            $pdo = getDbConnection();
            $pdo->beginTransaction();
            $localTransaction = true;
        }

        try {
            $stmt = $pdo->prepare('SELECT * FROM journal_entries WHERE id = :id');
            $stmt->execute([':id' => $journalEntryId]);
            $entry = $stmt->fetch();

            if (!$entry) {
                throw new Exception('Jurnal tidak ditemukan.');
            }
            if ($entry['status'] === 'reversed') {
                throw new Exception('Jurnal sudah pernah dibalik (reversed).');
            }

            // Get lines
            $stmtLines = $pdo->prepare('SELECT * FROM journal_entry_lines WHERE journal_entry_id = :id');
            $stmtLines->execute([':id' => $journalEntryId]);
            $lines = $stmtLines->fetchAll();

            // Create reversal lines (swap debit and credit)
            $reversalLines = [];
            foreach ($lines as $line) {
                $reversalLines[] = [
                    'account_id'  => $line['account_id'],
                    'description' => 'Pembalik ' . $entry['entry_number'] . ': ' . $line['description'],
                    'debit'       => $line['credit'],
                    'credit'      => $line['debit'],
                ];
            }

            // Create reversal journal entry
            $desc = 'Pembalikan jurnal ' . $entry['entry_number'] . ' - Alasan: ' . $reason;
            $revId = self::createEntry(
                date('Y-m-d'),
                'reversal',
                $journalEntryId,
                $entry['entry_number'],
                $desc,
                $reversalLines,
                $userId,
                true,
                $pdo
            );

            // Mark original as reversed
            $stmtUpd = $pdo->prepare('UPDATE journal_entries SET status = "reversed", updated_at = NOW(), updated_by = :user WHERE id = :id');
            $stmtUpd->execute([
                ':user' => $userId,
                ':id'   => $journalEntryId,
            ]);

            if ($localTransaction) {
                $pdo->commit();
            }

            return $revId;
        } catch (Exception $e) {
            if ($localTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Find account ID by code (supports single string or array of fallback candidate codes)
     */
    public static function getAccountIdByCode($code, $pdo = null) {
        if ($pdo === null) {
            $pdo = getDbConnection();
        }
        if (is_array($code)) {
            foreach ($code as $c) {
                $id = self::getAccountIdByCode($c, $pdo);
                if ($id) {
                    return (int)$id;
                }
            }
            return null;
        }
        $stmt = $pdo->prepare('SELECT id FROM accounts WHERE code = :code LIMIT 1');
        $stmt->execute([':code' => $code]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (int)$val : null;
    }

    /**
     * Require account ID by code. Throws exception if not found, preventing silent fallback bugs.
     */
    public static function requireAccountIdByCode($code, $pdo = null) {
        $id = self::getAccountIdByCode($code, $pdo);
        if (!$id) {
            $codesStr = is_array($code) ? implode(' / ', $code) : $code;
            throw new Exception("Akun buku besar dengan kode [{$codesStr}] tidak ditemukan pada Chart of Accounts.");
        }
        return (int)$id;
    }

    /**
     * Reverse a posted journal entry by reference type and ID
     */
    public static function reverseEntryByRef($refType, $refId, $reason, $userId, $pdo = null) {
        if ($pdo === null) {
            $pdo = getDbConnection();
        }
        $stmt = $pdo->prepare('SELECT id FROM journal_entries WHERE ref_type = :t AND ref_id = :id AND status = "posted" ORDER BY id DESC LIMIT 1');
        $stmt->execute([':t' => $refType, ':id' => $refId]);
        $jeId = $stmt->fetchColumn();
        if ($jeId) {
            return self::reverseEntry($jeId, $reason, $userId, $pdo);
        }
        return null;
    }

    /**
     * Preview next entry number for a given date
     */
    public static function previewNextEntryNumber($entryDate, $pdo = null) {
        if ($pdo === null) {
            $pdo = getDbConnection();
        }
        $ts = strtotime((string)$entryDate) ?: time();
        $prefix = 'JV-' . date('Ym', $ts);
        $stmtLast = $pdo->prepare("SELECT entry_number FROM journal_entries WHERE entry_number LIKE :pfx ORDER BY CAST(SUBSTRING_INDEX(entry_number, '-', -1) AS UNSIGNED) DESC LIMIT 1");
        $stmtLast->execute([':pfx' => $prefix . '-%']);
        $lastNum = $stmtLast->fetchColumn();
        $seq = 1;
        if ($lastNum) {
            $parts = explode('-', $lastNum);
            $seq = (int)end($parts) + 1;
        }
        return sprintf('%s-%04d', $prefix, $seq);
    }

    /**
     * Validate entry date format & ensure accounting period is not closed
     */
    public static function validateEntryDateAndPeriod($entryDate, $pdo = null) {
        if ($pdo === null) {
            $pdo = getDbConnection();
        }
        $entryDate = trim((string)$entryDate);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $entryDate, $m)) {
            throw new InvalidArgumentException('Format tanggal jurnal tidak sah (gunakan YYYY-MM-DD).');
        }
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new InvalidArgumentException('Tanggal jurnal tidak valid pada kalender.');
        }
        $ym = $m[1] . '-' . $m[2];
        try {
            $stmt = $pdo->prepare("SELECT status FROM accounting_periods WHERE period_ym = :ym LIMIT 1");
            $stmt->execute([':ym' => $ym]);
            $pStatus = $stmt->fetchColumn();
            if ($pStatus === 'closed') {
                throw new Exception("Periode akuntansi {$ym} sudah ditutup (closed). Jurnal tidak dapat dicatat pada periode ini.");
            }
        } catch (PDOException $e) {
            // Table may not exist before migration
        }
        return $entryDate;
    }

    /**
     * Validate manual journal lines strictly (min 2 lines, active COA, no dual debit+credit, balanced > 0)
     */
    public static function validateManualLines(array $lines, $pdo = null) {
        if ($pdo === null) {
            $pdo = getDbConnection();
        }
        if (count($lines) < 2) {
            throw new InvalidArgumentException('Jurnal manual wajib memiliki minimal 2 baris akun (Debit & Kredit).');
        }

        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $normalized = [];

        $stmtAcc = $pdo->prepare("SELECT id, code, name FROM accounts WHERE id = :id AND is_active = 1 LIMIT 1");

        foreach ($lines as $idx => $line) {
            $rowNum = $idx + 1;
            $accId = (int)($line['account_id'] ?? 0);
            if ($accId <= 0) {
                throw new InvalidArgumentException("Baris #{$rowNum}: Akun COA wajib dipilih.");
            }
            $stmtAcc->execute([':id' => $accId]);
            $acc = $stmtAcc->fetch(PDO::FETCH_ASSOC);
            if (!$acc) {
                throw new InvalidArgumentException("Baris #{$rowNum}: Akun COA tidak ditemukan atau tidak aktif.");
            }

            $rawDr = $line['debit'] ?? 0;
            $rawCr = $line['credit'] ?? 0;
            if (!is_numeric($rawDr) || !is_numeric($rawCr)) {
                throw new InvalidArgumentException("Baris #{$rowNum}: Nominal debit/kredit harus berupa angka yang sah.");
            }
            $dr = round((float)$rawDr, 2);
            $cr = round((float)$rawCr, 2);

            if ($dr < 0 || $cr < 0) {
                throw new InvalidArgumentException("Baris #{$rowNum}: Nominal debit dan kredit tidak boleh negatif.");
            }
            if ($dr > 0 && $cr > 0) {
                throw new InvalidArgumentException("Baris #{$rowNum}: Satu baris tidak boleh berisi nilai Debit dan Kredit sekaligus.");
            }
            if ($dr <= 0 && $cr <= 0) {
                throw new InvalidArgumentException("Baris #{$rowNum}: Salah satu nilai Debit atau Kredit harus lebih besar dari 0.");
            }

            $totalDebit += $dr;
            $totalCredit += $cr;
            $normalized[] = [
                'account_id'  => $accId,
                'description' => trim((string)($line['description'] ?? '')),
                'debit'       => $dr,
                'credit'      => $cr,
            ];
        }

        if ($totalDebit <= 0 || $totalCredit <= 0) {
            throw new InvalidArgumentException('Total Debit dan Total Kredit harus lebih besar dari nol.');
        }
        if (abs($totalDebit - $totalCredit) > 0.01) {
            throw new InvalidArgumentException('Jurnal tidak seimbang! Total Debit (' . number_format($totalDebit, 2) . ') harus sama dengan Total Kredit (' . number_format($totalCredit, 2) . ').');
        }

        return [
            'lines'        => $normalized,
            'total_debit'  => round($totalDebit, 2),
            'total_credit' => round($totalCredit, 2),
        ];
    }

    /**
     * Update an existing draft journal entry (cannot edit posted/reversed journals)
     */
    public static function updateDraftEntry($journalId, $entryDate, $refNumber, $description, array $lines, $userId, $pdo = null) {
        $localTransaction = false;
        if ($pdo === null) {
            $pdo = getDbConnection();
            $pdo->beginTransaction();
            $localTransaction = true;
        }
        try {
            $stmt = $pdo->prepare("SELECT * FROM journal_entries WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $journalId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$entry) {
                throw new Exception('Jurnal tidak ditemukan.');
            }
            if ($entry['status'] !== 'draft') {
                throw new Exception('Jurnal yang sudah berstatus ' . strtoupper($entry['status']) . ' tidak boleh diedit.');
            }

            $entryDate = self::validateEntryDateAndPeriod($entryDate, $pdo);
            $validated = self::validateManualLines($lines, $pdo);

            $stmtUpd = $pdo->prepare("
                UPDATE journal_entries
                SET entry_date = :edate, ref_number = :refnum, description = :descr,
                    total_debit = :tdr, total_credit = :tcr, updated_at = NOW(), updated_by = :uid
                WHERE id = :id AND status = 'draft'
            ");
            $stmtUpd->execute([
                ':edate'  => $entryDate,
                ':refnum' => $refNumber,
                ':descr'  => $description,
                ':tdr'    => $validated['total_debit'],
                ':tcr'    => $validated['total_credit'],
                ':uid'    => $userId,
                ':id'     => $journalId,
            ]);

            $pdo->prepare("DELETE FROM journal_entry_lines WHERE journal_entry_id = :id")->execute([':id' => $journalId]);
            $stmtLine = $pdo->prepare("
                INSERT INTO journal_entry_lines (journal_entry_id, account_id, description, debit, credit)
                VALUES (:jid, :aid, :descr, :dr, :cr)
            ");
            foreach ($validated['lines'] as $ln) {
                $stmtLine->execute([
                    ':jid'   => $journalId,
                    ':aid'   => $ln['account_id'],
                    ':descr' => $ln['description'] !== '' ? $ln['description'] : $description,
                    ':dr'    => $ln['debit'],
                    ':cr'    => $ln['credit'],
                ]);
            }

            logAudit($userId, 'update_draft_journal', 'journal_entries', $journalId, [
                'total_debit' => $entry['total_debit'],
                'description' => $entry['description'],
            ], [
                'total_debit' => $validated['total_debit'],
                'description' => $description,
            ]);

            if ($localTransaction) {
                $pdo->commit();
            }
            return true;
        } catch (Exception $e) {
            if ($localTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Post a draft journal entry to General Ledger (called after Manager approval)
     */
    public static function postDraftEntry($journalId, $userId, $pdo = null) {
        $localTransaction = false;
        if ($pdo === null) {
            $pdo = getDbConnection();
            $pdo->beginTransaction();
            $localTransaction = true;
        }
        try {
            $stmt = $pdo->prepare("SELECT * FROM journal_entries WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $journalId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$entry) {
                throw new Exception('Jurnal tidak ditemukan.');
            }
            if ($entry['status'] === 'posted') {
                if ($localTransaction) $pdo->commit();
                return true; // Idempotent guard against duplicate posting
            }
            if ($entry['status'] !== 'draft') {
                throw new Exception('Hanya jurnal berstatus DRAFT yang dapat diposting.');
            }

            self::validateEntryDateAndPeriod($entry['entry_date'], $pdo);

            $stmtLines = $pdo->prepare("SELECT account_id, description, debit, credit FROM journal_entry_lines WHERE journal_entry_id = :id");
            $stmtLines->execute([':id' => $journalId]);
            $lines = $stmtLines->fetchAll(PDO::FETCH_ASSOC);
            self::validateManualLines($lines, $pdo);

            $stmtPost = $pdo->prepare("
                UPDATE journal_entries
                SET status = 'posted', posted_by = :pby, posted_at = NOW(), updated_at = NOW(), updated_by = :uby
                WHERE id = :id AND status = 'draft'
            ");
            $stmtPost->execute([
                ':pby' => $userId,
                ':uby' => $userId,
                ':id'  => $journalId,
            ]);

            logAudit($userId, 'post_journal', 'journal_entries', $journalId, ['status' => 'draft'], [
                'status'       => 'posted',
                'entry_number' => $entry['entry_number'],
            ]);

            if ($localTransaction) {
                $pdo->commit();
            }
            return true;
        } catch (Exception $e) {
            if ($localTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
