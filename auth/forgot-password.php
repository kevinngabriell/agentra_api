<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../notification/notification.php';
require_once __DIR__ . '/../notification/waha_session.php';
require_once __DIR__ . '/../helpers/phone.php';
require_once __DIR__ . '/../helpers/rate_limit.php';

const FORGOT_GENERIC_MESSAGE = 'If that email exists, a reset link has been sent';

function forgotPasswordRespond(): void {
    jsonResponse(200, FORGOT_GENERIC_MESSAGE);
}

// Spends about the same work as the real path (one bcrypt hash), so the response time does not
// reveal whether the email exists (AC-12). Used on every branch that does not send a code.
function forgotPasswordDummyWork(): void {
    password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
}

function forgotPassword($conn, $input) {
    $email = trim($input['email'] ?? '');

    if (!$email) {
        jsonResponse(422, 'Email is required');
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonResponse(422, 'Email format is not valid');
    }

    // AC-03/AC-07: time-window limits replace the old permanent lock. They count every request
    // before the lookup, so the 429 does not depend on whether the email exists.
    rateLimitHit($conn, 'forgot:email:' . rateLimitKeyPart($email), 3, 3600);
    rateLimitHit($conn, 'forgot:ip:' . getUserIP(), 20, 3600);

    $emailEscaped = mysqli_real_escape_string($conn, $email);

    // Filter by app_id: app_user is shared with other Movira apps (AC-10).
    $result = mysqli_query($conn, "SELECT user_id, company_id, phone_number, reset_attempts FROM " . CORE_SCHEMA . ".app_user
        WHERE username = '$emailEscaped' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");

    $user = ($result && mysqli_num_rows($result) > 0) ? mysqli_fetch_assoc($result) : null;

    // AC-11: normalise the number to a real WhatsApp chatId (62xxxx@c.us). Without a valid one
    // there is nothing to send, so do not create a token and do not touch the counter.
    $chatId = $user ? normalizeIdPhone($user['phone_number'] ?? '') : null;
    $chatId = $chatId !== null ? $chatId . '@c.us' : null;

    if ($user === null || $chatId === null) {
        forgotPasswordDummyWork();
        forgotPasswordRespond();
    }

    $uid = mysqli_real_escape_string($conn, $user['user_id']);

    // 128-bit random token. Stored as a bcrypt hash (plaintext would leak active codes on a DB
    // read) plus a sha256 lookup key, so reset-password can find the row without a scan (AC-10).
    $token       = bin2hex(random_bytes(16));
    $tokenHash    = password_hash($token, PASSWORD_DEFAULT);
    $tokenHashEsc = mysqli_real_escape_string($conn, $tokenHash);
    $lookupEsc    = mysqli_real_escape_string($conn, hash('sha256', $token));

    $stored = mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user
        SET reset_token = '$tokenHashEsc',
            reset_token_lookup = '$lookupEsc',
            reset_token_expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR)
        WHERE user_id = '$uid' AND app_id = '" . AGENTRA_APP_ID . "'");

    if (!$stored) {
        error_log('forgot-password DB error: ' . mysqli_error($conn));
        jsonResponse(500, 'Internal Server Error');
    }

    $text = "Halo!\n\nKami menerima permintaan reset password untuk akun *{$email}*.\n\n*Kode Reset Password:*\n*{$token}*\n\nKode ini berlaku selama *1 jam*. Jangan bagikan kode ini kepada siapapun.\n\nJika kamu tidak merasa meminta ini, abaikan pesan ini.\nTerima kasih!";
    $companyId = $user['company_id'] ?? null;

    // Respond first, then send. fastcgi_finish_request() closes the HTTP response before the
    // WhatsApp call (up to 10 s) runs, so the response time no longer depends on WAHA (AC-12).
    register_shutdown_function(function () use ($conn, $uid, $chatId, $text, $companyId) {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        try {
            $session = resolveWahaSession($conn, $companyId, null);
            $sent    = sendWhatsAppText($chatId, $text, $session);
        } catch (\Throwable $e) {
            $sent = ['success' => false, 'error' => $e->getMessage()];
        }

        // Rate limiting is handled by rateLimitHit() before the lookup. Undelivered code: drop it
        // so nobody can use a code they never received.
        if (empty($sent['success'])) {
            mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user
                SET reset_token = NULL, reset_token_lookup = NULL, reset_token_expires_at = NULL
                WHERE user_id = '$uid' AND app_id = '" . AGENTRA_APP_ID . "'");
            error_log('forgot-password: WhatsApp send failed for ' . $uid . ': ' . json_encode($sent));
        }
    });

    forgotPasswordRespond();
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    switch ($method) {
        case 'POST':
            $input = input();
            forgotPassword($conn, $input);
            break;
        default:
            jsonResponse(405, 'Method not allowed');
            break;
    }
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log('forgot-password exception: ' . $e->getMessage());
    Response::internalError();
}
