<?php

require_once __DIR__ . '/db.php';

// Subscription billing and plan entitlements.
//
// Plans (app_services rows): Starter (free, forever), Profesional, Tim. A company's *effective* plan is
// the plan it has actually paid for; when a paid plan is unpaid or past its billing date the company
// falls back to Starter limits instead of being locked out. Features are gated server-side with
// requirePlanFeature() / assertPolicyQuota() — the web app only mirrors what the API enforces.

const PLAN_TIER_STARTER = 'starter';
const PLAN_TIER_PRO     = 'pro';
const PLAN_TIER_TEAM    = 'team';

const PLAN_TIER_RANK  = [PLAN_TIER_STARTER => 0, PLAN_TIER_PRO => 1, PLAN_TIER_TEAM => 2];
const PLAN_TIER_LABEL = [PLAN_TIER_STARTER => 'Starter', PLAN_TIER_PRO => 'Profesional', PLAN_TIER_TEAM => 'Tim'];

const STARTER_POLICY_LIMIT = 50;

// Lowest tier that includes each feature (mirrors the pricing cards).
const PLAN_FEATURE_MIN_TIER = [
    'whatsapp'              => PLAN_TIER_PRO,   // Notifikasi WhatsApp otomatis
    'export'                => PLAN_TIER_PRO,   // Ekspor data Excel & PDF
    'commission_statements' => PLAN_TIER_PRO,   // Laporan komisi lengkap (rekonsiliasi per statement)
    'sub_agents'            => PLAN_TIER_TEAM,  // Manajemen multi-agen, pembagian komisi, analitik tim
];

const SUBSCRIPTION_PAYMENT_EXPIRES_IN_HOURS = 24;

