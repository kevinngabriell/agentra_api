<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/account_identifier.php';

function resetPassword($conn, $input) {
    $token                = trim($input['token']                ?? '');
    $password             = $input['password']                  ?? '';
    $passwordConfirmation = $input['password_confirmation']     ?? '';

    if (!$token) {
        jsonError('ERR_AUTH_025', 422, 'Token reset wajib diisi');
    }

    // FI-01: the identifier (email or WhatsApp number, the same one used to request the code) narrows the
    // lookup to one account. Without it the endpoint would match any active reset code of any user.
    $ident = accountIdentifier((string)($input['identifier'] ?? $input['email'] ?? ''));
    if ($ident === null) {
        jsonError('ERR_AUTH_020', 422, 'Email atau nomor WhatsApp tidak valid');
    }

    if ($password === '') {
        jsonError('ERR_AUTH_027', 422, 'Password baru wajib diisi');
    }

    if (strlen($password) < 8) {
        jsonError('ERR_AUTH_028', 422, 'Password minimal 8 karakter');
    }

    // Reject passwords that contain the localpart of the requesting email —
    // a trivial password-diversity guard that requires no external service.
    if ($ident['column'] === 'username') {
        $localpart = strtolower(explode('@', $ident['value'])[0]);
        if ($localpart !== '' && stripos($password, $localpart) !== false) {
            jsonError('ERR_AUTH_022', 422, 'Password tidak boleh memuat bagian email Anda');
        }
    }

    if ($password !== $passwordConfirmation) {
        jsonError('ERR_AUTH_029', 422, 'Konfirmasi password tidak cocok');
    }

    // Find the row by the sha256 of the token (indexed, scoped to this app). The stored value is a
    // bcrypt hash, verified below. The old scan of "LIMIT 10 unexpired rows, all apps" could miss
    // the real row once more than ten resets were pending (AC-10).
    $row = dbOne($conn, "SELECT user_id, reset_token FROM " . CORE_SCHEMA . ".app_user
        WHERE reset_token_lookup = ? AND reset_token_expires_at > NOW() AND app_id = ? AND {$ident['column']} = ?
        LIMIT 1", [hash('sha256', $token), AGENTRA_APP_ID, $ident['value']]);

    if ($row === null || !password_verify($token, $row['reset_token'])) {
        jsonError('ERR_AUTH_030', 400, 'Token reset tidak valid atau sudah kedaluwarsa');
    }

    // token_version + 1 revokes every access and refresh token issued before this reset (AC-08).
    // A database error throws and the outer handler answers 500.
    dbExec($conn, "UPDATE " . CORE_SCHEMA . ".app_user
        SET password = ?,
            reset_token = NULL,
            reset_token_lookup = NULL,
            reset_token_expires_at = NULL,
            token_version = token_version + 1
        WHERE user_id = ? AND app_id = ?", [password_hash($password, PASSWORD_DEFAULT), $row['user_id'], AGENTRA_APP_ID]);

    jsonResponse(200, 'Password berhasil direset');
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    switch ($method) {
        case 'POST':
            $input = input();
            resetPassword($conn, $input);
            break;
        default:
            jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
            break;
    }
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log('reset-password exception: ' . $e->getMessage());
    Response::internalError();
}
