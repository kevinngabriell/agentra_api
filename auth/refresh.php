<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';

function refreshToken($conn, $input) {
    $refreshToken = trim($input['refresh_token'] ?? '');

    if (!$refreshToken) {
        jsonError('ERR_AUTH_031', 422, 'refresh_token wajib diisi');
    }

    try {
        $payload = JWT::decode($refreshToken, allowRefresh: true);
    } catch (\Throwable $e) {
        Response::unauthorized('Invalid or expired refresh token');
    }

    $userId = mysqli_real_escape_string($conn, $payload['sub'] ?? '');

    // Include company_id in the lookup so the refreshed access token keeps
    // the same claims as the original login token. Previously this dropped
    // company_id, which broke every company-scoped query after one refresh.
    // Filter by app_id: app_user is shared with other Movira apps (AC-10).
    $result = mysqli_query($conn, "SELECT user_id, username, app_role_id, company_id, account_status, token_version
        FROM " . CORE_SCHEMA . ".app_user
        WHERE user_id = '$userId' AND app_id = '" . AGENTRA_APP_ID . "'
        LIMIT 1");

    if (!$result || mysqli_num_rows($result) === 0) {
        jsonError('ERR_AUTH_032', 401, 'User tidak ditemukan');
    }

    $user = mysqli_fetch_assoc($result);

    if (!accountIsActive($user['account_status'] ?? null)) { // AC-47
        throw ApiException::from('ERR_AUTH_003');
    }

    // Password reset / change / disable bumps token_version: every refresh token issued before
    // that point is dead (AC-08). Tokens without a `tv` claim count as version 0.
    if ((int)($payload['tv'] ?? 0) !== (int)$user['token_version']) {
        throw ApiException::from('ERR_AUTH_004');
    }

    $claims = [
        'sub'        => $user['user_id'],
        'username'   => $user['username'],
        'role'       => $user['app_role_id'],
        'company_id' => $user['company_id'],
        'tv'         => (int)$user['token_version'],
    ];

    jsonResponse(200, 'Token refreshed successfully', [
        'access_token'  => JWT::encode($claims),
        'refresh_token' => JWT::encodeRefresh($claims),
        'token_type'    => 'Bearer',
        'expires_in'    => JWT::ACCESS_TTL,
    ]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    switch ($method) {
        case 'POST':
            $input = input();
            refreshToken($conn, $input);
            break;
        default:
            jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
            break;
    }
} catch (ApiException $e) {
    // AC-32: ERR_AUTH_003 (akun nonaktif) harus 403 dengan pesan yang benar, bukan 500.
    Response::error($e->errCode, $e->getMessage(), $e->httpStatus, $e->details);
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log('refresh exception: ' . $e->getMessage());
    Response::internalError();
}
