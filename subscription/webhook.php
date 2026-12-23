<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// POST /api/v1/subscription/webhook — SumoPod payment events.
// Public on purpose: SumoPod can't send a JWT. Authenticity comes from the Svix signature instead.

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/sumopod.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/account_verification.php';

function handleSumoPodWebhook($conn, string $event_id, array $event): void {
    $event_type = $event['event_type'] ?? '';
    $data       = $event['data'] ?? [];
    $order_id   = isset($data['order_id']) ? mysqli_real_escape_string($conn, (string)$data['order_id']) : '';
    $now        = date('Y-m-d H:i:s');

    if ($event_type === 'payment.test') {
        jsonResponse(200, 'Test event received');
    }
    if (!in_array($event_type, ['payment.completed', 'payment.failed', 'payment.expired'], true) || $order_id === '') {
        jsonResponse(200, 'Event ignored');
    }

    mysqli_begin_transaction($conn);
    try {
        $eid = mysqli_real_escape_string($conn, $event_id);
        $etp = mysqli_real_escape_string($conn, $event_type);

        // Svix retries reuse svix-id, so a duplicate PK means this delivery was already handled.
        // AC-33: ON DUPLICATE KEY (bukan INSERT IGNORE) supaya error lain (mis. truncation) tidak ditelan
        // dan dianggap "sudah diproses". Error seperti itu melempar exception -> 500 -> Svix retry.
        if (!mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".payment_webhook_event
            (id, event_type, order_id, received_at) VALUES ('$eid', '$etp', '$order_id', '$now')
            ON DUPLICATE KEY UPDATE id = id")) {
            throw new RuntimeException('payment_webhook_event insert: ' . mysqli_error($conn));
        }
        if (mysqli_affected_rows($conn) === 0) {
            mysqli_rollback($conn);
            jsonResponse(200, 'Event already processed');
        }

        $res     = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".subscription_payment WHERE order_id = '$order_id' LIMIT 1 FOR UPDATE");
        $payment = $res ? mysqli_fetch_assoc($res) : null;
        if (!$payment) {
            mysqli_commit($conn);
            jsonResponse(200, 'Unknown order, ignored');
        }
        // AC-04: a payment that actually went through must activate, whatever local status it has.
        // The GET endpoints mark pending rows 'expired' by the server clock, and a failed attempt can
        // come before the success. So only 'completed' is terminal here; failed/expired reach the
        // activation below. Only a status change on a non-pending row is ignored (see below).
        if ($payment['status'] === 'completed') {
            mysqli_commit($conn);
            jsonResponse(200, 'Payment already completed');
        }

        $payment_id = $payment['id'];

        if ($event_type !== 'payment.completed') {
            if ($payment['status'] !== 'pending') {
                mysqli_commit($conn);
                jsonResponse(200, 'Payment already ' . $payment['status']);
            }
            $new_status = $event_type === 'payment.failed' ? 'failed' : 'expired';
            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET status = '$new_status', updated_at = '$now' WHERE id = '$payment_id'");
            mysqli_commit($conn);
            jsonResponse(200, 'Payment marked ' . $new_status);
        }

        if ($payment['status'] !== 'pending') {
            // Paid after we had marked it locally expired/failed: activate, but leave a trace for review.
            error_log("SumoPod webhook: payment.completed for {$order_id} arrived while local status was {$payment['status']}");
        }

        // Never activate on an amount we didn't ask for — an underpaid link must not buy a full period.
        // Currency juga harus IDR bila payload menyebutkannya (AC-33).
        $currency_ok = !isset($data['currency']) || strtoupper((string)$data['currency']) === 'IDR';
        if ((int)($data['amount'] ?? -1) !== (int)$payment['amount'] || !$currency_ok) {
            // AC-33: jangan balas 409. Svix akan me-retry berhari-hari. Event tetap di-commit (tercatat di
            // payment_webhook_event) dan dibalas 200 supaya retry berhenti. Pembayaran ditinjau manual dari log.
            error_log("SumoPod webhook NEEDS REVIEW for $order_id: expected {$payment['amount']} IDR, got "
                . ($data['amount'] ?? 'null') . ' ' . ($data['currency'] ?? 'null') . " (event $event_id)");
            // Tandai event (status kolom payment_webhook_event, migrasi v2.3.0) agar bisa difilter untuk ditinjau.
            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".payment_webhook_event SET status = 'needs_review' WHERE id = '$eid'");
            mysqli_commit($conn);
            jsonResponse(200, 'Amount or currency mismatch recorded for review');
        }

        $paid_ts = !empty($data['paid_at']) ? strtotime($data['paid_at']) : false;
        $paid_at = $paid_ts !== false ? date('Y-m-d H:i:s', $paid_ts) : $now;
        $feeSql  = isset($data['fee']) ? (int)$data['fee'] : 'NULL';
        $netSql  = isset($data['net_amount']) ? (int)$data['net_amount'] : 'NULL';

        $subscription_id = activateSubscriptionFromPayment($conn, $payment, $now);
        // Akun pendaftaran yang OTP-nya sudah benar ikut aktif di sini (AC-31).
        promoteVerifiedAccounts($conn, $payment['company_id']);

        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET
                status = 'completed', subscription_id = '$subscription_id', fee = $feeSql, net_amount = $netSql,
                paid_at = '$paid_at', activated_at = '$now', updated_at = '$now'
            WHERE id = '$payment_id'");

        mysqli_commit($conn);
        jsonResponse(200, 'Payment completed and subscription activated');
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        error_log('SumoPod webhook processing failed: ' . $e->getMessage());
        jsonResponse(500, 'Webhook processing failed');
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(405, 'Method not allowed');
}
if (SUMOPOD_WEBHOOK_SECRET === '') {
    error_log('SumoPod webhook received but SUMOPOD_WEBHOOK_SECRET is not configured');
    jsonResponse(500, 'Webhook is not configured');
}

$raw_body = file_get_contents('php://input');
$svix_id  = $_SERVER['HTTP_SVIX_ID'] ?? '';

if (!verifySumoPodWebhookSignature(
    SUMOPOD_WEBHOOK_SECRET, $svix_id,
    $_SERVER['HTTP_SVIX_TIMESTAMP'] ?? '', $_SERVER['HTTP_SVIX_SIGNATURE'] ?? '', $raw_body
)) {
    jsonResponse(401, 'Invalid signature');
}

$event = json_decode($raw_body, true);
if (!is_array($event)) jsonResponse(400, 'Invalid JSON body');

handleSumoPodWebhook($conn, $svix_id, $event);
