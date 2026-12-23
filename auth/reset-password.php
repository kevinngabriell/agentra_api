<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';

function resetPassword($conn, $input) {
    $token                = trim($input['token']                ?? '');
    $password             = $input['password']                  ?? '';
    $passwordConfirmation = $input['password_confirmation']     ?? '';

    if (!$token) {
        jsonResponse(422, 'Reset token is required');
    }

    // FI-01: the email narrows the lookup to one account. Without it the endpoint would match
    // any active reset code of any user.
    $email = trim((string)($input['email'] ?? ''));
    if ($email === '') {
        jsonResponse(422, 'Email is required');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonResponse(422, 'Email format is not valid');
    }

    if ($password === '') {
        jsonResponse(422, 'New password is required');
    }

    if (strlen($password) < 8) {
        jsonResponse(422, 'Password must be at least 8 characters');
    }

    // Reject passwords that contain the localpart of the requesting email —
    // a trivial password-diversity guard that requires no external service.
    if (preg_match('/^[^@]+@[^@]+\.[^@]+$/', $input['email'] ?? '')) {
        $localpart = strtolower(explode('@', $input['email'])[0]);
        if ($localpart !== '' && stripos($password, $localpart) !== false) {
            jsonResponse(422, 'Password must not contain your email localpart');
        }
    }

    if ($password !== $passwordConfirmation) {
        jsonResponse(422, 'Password confirmation does not match');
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
        jsonResponse(400, 'Invalid or expired reset token');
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
            reset_attempts = 0,
            token_version = token_version + 1
        WHERE user_id = '$uid' AND app_id = '" . AGENTRA_APP_ID . "'");

    if (!$ok) {
        error_log('reset-password DB error: ' . mysqli_error($conn));
        jsonResponse(500, 'Internal server error');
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
            jsonResponse(405, 'Method not allowed');
            break;
    }
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log('reset-password exception: ' . $e->getMessage());
    Response::internalError();
}
