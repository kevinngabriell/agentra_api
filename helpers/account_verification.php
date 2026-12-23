<?php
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

function accountOtpGenerate(): string {
    return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

/** Menyimpan OTP baru (bcrypt) dan mereset percobaan. Mengganti OTP lama. */
function accountOtpIssue($conn, string $userId, string $companyId, bool $requiresPayment, string $otp): void {
    $uid  = mysqli_real_escape_string($conn, $userId);
    $cid  = mysqli_real_escape_string($conn, $companyId);
    $hash = mysqli_real_escape_string($conn, password_hash($otp, PASSWORD_DEFAULT));
    $rp   = $requiresPayment ? 1 : 0;
    $ttl  = ACCOUNT_OTP_TTL_MINUTES;
    $ok = mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".account_verification
        (user_id, company_id, requires_payment, otp_hash, otp_expires_at, otp_attempts, otp_verified_at)
        VALUES ('$uid', '$cid', $rp, '$hash', NOW() + INTERVAL $ttl MINUTE, 0, NULL)
        ON DUPLICATE KEY UPDATE company_id = VALUES(company_id), requires_payment = VALUES(requires_payment),
            otp_hash = VALUES(otp_hash), otp_expires_at = VALUES(otp_expires_at),
            otp_attempts = 0, otp_verified_at = NULL");
    if (!$ok) throw new RuntimeException('accountOtpIssue: ' . mysqli_error($conn));
}

/** Naikkan akun ke 'verified' jika OTP sudah benar DAN (kalau berbayar) pembayaran sudah aktif. */
function promoteVerifiedAccounts($conn, string $companyId): int {
    $cid = mysqli_real_escape_string($conn, $companyId);
    $res = mysqli_query($conn, "SELECT user_id, requires_payment FROM " . APP_SCHEMA . ".account_verification
        WHERE company_id = '$cid' AND otp_verified_at IS NOT NULL");
    if (!$res) throw new RuntimeException('promoteVerifiedAccounts: ' . mysqli_error($conn));

    $paid = null; // dihitung sekali, hanya jika ada akun berbayar yang menunggu
    $promoted = 0;
    while ($row = mysqli_fetch_assoc($res)) {
        if ((int)$row['requires_payment'] === 1) {
            if ($paid === null) {
                $p = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".subscription_payment
                    WHERE company_id = '$cid' AND activated_at IS NOT NULL LIMIT 1");
                $paid = $p && mysqli_num_rows($p) > 0;
            }
            if (!$paid) continue;
        }
        $uid = mysqli_real_escape_string($conn, $row['user_id']);
        $ok = mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET account_status = 'verified', updated_by = 'system-verification'
            WHERE user_id = '$uid' AND app_id = '" . AGENTRA_APP_ID . "' AND account_status = 'pending_verification'");
        if (!$ok) throw new RuntimeException('promoteVerifiedAccounts update: ' . mysqli_error($conn));
        $promoted += mysqli_affected_rows($conn);
    }
    return $promoted;
}
