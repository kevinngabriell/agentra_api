<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';

// $action = $parts[3] — e.g. 'renewal-reminder'
switch ($action) {
    case 'renewal-reminder':
        require __DIR__ . '/renewal-reminder.php';
        break;

    // AM-09: sends queued WhatsApp broadcasts in small batches (called by cron).
    case 'broadcast-worker':
        require __DIR__ . '/broadcast-worker.php';
        break;

    default:
        $authUser = requireAuth();
        jsonResponse(501, 'Not implemented yet');
}
