<?php
// AC-21 / AC-22: cron harian pengingat perpanjangan polis. Jalankan dari crontab:
//
//   php /path/ke/agentra_api/cron/renewal_reminder.php
//
// Tidak memakai token: script CLI tidak melewati requireAuth(). Berjalan untuk semua company yang punya
// polis; satu company yang gagal dicatat lalu dilewati (lihat helpers/renewal_reminder.php).
//
// Exit code: 0 = selesai, 1 = dilewati karena run lain masih memegang lock.

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../helpers/renewal_message.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/access.php';
require_once __DIR__ . '/../helpers/renewal_reminder.php';
require_once __DIR__ . '/../notification/notification.php';

if (!renewalReminderAcquireLock($conn)) {
    fwrite(STDERR, "renewal-reminder: run lain masih berjalan, dilewati.\n");
    exit(1);
}

$companyRes = mysqli_query($conn, "SELECT DISTINCT company_id FROM " . APP_SCHEMA . ".policies");
$companyIds = $companyRes ? array_column(mysqli_fetch_all($companyRes, MYSQLI_ASSOC), 'company_id') : [];

$summary = renewalReminderRun($conn, $companyIds);
renewalReminderReleaseLock($conn);

fwrite(STDOUT, json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL);
exit(0);
