<?php
// [NEW v1.1] Shared helpers for renewal WhatsApp messaging.
// [v2.4.0] Template final untuk nasabah (disetujui pemilik produk) dan fungsi pembentuk nilai placeholder baru.
// Semua fungsi di file ini murni (tanpa DB) supaya bisa diuji tanpa database.

const RENEWAL_PREMIUM_PENDING = 'akan kami informasikan';

const DEFAULT_RENEWAL_WA_TEMPLATE =
    "Yth. Bapak/Ibu {customer_name},\n\n" .
    "Dari {company_name}, kami mengingatkan bahwa polis Anda akan berakhir pada {coverage_end} ({days_until_expiry} hari lagi).\n\n" .
    "Detail polis:\n" .
    "• No. polis: {policy_number}\n" .
    "• Objek: {insured_object}\n" .
    "• Estimasi premi perpanjangan: {renewal_premium}\n\n" .
    "Agar perlindungan tidak terputus, mohon konfirmasi kepada kami jika Bapak/Ibu berkenan melanjutkan perpanjangan.\n\n" .
    "Pembayaran hanya kami terima melalui rekening resmi {company_name}. Kami tidak pernah meminta pembayaran ke nomor pribadi.\n\n" .
    "Jika Anda merasa pesan ini tidak ditujukan untuk Anda, silakan abaikan. Untuk berhenti menerima pengingat, balas \"STOP\".\n\n" .
    "Terima kasih.";

// Fills {placeholder} tokens in a message template from a policy/customer row.
// Expected keys in $row: customer_name, policy_number, product_type, insurer_name, coverage_end, days_until_expiry.
// Optional keys (v2.4.0): company_name, insured_object, renewal_premium (int|null). Missing values fall back safely.
function renderRenewalMessage(string $template, array $row): string {
    $daysLeft = isset($row['days_until_expiry']) ? (string)(int)$row['days_until_expiry'] : '-';
    // Guard against strtotime(false) returning "01/01/1970" for null / malformed / "0000-00-00" dates.
    $coverageEnd = '-';
    if (!empty($row['coverage_end']) && $row['coverage_end'] !== '0000-00-00') {
        $ts = strtotime($row['coverage_end']);
        if ($ts !== false) $coverageEnd = date('d/m/Y', $ts);
    }

    // Sanitize fields that flow into outbound WhatsApp messages — strip URLs
    // so a malicious customer_name can't turn the reminder into a phishing relay.
    $sanitize = static function ($v) {
        if (!is_string($v)) return '-';
        return preg_replace('#https?://\S+#i', '[link]', $v);
    };

    $replacements = [
        '{customer_name}'      => $sanitize($row['customer_name']      ?? '-'),
        '{policy_number}'      => $sanitize($row['policy_number']      ?? '-'),
        '{product_type}'       => $sanitize($row['product_type']       ?? '-'),
        '{insurer_name}'       => $sanitize($row['insurer_name']       ?? '-'),
        '{coverage_end}'       => $coverageEnd,
        '{days_until_expiry}'  => $daysLeft,
        '{company_name}'       => renewalCompanyName($row['company_name'] ?? null),
        '{insured_object}'     => renewalClean($row['insured_object'] ?? null, 120),
        // Null -> "akan kami informasikan". Premi polis lama tidak pernah dipakai di sini.
        '{renewal_premium}'    => renewalPremiumText($row['renewal_premium'] ?? null),
    ];

    return strtr($template, $replacements);
}

/** Nama perusahaan untuk pesan: URL dibersihkan, maksimal 80 karakter. */
function renewalCompanyName(mixed $name): string {
    return renewalClean($name, 80);
}

/**
 * Objek pertanggungan untuk pesan.
 *   motor : plat + merek/tipe, mis. "B 1234 XYZ (Toyota Avanza)"
 *   fire  : nama produk + wilayah singkat (kelurahan/kecamatan/kota), mis. "Asuransi Kebakaran, Menteng, Jakarta Pusat"
 *   lain  : nama produk
 * $risk berisi plate_number, vehicle_make, vehicle_model. $location berisi risk_village, risk_district, risk_city.
 */
function renewalInsuredObjectText(?string $group, array $risk, array $location, string $productName): string {
    if ($group === 'motor') {
        $plate = strtoupper(trim((string)($risk['plate_number'] ?? '')));
        $model = trim(implode(' ', array_filter([
            trim((string)($risk['vehicle_make'] ?? '')),
            trim((string)($risk['vehicle_model'] ?? '')),
        ])));
        if ($plate === '' && $model === '') return renewalClean($productName, 120);
        $text = $plate !== '' && $model !== '' ? "$plate ($model)" : $plate . $model;
        return renewalClean($text, 120);
    }

    if ($group === 'fire') {
        $where = implode(', ', array_filter(array_map(
            static fn($v) => trim((string)$v),
            [$location['risk_village'] ?? '', $location['risk_district'] ?? '', $location['risk_city'] ?? ''],
        )));
        $product = renewalClean($productName, 80);
        return renewalClean($where === '' ? $product : "$product, $where", 120);
    }

    return renewalClean($productName, 120);
}

/** Nominal premi perpanjangan untuk pesan, format "Rp 1.234.567". Null atau nol -> kalimat "akan kami informasikan". */
function renewalPremiumText(?int $premium): string {
    if ($premium === null || $premium <= 0) return RENEWAL_PREMIUM_PENDING;
    return 'Rp ' . number_format($premium, 0, ',', '.');
}

/** Teks bebas dari data: bukan string -> '-'; URL dibersihkan; dipangkas ke $max karakter. */
function renewalClean(mixed $value, int $max): string {
    if (!is_string($value) || trim($value) === '') return '-';
    $clean = preg_replace('#https?://\S+#i', '[link]', trim($value));
    return mb_substr($clean, 0, $max);
}

// Normalizes a local Indonesian WA number (08xx, +62, 62) to WAHA's chatId format (62xxxx@c.us).
// Returns null if the normalized number isn't a plausible Indonesian mobile number.
function toWaChatId(string $number): ?string {
    $digits = preg_replace('/\D/', '', $number);
    if ($digits === '') return null;

    if (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    } elseif (!str_starts_with($digits, '62')) {
        $digits = '62' . $digits;
    }

    // Indonesian mobile numbers are 9–15 digits after the 62 country code,
    // and the subscriber number starts with 8 (e.g. 8xx). Reject obvious junk.
    if (!preg_match('/^62\d{9,15}$/', $digits)) {
        return null;
    }
    if ($digits[2] !== '8') {
        return null;
    }

    return $digits . '@c.us';
}
