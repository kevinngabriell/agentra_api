<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';

// Katalog paket sengaja publik (halaman harga dan pendaftaran), keputusan ini didokumentasikan di
// API_DOCUMENTATION.md (AC-35). app_id TIDAK lagi diambil dari query string: katalog yang dikembalikan
// selalu milik Agentra, bukan app Movira lain yang memakai tabel app_services yang sama.

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
}

$result = mysqli_query($conn, "SELECT service_id, service_name, service_description, service_price, billing_cycle, is_active
    FROM " . CORE_SCHEMA . ".app_services
    WHERE app_id = '" . AGENTRA_APP_ID . "' AND is_active = 1
    ORDER BY service_price ASC");

if (!$result) {
    error_log('plans/index DB error: ' . mysqli_error($conn));
    jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
}

$services = mysqli_fetch_all($result, MYSQLI_ASSOC);

// AC-35: fitur seluruh paket diambil dalam satu query (sebelumnya satu query per paket / N+1).
$featuresByService = [];
if ($services) {
    $ids = array_map(fn($s) => "'" . mysqli_real_escape_string($conn, (string)$s['service_id']) . "'", $services);
    $fResult = mysqli_query($conn, "SELECT service_id, feature_text, sort_order
        FROM " . CORE_SCHEMA . ".app_service_features
        WHERE service_id IN (" . implode(', ', $ids) . ")
        ORDER BY service_id, sort_order ASC");

    if ($fResult) {
        while ($f = mysqli_fetch_assoc($fResult)) {
            $featuresByService[$f['service_id']][] = [
                'label'      => $f['feature_text'],
                'sort_order' => (int)$f['sort_order'],
            ];
        }
    }
}

$data = [];
foreach ($services as $svc) {
    $data[] = [
        'plan_id'       => $svc['service_id'],
        'name'          => $svc['service_name'],
        'tagline'       => $svc['service_description'],
        'price_idr'     => (int)$svc['service_price'],
        'billing_cycle' => $svc['billing_cycle'],
        'is_available'  => (bool)$svc['is_active'],
        'features'      => $featuresByService[$svc['service_id']] ?? [],
    ];
}

jsonResponse(200, 'OK', $data);
