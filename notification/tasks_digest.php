<?php
// CLI-only cron: daily WhatsApp digest of open tasks that are due today or overdue.
//
// Each company with a notification_settings row and at least one such task gets one message,
// sent to the company owner's phone (helpers/owner_contact.php). Companies with nothing due are skipped.
//
// Usage:
//   php notification/tasks_digest.php [--dry-run]
//
// Cron (daily, 07:30 WIB):
//   30 7 * * * /usr/bin/php8.3 /home/ubuntu/apps/agentra_api/notification/tasks_digest.php >> /var/log/agentra_tasks_digest.log 2>&1

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI only.');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/renewal_message.php';
require_once __DIR__ . '/../helpers/owner_contact.php';
require_once __DIR__ . '/notification.php';

$dryRun = in_array('--dry-run', $argv, true);
$conn   = getConn();
date_default_timezone_set('Asia/Jakarta');
$app = APP_SCHEMA;

$res = mysqli_query($conn, "SELECT t.company_id, t.title, t.due_date,
        DATEDIFF(t.due_date, CURDATE()) AS days, COALESCE(c.display_name, pc.display_name) AS customer, p.policy_number
    FROM $app.tasks t
    LEFT JOIN $app.customers c ON c.customer_id = t.customer_id
    LEFT JOIN $app.policies p ON p.policy_id = t.policy_id
    LEFT JOIN $app.customers pc ON pc.customer_id = p.customer_id
    WHERE t.status = 'open' AND t.due_date <= CURDATE()
      AND EXISTS (SELECT 1 FROM $app.notification_settings ns WHERE ns.company_id = t.company_id)
    ORDER BY t.company_id, t.due_date");
$byCompany = [];
foreach ($res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [] as $row) $byCompany[$row['company_id']][] = $row;

$sent = $failed = 0;
foreach ($byCompany as $cid => $tasks) {
    $lines = ["*Tugas hari ini (" . date('d/m/Y') . ")*", ''];
    foreach ($tasks as $t) {
        $ref = array_filter([$t['customer'], $t['policy_number']]);
        $late = (int)$t['days'] < 0 ? ' ⚠️ terlambat ' . abs((int)$t['days']) . ' hari' : '';
        $lines[] = '• ' . $t['title'] . ($ref ? ' (' . implode(' · ', $ref) . ')' : '') . $late;
    }
    $message = implode("\n", $lines);
    $number  = companyOwnerPhone($conn, (string)$cid);
    if (!$number) { echo "[skip] no owner phone for company $cid\n"; continue; }
    $chatId  = toWaChatId($number);
    if (!$chatId) { echo "[skip] invalid WhatsApp number for company $cid\n"; continue; }
    if ($dryRun) { echo "---- to $number ----\n$message\n\n"; continue; }

    // AC-41: cron yang di-retry tidak boleh mengirim digest yang sama dua kali pada hari yang sama.
    $cidEsc = mysqli_real_escape_string($conn, (string)$cid);
    $dup = mysqli_query($conn, "SELECT 1 FROM $app.whatsapp_digest_logs
        WHERE company_id = '$cidEsc' AND digest_type = 'tasks_digest' AND status = 'sent' AND DATE(sent_at) = CURDATE() LIMIT 1");
    if ($dup && mysqli_num_rows($dup) > 0) { echo "[skip] tasks digest already sent today for company $cid\n"; continue; }

    // Movira system digest -> company's Movira session (movira_prod).
    $session = resolveWahaSession($conn, (string)$cid, null);
    $result  = sendWhatsAppText($chatId, $message, $session);
    $ok      = !empty($result['success']);
    if ($ok) { $sent++; } else { $failed++; echo "[failed] company $cid\n"; }

    // Catat hasil (juga kegagalan) di whatsapp_digest_logs, dipakai untuk idempotensi di atas.
    $status   = $ok ? 'sent' : 'failed';
    $errEsc   = $ok ? 'NULL' : "'" . mysqli_real_escape_string($conn, mb_substr((string)json_encode($result, JSON_UNESCAPED_UNICODE), 0, 1000)) . "'";
    $logId    = 'wadlog_' . bin2hex(random_bytes(10));
    $waEsc    = mysqli_real_escape_string($conn, (string)$number);
    $msgEsc   = mysqli_real_escape_string($conn, $message);
    if (!mysqli_query($conn, "INSERT INTO $app.whatsapp_digest_logs
        (log_id, company_id, digest_type, wa_number, message_body, sent_at, status, error_message)
        VALUES ('$logId', '$cidEsc', 'tasks_digest', '$waEsc', '$msgEsc', NOW(), '$status', $errEsc)")) {
        error_log("tasks_digest audit log insert failed for company $cid: " . mysqli_error($conn));
    }
}
echo "Tasks digest: $sent sent, $failed failed\n";
