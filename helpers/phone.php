<?php
// Normalisasi nomor telepon Indonesia ke bentuk "62xxxxxxxxxx" (tanpa +, tanpa spasi).
// Dipakai saat register, update profil, dan membentuk chatId WhatsApp (AC-11).
// Mengembalikan null jika nomor tidak valid sebagai nomor seluler Indonesia.
function normalizeIdPhone(string $number): ?string {
    $digits = preg_replace('/\D/', '', $number);
    if ($digits === '') return null;

    if (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    } elseif (!str_starts_with($digits, '62')) {
        $digits = '62' . $digits;
    }

    // Nomor seluler Indonesia: 62 + 8xxxxxxxx (9–12 digit setelah 62). Tolak yang lain.
    if (!preg_match('/^628\d{8,11}$/', $digits)) {
        return null;
    }

    return $digits;
}
