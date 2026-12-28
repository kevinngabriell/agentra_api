<?php
// [v2.4.0] Pengingat perpanjangan polis ke NASABAH lewat WhatsApp. Jalur ini terpisah dari pengingat ke agen
// (helpers/renewal_reminder.php), dengan stempel, lock, dan log sendiri.
// Dipakai oleh cron/renewal_reminder_customer.php (CLI). Pemanggil wajib memuat dulu:
// helpers/db.php, helpers/subscription.php, helpers/messaging.php, helpers/product_types.php, helpers/risk_details.php,
// helpers/policy_log.php.
//
// Aturan:
//   - Perusahaan wajib punya fitur whatsapp DAN notification_settings.customer_renewal_wa_enabled = 1 (default mati).
//   - Polis: renewal_status = 'pending', coverage_end dalam jendela renewal_reminder_days, belum pernah diingatkan.
//   - Nasabah: status 'active' dan wa_opt_out = 0 (opt-out yang sama dengan broadcast).
//   - Template SELALU DEFAULT_RENEWAL_WA_TEMPLATE (template final yang disetujui), bukan template kustom agen.
//   - Stempel policies.customer_renewal_reminder_sent_at hanya setelah kirim berhasil. Kirim gagal = dicoba lagi besok.

const RENEWAL_CUSTOMER_LOCK         = 'agentra_renewal_customer_reminder';
const RENEWAL_CUSTOMER_BATCH_LIMIT  = 200; // pesan maksimal per perusahaan per run

function renewalCustomerAcquireLock(mysqli $conn): bool {
    $res = mysqli_query($conn, "SELECT GET_LOCK('" . RENEWAL_CUSTOMER_LOCK . "', 0) AS got");
    return $res && (int)(mysqli_fetch_assoc($res)['got'] ?? 0) === 1;
}

function renewalCustomerReleaseLock(mysqli $conn): void {
    mysqli_query($conn, "SELECT RELEASE_LOCK('" . RENEWAL_CUSTOMER_LOCK . "')");
}

/**
 * Jalankan pengingat nasabah untuk daftar perusahaan. Perusahaan yang gagal (exception) dicatat lalu dilewati.
 * Dengan $dryRun = true, tidak ada pesan terkirim dan tidak ada stempel: hasil ada di $summary['would_send'].
 */
function renewalCustomerRun(mysqli $conn, array $companyIds, bool $dryRun = false): array {
    $summary = [
        'companies_processed'   => 0,
        'sent'                  => 0,
        'failed'                => 0,
        'skipped_no_whatsapp'   => 0,
        'stamp_failed'          => 0,
        'company_errors'        => [],
        'would_send'            => [],
        'batch_limit_reached'   => [],
    ];

    foreach ($companyIds as $companyId) {
        $summary['companies_processed']++;
        try {
            renewalCustomerRunCompany($conn, (string)$companyId, $summary, $dryRun);
        } catch (\Throwable $e) {
            error_log("renewal-reminder-customer failed for company $companyId: " . $e->getMessage());
            $summary['company_errors'][] = (string)$companyId;
        }
    }

    return $summary;
}

