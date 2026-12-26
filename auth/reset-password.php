<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';

function resetPassword($conn, $input) {
    $token                = trim($input['token']                ?? '');
    $password             = $input['password']                  ?? '';
    $passwordConfirmation = $input['password_confirmation']     ?? '';

    if (!$token) {
        jsonError('ERR_AUTH_025', 422, 'Token reset wajib diisi');
    }

    // FI-01: the email narrows the lookup to one account. Without it the endpoint would match
    // any active reset code of any user.
    $email = trim((string)($input['email'] ?? ''));
    if ($email === '') {
        jsonError('ERR_AUTH_026', 422, 'Email wajib diisi');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonError('ERR_AUTH_020', 422, 'Format email tidak valid');
    }

    if ($password === '') {
        jsonError('ERR_AUTH_027', 422, 'Password baru wajib diisi');
    }

    if (strlen($password) < 8) {
        jsonError('ERR_AUTH_028', 422, 'Password minimal 8 karakter');
    }

    // Reject passwords that contain the localpart of the requesting email —
    // a trivial password-diversity guard that requires no external service.
    if (preg_match('/^[^@]+@[^@]+\.[^@]+$/', $input['email'] ?? '')) {
        $localpart = strtolower(explode('@', $input['email'])[0]);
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
    $lookup = mysqli_real_escape_string($conn, hash('sha256', $token));

    $where = "reset_token_lookup = '$lookup'
        AND reset_token_expires_at > NOW()
        AND app_id = '" . AGENTRA_APP_ID . "'";
    $emailEsc = mysqli_real_escape_string($conn, $email);
    $where .= " AND username = '$emailEsc'";

    $result = mysqli_query($conn, "SELECT user_id, reset_token FROM " . CORE_SCHEMA . ".app_user
        WHERE $where LIMIT 1");

    $row = ($result && mysqli_num_rows($result) > 0) ? mysqli_fetch_assoc($result) : null;

    if ($row === null || !password_verify($token, $row['reset_token'])) {
        jsonError('ERR_AUTH_030', 400, 'Token reset tidak valid atau sudah kedaluwarsa');
    }

    $uid       = mysqli_real_escape_string($conn, $row['user_id']);
    $hashed    = password_hash($password, PASSWORD_DEFAULT);
    $hashedEsc = mysqli_real_escape_string($conn, $hashed);

    // token_version + 1 revokes every access and refresh token issued before this reset (AC-08).
    $ok = mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user
        SET password = '$hashedEsc',
            reset_token = NULL,
            reset_token_lookup = NULL,
            reset_token_expires_at = NULL,
            token_version = token_version + 1
        WHERE user_id = '$uid' AND app_id = '" . AGENTRA_APP_ID . "'");

    if (!$ok) {
        error_log('reset-password DB error: ' . mysqli_error($conn));
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
    }

    jsonResponse(200, 'Password reset successfully');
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
