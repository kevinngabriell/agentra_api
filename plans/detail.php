<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';

// Require auth — the plan detail endpoint is not public.
$authUser = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
}

$planId = mysqli_real_escape_string($conn, trim($action ?? ''));

if (!$planId) {
    jsonError('ERR_PLAN_007', 422, 'plan_id wajib diisi');
}

$result = mysqli_query($conn, "SELECT service_id, service_name, service_description, service_price, billing_cycle, is_active
    FROM " . CORE_SCHEMA . ".app_services
    WHERE service_id = '$planId' AND app_id = '" . AGENTRA_APP_ID . "'
    LIMIT 1");

if (!$result || mysqli_num_rows($result) === 0) {
    jsonError('ERR_PLAN_008', 404, 'Paket tidak ditemukan');
}

$svc      = mysqli_fetch_assoc($result);
$sid      = mysqli_real_escape_string($conn, $svc['service_id']);
$features = [];

$fResult = mysqli_query($conn, "SELECT feature_text, sort_order
    FROM " . CORE_SCHEMA . ".app_service_features
    WHERE service_id = '$sid'
    ORDER BY sort_order ASC");

if ($fResult) {
    while ($f = mysqli_fetch_assoc($fResult)) {
        $features[] = [
            'label'      => $f['feature_text'],
            'sort_order' => (int)$f['sort_order'],
        ];
    }
}

jsonResponse(200, 'OK', [
    'plan_id'       => $svc['service_id'],
    'name'          => $svc['service_name'],
    'tagline'       => $svc['service_description'],
    'price_idr'     => (int)$svc['service_price'],
    'billing_cycle' => $svc['billing_cycle'],
    'is_available'  => (bool)$svc['is_active'],
    'features'      => $features,
]);
