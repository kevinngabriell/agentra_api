<?php

// AC-12: WhatsApp messages queued by the request (table message_outbox) and sent by the worker.
// Requests only INSERT here, so their response time does not depend on WAHA.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../notification/notification.php';
require_once __DIR__ . '/../notification/waha_session.php';

/**
 * Sends up to $limit queued messages, oldest first. Returns counts.
 *
 * $sender has the signature of sendWhatsAppText(). It is injectable so the worker can be tested
 * without sending real messages.
 */
function processMessageOutbox($conn, int $limit = 20, ?callable $sender = null): array {
    $sender ??= 'sendWhatsAppText';

    // Release rows claimed by a worker that died mid-batch.
    dbExec($conn, "UPDATE {app}.message_outbox SET status = 'queued', claim_token = NULL, updated_at = NOW()
        WHERE status = 'processing' AND updated_at < NOW() - INTERVAL 10 MINUTE");

    $token = bin2hex(random_bytes(16));
    dbExec($conn, "UPDATE {app}.message_outbox SET status = 'processing', claim_token = ?, updated_at = NOW()
        WHERE status = 'queued' ORDER BY created_at LIMIT " . max(1, $limit), [$token]);
    $batch = dbAll($conn, "SELECT * FROM {app}.message_outbox WHERE claim_token = ? ORDER BY created_at", [$token]);

    $sent   = 0;
    $failed = 0;
    foreach ($batch as $row) {
        try {
            $session = resolveWahaSession($conn, $row['company_id'], null);
            $r       = $sender($row['chat_id'], (string)$row['body'], $session);
            $ok      = !empty($r['success']);
            $error   = $ok ? null : mb_substr('WAHA ' . ($r['httpCode'] ?? '?') . ': ' . ($r['error'] ?? 'send failed'), 0, 300);
        } catch (\Throwable $e) {
            $ok    = false;
            $error = mb_substr($e->getMessage(), 0, 300);
        }

        $ok ? $sent++ : $failed++;

        // The code leaves the table as soon as the row is sent or has failed.
        dbExec($conn, "UPDATE {app}.message_outbox SET status = ?, error = ?, body = NULL, claim_token = NULL, updated_at = NOW()
            WHERE outbox_id = ?", [$ok ? 'sent' : 'failed', $error, $row['outbox_id']]);

        // Undelivered reset code: drop the token so nobody can use a code they never received.
        if (!$ok && $row['purpose'] === 'forgot_password' && $row['ref_id'] !== null) {
            dbExec($conn, "UPDATE " . CORE_SCHEMA . ".app_user
                SET reset_token = NULL, reset_token_lookup = NULL, reset_token_expires_at = NULL
                WHERE user_id = ? AND app_id = ?", [$row['ref_id'], AGENTRA_APP_ID]);
        }
        if (!$ok) {
            error_log('message-outbox: send failed for ' . $row['outbox_id'] . ': ' . $error);
        }
    }

    $remaining = (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.message_outbox WHERE status IN ('queued', 'processing')");

    return ['processed' => count($batch), 'sent' => $sent, 'failed' => $failed, 'remaining' => $remaining];
}
