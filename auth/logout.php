<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/auth_session.php';

// POST /api/v1/auth/logout  { "refresh_token" }
// Mencabut sesi ini saja (FI-02); perangkat lain tetap masuk. Refresh token diterima supaya logout tetap
// bekerja setelah access token kedaluwarsa. Tanpa body, sesi diambil dari access token.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
}

$input        = input();
$refreshToken = is_string($input['refresh_token'] ?? null) ? trim($input['refresh_token']) : '';

if ($refreshToken !== '') {
    try {
        $authUser = JWT::decode($refreshToken, allowRefresh: true);
    } catch (\Throwable $e) {
        Response::unauthorized('Invalid or expired refresh token');
    }
    [$sid] = sessionIdentity($authUser, $refreshToken);
} else {
    $authUser = requireAuth();
    $sid      = (string)($authUser['sid'] ?? '');
}

if ($sid !== '') {
    // Token lama belum punya baris sesi: buat dulu supaya tidak bisa ditukar lagi.
    if (str_starts_with($sid, 'legacy_')) {
        dbExec($conn, "INSERT IGNORE INTO {app}.user_session (session_id, user_id, current_jti, expires_at)
            VALUES (?, ?, 'legacy', NOW() + INTERVAL ? SECOND)", [$sid, (string)($authUser['sub'] ?? ''), JWT::REFRESH_TTL]);
    }
    sessionRevoke($conn, $sid, 'logout');
}

jsonResponse(200, 'Berhasil keluar');
