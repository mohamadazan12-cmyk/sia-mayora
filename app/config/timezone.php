<?php
/**
 * Centralized Application Timezone Configuration
 * PT Mayora Indah Tbk - Sistem Informasi Akuntansi & Operasional
 *
 * Seluruh operasi aplikasi, pencatatan waktu PHP, dan sesi koneksi MySQL
 * distandarisasi ke Waktu Indonesia Barat (Asia/Jakarta, UTC+07:00).
 */

if (!defined('APP_TIMEZONE')) {
    define('APP_TIMEZONE', 'Asia/Jakarta');
}

if (!defined('APP_MYSQL_TIMEZONE')) {
    define('APP_MYSQL_TIMEZONE', '+07:00');
}

if (!defined('APP_TIMEZONE_LABEL')) {
    define('APP_TIMEZONE_LABEL', 'WIB');
}

if (date_default_timezone_get() !== APP_TIMEZONE) {
    date_default_timezone_set(APP_TIMEZONE);
}

/**
 * Get centralized DateTimeZone instance (Asia/Jakarta)
 */
function getAppTimezone(): DateTimeZone {
    static $tz = null;
    if ($tz === null) {
        $tz = new DateTimeZone(APP_TIMEZONE);
    }
    return $tz;
}
