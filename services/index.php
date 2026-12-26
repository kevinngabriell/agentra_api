<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';

// $action = $parts[3] — e.g. 'renewal-reminder'
switch ($action) {
    // Pemicu manual dari FE (token user). Cron memakai cron/renewal_reminder.php, bukan endpoint ini.
    case 'renewal-reminder':
        require __DIR__ . '/renewal-reminder.php';
        break;

    // AC-22: worker broadcast/outbox tidak lagi lewat HTTP (dulu butuh token service lintas-tenant).
    // Jalankan: php cron/broadcast_worker.php
    case 'broadcast-worker':
        jsonError('ERR_SVC_001', 410, 'Endpoint ini sudah dipindah ke CLI: php cron/broadcast_worker.php');
        break;

    default:
        jsonError('ERR_COMMON_002', 404, 'Rute tidak ditemukan');
}
