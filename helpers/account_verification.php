<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/subscription.php';
// Verifikasi akun pendaftaran (AC-31).
//
// Akun baru: app_user.account_status = 'pending_verification'. Akun jadi 'verified' hanya ketika:
//   - OTP WhatsApp berhasil diverifikasi, DAN
//   - untuk paket berbayar, pembayaran sudah aktif (activated_at terisi oleh konfirmasi transfer manual,
//     subscription/confirm-payment.php).
// Paket gratis (Starter) hanya butuh OTP. Urutan OTP dan pembayaran bebas: promoteVerifiedAccounts()
// dipanggil dari verify-account (sisi OTP) dan dari confirm-payment.php (sisi bayar).

const ACCOUNT_OTP_TTL_MINUTES   = 10;
const ACCOUNT_OTP_MAX_ATTEMPTS  = 5;
/** Pesan generik untuk semua kegagalan verifikasi, supaya tidak membocorkan keberadaan akun. */
const ACCOUNT_OTP_INVALID_MSG   = 'Kode verifikasi tidak valid atau sudah kedaluwarsa.';

/**
 * Dev/staging saja: OTP_DEFAULT_CODE (tepat 6 digit di .env) menjadi kode untuk semua OTP akun baru dan
 * WhatsApp tidak dikirim. Sama dengan Aluria (helpers/otp.php). Selalu nonaktif di production, walaupun
 * variabelnya masih ada di .env.
 */
function devDefaultOtp(): ?string {
    static $code = false;
    if ($code === false) {
        if (APP_ENV === 'production') {
            $code = null;
        } else {
            $raw  = trim((string)($_ENV['OTP_DEFAULT_CODE'] ?? getenv('OTP_DEFAULT_CODE') ?: ''));
            $code = preg_match('/^[0-9]{6}$/', $raw) ? $raw : null;
        }
    }
    return $code;
}

function accountOtpGenerate(): string {
    return devDefaultOtp() ?? str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

/** Menyimpan OTP baru (bcrypt) dan mereset percobaan. Mengganti OTP lama. */
function accountOtpIssue($conn, string $userId, string $companyId, bool $requiresPayment, string $otp): void {
    $ttl = ACCOUNT_OTP_TTL_MINUTES;
    dbExec($conn, "INSERT INTO {app}.account_verification
        (user_id, company_id, requires_payment, otp_hash, otp_expires_at, otp_attempts, otp_verified_at)
        VALUES (?, ?, ?, ?, NOW() + INTERVAL $ttl MINUTE, 0, NULL)
        ON DUPLICATE KEY UPDATE company_id = VALUES(company_id), requires_payment = VALUES(requires_payment),
            otp_hash = VALUES(otp_hash), otp_expires_at = VALUES(otp_expires_at),
            otp_attempts = 0, otp_verified_at = NULL",
        [$userId, $companyId, $requiresPayment, password_hash($otp, PASSWORD_DEFAULT)]);
}

/** Naikkan akun ke 'verified' jika OTP sudah benar DAN (kalau berbayar) pembayaran sudah aktif. */
function promoteVerifiedAccounts($conn, string $companyId): int {
    $rows = dbAll($conn, "SELECT user_id, requires_payment FROM {app}.account_verification
        WHERE company_id = ? AND otp_verified_at IS NOT NULL", [$companyId]);

    $paid = null; // dihitung sekali, hanya jika ada akun berbayar yang menunggu
    $promoted = 0;
    foreach ($rows as $row) {
        if ((int)$row['requires_payment'] === 1) {
            if ($paid === null) {
                $paid = dbOne($conn, "SELECT 1 FROM {app}.subscription_payment
                    WHERE company_id = ? AND activated_at IS NOT NULL LIMIT 1", [$companyId]) !== null;
            }
            if (!$paid) continue;
        }
        $promoted += dbExec($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET account_status = 'verified', updated_by = 'system-verification'
            WHERE user_id = ? AND app_id = ? AND account_status = 'pending_verification'", [$row['user_id'], AGENTRA_APP_ID]);
    }
    return $promoted;
}

/**
 * Tagihan untuk akun paket berbayar yang baru lolos OTP. Akun pending belum bisa login, jadi tidak bisa
 * memanggil subscription/checkout sendiri: tanpa ini pembayarannya tidak pernah ada dan akun tidak pernah aktif.
 * Memakai tagihan pending yang masih berlaku kalau ada. Null kalau rekening tujuan atau paket tidak tersedia.
 */
function accountPaymentInstructions($conn, string $companyId, string $userId): ?array {
    $bank = billingBankAccount($conn);
    if ($bank === null) return null;

    $service = dbOne($conn, "SELECT svc.service_id, svc.service_price, svc.billing_cycle
        FROM " . CORE_SCHEMA . ".app_subscription s
        JOIN " . CORE_SCHEMA . ".app_services svc ON svc.service_id = s.service_id
        WHERE s.app_company_id = ? AND s.app_id = ? AND s.subscription_status = 'active'
        ORDER BY s.created_at DESC LIMIT 1", [$companyId, AGENTRA_APP_ID]);
    if (!$service || (int)$service['service_price'] <= 0 || !in_array($service['billing_cycle'], ['monthly', 'yearly'], true)) return null;

    dbExec($conn, "UPDATE {app}.subscription_payment SET status = 'expired'
        WHERE company_id = ? AND status = 'pending' AND expires_at IS NOT NULL AND expires_at < NOW()", [$companyId]);
    $find = fn() => dbOne($conn, "SELECT order_id, amount FROM {app}.subscription_payment
        WHERE company_id = ? AND status = 'pending' LIMIT 1", [$companyId]);

    $payment = $find();
    if (!$payment) {
        $payment = ['order_id' => 'AGT-SUB-' . strtoupper(bin2hex(random_bytes(6))), 'amount' => (int)$service['service_price']];
        $now = date('Y-m-d H:i:s');
        try {
            dbExec($conn, "INSERT INTO {app}.subscription_payment
                (id, company_id, service_id, order_id, amount, billing_cycle, status, expires_at, created_by, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?)",
                ['spy_' . bin2hex(random_bytes(8)), $companyId, $service['service_id'], $payment['order_id'], $payment['amount'],
                 $service['billing_cycle'], date('Y-m-d H:i:s', time() + SUBSCRIPTION_PAYMENT_EXPIRES_IN_HOURS * 3600), $userId, $now, $now]);
        } catch (\mysqli_sql_exception $e) {
            if ($e->getCode() !== 1062) throw $e; // request paralel sudah membuat tagihannya
            $payment = $find();
            if (!$payment) return null;
        }
    }
    return bankTransferInstructions($bank, $payment['order_id'], (int)$payment['amount']);
}
