<?php
// AM-09: POST /api/v1/services/broadcast-worker
//
// Sends queued WhatsApp broadcast messages (queued by communications/index.php) in small batches.
// Call it from the same external cron as renewal-reminder, about once a minute, with a service token
// that has scope "broadcast-worker" (mint-cron-token.php). Each call sends at most $batchSize messages,
// so one request never holds the single PHP server for more than a few seconds.
//
// Rows left in 'processing' for more than 10 minutes (a worker that died mid-batch) go back to 'queued'.

require_once __DIR__ . '/../helpers/messaging.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../notification/notification.php';

$authUser = requireAuth('broadcast-worker');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(405, 'Method Not Allowed');
}

$batchSize = 25;

// Release rows claimed by a worker that never finished.
dbExec($conn, "UPDATE {app}.message_broadcast_queue SET status = 'queued', claim_token = NULL, updated_at = NOW()
    WHERE status = 'processing' AND updated_at < NOW() - INTERVAL 10 MINUTE");

// Claim one batch: mark the oldest queued rows with a token for this run, then read back exactly those rows.
$token = bin2hex(random_bytes(16));
dbExec($conn, "UPDATE {app}.message_broadcast_queue SET status = 'processing', claim_token = ?, updated_at = NOW()
    WHERE status = 'queued' ORDER BY created_at LIMIT " . (int)$batchSize, [$token]);
$batch = dbAll($conn, "SELECT * FROM {app}.message_broadcast_queue WHERE claim_token = ? ORDER BY created_at", [$token]);

$sent = 0;
$failed = 0;
$touched = [];
foreach ($batch as $i => $row) {
    if ($i > 0) usleep(MSG_SEND_PAUSE_US);
    try {
        $r = msgSend($conn, $row['company_id'], [
            'customer_id' => $row['customer_id'], 'template_id' => $row['template_id'], 'broadcast_id' => $row['broadcast_id'],
            'message_type' => 'broadcast', 'trigger_source' => 'broadcast', 'recipient' => $row['recipient'],
            'body' => $row['body'], 'sent_by' => $row['sent_by'],
        ]);
        $ok    = ($r['status'] ?? '') === 'sent';
        $error = $ok ? null : (isset($r['error']) ? mb_substr((string)$r['error'], 0, 300) : null);
    } catch (\Throwable $e) {
        $ok    = false;
        $error = mb_substr($e->getMessage(), 0, 300);
        error_log('broadcast-worker send failed for queue ' . $row['queue_id'] . ': ' . $e->getMessage());
    }

    $ok ? $sent++ : $failed++;
    dbExec($conn, "UPDATE {app}.message_broadcast_queue SET status = ?, error = ?, claim_token = NULL, updated_at = NOW() WHERE queue_id = ?",
        [$ok ? 'sent' : 'failed', $error, $row['queue_id']]);
    $touched[$row['broadcast_id']] = true;
}

// Refresh the counters of every broadcast this batch touched. 'done' once none of its rows are left.
foreach (array_keys($touched) as $bid) {
    dbExec($conn, "UPDATE {app}.message_broadcasts b SET
            b.sent_count   = (SELECT COUNT(*) FROM {app}.message_broadcast_queue q WHERE q.broadcast_id = b.broadcast_id AND q.status = 'sent'),
            b.failed_count = (SELECT COUNT(*) FROM {app}.message_broadcast_queue q WHERE q.broadcast_id = b.broadcast_id AND q.status = 'failed'),
            b.status       = IF(EXISTS (SELECT 1 FROM {app}.message_broadcast_queue q
                                        WHERE q.broadcast_id = b.broadcast_id AND q.status IN ('queued', 'processing')), 'sending', 'done')
        WHERE b.broadcast_id = ?", [$bid]);
}

$remaining = (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.message_broadcast_queue WHERE status IN ('queued', 'processing')");

jsonResponse(200, 'Broadcast batch processed', [
    'processed' => count($batch),
    'sent'      => $sent,
    'failed'    => $failed,
    'remaining' => $remaining,
]);
