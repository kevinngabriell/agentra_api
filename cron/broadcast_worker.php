<?php
// AM-09 / AC-12 / AC-22: worker broadcast WhatsApp dan outbox kode reset password. Jalankan tiap menit:
//
//   * * * * * php /path/ke/agentra_api/cron/broadcast_worker.php
//
// Tidak memakai token: script CLI tidak melewati requireAuth(). Isi logikanya ada di
// services/broadcast-worker.php, yang mengembalikan ringkasan batch.

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../helpers/messaging.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/message_outbox.php';
require_once __DIR__ . '/../notification/notification.php';

$result = require __DIR__ . '/../services/broadcast-worker.php';

fwrite(STDOUT, json_encode(['status' => 'ok', 'data' => $result], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL);
exit(0);
