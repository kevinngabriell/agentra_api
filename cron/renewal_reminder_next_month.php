<?php
// Cron pengingat perpanjangan polis untuk polis yang berakhir di BULAN KALENDER BERIKUTNYA.
// Dikirim ke agen penerbit (digest WhatsApp), sama seperti cron/renewal_reminder.php.
//
//   php /path/ke/agentra_api/cron/renewal_reminder_next_month.php
//
// Crontab (09:00 WIB; server harus berjalan dengan zona waktu Asia/Jakarta atau lewat CRON_TZ):
//   0 9 * * * /usr/bin/php8.3 /home/ubuntu/apps/agentra_api/cron/renewal_reminder_next_month.php >> /var/log/agentra_renewal_next_month.log 2>&1
//
// Setiap polis hanya dikirim sekali: penanda renewal_reminder_sent_at dipakai bersama dengan cron harian,
// jadi polis yang sudah diingatkan (oleh jalur mana pun) tidak diingatkan lagi.
// Lock yang sama dengan cron harian dipakai, sehingga dua run tidak pernah mengirim bersamaan.
//
// Exit code: 0 = selesai, 1 = dilewati karena run lain masih memegang lock.

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../helpers/renewal_message.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/access.php';
require_once __DIR__ . '/../helpers/renewal_reminder.php';
require_once __DIR__ . '/../notification/notification.php';

date_default_timezone_set('Asia/Jakarta');

if (!renewalReminderAcquireLock($conn)) {
    fwrite(STDERR, "renewal-reminder-next-month: run lain masih berjalan, dilewati.\n");
    exit(1);
}

$companyRes = mysqli_query($conn, "SELECT DISTINCT company_id FROM " . APP_SCHEMA . ".policies");
$companyIds = $companyRes ? array_column(mysqli_fetch_all($companyRes, MYSQLI_ASSOC), 'company_id') : [];

$summary = renewalReminderRun($conn, $companyIds, 'next_month');
renewalReminderReleaseLock($conn);

fwrite(STDOUT, json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL);
exit(0);
