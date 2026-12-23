<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/access.php';

if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
    jsonResponse(405, 'Method not allowed');
}

$authUser = requireAuth();
$userId   = mysqli_real_escape_string($conn, $authUser['sub'] ?? '');

// Otorisasi (AC-13): claim `role` di JWT berisi app_role_id (ID buram), bukan nama peran,
// jadi cek in_array(['admin','owner','manager']) tidak pernah cocok dan endpoint ini selalu 403.
// Interim, sama dengan checkout: non-sub-agent boleh; sub-agent (portal read-only) tidak.
// Model peran yang sebenarnya belum ada (lihat AM-12).
if (findSubAgentLogin($conn, $authUser) !== null) {
    throw ApiException::from('ERR_SUB_013');
}

$body         = input();
$newPlanId    = mysqli_real_escape_string($conn, trim($body['new_plan_id']   ?? ''));
$billingCycle = mysqli_real_escape_string($conn, trim($body['billing_cycle'] ?? ''));

if (!$newPlanId || !$billingCycle) {
    jsonResponse(400, 'new_plan_id dan billing_cycle wajib diisi.');
}

if (!in_array($billingCycle, ['monthly', 'yearly'], true)) {
    jsonResponse(400, 'billing_cycle harus monthly atau yearly.');
}

$userResult = mysqli_query($conn, "SELECT company_id FROM " . CORE_SCHEMA . ".app_user
    WHERE user_id = '$userId' LIMIT 1");

if (!$userResult || mysqli_num_rows($userResult) === 0) {
    jsonResponse(401, 'Token tidak valid atau sudah kedaluwarsa.');
}

$user      = mysqli_fetch_assoc($userResult);
$companyId = mysqli_real_escape_string($conn, $user['company_id']);

// Plan dibatasi ke app Agentra (AC-14b): tanpa app_id, service_id plan app lain bisa dipasang.
$planResult = mysqli_query($conn, "SELECT service_id, service_name, service_price
    FROM " . CORE_SCHEMA . ".app_services
    WHERE service_id = '$newPlanId' AND app_id = '" . AGENTRA_APP_ID . "' AND is_active = 1
    LIMIT 1");

if (!$planResult || mysqli_num_rows($planResult) === 0) {
    jsonResponse(400, 'Plan yang dipilih tidak valid atau tidak tersedia.');
}

$newPlan = mysqli_fetch_assoc($planResult);

// Paid plans are only activated by a confirmed payment (subscription/checkout + confirm-payment.php);
// this endpoint can only move a company down to a free plan.
if ((int)$newPlan['service_price'] > 0) {
    throw ApiException::from('ERR_SUB_008');
}

// Join ke app_services supaya harga plan saat ini diketahui (untuk menentukan apakah plan berbayar
// masih berlaku) dan difilter per app (AC-14c).
$subResult = mysqli_query($conn, "SELECT s.subscription_id, s.service_id, s.billing_cycle, s.payment_status,
        s.next_billing_date, svc.service_price
    FROM " . CORE_SCHEMA . ".app_subscription s
    JOIN " . CORE_SCHEMA . ".app_services svc ON svc.service_id = s.service_id
    WHERE s.app_company_id = '$companyId' AND s.app_id = '" . AGENTRA_APP_ID . "'
      AND s.subscription_status = 'active'
    ORDER BY s.created_at DESC
    LIMIT 1");

if (!$subResult || mysqli_num_rows($subResult) === 0) {
    jsonResponse(404, 'Tidak ada langganan aktif.');
}

$sub = mysqli_fetch_assoc($subResult);

if ($sub['service_id'] === $newPlanId && $sub['billing_cycle'] === $billingCycle) {
    jsonResponse(409, 'Anda sudah menggunakan plan ini.');
}

// Plan berbayar yang sudah dibayar dan masih berlaku: downgrade ke plan gratis baru berlaku saat
// periode berjalan habis (AC-14a). Baris tidak perlu diubah sekarang: setelah next_billing_date
// lewat, getCompanyPlan() sudah menurunkan company ke Starter dengan sendirinya.
$paidPeriodRunning = (int)$sub['service_price'] > 0
    && $sub['payment_status'] === 'paid'
    && $sub['next_billing_date'] !== null
    && $sub['next_billing_date'] >= date('Y-m-d');

if ($paidPeriodRunning) {
    jsonResponse(200, 'Perubahan plan berhasil. Akan berlaku mulai ' . date('j F Y', strtotime($sub['next_billing_date'])) . '.', [
        'subscription_id'       => $sub['subscription_id'],
        'new_plan_id'           => $newPlan['service_id'],
        'new_plan_name'         => $newPlan['service_name'],
        'billing_cycle'         => $billingCycle,
        'effective_date'        => $sub['next_billing_date'],
        'effective_immediately' => false,
        'new_price_idr'         => (int)$newPlan['service_price'],
    ]);
}

// Tidak ada periode berbayar yang perlu dilindungi (sudah gratis atau sudah lewat): langsung berlaku.
$subId = mysqli_real_escape_string($conn, $sub['subscription_id']);

// Check the UPDATE return value directly — mysqli_errno reflects the LAST
// query on the connection, which may be from a prior unrelated query.
$ok = mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_subscription
    SET service_id = '$newPlanId', billing_cycle = '$billingCycle', payment_status = 'paid'
    WHERE subscription_id = '$subId'");

if (!$ok) {
    error_log('change-plan UPDATE failed: ' . mysqli_error($conn));
    jsonResponse(500, 'Gagal memperbarui langganan');
}

jsonResponse(200, 'Perubahan plan berhasil dan langsung berlaku.', [
    'subscription_id'       => $sub['subscription_id'],
    'new_plan_id'           => $newPlan['service_id'],
    'new_plan_name'         => $newPlan['service_name'],
    'billing_cycle'         => $billingCycle,
    'effective_date'        => date('Y-m-d'),
    'effective_immediately' => true,
    'new_price_idr'         => (int)$newPlan['service_price'],
]);
