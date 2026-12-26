<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/phone.php';
require_once __DIR__ . '/../helpers/password.php';
require_once __DIR__ . '/../helpers/account_verification.php';
require_once __DIR__ . '/../notification/notification.php';
require_once __DIR__ . '/../notification/waha_session.php';

// The Agentra app_id is a fixed constant — defined in config.php as AGENTRA_APP_ID.
// Self-registration always targets THIS app.
// New self-registered accounts always get DEFAULT_REGISTER_ROLE (config.php / .env).
// Privilege escalation (admin/owner) must go through an authenticated admin path.

function createNewCompany($conn, $input){
    // AC-07: stops bulk sign-up of companies from one address.
    require_once __DIR__ . '/../helpers/rate_limit.php';
    rateLimitHit($conn, 'register:ip:' . getUserIP(), 10, 3600);

    $requiredFields = ['name', 'email', 'password', 'phone', 'business_name', 'plan'];
    foreach ($requiredFields as $field) {
        if (empty($input[$field])) {
            jsonError('ERR_COMMON_001', 422, "Field {$field} wajib diisi", ['fields' => [$field => 'wajib diisi']]);
        }
    }

    // Setiap field teks harus string (AC-31). Array atau angka dari JSON membuat trim() melempar
    // TypeError, dan klien mendapat 500 alih-alih 422.
    foreach (['name', 'email', 'password', 'password_confirmation', 'phone', 'business_name', 'city', 'plan'] as $field) {
        if (isset($input[$field]) && !is_string($input[$field])) {
            Response::validationError([$field => "{$field} harus berupa teks"]);
        }
    }

    // Validate raw values BEFORE escaping — cleanInput mutates the value
    // (injecting backslashes) and would corrupt the email format check.
    $name                 = trim($input['name']                  ?? '');
    $email                = trim($input['email']                 ?? '');
    $password             = $input['password']                    ?? '';
    $passwordConfirmation = $input['password_confirmation']       ?? '';
    $phone                = trim($input['phone']                 ?? '');
    // AC-11: store the phone as 62xxxxxxxxxx so the reset-password WhatsApp chatId is valid.
    $phoneNormalized      = normalizeIdPhone($phone);
    if ($phoneNormalized === null) {
        jsonError('ERR_AUTH_019', 400, 'Nomor telepon tidak valid');
    }
    $phone                = $phoneNormalized;
    $businessName         = trim($input['business_name']         ?? '');
    // city is optional at signup (it can be filled in later from settings).
    $city                 = trim($input['city']                  ?? '');
    $plan                 = trim($input['plan']                  ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonError('ERR_AUTH_020', 400, 'Format email tidak valid');
    }

    if (strlen($password) < 8) {
        jsonError('ERR_AUTH_021', 400, 'Password minimal 8 karakter');
    }

    // Reject passwords that contain the email localpart — trivial diversity guard.
    if (passwordContainsEmailLocalpart($password, $email)) {
        jsonError('ERR_AUTH_022', 400, 'Password tidak boleh memuat bagian email Anda');
    }

    if ($password !== $passwordConfirmation) {
        jsonError('ERR_AUTH_023', 400, 'Konfirmasi password tidak cocok');
    }

    // Escape now that validation is complete.
    $nameEsc         = mysqli_real_escape_string($conn, $name);
    $emailEsc        = mysqli_real_escape_string($conn, $email);
    $phoneEsc        = mysqli_real_escape_string($conn, $phone);
    $appId           = AGENTRA_APP_ID; // server-controlled, not client-controlled
    $appRoleId       = DEFAULT_REGISTER_ROLE; // server-controlled, not client-controlled
    $businessNameEsc = mysqli_real_escape_string($conn, $businessName);
    $cityEsc         = mysqli_real_escape_string($conn, $city);
    $planEsc         = mysqli_real_escape_string($conn, $plan);

    // verify plan exists
    $serviceResult = mysqli_query($conn, "SELECT service_id, service_price FROM " . CORE_SCHEMA . ".app_services WHERE service_id = '$planEsc' AND app_id = '$appId' AND is_active = 1 LIMIT 1");
    if (!$serviceResult || mysqli_num_rows($serviceResult) === 0) {
        jsonError('ERR_AUTH_024', 404, 'Paket tidak ditemukan');
    }

    $service = mysqli_fetch_assoc($serviceResult);
    $serviceId = $service['service_id'];
    // Starter (free) is active for good. A paid plan starts unpaid — no trial — and the account runs on
    // Starter limits until the checkout payment is confirmed (see helpers/subscription.php).
    $isFree = (int)$service['service_price'] <= 0;

    // check duplicate company
    $dupCompany = mysqli_query($conn, "SELECT company_id FROM " . CORE_SCHEMA . ".app_company WHERE app_id = '$appId' AND company_name = '$businessNameEsc' LIMIT 1");
    if ($dupCompany && mysqli_num_rows($dupCompany) > 0) {
        jsonError('ERR_AUTH_010', 409, 'Pendaftaran tidak dapat diproses. Jika sudah punya akun, silakan masuk atau hubungi tim kami.');
    }

    // check duplicate user
    $dupUser = mysqli_query($conn, "SELECT user_id FROM " . CORE_SCHEMA . ".app_user WHERE app_id = '$appId' AND (username = '$emailEsc' OR phone_number = '$phoneEsc') LIMIT 1");
    if ($dupUser && mysqli_num_rows($dupUser) > 0) {
        jsonError('ERR_AUTH_010', 409, 'Pendaftaran tidak dapat diproses. Jika sudah punya akun, silakan masuk atau hubungi tim kami.');
    }

    $companyId      = generateUUID();
    $subscriptionId = generateUUID();
    $userId         = generateUUID();
    $today          = date('Y-m-d');
    $periodEnd      = $isFree ? date('Y-m-d', strtotime('+100 years')) : $today;
    $periodEndDt    = $periodEnd . ' 23:59:59';
    $paymentStatus  = $isFree ? 'paid' : 'unpaid';
    // Use PASSWORD_DEFAULT so PHP can upgrade to Argon2 without code changes,
    // and password_needs_rehash() can re-hash on next login.
    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

    // Three dependent INSERTs — wrap in a transaction so a partial failure
    // (e.g. subscription insert fails after company insert) doesn't leave
    // orphaned rows that would block a clean retry.
    mysqli_begin_transaction($conn);
    try {
        if (DEFAULT_REGISTER_ROLE === '') throw new Exception('DEFAULT_REGISTER_ROLE is not configured');

        $okCompany = mysqli_query($conn, "INSERT INTO " . CORE_SCHEMA . ".app_company
            (company_id, company_name, city, app_id, status, expired_at)
            VALUES ('$companyId', '$businessNameEsc', '$cityEsc', '$appId', 'active', '$periodEndDt')");
        if (!$okCompany) throw new Exception('company insert failed');

        $okSub = mysqli_query($conn, "INSERT INTO " . CORE_SCHEMA . ".app_subscription
            (subscription_id, app_company_id, app_id, service_id, start_date, next_billing_date, billing_cycle, subscription_status, payment_status)
            VALUES ('$subscriptionId', '$companyId', '$appId', '$serviceId', '$today', '$periodEnd', 'monthly', 'active', '$paymentStatus')");
        if (!$okSub) throw new Exception('subscription insert failed');

        $okUser = mysqli_query($conn, "INSERT INTO " . CORE_SCHEMA . ".app_user
            (user_id, username, first_name, email, password, phone_number, account_status, app_id, app_role_id, company_id)
            VALUES ('$userId', '$emailEsc', '$nameEsc', '$emailEsc', '$hashedPassword', '$phoneEsc', 'pending_verification', '$appId', '$appRoleId', '$companyId')");
        if (!$okUser) throw new Exception('user insert failed');

        mysqli_commit($conn);
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        RequestLogger::setException($e);
        error_log('register failed: ' . $e->getMessage() . ' / ' . mysqli_error($conn));
        Response::internalError();
    }

    // OTP WhatsApp untuk verifikasi kepemilikan nomor (AC-31). Dikirim setelah respons, supaya
    // waktu balas tidak bergantung pada WAHA. Kalau gagal, pengguna bisa minta ulang lewat resend-verification.
    $otp = accountOtpGenerate();
    try {
        accountOtpIssue($conn, $userId, $companyId, !$isFree, $otp);
        register_shutdown_function(function () use ($conn, $companyId, $phone, $otp) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                $session = resolveWahaSession($conn, $companyId, null);
                $sent = sendWhatsAppText($phone . '@c.us', "Kode verifikasi akun Agentra Anda: *{$otp}*\n\nKode berlaku " . ACCOUNT_OTP_TTL_MINUTES . " menit. Jangan bagikan kode ini kepada siapa pun.", $session);
                if (empty($sent['success'])) error_log('register: OTP WhatsApp send failed for ' . $companyId);
            } catch (\Throwable $e) {
                error_log('register: OTP WhatsApp exception: ' . $e->getMessage());
            }
        });
    } catch (\Throwable $e) {
        error_log('register: OTP issue failed: ' . $e->getMessage());
    }

    jsonResponse(201, 'Akun berhasil dibuat. Masukkan kode verifikasi yang dikirim ke WhatsApp Anda untuk mengaktifkan akun.' . ($isFree ? '' : ' Paket berbayar aktif setelah pembayaran dikonfirmasi.'), [
        'name'                 => $name,
        'email'                => $email,
        'plan'                 => $plan,
        'account_status'       => 'pending_verification',
        'verification_required' => true,
        'payment_required'     => !$isFree,
    ]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn = getConn();

    switch($method){
        case 'POST':
            $input = input();
            createNewCompany($conn, $input);
            break;
        default : 
            jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
            break;
    }

} catch (\Throwable $e){
    RequestLogger::setException($e);
    error_log('register exception: ' . $e->getMessage());
    Response::internalError();
}
