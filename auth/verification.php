<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// POST /api/v1/auth/verify-account  { "email", "otp" }   (AC-31)
// Mengaktifkan akun pendaftaran setelah OTP WhatsApp benar. Untuk paket berbayar, akun baru aktif
// setelah pembayaran juga dikonfirmasi (lihat helpers/account_verification.php).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/account_verification.php';
require_once __DIR__ . '/../helpers/phone.php';
require_once __DIR__ . '/../notification/notification.php';
require_once __DIR__ . '/../notification/waha_session.php';

function verifyAccount($conn, array $input): void {
    $email = trim((string)($input['email'] ?? ''));
    $otp   = trim((string)($input['otp'] ?? ''));
    if ($email === '' || $otp === '') {
        jsonError('ERR_AUTH_017', 422, 'Email dan kode verifikasi wajib diisi');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonError('ERR_AUTH_018', 422, 'Format email tidak valid');
    }

    // Brute force 6 digit: dibatasi per akun dan per IP (fixed window, lihat rate_limit.php).
    rateLimitHit($conn, 'verify:email:' . rateLimitKeyPart($email), 10, 900);
    rateLimitHit($conn, 'verify:ip:' . getUserIP(), 30, 900);

    $row = dbOne($conn, "SELECT u.user_id, u.company_id, u.phone_number, u.account_status, v.otp_hash, v.otp_expires_at, v.otp_attempts
        FROM " . CORE_SCHEMA . ".app_user u
        LEFT JOIN {app}.account_verification v ON v.user_id COLLATE utf8mb4_unicode_ci = u.user_id COLLATE utf8mb4_unicode_ci
        WHERE u.username = ? AND u.app_id = ? LIMIT 1", [$email, AGENTRA_APP_ID]);

    if (!$row || $row['account_status'] !== 'pending_verification' || empty($row['otp_hash'])) {
        jsonError('ERR_AUTH_033', 400, ACCOUNT_OTP_INVALID_MSG);
    }
    if ((int)$row['otp_attempts'] >= ACCOUNT_OTP_MAX_ATTEMPTS
        || strtotime($row['otp_expires_at']) < time()) {
        jsonError('ERR_AUTH_033', 400, ACCOUNT_OTP_INVALID_MSG);
    }

    $uid = $row['user_id'];
    if (!password_verify($otp, $row['otp_hash'])) {
        dbExec($conn, "UPDATE {app}.account_verification SET otp_attempts = otp_attempts + 1 WHERE user_id = ?", [$uid]);
        jsonError('ERR_AUTH_033', 400, ACCOUNT_OTP_INVALID_MSG);
    }

    // OTP sekali pakai: hash dihapus begitu berhasil.
    dbExec($conn, "UPDATE {app}.account_verification
        SET otp_verified_at = NOW(), otp_hash = NULL, otp_expires_at = NULL, otp_attempts = 0
        WHERE user_id = ?", [$uid]);

    promoteVerifiedAccounts($conn, $row['company_id']);

    $status = dbValue($conn, "SELECT account_status FROM " . CORE_SCHEMA . ".app_user
        WHERE user_id = ? AND app_id = ? LIMIT 1", [$uid, AGENTRA_APP_ID]);

    if ($status === 'verified') {
        jsonResponse(200, 'Akun berhasil diverifikasi. Silakan masuk.', ['account_status' => 'verified']);
    }
    // Paket berbayar: buat tagihannya, tampilkan di respons, dan kirim juga lewat WhatsApp supaya
    // instruksinya tidak hilang kalau halaman ditutup.
    $payment = accountPaymentInstructions($conn, $row['company_id'], $uid);
    $chatId  = $payment ? normalizeIdPhone($row['phone_number'] ?? '') : null;
    if ($payment && $chatId !== null) {
        register_shutdown_function(function () use ($conn, $row, $chatId, $payment) {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try {
                $text = "Pembayaran paket Agentra Anda:\n\n{$payment['bank_name']} {$payment['account_number']}\na.n. {$payment['account_name']}\n"
                    . "Nominal: Rp " . number_format($payment['amount'], 0, ',', '.') . "\nBerita transfer: {$payment['transfer_note']}\n\n"
                    . "Akun aktif setelah pembayaran kami konfirmasi.";
                $sent = sendWhatsAppText($chatId . '@c.us', $text, resolveWahaSession($conn, $row['company_id'], AGENTRA_APP_ID));
                if (empty($sent['success'])) error_log('verify-account: payment WhatsApp send failed for ' . $row['company_id']);
            } catch (\Throwable $e) {
                error_log('verify-account: ' . $e->getMessage());
            }
        });
    }
    jsonResponse(200, 'Kode benar. Akun aktif setelah pembayaran paket dikonfirmasi.', [
        'account_status' => 'pending_verification',
        'payment'        => $payment,
    ]);
}

function resendVerification($conn, array $input): void {
    $email = trim((string)($input['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonError('ERR_AUTH_018', 422, 'Format email tidak valid');
    }
    rateLimitHit($conn, 'resend:email:' . rateLimitKeyPart($email), 3, 3600);
    rateLimitHit($conn, 'resend:ip:' . getUserIP(), 10, 3600);

    // Respons sama untuk akun yang ada maupun tidak, supaya endpoint ini tidak bisa dipakai
    // untuk mengecek email terdaftar.
    $generic = 'Jika akun ini menunggu verifikasi, kode baru akan dikirim ke WhatsApp.';

    $row = dbOne($conn, "SELECT u.user_id, u.company_id, u.phone_number, v.requires_payment
        FROM " . CORE_SCHEMA . ".app_user u
        JOIN {app}.account_verification v ON v.user_id COLLATE utf8mb4_unicode_ci = u.user_id COLLATE utf8mb4_unicode_ci
        WHERE u.username = ? AND u.app_id = ?
          AND u.account_status = 'pending_verification' AND v.otp_verified_at IS NULL LIMIT 1", [$email, AGENTRA_APP_ID]);
    $chatId = $row ? normalizeIdPhone($row['phone_number'] ?? '') : null;

    if ($row && $chatId !== null) {
        $otp = accountOtpGenerate();
        accountOtpIssue($conn, $row['user_id'], $row['company_id'], (bool)$row['requires_payment'], $otp);
        register_shutdown_function(function () use ($conn, $row, $chatId, $otp) {
            if (devDefaultOtp() !== null) return; // dev: OTP default, tidak ada yang dikirim
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try {
                $session = resolveWahaSession($conn, $row['company_id'], AGENTRA_APP_ID);
                $sent = sendWhatsAppText($chatId . '@c.us', "Kode verifikasi akun Agentra Anda: *{$otp}*\n\nKode berlaku " . ACCOUNT_OTP_TTL_MINUTES . " menit.", $session);
                if (empty($sent['success'])) error_log('resend-verification: WhatsApp send failed for ' . $row['user_id']);
            } catch (\Throwable $e) {
                error_log('resend-verification: ' . $e->getMessage());
            }
        });
    }
    jsonResponse(200, $generic);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();
    if ($method !== 'POST') Response::methodNotAllowed();
    $input = input();
    if ($action === 'verify-account')       verifyAccount($conn, $input);
    if ($action === 'resend-verification')  resendVerification($conn, $input);
    jsonError('ERR_COMMON_002', 404, 'Rute tidak ditemukan');
} catch (ApiException $e) {
    throw $e;
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log('auth verification: ' . $e->getMessage());
    Response::internalError();
}
