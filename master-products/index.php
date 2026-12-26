<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/product_types.php';
require_once __DIR__ . '/../helpers/risk_details.php'; // RISK_FIELDS, used by productTypeCatalog()
require_once __DIR__ . '/../helpers/db.php';

/** How many policies of the company use this product code (policies.product_type holds the code). AM-34. */
function productCodeUsage($conn, $company_id, string $code): int {
    return (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.policies WHERE company_id = ? AND product_type = ?", [(string)$company_id, $code]);
}

// --- PRODUCT TYPES (fixed list + per-type form options) ---
function getProductTypes() {
    jsonResponse(200, 'Product types found', ['data' => productTypeCatalog()]);
}

// --- GET ALL ---
function getAllMasterProducts($conn, $company_id) {
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $result = mysqli_query($conn,
        "SELECT product_id, product_code, product_name, product_type, commission_rate,
                default_tax_rate, policy_prefixes, is_active,
                created_by, created_at, updated_by, updated_at
         FROM " . APP_SCHEMA . ".master_products
         WHERE company_id = '$company_id'
         ORDER BY product_name ASC"
    );

    // An empty list is a 200 with an empty array, not a 404 (AM-54).
    $rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    jsonResponse(200, $rows ? 'Master products found' : 'No master products found', ['data' => $rows]);
}

// --- CREATE ---
function createMasterProduct($conn, $input, $username, $company_id) {
    $username = mysqli_real_escape_string($conn, (string)$username);
    foreach (['product_code', 'product_name', 'commission_rate'] as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonError('ERR_COMMON_001', 422, "$field wajib diisi", ['fields' => [$field => 'wajib diisi']]);
        }
    }

    $product_type = strtolower(trim((string)($input['product_type'] ?? '')));
    if (!isValidProductType($product_type)) {
        jsonError('ERR_COMMON_001', 422, 'product_type wajib diisi dan harus salah satu dari: ' . implode(', ', array_keys(PRODUCT_TYPES)), ['fields' => ['product_type' => 'wajib diisi']]);
    }

    $product_code    = strtolower(trim(mysqli_real_escape_string($conn, $input['product_code'])));
    $product_name    = trim(mysqli_real_escape_string($conn, $input['product_name']));
    $commission_rate = $input['commission_rate'];

    if (!is_numeric($commission_rate) || $commission_rate < 0 || $commission_rate > 100) {
        jsonError('ERR_PROD_010', 422, 'commission_rate harus angka antara 0 dan 100');
    }
    $commission_rate = number_format((float)$commission_rate, 2, '.', '');

    // [NEW v1.1] default_tax_rate: decimal 0–1 (e.g. 0.0250 = 2.5% PPh). Defaults to 0.025.
    $default_tax_rate = 0.025;
    if (isset($input['default_tax_rate']) && $input['default_tax_rate'] !== '') {
        $t = (float)$input['default_tax_rate'];
        if ($t < 0 || $t > 1) {
            jsonError('ERR_PROD_011', 422, 'default_tax_rate harus desimal antara 0 dan 1 (mis. 0.025 = 2.5%)');
        }
        $default_tax_rate = $t;
    }
    $default_tax_rate = number_format($default_tax_rate, 4, '.', '');

    if (isset($input['policy_prefixes']) && is_array($input['policy_prefixes'])) {
        jsonError('ERR_PROD_012', 422, 'policy_prefixes harus berupa teks');
    }

    $policy_prefixes_sql = 'NULL';
    if (isset($input['policy_prefixes']) && trim($input['policy_prefixes']) !== '') {
        $policy_prefixes_sql = "'" . mysqli_real_escape_string($conn, trim($input['policy_prefixes'])) . "'";
    }

    $dup = mysqli_query($conn,
        "SELECT 1 FROM " . APP_SCHEMA . ".master_products
         WHERE company_id = '$company_id' AND product_code = '$product_code' LIMIT 1"
    );
    if (!$dup) { jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.'); return; }
    if (!$dup || mysqli_num_rows($dup) > 0) {
        jsonError('ERR_PROD_013', 409, 'Produk master dengan kode ini sudah ada');
    }

    $product_id = 'prod_' . bin2hex(random_bytes(10)); // AC-39
    $now        = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".master_products
                (product_id, company_id, product_code, product_name, product_type,
                 commission_rate, default_tax_rate, policy_prefixes, created_by, created_at)
            VALUES
                ('$product_id', '$company_id', '$product_code', '$product_name', '$product_type',
                 $commission_rate, $default_tax_rate, $policy_prefixes_sql, '$username', '$now')";

    if (mysqli_query($conn, $sql)) {
        jsonResponse(201, 'Master product created', ['product_id' => $product_id]);
    } else {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
}

// --- GET DETAIL ---
function getMasterProductDetail($conn, $product_id, $company_id) {
    $product_id = mysqli_real_escape_string($conn, $product_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $result = mysqli_query($conn,
        "SELECT product_id, product_code, product_name, product_type, commission_rate,
                default_tax_rate, policy_prefixes, is_active,
                created_by, created_at, updated_by, updated_at
         FROM " . APP_SCHEMA . ".master_products
         WHERE product_id = '$product_id' AND company_id = '$company_id' LIMIT 1"
    );

    if (!$result || mysqli_num_rows($result) === 0) {
        jsonError('ERR_PROD_014', 404, 'Produk master tidak ditemukan');
    }

    jsonResponse(200, 'Master product found', mysqli_fetch_assoc($result));
}

// --- UPDATE ---
function updateMasterProduct($conn, $product_id, $input, $username, $company_id) {
    $username = mysqli_real_escape_string($conn, (string)$username);
    $product_id = mysqli_real_escape_string($conn, $product_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $check = mysqli_query($conn,
        "SELECT product_code FROM " . APP_SCHEMA . ".master_products
         WHERE product_id = '$product_id' AND company_id = '$company_id' LIMIT 1"
    );
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_PROD_014', 404, 'Produk master tidak ditemukan');
    }
    $current = mysqli_fetch_assoc($check);
    $updates = [];

    if (isset($input['product_code'])) {
        $code = strtolower(trim(mysqli_real_escape_string($conn, $input['product_code'])));
        if ($code !== $current['product_code']) {
            $dup = mysqli_query($conn,
                "SELECT 1 FROM " . APP_SCHEMA . ".master_products
                 WHERE company_id = '$company_id' AND product_code = '$code' AND product_id != '$product_id' LIMIT 1"
            );
            if (!$dup) { jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.'); return; }
            if (!$dup || mysqli_num_rows($dup) > 0) {
                jsonError('ERR_PROD_013', 409, 'Produk master dengan kode ini sudah ada');
            }
            // AM-34: policies.product_type stores the code. Renaming it would strand those policies from their product line.
            if ($used = productCodeUsage($conn, $company_id, $current['product_code'])) {
                jsonError('ERR_COMMON_008', 409, "Kode produk dipakai oleh $used polis dan tidak dapat diganti. Nonaktifkan produk (is_active = 0) dan buat yang baru.");
            }
        }
        $updates[] = "product_code = '$code'";
    }

    if (isset($input['product_name'])) {
        $name = trim(mysqli_real_escape_string($conn, $input['product_name']));
        $updates[] = "product_name = '$name'";
    }

    if (isset($input['product_type'])) {
        $type = strtolower(trim((string)$input['product_type']));
        if (!isValidProductType($type)) {
            jsonError('ERR_COMMON_001', 422, 'product_type harus salah satu dari: ' . implode(', ', array_keys(PRODUCT_TYPES)), ['fields' => ['product_type' => 'tidak valid']]);
        }
        $updates[] = "product_type = '$type'";
    }

    if (isset($input['commission_rate'])) {
        $rate = $input['commission_rate'];
        if (!is_numeric($rate) || $rate < 0 || $rate > 100) {
            jsonError('ERR_PROD_010', 422, 'commission_rate harus angka antara 0 dan 100');
        }
        $updates[] = "commission_rate = " . number_format((float)$rate, 2, '.', '');
    }

    // [NEW v1.1] Update default PPh rate for this product type.
    if (isset($input['default_tax_rate']) && $input['default_tax_rate'] !== '') {
        $t = (float)$input['default_tax_rate'];
        if ($t < 0 || $t > 1) {
            jsonError('ERR_PROD_011', 422, 'default_tax_rate harus desimal antara 0 dan 1 (mis. 0.025 = 2.5%)');
        }
        $updates[] = "default_tax_rate = " . number_format($t, 4, '.', '');
    }

    if (array_key_exists('policy_prefixes', $input)) {
        if (is_array($input['policy_prefixes'])) {
            jsonError('ERR_PROD_012', 422, 'policy_prefixes harus berupa teks');
        }
        $val = trim($input['policy_prefixes'] ?? '');
        $updates[] = $val !== ''
            ? "policy_prefixes = '" . mysqli_real_escape_string($conn, $val) . "'"
            : "policy_prefixes = NULL";
    }

    if (isset($input['is_active'])) {
        $updates[] = "is_active = " . ($input['is_active'] ? 1 : 0);
    }

    if (empty($updates)) {
        jsonError('ERR_PROD_015', 422, 'Tidak ada field yang diubah');
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".master_products SET " . implode(', ', $updates) . " WHERE product_id = '$product_id' AND company_id = '$company_id'")) {
        jsonResponse(200, 'Master product updated successfully');
    } else {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
}

// --- DELETE ---
function deleteMasterProduct($conn, $product_id, $company_id) {
    $product_id = mysqli_real_escape_string($conn, $product_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $check = mysqli_query($conn,
        "SELECT 1 FROM " . APP_SCHEMA . ".master_products WHERE product_id = '$product_id' AND company_id = '$company_id' LIMIT 1"
    );
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_PROD_014', 404, 'Produk master tidak ditemukan');
    }

    // AM-34: a product still used by policies cannot be removed; deactivating it keeps those policies' product line.
    $code = dbValue($conn, "SELECT product_code FROM {app}.master_products WHERE product_id = ? AND company_id = ?", [$product_id, $company_id]);
    if ($code !== null && ($used = productCodeUsage($conn, $company_id, (string)$code))) {
        jsonError('ERR_COMMON_008', 409, "Produk dipakai oleh $used polis dan tidak dapat dihapus. Nonaktifkan produk (is_active = 0) saja.");
    }

    if (mysqli_query($conn, "DELETE FROM " . APP_SCHEMA . ".master_products WHERE product_id = '$product_id' AND company_id = '$company_id'")) {
        jsonResponse(200, 'Master product deleted successfully');
    } else {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = authUserId($authUser);

if (!$company_id) {
    jsonError('ERR_PROD_016', 422, 'company_id wajib diisi');
    exit;
}

$product_id = !empty($action) ? $action : null;

try {
    $conn = getConn();

    if ($product_id) {
        switch ($method) {
            case 'GET':
                if ($product_id === 'types') { getProductTypes(); break; }
                getMasterProductDetail($conn, $product_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateMasterProduct($conn, $product_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteMasterProduct($conn, $product_id, $company_id);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllMasterProducts($conn, $company_id);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createMasterProduct($conn, $input, $username, $company_id);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }
    }

} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log($e->getMessage());
    Response::internalError();
}
