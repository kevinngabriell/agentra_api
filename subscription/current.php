<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/subscription.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
}

$authUser = requireAuth();
$userId   = trim($authUser['sub'] ?? '');

$user = dbOne($conn, "SELECT company_id FROM " . CORE_SCHEMA . ".app_user
    WHERE user_id = ? AND app_id = ? LIMIT 1", [$userId, AGENTRA_APP_ID]);

if (!$user) {
    jsonError('ERR_PLAN_011', 401, 'Token autentikasi tidak valid atau sudah kedaluwarsa');
}

$companyId = trim($user['company_id']);

$sub = dbOne($conn, "SELECT s.subscription_id, s.service_id, s.billing_cycle, s.subscription_status,
        s.start_date, s.next_billing_date, s.payment_status,
        svc.service_name, svc.service_price
    FROM " . CORE_SCHEMA . ".app_subscription s
    JOIN " . CORE_SCHEMA . ".app_services svc ON s.service_id = svc.service_id
    WHERE s.app_company_id = ? AND s.subscription_status = 'active'
    ORDER BY s.created_at DESC
    LIMIT 1", [$companyId]);

if (!$sub) {
    jsonError('ERR_PLAN_013', 404, 'Tidak ada langganan aktif.');
}

$plan = getCompanyPlan($conn, $companyId);

$periodEnd = date('Y-m-d', strtotime($sub['next_billing_date'] . ' -1 day'));

// A pending (unexpired) checkout lets the web app resume payment instead of starting a new one.
dbExec($conn, "UPDATE {app}.subscription_payment SET status = 'expired'
    WHERE company_id = ? AND status = 'pending' AND expires_at IS NOT NULL AND expires_at < NOW()", [$companyId]);
$pending = dbOne($conn, "SELECT id AS payment_id, order_id, service_id, amount, status, expires_at
    FROM {app}.subscription_payment
    WHERE company_id = ? AND status = 'pending' ORDER BY created_at DESC LIMIT 1", [$companyId]);
if ($pending) {
    $pending['amount']        = (int)$pending['amount'];
    $bank = billingBankAccount($conn);
    $pending['bank_transfer'] = $bank ? bankTransferInstructions($bank, $pending['order_id'], $pending['amount']) : null;
}

jsonResponse(200, 'OK', [
    'subscription_id'      => $sub['subscription_id'],
    'plan'                 => [
        'plan_id'   => $sub['service_id'],
        'name'      => $sub['service_name'],
        'price_idr' => (int)$sub['service_price'],
    ],
    'billing_cycle'        => $sub['billing_cycle'],
    'status'               => $sub['subscription_status'],
    'payment_status'       => $sub['payment_status'],
    'current_period_start' => $sub['start_date'],
    'current_period_end'   => $periodEnd,
    'next_billing_date'    => $sub['next_billing_date'],
    // What the company can actually use right now (falls back to Starter while a paid plan is unpaid or lapsed).
    'effective'            => [
        'tier'            => $plan['tier'],
        'plan_name'       => PLAN_TIER_LABEL[$plan['tier']],
        'subscribed_tier' => $plan['subscribed_tier'],
        'in_effect'       => $plan['in_effect'],
        'policy_limit'    => $plan['policy_limit'],
        'features'        => array_keys(array_filter(PLAN_FEATURE_MIN_TIER, fn($min) => PLAN_TIER_RANK[$plan['tier']] >= PLAN_TIER_RANK[$min])),
    ],
    'pending_payment'      => $pending,
    'usage'                => [
        'active_policy_count' => countActivePolicies($conn, $companyId),
    ],
]);