function renewalCustomerRunCompany(mysqli $conn, string $companyId, array &$summary, bool $dryRun): void {
    if (!companyHasFeature($conn, $companyId, 'whatsapp')) return;

    $settings = dbOne($conn, "SELECT renewal_reminder_days, customer_renewal_wa_enabled
        FROM {app}.notification_settings WHERE company_id = ? LIMIT 1", [$companyId]);
    if ($settings === null || (int)$settings['customer_renewal_wa_enabled'] !== 1) return;
    $days = (int)$settings['renewal_reminder_days'];

    $policies = dbAll($conn, "SELECT p.policy_id, p.customer_id, p.policy_number, p.product_type, p.coverage_end,
            DATEDIFF(p.coverage_end, CURDATE()) AS days_until_expiry,
            c.display_name AS customer_name, c.customer_type, c.personal_whatsapp, c.pic_whatsapp
        FROM {app}.policies p
        JOIN {app}.customers c ON c.customer_id = p.customer_id AND c.company_id = p.company_id
        WHERE p.company_id = ?
          AND p.renewal_status = 'pending'
          AND p.customer_renewal_reminder_sent_at IS NULL
          AND p.coverage_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY)
          AND c.status = 'active'
          AND c.wa_opt_out = 0
        ORDER BY p.coverage_end ASC, p.policy_id ASC
        LIMIT " . RENEWAL_CUSTOMER_BATCH_LIMIT, [$companyId, $days]);

    if (count($policies) === RENEWAL_CUSTOMER_BATCH_LIMIT) {
        $summary['batch_limit_reached'][] = $companyId; // sisanya diproses di run berikutnya
    }

    foreach ($policies as $p) {
        $chatId = msgChatId($p);
        if ($chatId === null) {
            $summary['skipped_no_whatsapp']++;
            continue;
        }

        $context = renewalCustomerContext($conn, $companyId, $p['policy_id']);
        $body    = renderRenewalMessage(DEFAULT_RENEWAL_WA_TEMPLATE, array_merge($p, $context));

        if ($dryRun) {
            $summary['would_send'][] = ['company_id' => $companyId, 'policy_id' => $p['policy_id'], 'chat_id' => $chatId, 'body' => $body];
            continue;
        }

        $result = msgSend($conn, $companyId, [
            'customer_id' => $p['customer_id'], 'policy_id' => $p['policy_id'], 'message_type' => 'renewal',
            'trigger_source' => 'auto', 'recipient' => $chatId, 'body' => $body, 'sent_by' => null,
        ]);
        usleep(MSG_SEND_PAUSE_US);

        if ($result['status'] !== 'sent') {
            $summary['failed']++;
            continue;
        }

        // Pesan sudah terkirim. Kalau stempel gagal, run berikutnya bisa mengirim ulang: dicatat supaya terlihat.
        try {
            $stamped = dbExec($conn, "UPDATE {app}.policies SET customer_renewal_reminder_sent_at = NOW()
                WHERE policy_id = ? AND company_id = ?", [$p['policy_id'], $companyId]);
            if ($stamped < 1) throw new RuntimeException('no rows stamped');
        } catch (\Throwable $e) {
            error_log("renewal-reminder-customer stamp failed for policy {$p['policy_id']}: " . $e->getMessage());
            $summary['stamp_failed']++;
        }

        insertPolicyLog($conn, $p['policy_id'], $companyId, 'renewal_customer_reminder_sent',
            'Pengingat perpanjangan dikirim ke nasabah via WhatsApp', 'system', null, null, 'message_log', $result['log_id']);
        $summary['sent']++;
    }
}

/**
 * Nilai placeholder yang diambil dari DB untuk satu polis: company_name, insured_object, renewal_premium.
 * Dipakai jalur otomatis dan tombol kirim manual (renewals/index.php), supaya keduanya mengisi pesan dengan cara yang sama.
 */
function renewalCustomerContext(mysqli $conn, string $companyId, string $policyId): array {
    $row = dbOne($conn, "SELECT p.policy_number, p.product_type, p.risk_village, p.risk_district, p.risk_city,
            COALESCE(mp.product_name, p.product_type) AS product_name,
            rd.plate_number, rd.vehicle_make, rd.vehicle_model,
            rw.stage AS workflow_stage, rw.new_premium AS workflow_premium,
            ac.company_name
        FROM {app}.policies p
        LEFT JOIN {app}.master_products mp ON mp.company_id = p.company_id AND mp.product_code = p.product_type
            AND (mp.insurer_id = p.insurer_id OR (mp.insurer_id IS NULL AND NOT EXISTS (
                SELECT 1 FROM {app}.master_products x WHERE x.company_id = p.company_id
                  AND x.product_code = p.product_type AND x.insurer_id = p.insurer_id)))
        LEFT JOIN {app}.policy_risk_details rd ON rd.policy_id = p.policy_id
        LEFT JOIN {app}.renewal_workflows rw ON rw.policy_id = p.policy_id AND rw.company_id = p.company_id
        LEFT JOIN " . CORE_SCHEMA . ".app_company ac ON ac.company_id = p.company_id AND ac.app_id = ?
        WHERE p.policy_id = ? AND p.company_id = ? LIMIT 1", [AGENTRA_APP_ID, $policyId, $companyId]);
    if ($row === null) return ['company_name' => null, 'insured_object' => null, 'renewal_premium' => null];

    $group = riskGroup($row['product_type'], $row['policy_number'], productTypeOf($conn, $companyId, $row['product_type']));

    // Premi hanya dari penawaran aktif. Premi polis lama tidak pernah dipakai.
    $premium = in_array($row['workflow_stage'], ['offered', 'accepted'], true) && $row['workflow_premium'] !== null
        ? (int)$row['workflow_premium']
        : null;

    return [
        'company_name'    => $row['company_name'] ?? null,
        'insured_object'  => renewalInsuredObjectText($group, $row, $row, $row['product_name']),
        'renewal_premium' => $premium,
    ];
}
