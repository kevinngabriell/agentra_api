<?php
// AC-21 / AC-22: bootstrap untuk job cron. Hanya CLI; web mendapat 403.
//
// Sengaja TIDAK memuat general.php: file itu memasang RequestLogger dan handler HTTP, sehingga setiap run
// cron akan menulis log request palsu. Yang dimuat hanya config, error envelope, dan koneksi DB.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Forbidden: script ini hanya bisa dijalankan dari CLI.\n");
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers/ErrorCode.php';
require_once __DIR__ . '/../helpers/ApiException.php';
require_once __DIR__ . '/../helpers/Response.php';
require_once __DIR__ . '/../connection/db.php';

$conn = getConn();
