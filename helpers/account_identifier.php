<?php
require_once __DIR__ . '/phone.php';

/**
 * Pengenal akun untuk lupa password: email (kolom username) atau nomor WhatsApp (kolom phone_number).
 * Mengembalikan kolom dan nilai yang dicocokkan di app_user, atau null kalau formatnya tidak valid.
 * Nama kolomnya selalu dari dua nilai tetap di sini, jadi aman dipakai di SQL.
 */
function accountIdentifier(string $raw): ?array {
    $raw = trim($raw);
    if ($raw === '') return null;
    if (str_contains($raw, '@')) {
        return filter_var($raw, FILTER_VALIDATE_EMAIL) ? ['column' => 'username', 'value' => $raw] : null;
    }
    $phone = normalizeIdPhone($raw); // 62xxxxxxxxxx, sama dengan format phone_number saat daftar
    return $phone === null ? null : ['column' => 'phone_number', 'value' => $phone];
}
