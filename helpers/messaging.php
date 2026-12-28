<?php

// Customer messaging over WhatsApp (migration_communications.sql): templates, placeholder
// rendering, sending and the message log. Used by communications/index.php,
// renewals/index.php and notification/greetings.php.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/renewal_message.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/subscription.php';
require_once __DIR__ . '/../notification/notification.php';

const MSG_TEMPLATE_TYPES = ['invoice', 'payment_reminder', 'birthday', 'holiday', 'broadcast', 'custom'];
const MSG_LOG_TYPES      = ['renewal', 'invoice', 'payment_reminder', 'birthday', 'holiday', 'broadcast', 'custom'];
const MSG_MAX_BODY       = 2000;
const MSG_BROADCAST_MAX  = 100;
// Pause between sends in a broadcast, so WhatsApp does not see a burst (microseconds).
const MSG_SEND_PAUSE_US  = 400000;

const MSG_PLACEHOLDERS = [
    '{customer_name}', '{policy_number}', '{product_type}', '{insurer_name}', '{coverage_end}',
    '{days_until_expiry}', '{premium_amount}', '{amount_due}', '{due_date}',
];

function msgDefaultTemplates(): array {
    return [
        ['payment_reminder', 'Pengingat pembayaran premi',
            "Yth. {customer_name},\n\nKami mengingatkan bahwa premi polis {policy_number} ({product_type}) sebesar {amount_due} jatuh tempo pada {due_date}. Mohon segera melakukan pembayaran agar perlindungan polis tetap berlaku.\n\nAbaikan pesan ini jika Anda sudah membayar. Terima kasih.", 0, null, 0],
        ['invoice', 'Nota debet / invoice premi',
            "Yth. {customer_name},\n\nTerlampir tagihan premi polis {policy_number} ({product_type}, {insurer_name}).\nTotal yang harus dibayar: {amount_due}\nJatuh tempo: {due_date}\n\nTerima kasih atas kepercayaan Bapak/Ibu.", 0, null, 0],
        ['birthday', 'Ucapan ulang tahun',
            "Selamat ulang tahun, {customer_name}! Semoga sehat, sukses dan dilimpahi kebahagiaan. Terima kasih telah mempercayakan perlindungan Anda kepada kami.", 0, null, 0],
        ['holiday', 'Ucapan Tahun Baru',
            "Selamat Tahun Baru, {customer_name}! Semoga tahun ini membawa kesehatan dan kesuksesan. Terima kasih atas kepercayaan Bapak/Ibu kepada kami.", 0, date('Y') . '-01-01', 1],
        ['broadcast', 'Informasi untuk nasabah',
            "Halo {customer_name}, kami ingin menyampaikan informasi terbaru terkait perlindungan asuransi Anda. Silakan hubungi kami jika ada yang ingin ditanyakan.", 0, null, 0],
    ];
}

/** Creates the default templates the first time a company has none. */
function msgEnsureDefaults($conn, string $company_id, string $username): void {
    // AC-30: parameter terikat (dbOne/dbExec), tidak ada string SQL yang disusun dari nilai.
    if (dbOne($conn, "SELECT 1 FROM {app}.message_templates WHERE company_id = ? LIMIT 1", [$company_id])) return;
    foreach (msgDefaultTemplates() as [$type, $name, $body, $auto, $date, $yearly]) {
        $id = 'tpl_' . bin2hex(random_bytes(10));
        try {
            dbExec($conn, "INSERT INTO {app}.message_templates
                (template_id, company_id, template_type, name, body, send_on_date, repeat_yearly, auto_send, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$id, $company_id, $type, $name, $body, $date, (int)$yearly, (int)$auto, $username]);
        } catch (\Throwable $e) {
            error_log('msgEnsureDefaults: ' . $e->getMessage()); // seeding gagal tidak boleh menggagalkan kirim
        }
    }
}

/** WhatsApp chat id for a customer row (company customers use the PIC number), or null. */
function msgChatId(array $customer): ?string {
    $number = ($customer['customer_type'] ?? '') === 'company' ? ($customer['pic_whatsapp'] ?? '') : ($customer['personal_whatsapp'] ?? '');
    return $number ? toWaChatId($number) : null;
}

