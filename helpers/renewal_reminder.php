<?php
// AC-21: logika pengingat perpanjangan polis. Dipakai dua jalur:
//   - HTTP  POST /services/renewal-reminder  : pemicu manual dari FE, hanya untuk company milik user.
//   - CLI   cron/renewal_reminder.php        : cron harian, untuk semua company.
// Pemanggil wajib memuat dulu: renewal_message.php, subscription.php, access.php, notification/notification.php.
require_once __DIR__ . '/owner_contact.php';

const RENEWAL_REMINDER_LOCK = 'agentra_renewal_reminder';

/**
 * Lock bersama untuk satu run. Dipakai sebelum rate limit, supaya cek dan kirim tidak balapan
 * (TOCTOU). Lock juga lepas otomatis kalau koneksi putus.
 */
function renewalReminderAcquireLock(mysqli $conn): bool {
    $res = mysqli_query($conn, "SELECT GET_LOCK('" . RENEWAL_REMINDER_LOCK . "', 0) AS got");
    return $res && (int)(mysqli_fetch_assoc($res)['got'] ?? 0) === 1;
}

function renewalReminderReleaseLock(mysqli $conn): void {
    mysqli_query($conn, "SELECT RELEASE_LOCK('" . RENEWAL_REMINDER_LOCK . "')");
}

/** Nama bulan Indonesia untuk bulan kalender $offset bulan dari sekarang, mis. "Februari 2027". */
function renewalReminderMonthLabel(int $offset): string {
    $names = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $ts = strtotime("first day of +$offset month");
    return $names[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts);
}

/**
 * Jalankan pengingat untuk daftar company. Company yang gagal (exception) dicatat lalu dilewati,
 * company lain tetap diproses (AC-21).
 */
function renewalReminderRun(mysqli $conn, array $companyIds, string $scope = 'window'): array {
    $summary = [
        'companies_processed' => 0,
        'agents_notified'     => 0,
        'policies_included'   => 0,
        'send_failures'       => [],
    ];

    foreach ($companyIds as $company_id) {
        $summary['companies_processed']++;
        try {
            renewalReminderRunCompany($conn, (string)$company_id, $summary, $scope);
        } catch (\Throwable $e) {
            error_log("renewal-reminder failed for company $company_id: " . $e->getMessage());
            $summary['send_failures'][] = ['company_id' => $company_id, 'agent_id' => null, 'error' => 'company run failed'];
        }
    }

    return $summary;
}

/**
 * $scope:
 *   'window'     -> polis yang berakhir dalam renewal_reminder_days ke depan (cron harian, default).
 *   'next_month' -> polis yang berakhir di bulan kalender berikutnya (cron 09:00, cron/renewal_reminder_next_month.php).
 * Kedua scope memakai penanda renewal_reminder_sent_at yang sama, jadi satu polis hanya dikirim sekali.
 */
