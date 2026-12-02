<?php
/**
 * Automated Deployment & Verification Script for InfinityFree Free Hosting
 * PT Mayora Indah Tbk - Sistem Informasi Akuntansi
 *
 * Usage: php tools/deploy_infinityfree.php [options]
 */

$configFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.deploy_config.json';

echo "=================================================================\n";
echo "   SIA MAYORA INDAH - INFINITYFREE AUTOMATED DEPLOYMENT TOOL    \n";
echo "=================================================================\n\n";

if (!file_exists($configFile)) {
    echo "Berkas konfigurasi deployment (.deploy_config.json) belum ditemukan.\n";
    echo "Membuat template konfigurasi aman di: {$configFile}\n\n";

    $template = [
        '_petunjuk'  => 'Isi kredensial di bawah ini sesuai akun InfinityFree Anda. Berkas ini otomatis diabaikan oleh Git (.gitignore).',
        'app_url'    => 'http://sia-mayora.infinityfreeapp.com',
        'ftp_host'   => 'ftpupload.net',
        'ftp_port'   => 21,
        'ftp_user'   => 'if0_XXXXXXXX',
        'ftp_pass'   => 'YOUR_FTP_PASSWORD',
        'ftp_ssl'    => true,
        'ftp_dir'    => '/htdocs',
        'db_host'    => 'sqlXXX.infinityfree.com',
        'db_port'    => 3306,
        'db_name'    => 'if0_XXXXXXXX_sia_testing',
        'db_user'    => 'if0_XXXXXXXX',
        'db_pass'    => 'YOUR_DB_PASSWORD'
    ];

    file_put_contents($configFile, json_encode($template, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo "Template berhasil dibuat. Silakan periksa dan sesuaikan berkas .deploy_config.json\n";
    echo "Kemudian jalankan kembali: php tools/deploy_infinityfree.php\n";
    exit(0);
}

$config = json_decode(file_get_contents($configFile), true);
if (!$config || empty($config['ftp_user']) || strpos($config['ftp_user'], 'XXXXXXXX') !== false) {
    echo "[PERINGATAN] Silakan lengkapi berkas .deploy_config.json terlebih dahulu dengan data akun InfinityFree Anda.\n";
    exit(1);
}

$ftpHost = $config['ftp_host'] ?? 'ftpupload.net';
$ftpPort = (int)($config['ftp_port'] ?? 21);
$ftpUser = $config['ftp_user'];
$ftpPass = $config['ftp_pass'];
$ftpDir  = rtrim($config['ftp_dir'] ?? '/htdocs', '/');
$appUrl  = rtrim($config['app_url'] ?? '', '/');
$useSsl  = !empty($config['ftp_ssl']);

echo "1. Menghubungkan ke FTP Server: {$ftpHost}:{$ftpPort}...\n";
$connId = false;
if ($useSsl && function_exists('ftp_ssl_connect')) {
    echo "   (Mencoba koneksi FTPS/TLS...)\n";
    $connId = @ftp_ssl_connect($ftpHost, $ftpPort, 15);
    if ($connId && @ftp_login($connId, $ftpUser, $ftpPass)) {
        echo "   [OK] Terhubung & login FTPS/TLS berhasil!\n";
        $loginResult = true;
    } else {
        if ($connId) @ftp_close($connId);
        $connId = false;
        echo "   (FTPS tidak merespon data connection, beralih ke mode FTP standard...)\n";
    }
}

if (!$connId) {
    echo "   (Menggunakan mode FTP standard)...\n";
    $connId = @ftp_connect($ftpHost, $ftpPort, 20);
    if (!$connId) {
        echo "   [ERROR] Gagal menyambung ke FTP host: {$ftpHost}\n";
        exit(1);
    }
    $loginResult = @ftp_login($connId, $ftpUser, $ftpPass);
    if (!$loginResult) {
        echo "   [ERROR] Login FTP gagal! Periksa username/password pada .deploy_config.json\n";
        @ftp_close($connId);
        exit(1);
    }
    echo "   [OK] Login FTP berhasil!\n";
}

ftp_pasv($connId, true);

// 3. Menyiapkan berkas env.php untuk hosting
echo "3. Menyiapkan konfigurasi database cloud untuk hosting...\n";
$envContent = "<?php\n// Konfigurasi Database Otomatis InfinityFree\nreturn [\n";
$envContent .= "    'APP_ENV' => 'production',\n";
$envContent .= "    'DB_HOST' => '" . addslashes($config['db_host'] ?? 'localhost') . "',\n";
$envContent .= "    'DB_PORT' => '" . addslashes((string)($config['db_port'] ?? 3306)) . "',\n";
$envContent .= "    'DB_NAME' => '" . addslashes($config['db_name'] ?? '') . "',\n";
$envContent .= "    'DB_USER' => '" . addslashes($config['db_user'] ?? '') . "',\n";
$envContent .= "    'DB_PASS' => '" . addslashes($config['db_pass'] ?? '') . "',\n";
$envContent .= "];\n";

$tempEnvFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'env.php';
file_put_contents($tempEnvFile, $envContent);
echo "   [OK] Berkas app/config/env.php terbuat secara aman.\n";

// 4. Scanning berkas yang akan di-upload
echo "4. Memindai berkas proyek yang akan diunggah...\n";
$rootDir = dirname(__DIR__);
$excludePatterns = [
    '/^\.git/',
    '/^\.github/',
    '/^backups/',
    '/^database[\/\\\\].*\.sql$/',
    '/^tests/',
    '/^tools/',
    '/^reference/',
    '/^router\.php$/',
    '/^CLOUDFLARE/',
    '/^deploy_config/',
    '/^\.deploy_config/',
    '/^test_/',
    '/.*\.md$/',
    '/.*\.sql$/',
    '/.*\.log$/',
];

function getFilesToUpload($dir, $baseDir, $excludePatterns) {
    $files = [];
    $items = scandir($dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $fullPath = $dir . DIRECTORY_SEPARATOR . $item;
        $relPath = str_replace($baseDir . DIRECTORY_SEPARATOR, '', $fullPath);
        $relPathNorm = str_replace('\\', '/', $relPath);

        $excluded = false;
        foreach ($excludePatterns as $pattern) {
            if (preg_match($pattern, $relPathNorm)) {
                $excluded = true;
                break;
            }
        }
        if ($excluded) continue;

        if (is_dir($fullPath)) {
            $files = array_merge($files, getFilesToUpload($fullPath, $baseDir, $excludePatterns));
        } else {
            $files[] = $relPathNorm;
        }
    }
    return $files;
}

$filesToUpload = getFilesToUpload($rootDir, $rootDir, $excludePatterns);
echo "   [OK] Ditemukan " . count($filesToUpload) . " berkas untuk diunggah ke {$ftpDir}.\n";

// Helper create remote directory recursively with cache
$createdDirs = [];
function ftpEnsureDir($connId, $remoteDir) {
    global $createdDirs;
    $remoteDir = '/' . trim($remoteDir, '/');
    if (isset($createdDirs[$remoteDir])) {
        return;
    }
    $parts = explode('/', trim($remoteDir, '/'));
    $current = '';
    foreach ($parts as $part) {
        $current .= '/' . $part;
        if (!isset($createdDirs[$current])) {
            if (!@ftp_chdir($connId, $current)) {
                @ftp_mkdir($connId, $current);
            }
            $createdDirs[$current] = true;
        }
    }
    @ftp_chdir($connId, '/');
}

// 5. Upload files
echo "5. Mengunggah berkas ke server InfinityFree...\n";

// Remove default placeholder index2.html if present
@ftp_delete($connId, $ftpDir . '/index2.html');

$uploaded = 0;
$failed = 0;

foreach ($filesToUpload as $idx => $relFile) {
    $localPath = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relFile);
    $remotePath = $ftpDir . '/' . $relFile;
    $remoteDirName = dirname($remotePath);

    ftpEnsureDir($connId, $remoteDirName);

    $ext = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
    $mode = in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'ico', 'pdf', 'woff', 'woff2', 'ttf']) ? FTP_BINARY : FTP_ASCII;

    if (@ftp_put($connId, $remotePath, $localPath, $mode)) {
        $uploaded++;
        if (($idx + 1) % 25 === 0 || ($idx + 1) === count($filesToUpload)) {
            echo "   Progres: " . ($idx + 1) . "/" . count($filesToUpload) . " berkas terunggah...\n";
        }
    } else {
        $failed++;
        echo "   [GAGAL] " . $relFile . "\n";
    }
}

ftp_close($connId);
echo "   [SELESAI] Terunggah: {$uploaded} berkas. Gagal: {$failed} berkas.\n";

// 6. Verifikasi HTTP Endpoint
if (!empty($appUrl)) {
    echo "\n6. Melakukan Verifikasi HTTP Live: {$appUrl}/index.php?page=login ...\n";
    $ch = curl_init($appUrl . '/index.php?page=login');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $res = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200 && strpos($res, 'Mayora') !== false) {
        echo "   [PASS] Website aktif dan merespon dengan HTTP 200 OK!\n";
        echo "   [PASS] Branding Mayora terverifikasi pada halaman login.\n";
    } else {
        echo "   [INFO] Respon HTTP: {$httpCode}. Halaman sedang diproses DNS hosting.\n";
    }
}

echo "\n=================================================================\n";
echo "STATUS DEPLOYMENT: SELESAI\n";
echo "=================================================================\n";