// Rekening tujuan transfer manual untuk pembayaran paket. Sumbernya satu baris di system_setting
// (key billing.bank_account, JSON {bank_name, account_holder, account_number}) pada schema core
// environment ini (CORE_SCHEMA). Null kalau baris belum ada atau isinya tidak lengkap.
function billingBankAccount($conn): ?array {
    static $cache = false;
    if ($cache !== false) return $cache;

    $row = dbOne($conn, "SELECT setting_value FROM " . CORE_SCHEMA . ".system_setting
        WHERE setting_key = 'billing.bank_account' LIMIT 1");
    $data = $row ? json_decode((string)$row['setting_value'], true) : null;
    if (!is_array($data) || empty($data['bank_name']) || empty($data['account_number']) || empty($data['account_holder'])) {
        error_log('billing.bank_account di system_setting kosong atau tidak lengkap');
        return $cache = null;
    }
    return $cache = [
        'bank_name'      => (string)$data['bank_name'],
        'account_number' => (string)$data['account_number'],
        'account_name'   => (string)$data['account_holder'],
    ];
}

/** Instruksi transfer untuk satu tagihan. order_id dipakai sebagai berita transfer supaya mudah dicocokkan. */
function bankTransferInstructions(array $bank, string $order_id, int $amount): array {
    return $bank + ['amount' => $amount, 'transfer_note' => $order_id];
}

/**
 * Tier paket dari kolom app_services.tier (AC-42). Nama plan tidak lagi dipakai, jadi rename di dashboard
 * Movira tidak mengubah hak akses. Kolom kosong (baris yang belum di-backfill) jatuh ke aturan harga saja.
 */
function planTierOf(?string $tier, int $price): string {
    if (in_array($tier, [PLAN_TIER_STARTER, PLAN_TIER_PRO, PLAN_TIER_TEAM], true)) return $tier;
    return $price <= 0 ? PLAN_TIER_STARTER : PLAN_TIER_PRO;
}

// Clamps the day-of-month so Jan 31 + 1 month = Feb 28/29, not Mar 3.
function addBillingCycle(string $date, string $billing_cycle): string {
    $base = new DateTime($date);
    $day  = (int)$base->format('j');
    $base->modify('first day of this month');
    $base->modify($billing_cycle === 'yearly' ? '+1 year' : '+1 month');
    $base->setDate((int)$base->format('Y'), (int)$base->format('n'), min($day, (int)$base->format('t')));
    return $base->format('Y-m-d');
}

/**
 * The company's subscribed vs effective plan.
 * Returns tier (effective), subscribed_tier, plan_name, in_effect, policy_limit (null = unlimited),
 * payment_status and period_end.
 */
function getCompanyPlan($conn, string $company_id, bool $fresh = false): array {
    static $cache = [];
    if (!$fresh && isset($cache[$company_id])) return $cache[$company_id];

    $sub = dbOne($conn, "SELECT s.service_id, s.billing_cycle, s.payment_status, s.next_billing_date,
            svc.service_name, svc.service_price, svc.tier
        FROM " . CORE_SCHEMA . ".app_subscription s
        JOIN " . CORE_SCHEMA . ".app_services svc ON svc.service_id = s.service_id
        WHERE s.app_company_id = ? AND s.app_id = ? AND s.subscription_status = 'active'
        ORDER BY s.created_at DESC LIMIT 1", [$company_id, AGENTRA_APP_ID]);

    $plan = [
        'tier' => PLAN_TIER_STARTER, 'subscribed_tier' => PLAN_TIER_STARTER, 'plan_id' => $sub['service_id'] ?? null,
        'plan_name' => PLAN_TIER_LABEL[PLAN_TIER_STARTER], 'in_effect' => true, 'payment_status' => $sub['payment_status'] ?? null,
        'period_end' => $sub['next_billing_date'] ?? null, 'billing_cycle' => $sub['billing_cycle'] ?? null,
    ];

    if ($sub) {
        $subscribed = planTierOf($sub['tier'] ?? null, (int)$sub['service_price']);
        $plan['subscribed_tier'] = $subscribed;
        $plan['plan_name']       = $sub['service_name'];
        if ($subscribed !== PLAN_TIER_STARTER) {
            $paidAndCurrent = $sub['payment_status'] === 'paid'
                && $sub['next_billing_date'] !== null && $sub['next_billing_date'] >= date('Y-m-d');
            $plan['in_effect'] = $paidAndCurrent;
            $plan['tier']      = $paidAndCurrent ? $subscribed : PLAN_TIER_STARTER;
        }
    }
    $plan['policy_limit'] = $plan['tier'] === PLAN_TIER_STARTER ? STARTER_POLICY_LIMIT : null;

    return $cache[$company_id] = $plan;
}

function companyHasFeature($conn, string $company_id, string $feature): bool {
    $min = PLAN_FEATURE_MIN_TIER[$feature] ?? PLAN_TIER_STARTER;
    return PLAN_TIER_RANK[getCompanyPlan($conn, $company_id)['tier']] >= PLAN_TIER_RANK[$min];
}

/** Throws 403 ERR_PLAN_005 unless the company's effective plan includes the feature. */
function requirePlanFeature($conn, string $company_id, string $feature): void {
    if (companyHasFeature($conn, $company_id, $feature)) return;
    $required = PLAN_FEATURE_MIN_TIER[$feature] ?? PLAN_TIER_PRO;
    throw ApiException::from('ERR_PLAN_005', [
        'feature' => $feature, 'required_plan' => PLAN_TIER_LABEL[$required], 'required_tier' => $required,
    ]);
}

function countActivePolicies($conn, string $company_id): int {
    return (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.policies
        WHERE company_id = ? AND renewal_status NOT IN ('lapsed', 'cancelled')", [$company_id]);
}

/**
 * AC-43: kunci baris company (FOR UPDATE) supaya create polis paralel untuk company yang sama berjalan
 * berurutan. Harus dipanggil di dalam transaksi, sebelum assertPolicyQuota dan sebelum insert polis.
 */
function lockCompanyForQuota($conn, string $company_id): void {
    dbAll($conn, "SELECT company_id FROM " . CORE_SCHEMA . ".app_company
        WHERE company_id = ? AND app_id = ? FOR UPDATE", [$company_id, AGENTRA_APP_ID]);
}

/**
 * Throws 403 ERR_PLAN_006 if adding $adding more active policies would exceed the plan's cap.
 * Panggil di dalam transaksi setelah lockCompanyForQuota() (AC-43).
 */
function assertPolicyQuota($conn, string $company_id, int $adding = 1): void {
    $plan = getCompanyPlan($conn, $company_id);
    if ($plan['policy_limit'] === null) return;
    if (countActivePolicies($conn, $company_id) + $adding > $plan['policy_limit']) {
        throw ApiException::from('ERR_PLAN_006', [
            'plan' => PLAN_TIER_LABEL[$plan['tier']], 'limit' => $plan['policy_limit'], 'required_tier' => PLAN_TIER_PRO,
        ]);
    }
}

// Caller owns the transaction. Marks the subscription paid for a new period and syncs app_company.expired_at.
function activateSubscriptionFromPayment($conn, array $payment, string $now): string {
    $company_id    = $payment['company_id'];
    $service_id    = $payment['service_id'];
    $billing_cycle = $payment['billing_cycle'] === 'yearly' ? 'yearly' : 'monthly';
    $amount        = (int)$payment['amount'];
    $today         = date('Y-m-d');

    $existing = dbOne($conn, "SELECT subscription_id, service_id, subscription_status, payment_status, current_period_end, next_billing_date
        FROM " . CORE_SCHEMA . ".app_subscription
        WHERE app_company_id = ? AND app_id = ?
          AND subscription_status IN ('active', 'paused', 'pending', 'expired')
        ORDER BY created_at DESC LIMIT 1 FOR UPDATE", [$company_id, AGENTRA_APP_ID]);

    // Renewing the same plan early extends from the current period end; anything else starts today.
    $period_start = $today;
    if ($existing && $existing['subscription_status'] === 'active' && $existing['payment_status'] === 'paid' && $existing['service_id'] === $payment['service_id']) {
        $current_end = $existing['current_period_end'] ?? $existing['next_billing_date'];
        if ($current_end && $current_end > $today) $period_start = $current_end;
    }
    $period_end = addBillingCycle($period_start, $billing_cycle);

    if ($existing) {
        $subscription_id = $existing['subscription_id'];
        dbExec($conn, "UPDATE " . CORE_SCHEMA . ".app_subscription SET
                service_id = ?, billing_cycle = ?,
                subscription_status = 'active', payment_status = 'paid',
                start_date = ?, current_period_start = ?, current_period_end = ?,
                next_billing_date = ?,
                pricing_model_snapshot = 'fixed', price_snapshot = ?
            WHERE subscription_id = ?",
            [$service_id, $billing_cycle, $today, $period_start, $period_end, $period_end, $amount, $subscription_id]);
    } else {
        $subscription_id = generateUUID();
        dbExec($conn, "INSERT INTO " . CORE_SCHEMA . ".app_subscription
            (subscription_id, app_company_id, app_id, service_id, start_date, next_billing_date,
             billing_cycle, subscription_status, payment_status, current_period_start, current_period_end,
             pricing_model_snapshot, price_snapshot, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'active', 'paid', ?, ?, 'fixed', ?, ?)",
            [$subscription_id, $company_id, AGENTRA_APP_ID, $service_id, $today, $period_end,
             $billing_cycle, $period_start, $period_end, $amount, $now]);
    }

    dbExec($conn, "UPDATE " . CORE_SCHEMA . ".app_company SET expired_at = ?
        WHERE company_id = ? AND app_id = ?", [$period_end . ' 23:59:59', $company_id, AGENTRA_APP_ID]);

    return $subscription_id;
}
