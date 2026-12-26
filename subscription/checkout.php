<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// POST /api/v1/subscription/checkout  { "service_id": "<plan_id>" }
// Membuat tagihan pending dan mengembalikan rekening tujuan transfer manual. Paket diaktifkan setelah
// admin mengonfirmasi transfer lewat subscription/confirm-payment.php, bukan oleh request ini.

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/subscription.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
}

$authUser   = requireAuth();
$company_id = $authUser['company_id'] ?? null;
if (!$company_id) jsonError('ERR_PLAN_015', 422, 'company_id wajib diisi');

// Self-registered owners hold the plain 'user' role, so the role can't gate this; a sub-agent login
// (read-only portal) must never be able to buy or change the company's plan.
require_once __DIR__ . '/../helpers/access.php';
if (findSubAgentLogin($conn, $authUser) !== null) {
    throw ApiException::from('ERR_SUB_013');
}
requireRole($conn, $authUser, ROLES_OWNER); // AC-13: peran dari app_role, owner/user saja

$company_id = mysqli_real_escape_string($conn, $company_id);
$username   = mysqli_real_escape_string($conn, (string)($authUser['sub'] ?? ''));
$input      = input();
$service_id = mysqli_real_escape_string($conn, trim((string)($input['service_id'] ?? '')));
if ($service_id === '') throw ApiException::from('ERR_COMMON_001', ['field' => 'service_id']);

$bank = billingBankAccount($conn);
if ($bank === null) {
    jsonError('ERR_PLAN_016', 503, 'Pembayaran belum tersedia. Silakan hubungi kami.');
}

$svcRes  = mysqli_query($conn, "SELECT service_id, service_name, service_price, billing_cycle, pricing_model
    FROM " . CORE_SCHEMA . ".app_services
    WHERE service_id = '$service_id' AND app_id = '" . AGENTRA_APP_ID . "' AND is_active = 1 LIMIT 1");
$service = $svcRes ? mysqli_fetch_assoc($svcRes) : null;
if (!$service) throw ApiException::from('ERR_SUB_004');

$amount = (int)$service['service_price'];
if (($service['pricing_model'] ?? 'fixed') !== 'fixed' || !in_array($service['billing_cycle'], ['monthly', 'yearly'], true) || $amount <= 0) {
    throw ApiException::from('ERR_SUB_011');
}

mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET status = 'expired'
    WHERE company_id = '$company_id' AND status = 'pending' AND expires_at IS NOT NULL AND expires_at < NOW()");

$now           = date('Y-m-d H:i:s');
$expiresAt     = date('Y-m-d H:i:s', time() + SUBSCRIPTION_PAYMENT_EXPIRES_IN_HOURS * 3600);
$payment_id    = 'spy_' . bin2hex(random_bytes(8));
$order_id      = 'AGT-SUB-' . strtoupper(bin2hex(random_bytes(6)));
$billing_cycle = $service['billing_cycle'];

mysqli_begin_transaction($conn);
try {
    $dup = mysqli_query($conn, "SELECT id AS payment_id, order_id, expires_at
        FROM " . APP_SCHEMA . ".subscription_payment WHERE company_id = '$company_id' AND status = 'pending' LIMIT 1 FOR UPDATE");
    $existing = $dup ? mysqli_fetch_assoc($dup) : null;
    if ($existing) {
        mysqli_rollback($conn);
        throw ApiException::from('ERR_SUB_009', $existing);
    }
    mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".subscription_payment
        (id, company_id, service_id, order_id, amount, billing_cycle, status, expires_at, created_by, created_at, updated_at)
        VALUES ('$payment_id', '$company_id', '$service_id', '$order_id', $amount, '$billing_cycle', 'pending', '$expiresAt', '$username', '$now', '$now')");
    mysqli_commit($conn);
} catch (mysqli_sql_exception $e) {
    mysqli_rollback($conn);
    // The unique index on pending_company_key rejects a concurrent second pending payment.
    if ($e->getCode() === 1062) throw ApiException::from('ERR_SUB_009');
    throw $e;
}

jsonResponse(201, 'Pembayaran dibuat', [
    'payment_id'    => $payment_id,
    'order_id'      => $order_id,
    'service_id'    => $service['service_id'],
    'service_name'  => $service['service_name'],
    'amount'        => $amount,
    'status'        => 'pending',
    'bank_transfer' => bankTransferInstructions($bank, $order_id, $amount),
    'expires_at'    => $expiresAt,
]);
