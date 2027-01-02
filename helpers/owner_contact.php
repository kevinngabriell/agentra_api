<?php
// Nomor WhatsApp penerima ringkasan perusahaan = nomor profil owner (app_user.phone_number).
// Nomor itu sudah terverifikasi OTP saat daftar, jadi tidak perlu disimpan lagi di notification_settings.
//
// Owner = user perusahaan dengan peran 'owner' (atau 'user', peran pendaftar mandiri, lihat access.php).
// Kalau ada lebih dari satu, yang pertama dibuat yang dipakai.

require_once __DIR__ . '/db.php';

/** Nomor HP owner perusahaan dalam bentuk 62xxxxxxxxxx, atau null kalau tidak ada. */
function companyOwnerPhone($conn, string $company_id): ?string {
    $row = dbOne($conn, "SELECT u.phone_number FROM " . CORE_SCHEMA . ".app_user u
        JOIN " . CORE_SCHEMA . ".app_role r ON r.app_role_id = u.app_role_id AND r.app_id = ?
        WHERE u.company_id = ? AND u.app_id = ? AND LOWER(TRIM(r.role_name)) IN ('owner', 'user')
          AND u.account_status = 'active' AND u.phone_number IS NOT NULL AND u.phone_number <> ''
        ORDER BY (LOWER(TRIM(r.role_name)) = 'owner') DESC, u.created_at ASC
        LIMIT 1", [AGENTRA_APP_ID, $company_id, AGENTRA_APP_ID]);
    return $row['phone_number'] ?? null;
}
