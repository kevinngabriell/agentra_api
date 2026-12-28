<?php
// [v2.4.0] Uji unit untuk render pesan pengingat perpanjangan ke nasabah. Tanpa database.
// Jalankan: php scripts/test-renewal-customer-message.php   (exit 0 = semua lulus, 1 = ada yang gagal)

require_once __DIR__ . '/../helpers/renewal_message.php';

$failures = 0;
$passes   = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $passes;
    if ($ok) { $passes++; return; }
    $failures++;
    fwrite(STDOUT, "FAIL: $name" . ($detail !== '' ? "\n  $detail" : '') . "\n");
}

$baseRow = [
    'customer_name'     => 'Budi Santoso',
    'company_name'      => 'PT Contoh Asuransi',
    'policy_number'     => 'POL-2026-0001',
    'product_type'      => 'Kendaraan',
    'insurer_name'      => 'Insurer A',
    'coverage_end'      => '2027-01-20',
    'days_until_expiry' => 23,
    'insured_object'    => 'B 1234 XYZ (Toyota Avanza)',
    'renewal_premium'   => 1234567,
];

// 1. Template final terisi lengkap dengan penawaran aktif.
$msg = renderRenewalMessage(DEFAULT_RENEWAL_WA_TEMPLATE, $baseRow);
check('nama nasabah terisi', str_contains($msg, 'Yth. Bapak/Ibu Budi Santoso,'));
check('nama perusahaan terisi di dua tempat', substr_count($msg, 'PT Contoh Asuransi') === 2, 'hitung: ' . substr_count($msg, 'PT Contoh Asuransi'));
check('tanggal berakhir dalam format d/m/Y', str_contains($msg, 'pada 20/01/2027 (23 hari lagi)'));
check('nomor polis terisi', str_contains($msg, 'No. polis: POL-2026-0001'));
check('objek terisi', str_contains($msg, 'Objek: B 1234 XYZ (Toyota Avanza)'));
check('premi penawaran terformat', str_contains($msg, 'Estimasi premi perpanjangan: Rp 1.234.567'));
check('tidak ada placeholder yang tersisa', !preg_match('/\{[a-z_]+\}/', $msg), 'sisa: ' . (preg_match('/\{[a-z_]+\}/', $msg, $m) ? $m[0] : ''));
check('kalimat rekening resmi ada', str_contains($msg, 'Pembayaran hanya kami terima melalui rekening resmi PT Contoh Asuransi'));
check('kalimat STOP ada', str_contains($msg, 'balas "STOP"'));

// 2. Tanpa penawaran aktif: premi polis lama tidak dipakai, diganti kalimat fallback.
$noOffer = $baseRow;
$noOffer['renewal_premium'] = null;
$noOffer['premium_amount']  = 999999; // premi polis lama, tidak boleh muncul
$msg = renderRenewalMessage(DEFAULT_RENEWAL_WA_TEMPLATE, $noOffer);
check('fallback "akan kami informasikan" saat belum ada penawaran', str_contains($msg, 'Estimasi premi perpanjangan: akan kami informasikan'));
check('premi polis lama tidak pernah dipakai', !str_contains($msg, '999') && !str_contains($msg, 'Rp 999.999'));

// 3. URL di data bebas dibersihkan, termasuk nama perusahaan dan objek.
$evil = $baseRow;
$evil['company_name']   = 'PT Aman https://phish.example/login';
$evil['insured_object'] = 'B 1 A https://phish.example';
$evil['customer_name']  = 'Budi http://x.example';
$msg = renderRenewalMessage(DEFAULT_RENEWAL_WA_TEMPLATE, $evil);
check('URL di nama perusahaan dibersihkan', str_contains($msg, 'PT Aman [link]') && !str_contains($msg, 'phish.example'));
check('URL di objek dibersihkan', str_contains($msg, 'Objek: B 1 A [link]'));
check('URL di nama nasabah dibersihkan', !str_contains($msg, 'x.example'));