function renewalReminderRunCompany(mysqli $conn, string $company_id, array &$summary, string $scope = 'window'): void {
    $cid = mysqli_real_escape_string($conn, $company_id);

    // Automatic WhatsApp reminders are a Profesional/Tim feature.
    if (!companyHasFeature($conn, $company_id, 'whatsapp')) return;

    $settingsRes = mysqli_query($conn, "SELECT renewal_reminder_days FROM " . APP_SCHEMA . ".notification_settings WHERE company_id = '$cid' LIMIT 1");
    $settings = $settingsRes && mysqli_num_rows($settingsRes) > 0 ? mysqli_fetch_assoc($settingsRes) : null;
    $reminderDays = $settings ? (int)$settings['renewal_reminder_days'] : 30;
    $companyWaFallback = companyOwnerPhone($conn, $company_id);

    if ($scope === 'next_month') {
        $windowSql = "p.coverage_end BETWEEN DATE_ADD(LAST_DAY(CURDATE()), INTERVAL 1 DAY)
                                        AND LAST_DAY(DATE_ADD(CURDATE(), INTERVAL 1 MONTH))";
        $header = 'Pengingat perpanjangan polis bulan ' . renewalReminderMonthLabel(1) . ':';
    } else {
        $windowSql = "p.coverage_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $reminderDays DAY)";
        $header = "Pengingat perpanjangan polis ({$reminderDays} hari ke depan):";
    }

    $policiesRes = mysqli_query($conn, "SELECT
            p.policy_id, p.policy_number, p.product_type, p.coverage_end, p.issuing_agent_id,
            DATEDIFF(p.coverage_end, CURDATE()) AS days_until_expiry,
            c.display_name AS customer_name,
            i.short_name   AS insurer_name
        FROM " . APP_SCHEMA . ".policies p
        LEFT JOIN " . APP_SCHEMA . ".customers c ON c.customer_id = p.customer_id
        LEFT JOIN " . APP_SCHEMA . ".insurers  i ON i.insurer_id  = p.insurer_id
        WHERE p.company_id = '$cid'
          AND p.renewal_status = 'pending'
          AND p.renewal_reminder_sent_at IS NULL
          AND $windowSql
        ORDER BY p.issuing_agent_id, p.coverage_end ASC");

    $policies = $policiesRes ? mysqli_fetch_all($policiesRes, MYSQLI_ASSOC) : [];
    if (empty($policies)) {
        return;
    }

    // Group by issuing agent — NULL group = main agent / company-level policies.
    $byAgent = [];
    foreach ($policies as $p) {
        $byAgent[$p['issuing_agent_id'] ?? ''][] = $p;
    }

    foreach ($byAgent as $agentId => $agentPolicies) {
        $waNumber = $companyWaFallback;
        if ($agentId !== '') {
            $aid = mysqli_real_escape_string($conn, $agentId);
            // Sub-agents (v1.7.0) first, then the older login-based agent_profiles.
            $agentRes = mysqli_query($conn, "SELECT whatsapp_number FROM " . APP_SCHEMA . ".sub_agents WHERE sub_agent_id = '$aid' AND company_id = '$cid' AND wa_digest_enabled = 1 LIMIT 1");
            if (!$agentRes || mysqli_num_rows($agentRes) === 0) {
                $agentRes = mysqli_query($conn, "SELECT whatsapp_number FROM " . APP_SCHEMA . ".agent_profiles WHERE user_id = '$aid' AND company_id = '$cid' LIMIT 1");
            }
            if ($agentRes && mysqli_num_rows($agentRes) > 0) {
                $agentWa = mysqli_fetch_assoc($agentRes)['whatsapp_number'];
                if ($agentWa) { $waNumber = $agentWa; }
            }
        }

        if (!$waNumber) {
            $summary['send_failures'][] = ['company_id' => $company_id, 'agent_id' => $agentId ?: null, 'error' => 'No WhatsApp number on file'];
            continue;
        }

        $chatId = toWaChatId($waNumber);
        if (!$chatId) {
            $summary['send_failures'][] = ['company_id' => $company_id, 'agent_id' => $agentId ?: null, 'error' => 'Invalid WhatsApp number'];
            continue;
        }

        $lines = [$header];
        foreach ($agentPolicies as $i => $p) {
            $n = $i + 1;
            $endDate = date('d/m/Y', strtotime($p['coverage_end']));
            // Sanitize DB-sourced fields that flow into the outbound WhatsApp
            // message — a customer created with display_name containing a URL
            // would otherwise turn the API into a phishing relay, since
            // WhatsApp renders URLs as clickable links.
            $safeName = mb_substr(preg_replace('#https?://\S+#i', '[link]', $p['customer_name'] ?? ''), 0, 80);
            $safeInsurer = mb_substr(preg_replace('#https?://\S+#i', '[link]', $p['insurer_name'] ?? ''), 0, 80);
            $lines[] = "{$n}. {$p['policy_number']} — {$safeName} ({$safeInsurer}), berakhir {$endDate} ({$p['days_until_expiry']} hari lagi)";
        }
        $message = implode("\n", $lines);

        // Agentra -> customer: the company's own session for Agentra.
        $session    = resolveWahaSession($conn, $company_id, AGENTRA_APP_ID);
        $sendResult = sendWhatsAppText($chatId, $message, $session);
        $now = date('Y-m-d H:i:s');
        $status = !empty($sendResult['success']) ? 'sent' : 'failed';

        $log_id = 'wadlog_' . bin2hex(random_bytes(10));
        $waEsc  = mysqli_real_escape_string($conn, $waNumber);
        $msgEsc = mysqli_real_escape_string($conn, $message);
        // Avoid persisting the WAHA 'raw' response (could echo API key or stack
        // traces). Persist only the structured error/data.
        $errPayload = $status === 'failed'
            ? ($sendResult['error'] ?? ['httpCode' => $sendResult['httpCode'] ?? 0, 'data' => $sendResult['data'] ?? null])
            : null;
        // Guard json_encode against non-UTF-8 bytes.
        if ($errPayload !== null) {
            $errJson = json_encode($errPayload, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($errJson === false) {
                $errJson = json_encode(['__encode_error' => json_last_error_msg()]);
            }
            $errEsc = "'" . mysqli_real_escape_string($conn, $errJson) . "'";
        } else {
            $errEsc = 'NULL';
        }

        $okLog = mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".whatsapp_digest_logs
            (log_id, company_id, digest_type, wa_number, message_body, sent_at, status, error_message)
            VALUES ('$log_id', '$cid', 'renewal_reminder', '$waEsc', '$msgEsc', '$now', '$status', $errEsc)");

        if ($status === 'sent') {
            // Defensive: never build `WHERE policy_id IN ()` — MySQL rejects it.
            if (!empty($agentPolicies)) {
                $ids = implode(',', array_map(fn($p) => "'" . mysqli_real_escape_string($conn, $p['policy_id']) . "'", $agentPolicies));
                $okStamp = mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".policies SET renewal_reminder_sent_at = '$now' WHERE policy_id IN ($ids)");
                if (!$okStamp) {
                    // The WhatsApp message was sent but the stamp failed — the
                    // next run WILL re-send. Log it so ops can see the
                    // duplicate risk instead of silently breaking the
                    // "notified once" guarantee.
                    error_log("renewal-reminder stamp failed for company $company_id agent $agentId: " . mysqli_error($conn));
                    $summary['send_failures'][] = [
                        'company_id' => $company_id,
                        'agent_id'   => $agentId ?: null,
                        'error'      => 'send ok but stamp failed — may resend',
                    ];
                    // Lanjut ke agen berikutnya di company yang sama (AC-21). Ini `continue` (loop agen),
                    // bukan `continue 2` yang dulu melompati semua agen sisa di company ini.
                    continue;
                }
            }
            $summary['agents_notified']++;
            $summary['policies_included'] += count($agentPolicies);
        } else {
            if (!$okLog) {
                error_log("renewal-reminder audit log insert failed for company $company_id agent $agentId: " . mysqli_error($conn));
            }
            $summary['send_failures'][] = ['company_id' => $company_id, 'agent_id' => $agentId ?: null, 'error' => $sendResult['error'] ?? 'send failed'];
        }
    }
}
