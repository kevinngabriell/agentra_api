<?php
require_once __DIR__ . '/../config.php';

function getConn(): mysqli {
    static $instance = null;
    if ($instance !== null) return $instance;

    // Host dari DB_HOST di .env (AC-20). Tidak ada lagi IP dev yang di-hardcode.
    $host = $_ENV['DB_HOST'] ?? '127.0.0.1';
    $port = (int)($_ENV['DB_PORT'] ?? 3306);
    $user = $_ENV['DB_USER'] ?? '';
    $pass = $_ENV['DB_PASS'] ?? '';

    // AM-50: query yang gagal MELEMPAR mysqli_sql_exception. Ini default PHP >= 8.1; dinyatakan eksplisit
    // supaya kode tidak ditulis seolah-olah query mysqli mengembalikan false. Tangkap dengan try/catch.
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    // PHP 8.1+ melempar mysqli_sql_exception saat gagal konek (tidak lagi mengisi connect_error).
    // Detail host/user hanya masuk log server; client mendapat envelope JSON 503.
    try {
        $instance = new mysqli($host, $user, $pass, '', $port);
    } catch (mysqli_sql_exception $e) {
        error_log('DB connection failed: ' . $e->getMessage());
        Response::error('ERR_COMMON_005', 'Layanan database sedang tidak tersedia. Coba lagi beberapa saat.', 503);
    }

    $instance->set_charset('utf8mb4');
    $instance->query("SET time_zone = '+07:00'");

    return $instance;
}
