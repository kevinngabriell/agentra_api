<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// GET /api/v1/subscription/payments/{payment_id} — one checkout's status (polled after the user pays).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/subscription.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
}

$authUser   = requireAuth();
$company_id = $authUser['company_id'] ?? null;
if (!$company_id) jsonError('ERR_PLAN_015', 422, 'company_id wajib diisi');
$company_id = mysqli_real_escape_string($conn, $company_id);
$payment_id = mysqli_real_escape_string($conn, (string)($parts[4] ?? ''));
if ($payment_id === '') throw ApiException::from('ERR_SUB_010');

mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET status = 'expired'
    WHERE company_id = '$company_id' AND status = 'pending' AND expires_at IS NOT NULL AND expires_at < NOW()");

$res = mysqli_query($conn, "SELECT id AS payment_id, order_id, service_id, subscription_id, amount, billing_cycle,
        status, expires_at, paid_at, activated_at, created_at
    FROM " . APP_SCHEMA . ".subscription_payment WHERE id = '$payment_id' AND company_id = '$company_id' LIMIT 1");
$payment = $res ? mysqli_fetch_assoc($res) : null;
if (!$payment) throw ApiException::from('ERR_SUB_010');

$payment['amount']       = (int)$payment['amount'];
$payment['is_activated'] = $payment['activated_at'] !== null;
if ($payment['status'] === 'pending') {
    $bank = billingBankAccount($conn);
    $payment['bank_transfer'] = $bank ? bankTransferInstructions($bank, $payment['order_id'], $payment['amount']) : null;
}

jsonResponse(200, 'Pembayaran ditemukan', $payment);
