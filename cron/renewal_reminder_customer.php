<?php
// [v2.4.0] Cron harian pengingat perpanjangan polis ke NASABAH lewat WhatsApp. Hanya perusahaan dengan
// notification_settings.customer_renewal_wa_enabled = 1 (default mati). Jalur agen tetap di cron/renewal_reminder.php.
//
//   php /path/ke/agentra_api/cron/renewal_reminder_customer.php [--dry-run]
//
// Crontab (contoh, 08:30 WIB; sesuaikan setelah uji di nomor uji):
//   30 8 * * * /usr/bin/php8.3 /path/ke/agentra_api/cron/renewal_reminder_customer.php >> /var/log/agentra_renewal_customer.log 2>&1
//
// --dry-run : tidak mengirim apa pun dan tidak menstempel. Hasil ditulis ke STDOUT sebagai daftar pesan yang akan dikirim.
// Exit code : 0 = selesai, 1 = dilewati karena run lain masih memegang lock.

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/messaging.php';
require_once __DIR__ . '/../helpers/product_types.php';
require_once __DIR__ . '/../helpers/risk_details.php';
require_once __DIR__ . '/../helpers/policy_log.php';
require_once __DIR__ . '/../helpers/renewal_customer_reminder.php';

date_default_timezone_set('Asia/Jakarta');
$dryRun = in_array('--dry-run', $argv, true);

if (!renewalCustomerAcquireLock($conn)) {
    fwrite(STDERR, "renewal-reminder-customer: run lain masih berjalan, dilewati.\n");
    exit(1);
}

$companyRes = mysqli_query($conn, "SELECT company_id FROM " . APP_SCHEMA . ".notification_settings WHERE customer_renewal_wa_enabled = 1");
$companyIds = $companyRes ? array_column(mysqli_fetch_all($companyRes, MYSQLI_ASSOC), 'company_id') : [];

$summary = renewalCustomerRun($conn, $companyIds, $dryRun);
renewalCustomerReleaseLock($conn);

if ($dryRun) {
    foreach ($summary['would_send'] as $item) {
        fwrite(STDOUT, "[dry-run] company={$item['company_id']} policy={$item['policy_id']} to={$item['chat_id']}\n" . $item['body'] . "\n---\n");
    }
    unset($summary['would_send']);
}
fwrite(STDOUT, json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL);
exit(0);
