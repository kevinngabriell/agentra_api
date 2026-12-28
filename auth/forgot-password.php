<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/phone.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/message_outbox.php';
require_once __DIR__ . '/../helpers/account_identifier.php';

const FORGOT_GENERIC_MESSAGE = 'Jika email tersebut terdaftar, kode reset akan dikirim';

function forgotPasswordRespond(): void {
    jsonResponse(200, FORGOT_GENERIC_MESSAGE);
}

// Spends about the same work as the real path (one bcrypt hash), so the response time does not
// reveal whether the email exists (AC-12). Used on every branch that does not send a code.
function forgotPasswordDummyWork(): void {
    password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
}

function forgotPassword($conn, $input) {
    // Pengenal: email atau nomor WhatsApp. `email` tetap diterima untuk klien lama.
    $ident = accountIdentifier((string)($input['identifier'] ?? $input['email'] ?? ''));
    if ($ident === null) {
        jsonError('ERR_AUTH_020', 422, 'Masukkan email atau nomor WhatsApp yang valid');
    }

    // AC-03/AC-07: time-window limits replace the old permanent lock. They count every request
    // before the lookup, so the 429 does not depend on whether the account exists.
    rateLimitHit($conn, 'forgot:' . $ident['column'] . ':' . rateLimitKeyPart($ident['value']), 3, 3600);
    rateLimitHit($conn, 'forgot:ip:' . getUserIP(), 20, 3600);

    // Filter by app_id: app_user is shared with other Movira apps (AC-10).
    $user = dbOne($conn, "SELECT user_id, username, company_id, phone_number FROM " . CORE_SCHEMA . ".app_user
        WHERE {$ident['column']} = ? AND app_id = ? LIMIT 1", [$ident['value'], AGENTRA_APP_ID]);

    // AC-11: normalise the number to a real WhatsApp chatId (62xxxx@c.us). Without a valid one
    // there is nothing to send, so do not create a token and do not touch the counter.
    $chatId = $user ? normalizeIdPhone($user['phone_number'] ?? '') : null;
    $chatId = $chatId !== null ? $chatId . '@c.us' : null;

    if ($user === null || $chatId === null) {
        forgotPasswordDummyWork();
        forgotPasswordRespond();
    }

    $uid = $user['user_id'];

    // 128-bit random token. Stored as a bcrypt hash (plaintext would leak active codes on a DB
    // read) plus a sha256 lookup key, so reset-password can find the row without a scan (AC-10).
    $token       = bin2hex(random_bytes(16));
    $tokenHash    = password_hash($token, PASSWORD_DEFAULT);
    $lookup       = hash('sha256', $token);

    $email = $user['username']; // email akun, dipakai di pesan walaupun pencariannya lewat nomor WhatsApp
    $text = "Halo!\n\nKami menerima permintaan reset password untuk akun *{$email}*.\n\n*Kode Reset Password:*\n*{$token}*\n\nKode ini berlaku selama *1 jam*. Jangan bagikan kode ini kepada siapapun.\n\nJika kamu tidak merasa meminta ini, abaikan pesan ini.\nTerima kasih!";
    $companyId = $user['company_id'] ?? null;

    // AC-12: the token and the WhatsApp message are written in one transaction. The worker
    // (services/broadcast-worker.php) sends the message, so this request never waits for WAHA and
    // the response time does not reveal whether the email exists. A failed write is a 500 with
    // nothing left behind. The worker drops the token if the send fails.
    dbTransaction($conn, function () use ($conn, $uid, $tokenHash, $lookup, $chatId, $text, $companyId) {
        dbExec($conn, "UPDATE " . CORE_SCHEMA . ".app_user
            SET reset_token = ?,
                reset_token_lookup = ?,
                reset_token_expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR)
            WHERE user_id = ? AND app_id = ?", [$tokenHash, $lookup, $uid, AGENTRA_APP_ID]);

        dbExec($conn, "INSERT INTO {app}.message_outbox (outbox_id, purpose, company_id, ref_id, chat_id, body)
            VALUES (?, 'forgot_password', ?, ?, ?, ?)",
            [dbNewId('mo'), $companyId, $uid, $chatId, $text]);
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
            jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
            break;
    }
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log('forgot-password exception: ' . $e->getMessage());
    Response::internalError();
}