function msgFindCustomer($conn, string $company_id, string $customer_id): array {
    $row = dbOne($conn, "SELECT customer_id, customer_type, display_name, status, personal_whatsapp, pic_whatsapp, date_of_birth
        FROM {app}.customers WHERE customer_id = ? AND company_id = ? LIMIT 1", [$customer_id, $company_id]);
    if ($row === null) throw ApiException::from('ERR_MSG_004');
    return $row;
}

/** The policy fields a template can use, or an empty array when no policy is given. */
function msgPolicyContext($conn, string $company_id, ?string $policy_id, ?string $customer_id = null): array {
    if (!$policy_id) return [];
    $p = dbOne($conn, "SELECT p.policy_id, p.customer_id, p.policy_number, COALESCE(mp.product_name, p.product_type) AS product_name,
            p.coverage_start, p.coverage_end, p.premium_amount, p.customer_premium_amount, p.payment_due_date,
            DATEDIFF(p.coverage_end, CURDATE()) AS days_until_expiry, i.short_name AS insurer_name
        FROM {app}.policies p
        LEFT JOIN {app}.insurers i ON i.insurer_id = p.insurer_id
        LEFT JOIN {app}.master_products mp ON mp.company_id = p.company_id AND mp.product_code = p.product_type
            AND (mp.insurer_id = p.insurer_id OR (mp.insurer_id IS NULL AND NOT EXISTS (
                SELECT 1 FROM {app}.master_products x WHERE x.company_id = p.company_id
                  AND x.product_code = p.product_type AND x.insurer_id = p.insurer_id)))
        WHERE p.policy_id = ? AND p.company_id = ? LIMIT 1", [$policy_id, $company_id]);
    if ($p === null) throw ApiException::from('ERR_MSG_007');
    if ($customer_id !== null && $p['customer_id'] !== $customer_id) throw ApiException::from('ERR_MSG_007');

    $billed = (int)$p['customer_premium_amount'] > 0 ? (int)$p['customer_premium_amount'] : (int)$p['premium_amount'];
    $due    = $p['payment_due_date'] ?: date('Y-m-d', strtotime($p['coverage_start'] . ' +' . PAYMENT_WARRANTY_DAYS . ' days'));
    return [
        'policy_number'     => $p['policy_number'],
        'product_type'      => $p['product_name'],
        'insurer_name'      => $p['insurer_name'] ?? '-',
        'coverage_end'      => $p['coverage_end'],
        'days_until_expiry' => $p['days_until_expiry'],
        'premium_amount'    => (int)$p['premium_amount'],
        'amount_due'        => $billed,
        'due_date'          => $due,
    ];
}

function msgDate(?string $date): string {
    if (!$date || $date === '0000-00-00') return '-';
    $ts = strtotime($date);
    return $ts === false ? '-' : date('d/m/Y', $ts);
}

function msgIdr(int $n): string {
    return 'Rp ' . number_format($n, 0, ',', '.');
}

/** Fills {placeholder} tokens. Values that come from customer-entered data have URLs stripped. */
function msgRender(string $template, array $customer, array $policy = []): string {
    $clean = static fn($v) => is_string($v) ? preg_replace('#https?://\S+#i', '[link]', $v) : '-';
    $map = [
        '{customer_name}'     => $clean($customer['display_name'] ?? '-'),
        '{policy_number}'     => $clean($policy['policy_number'] ?? '-'),
        '{product_type}'      => $clean($policy['product_type'] ?? '-'),
        '{insurer_name}'      => $clean($policy['insurer_name'] ?? '-'),
        '{coverage_end}'      => msgDate($policy['coverage_end'] ?? null),
        '{days_until_expiry}' => isset($policy['days_until_expiry']) ? (string)(int)$policy['days_until_expiry'] : '-',
        '{premium_amount}'    => isset($policy['premium_amount']) ? msgIdr((int)$policy['premium_amount']) : '-',
        '{amount_due}'        => isset($policy['amount_due']) ? msgIdr((int)$policy['amount_due']) : '-',
        '{due_date}'          => msgDate($policy['due_date'] ?? null),
    ];
    return strtr($template, $map);
}

/** Writes one message_log row. */
function msgLog($conn, string $company_id, array $f): string {
    $id    = 'msg_' . bin2hex(random_bytes(10));
    $error = isset($f['error']) ? mb_substr((string)$f['error'], 0, 300) : null;
    try {
        // AC-30: semua field sebagai parameter terikat. Kosong dan null sama-sama NULL di kolom.
        $nz = static fn($v) => ($v === '' ? null : $v);
        dbExec($conn, "INSERT INTO {app}.message_log
            (log_id, company_id, customer_id, policy_id, template_id, broadcast_id, message_type, trigger_source, recipient, body, status, error, sent_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$id, $company_id, $nz($f['customer_id'] ?? null), $nz($f['policy_id'] ?? null), $nz($f['template_id'] ?? null),
             $nz($f['broadcast_id'] ?? null), $f['message_type'], $f['trigger_source'], $f['recipient'], $nz($f['body']),
             $f['status'], $nz($error), $nz($f['sent_by'] ?? null)]);
    } catch (\Throwable $e) {
        // Never let the log break a send that already went out.
        error_log('msgLog: ' . $e->getMessage());
    }
    return $id;
}

/**
 * Sends one WhatsApp text and logs the outcome. Returns ['status' => 'sent'|'failed', 'error' => ?string, 'log_id' => string].
 * $f needs customer_id, message_type, trigger_source, body, recipient (chat id); policy_id, template_id, broadcast_id, sent_by are optional.
 */
function msgSend($conn, string $company_id, array $f): array {
    // Automatic sends (greetings) and any caller that skipped the route-level check stop here too.
    if (!companyHasFeature($conn, $company_id, 'whatsapp')) {
        return ['status' => 'failed', 'error' => 'plan_not_included', 'log_id' => ''];
    }
    // Agentra -> customer/agent: the company's own session for Agentra.
    $session = resolveWahaSession($conn, $company_id, AGENTRA_APP_ID);
    $result  = sendWhatsAppText($f['recipient'], $f['body'], $session);
    $ok     = !empty($result['success']);
    $error  = null;
    if (!$ok) {
        $raw   = $result['error'] ?? ('HTTP ' . ($result['httpCode'] ?? '?'));
        $error = is_string($raw) ? $raw : json_encode($raw, JSON_UNESCAPED_UNICODE);
    }
    $logId = msgLog($conn, $company_id, $f + ['status' => $ok ? 'sent' : 'failed', 'error' => $error]);
    return ['status' => $ok ? 'sent' : 'failed', 'error' => $error, 'log_id' => $logId];
}
