<?php
// Aturan password yang dipakai bersama oleh register dan ganti password (AC-26).
// Password TIDAK di-trim: spasi di awal atau akhir adalah bagian dari password. Hash selalu
// PASSWORD_DEFAULT supaya PHP bisa menaikkan algoritma tanpa perubahan kode.

const PASSWORD_MIN_LENGTH = 8;

/** True kalau password memuat localpart email (bagian sebelum @), tanpa membedakan huruf besar-kecil. */
function passwordContainsEmailLocalpart(string $password, string $email): bool {
    $localpart = strtolower(explode('@', $email)[0] ?? '');
    return $localpart !== '' && stripos($password, $localpart) !== false;
}
