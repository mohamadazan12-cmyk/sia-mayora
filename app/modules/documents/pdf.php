<?php
/**
 * Pusat Cetak Dokumen - PDF A4
 * PT Mayora Indah Tbk. - Sistem Informasi Akuntansi
 *
 * URL: index.php?page=documents/pdf&type=<doc_type>&id=<id>[&auto=1]
 *
 * Halaman ini berdiri sendiri (tanpa sidebar/header aplikasi) sehingga hasil
 * cetak bersih: satu lembar A4 profesional lengkap dengan identitas perusahaan,
 * nomor dokumen, rincian, status, dan blok tanda tangan (Dibuat/Diperiksa/Disetujui).
 */

require_once __DIR__ . '/../../includes/document_pdf.php';

$db = getDbConnection();
$user = currentUser();
header('Cache-Control: private, no-store');

function docPdfNotFound(): void {
    http_response_code(404);
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>Dokumen tidak ditemukan</title>'
        . '<style>body{font-family:Segoe UI,Arial,sans-serif;background:#f1f5f9;color:#0f172a;padding:40px;}'
        . '.box{max-width:620px;margin:0 auto;background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:26px 28px;}'
        . 'h1{font-size:17px;margin:0 0 8px;}p{font-size:13px;color:#475569;line-height:1.6;}'
        . '</style></head><body><div class="box"><h1>Dokumen tidak ditemukan</h1>'
        . '<p>Data dokumen yang diminta tidak tersedia atau aksesnya dibatasi.</p></div></body></html>';
    exit;
}

$type = trim((string)($_GET['type'] ?? ''));
$docId = (int)($_GET['id'] ?? 0);


$types = docPdfTypes();
if ($type === '' || !isset($types[$type]) || $docId <= 0) {
    http_response_code(400);
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>Dokumen tidak valid</title>'
        . '<style>body{font-family:Segoe UI,Arial,sans-serif;background:#f1f5f9;color:#0f172a;padding:40px;}'
        . '.box{max-width:620px;margin:0 auto;background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:26px 28px;}'
        . 'h1{font-size:17px;margin:0 0 8px;}p{font-size:13px;color:#475569;line-height:1.6;}'
        . 'a{display:inline-block;margin-top:14px;background:#EE2726;color:#fff;text-decoration:none;'
        . 'padding:8px 16px;border-radius:6px;font-size:12.5px;font-weight:700;}</style></head><body><div class="box">'
        . '<h1>Dokumen tidak valid</h1><p>Jenis dokumen atau nomor referensi tidak dikenali. '
        . 'Silakan kembali ke halaman transaksi dan gunakan tombol cetak yang tersedia.</p>'
        . '<a href="index.php?page=dashboard">Kembali ke Dashboard</a></div></body></html>';
    exit;
}

if (!docPdfCanAccess($type, $user, $db, $docId)) {
    if ($type === 'payslip' && strtolower((string)($user['role_code'] ?? '')) === 'karyawan') {
        docPdfNotFound();
    }
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>Akses ditolak</title>'
        . '<style>body{font-family:Segoe UI,Arial,sans-serif;background:#f1f5f9;color:#0f172a;padding:40px;}'
        . '.box{max-width:620px;margin:0 auto;background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:26px 28px;}'
        . 'h1{font-size:17px;margin:0 0 8px;}p{font-size:13px;color:#475569;line-height:1.6;}'
        . 'a{display:inline-block;margin-top:14px;background:#EE2726;color:#fff;text-decoration:none;'
        . 'padding:8px 16px;border-radius:6px;font-size:12.5px;font-weight:700;}</style></head><body><div class="box">'
        . '<h1>Akses ditolak</h1><p>Peran Anda tidak berwenang mencetak dokumen '
        . htmlspecialchars($types[$type]['label'], ENT_QUOTES, 'UTF-8') . ' ini.</p>'
        . '<a href="index.php?page=dashboard">Kembali ke Dashboard</a></div></body></html>';
    exit;
}

$doc = docPdfBuild($db, $type, $docId);
if (!$doc) {
    http_response_code(404);
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>Dokumen tidak ditemukan</title>'
        . '<style>body{font-family:Segoe UI,Arial,sans-serif;background:#f1f5f9;color:#0f172a;padding:40px;}'
        . '.box{max-width:620px;margin:0 auto;background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:26px 28px;}'
        . 'h1{font-size:17px;margin:0 0 8px;}p{font-size:13px;color:#475569;line-height:1.6;}'
        . 'a{display:inline-block;margin-top:14px;background:#EE2726;color:#fff;text-decoration:none;'
        . 'padding:8px 16px;border-radius:6px;font-size:12.5px;font-weight:700;}</style></head><body><div class="box">'
        . '<h1>Dokumen tidak ditemukan</h1><p>Data dokumen yang diminta tidak tersedia atau sudah dihapus.</p>'
        . '<a href="index.php?page=dashboard">Kembali ke Dashboard</a></div></body></html>';
    exit;
}

// Catat jejak audit pencetakan dokumen (tanpa mengubah data transaksi)
if (function_exists('logAudit')) {
    try {
        logAudit($user['id'], 'export', 'documents', $docId, null, [
            'doc_type' => $type,
            'doc_number' => $doc['number'],
            'format' => 'pdf_a4',
        ]);
    } catch (Throwable $e) {
        // Kegagalan audit tidak boleh menggagalkan pencetakan dokumen
    }
}

$backUrl = $_GET['back'] ?? '';
if ($backUrl !== '' && !preg_match('/^index\.php\?page=[a-zA-Z0-9_\/]+(&[a-zA-Z0-9_=&%\.\-]*)?$/', $backUrl)) {
    $backUrl = '';
}

header('Content-Type: text/html; charset=utf-8');
echo docPdfRender($doc, $backUrl);
exit;