// 4. Nama perusahaan dibatasi 80 karakter.
check('nama perusahaan maksimal 80 karakter', renewalCompanyName(str_repeat('A', 200)) === str_repeat('A', 80));
check('nama perusahaan kosong jadi "-"', renewalCompanyName('   ') === '-');
check('nama perusahaan bukan string jadi "-"', renewalCompanyName(null) === '-');

// 5. Format premi.
check('premi null -> kalimat fallback', renewalPremiumText(null) === 'akan kami informasikan');
check('premi nol -> kalimat fallback', renewalPremiumText(0) === 'akan kami informasikan');
check('premi 1234567 -> Rp 1.234.567', renewalPremiumText(1234567) === 'Rp 1.234.567');
check('premi 500000 -> Rp 500.000', renewalPremiumText(500000) === 'Rp 500.000');

// 6. Objek pertanggungan per kelompok risiko.
check('motor: plat + merek/tipe',
    renewalInsuredObjectText('motor', ['plate_number' => 'b 1234 xyz', 'vehicle_make' => 'Toyota', 'vehicle_model' => 'Avanza'], [], 'Kendaraan')
    === 'B 1234 XYZ (Toyota Avanza)');
check('motor: tanpa plat -> merek/tipe saja',
    renewalInsuredObjectText('motor', ['plate_number' => '', 'vehicle_make' => 'Honda', 'vehicle_model' => 'Beat'], [], 'Kendaraan')
    === 'Honda Beat');
check('motor: tanpa detail sama sekali -> nama produk',
    renewalInsuredObjectText('motor', [], [], 'Kendaraan') === 'Kendaraan');
check('fire: nama produk + wilayah',
    renewalInsuredObjectText('fire', [], ['risk_village' => 'Menteng', 'risk_district' => '', 'risk_city' => 'Jakarta Pusat'], 'Asuransi Kebakaran')
    === 'Asuransi Kebakaran, Menteng, Jakarta Pusat');
check('fire: tanpa wilayah -> nama produk',
    renewalInsuredObjectText('fire', [], [], 'Asuransi Kebakaran') === 'Asuransi Kebakaran');
check('lainnya: nama produk saja',
    renewalInsuredObjectText('pa', ['plate_number' => 'B 1 A'], ['risk_city' => 'Bandung'], 'Kecelakaan Diri') === 'Kecelakaan Diri');
check('grup null: nama produk saja',
    renewalInsuredObjectText(null, [], [], 'Produk Lain') === 'Produk Lain');

// 7. Objek panjang dipangkas.
check('objek dipangkas 120 karakter', mb_strlen(renewalInsuredObjectText('fire', [], ['risk_city' => str_repeat('X', 300)], 'Kebakaran')) <= 120);

// 8. Template kustom agen lama tetap jalan (placeholder lama tidak berubah).
$legacy = 'Halo {customer_name}, polis {product_type} nomor {policy_number} berakhir {coverage_end} ({days_until_expiry} hari lagi) via {insurer_name}.';
$out = renderRenewalMessage($legacy, $baseRow);
check('template kustom lama tetap terisi', $out === 'Halo Budi Santoso, polis Kendaraan nomor POL-2026-0001 berakhir 20/01/2027 (23 hari lagi) via Insurer A.', $out);

// 9. Row tanpa kunci baru (jalur manual lama) tidak menghasilkan "-" yang janggal untuk premi.
$bare = ['customer_name' => 'Ani', 'policy_number' => 'P1', 'coverage_end' => '2027-02-01', 'days_until_expiry' => 5];
$out  = renderRenewalMessage('Premi: {renewal_premium}. Objek: {insured_object}. Dari: {company_name}.', $bare);
check('tanpa kunci baru: premi fallback, objek dan perusahaan "-"', $out === 'Premi: akan kami informasikan. Objek: -. Dari: -.', $out);

fwrite(STDOUT, "Lulus: $passes, gagal: $failures\n");
exit($failures === 0 ? 0 : 1);
