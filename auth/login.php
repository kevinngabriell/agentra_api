<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/rate_limit.php';

function login($conn, $input){
    $email    = trim($input['email']    ?? '');
    $password = $input['password']      ?? '';

    if (!$email || $password === '') {
        throw ApiException::from('ERR_AUTH_005');
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw ApiException::from('ERR_AUTH_006');
    }

    // AC-07: guessing limits per email (stops targeted brute force) and per IP (stops spraying).
    rateLimitHit($conn, 'login:email:' . rateLimitKeyPart($email), 10, 900);
    rateLimitHit($conn, 'login:ip:' . getUserIP(), 50, 900);

    $emailEscaped = mysqli_real_escape_string($conn, $email);

    $result = mysqli_query($conn, "SELECT user_id, username, password, app_role_id, company_id, account_status, token_version FROM " . CORE_SCHEMA . ".app_user WHERE username = '$emailEscaped' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");

    if (!$result) {
        error_log('login DB error: ' . mysqli_error($conn));
        throw ApiException::from('ERR_COMMON_005');
    }

    // AC-06: a real hash made with the same algorithm and cost as stored passwords, so an unknown
    // email takes as long to reject as a wrong password. (The old constant was not a valid bcrypt
    // string, so password_verify returned at once.)
    static $dummyHash = null;
    $dummyHash ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    $user = ($result && mysqli_num_rows($result) > 0) ? mysqli_fetch_assoc($result) : ['password' => $dummyHash];

    if (!password_verify($password, $user['password'])) {
        throw ApiException::from('ERR_AUTH_001');
    }

    if (!isset($user['user_id'])) {
        throw ApiException::from('ERR_AUTH_001');
    }

    // Akun baru menunggu OTP dan pembayaran (AC-31). Dicek setelah password, supaya status akun
    // tidak bocor ke orang yang tidak tahu password-nya.
    if (($user['account_status'] ?? null) === 'pending_verification') {
        throw ApiException::from('ERR_AUTH_016');
    }

    // AC-47: allow-list (bukan deny-list) agar konsisten dengan SSO.
    if (!accountIsActive($user['account_status'] ?? null)) {
        throw ApiException::from('ERR_AUTH_003');
    }

    if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        if ($newHash !== false) {
            $uid = mysqli_real_escape_string($conn, $user['user_id']);
            mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET password = '$newHash' WHERE user_id = '$uid'");
        }
    }

    $claims = [
        'sub'        => $user['user_id'],
        'username'   => $user['username'],
        'role'       => $user['app_role_id'],
        'company_id' => $user['company_id'],
        'tv'         => (int)($user['token_version'] ?? 0),
    ];

    RequestLogger::setActor($claims);

    Response::success([
        'access_token'  => JWT::encode($claims),
        'refresh_token' => JWT::encodeRefresh($claims),
        'token_type'    => 'Bearer',
        'expires_in'    => JWT::ACCESS_TTL,
    ], null, 200, 'Login successful');
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn = getConn();

    switch($method){
        case 'POST':
            $input = input();
            login($conn, $input);
            break;
        default :
            Response::methodNotAllowed();
    }

} catch (ApiException $e) {
    Response::error($e->errCode, $e->getMessage(), $e->httpStatus, $e->details);
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log('login exception: ' . $e->getMessage());
    Response::internalError();
}
