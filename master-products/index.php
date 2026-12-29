<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/product_types.php';
require_once __DIR__ . '/../helpers/risk_details.php'; // RISK_FIELDS, used by productTypeCatalog()
require_once __DIR__ . '/../helpers/db.php';

/** Batas panjang field teks produk master (karakter, setelah trim). Field array ditolak di handler masing-masing. */
const PRODUCT_TEXT_MAX = ['product_code' => 50, 'product_name' => 150, 'policy_prefixes' => 100];

/**
 * Validasi field teks produk: panjang maksimum (ERR_V21_003) dan format awalan polis.
 * Awalan polis: angka/kode dipisah koma, mis. "01,08,88" (sama dengan validasi di form).
 */
function assertProductTextLengths(array $input): void {
    foreach (PRODUCT_TEXT_MAX as $field => $max) {
        if (isset($input[$field]) && !is_array($input[$field])) {
            inText($input, $field, $max);
        }
    }

    if (isset($input['policy_prefixes']) && is_string($input['policy_prefixes'])) {
        $prefixes = trim($input['policy_prefixes']);
        if ($prefixes !== '' && !preg_match('/^[^,\s]+(\s*,\s*[^,\s]+)*$/', $prefixes)) {
            jsonError('ERR_COMMON_001', 422, 'policy_prefixes harus dipisahkan koma, contoh: 01,08,88', ['fields' => ['policy_prefixes' => 'format tidak valid']]);
        }
    }

    // Kode produk: hanya huruf kecil, angka, - dan _ (sama dengan form). Huruf besar ditolak, tidak diubah diam-diam.
    if (isset($input['product_code']) && is_string($input['product_code'])) {
        if (!preg_match('/^[a-z0-9_-]+$/', trim($input['product_code']))) {
            jsonError('ERR_COMMON_001', 422, 'product_code hanya boleh huruf kecil, angka, - dan _ tanpa spasi', ['fields' => ['product_code' => 'format tidak valid']]);
        }
    }
}

/** How many policies of the company use this product code (policies.product_type holds the code). AM-34. */
function productCodeUsage($conn, $company_id, string $code): int {
    return (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.policies WHERE company_id = ? AND product_type = ?", [(string)$company_id, $code]);
}

// --- PRODUCT TYPES (fixed list + per-type form options) ---
function getProductTypes() {
    listResponse('Jenis produk ditemukan', productTypeCatalog());
}

/** v2.5.0: a product can only belong to an insurer of the same company. */
function assertInsurerOfCompany($conn, string $insurer_id, $company_id): void {
    $ok = dbOne($conn, "SELECT 1 FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? LIMIT 1", [$insurer_id, (string)$company_id]);
    if (!$ok) {
        jsonError('ERR_PROD_017', 422, 'Perusahaan asuransi tidak ditemukan', ['fields' => ['insurer_id' => 'tidak valid']]);
    }
}

// --- GET ALL ---
function getAllMasterProducts($conn, $company_id) {
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $result = mysqli_query($conn,
        "SELECT product_id, insurer_id, product_code, product_name, product_type, commission_rate,
                default_tax_rate, policy_prefixes, is_active,
                created_by, created_at, updated_by, updated_at
         FROM " . APP_SCHEMA . ".master_products
         WHERE company_id = '$company_id'
         ORDER BY product_name ASC"
    );

    // An empty list is a 404 ERR_COMMON_020 (listResponse).
    $rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    listResponse($rows ? 'Produk ditemukan' : 'Produk tidak ditemukan', $rows);
}

// --- CREATE ---
function createMasterProduct($conn, $input, $username, $company_id) {
    $username = mysqli_real_escape_string($conn, (string)$username);
    foreach (['product_code', 'product_name', 'commission_rate'] as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonError('ERR_COMMON_001', 422, "$field wajib diisi", ['fields' => [$field => 'wajib diisi']]);
        }
    }

    assertProductTextLengths($input);

    $insurer_id = trim((string)($input['insurer_id'] ?? ''));
    if ($insurer_id === '') {
        jsonError('ERR_COMMON_001', 422, 'insurer_id wajib diisi', ['fields' => ['insurer_id' => 'wajib diisi']]);
    }
    assertInsurerOfCompany($conn, $insurer_id, $company_id);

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

    $insurer_sql = mysqli_real_escape_string($conn, $insurer_id);
    $dup = mysqli_query($conn,
        "SELECT 1 FROM " . APP_SCHEMA . ".master_products
         WHERE company_id = '$company_id' AND insurer_id = '$insurer_sql' AND product_code = '$product_code' LIMIT 1"
    );
    if (!$dup) { jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.'); return; }
    if (mysqli_num_rows($dup) > 0) {
        jsonError('ERR_PROD_013', 409, 'Produk master dengan kode ini sudah ada untuk perusahaan asuransi ini');
    }

    $product_id = 'prod_' . bin2hex(random_bytes(10)); // AC-39
    $now        = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".master_products
                (product_id, company_id, insurer_id, product_code, product_name, product_type,
                 commission_rate, default_tax_rate, policy_prefixes, created_by, created_at)
            VALUES
                ('$product_id', '$company_id', '$insurer_sql', '$product_code', '$product_name', '$product_type',
                 $commission_rate, $default_tax_rate, $policy_prefixes_sql, '$username', '$now')";

    if (mysqli_query($conn, $sql)) {
        jsonResponse(201, 'Produk dibuat', ['product_id' => $product_id]);
    } else {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
}

// --- GET DETAIL ---
function getMasterProductDetail($conn, $product_id, $company_id) {
    $product_id = mysqli_real_escape_string($conn, $product_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $result = mysqli_query($conn,
        "SELECT product_id, insurer_id, product_code, product_name, product_type, commission_rate,
                default_tax_rate, policy_prefixes, is_active,
                created_by, created_at, updated_by, updated_at
         FROM " . APP_SCHEMA . ".master_products
         WHERE product_id = '$product_id' AND company_id = '$company_id' LIMIT 1"
    );

    if (!$result || mysqli_num_rows($result) === 0) {
        jsonError('ERR_PROD_014', 404, 'Produk master tidak ditemukan');
    }

    jsonResponse(200, 'Produk ditemukan', mysqli_fetch_assoc($result));
}

// --- UPDATE ---
function updateMasterProduct($conn, $product_id, $input, $username, $company_id) {
    $username = mysqli_real_escape_string($conn, (string)$username);
    $product_id = mysqli_real_escape_string($conn, $product_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $check = mysqli_query($conn,
        "SELECT product_code, insurer_id FROM " . APP_SCHEMA . ".master_products
         WHERE product_id = '$product_id' AND company_id = '$company_id' LIMIT 1"
    );
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_PROD_014', 404, 'Produk master tidak ditemukan');
    }
    $current = mysqli_fetch_assoc($check);
    assertProductTextLengths($input);
    $updates = [];

    // v2.5.0: the (insurer, code) pair must stay unique. Checked whenever either part changes.
    $finalCode     = $current['product_code'];
    $finalInsurer  = (string)$current['insurer_id'];
    $codeChanged   = false;
    $insurerChanged = false;

    if (isset($input['insurer_id'])) {
        $newInsurer = trim((string)$input['insurer_id']);
        if ($newInsurer === '') {
            jsonError('ERR_COMMON_001', 422, 'insurer_id tidak boleh kosong', ['fields' => ['insurer_id' => 'wajib diisi']]);
        }
        assertInsurerOfCompany($conn, $newInsurer, $company_id);
        if ($newInsurer !== $finalInsurer) {
            $finalInsurer = $newInsurer;
            $insurerChanged = true;
            $updates[] = "insurer_id = '" . mysqli_real_escape_string($conn, $newInsurer) . "'";
        }
    }

    if (isset($input['product_code'])) {
        $code = strtolower(trim(mysqli_real_escape_string($conn, $input['product_code'])));
        if ($code !== $current['product_code']) {
            $codeChanged = true;
            $finalCode = $code;
            // AM-34: policies.product_type stores the code. Renaming it would strand those policies from their product line.
            if ($used = productCodeUsage($conn, $company_id, $current['product_code'])) {
                jsonError('ERR_COMMON_008', 409, "Kode produk dipakai oleh $used polis dan tidak dapat diganti. Nonaktifkan produk (is_active = 0) dan buat yang baru.");
            }
        }
        $updates[] = "product_code = '$code'";
    }

    if ($codeChanged || $insurerChanged) {
        $dup = mysqli_query($conn,
            "SELECT 1 FROM " . APP_SCHEMA . ".master_products
             WHERE company_id = '$company_id' AND insurer_id = '" . mysqli_real_escape_string($conn, $finalInsurer) . "'
               AND product_code = '" . mysqli_real_escape_string($conn, $finalCode) . "' AND product_id != '$product_id' LIMIT 1"
        );
        if (!$dup) { jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.'); return; }
        if (mysqli_num_rows($dup) > 0) {
            jsonError('ERR_PROD_013', 409, 'Produk master dengan kode ini sudah ada untuk perusahaan asuransi ini');
        }
    }

    if (isset($input['product_name'])) {
        if (trim((string)$input['product_name']) === '') {
            jsonError('ERR_COMMON_001', 422, 'product_name tidak boleh kosong', ['fields' => ['product_name' => 'wajib diisi']]);
        }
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
        jsonResponse(200, 'Produk berhasil diperbarui');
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
        jsonResponse(200, 'Produk berhasil dihapus');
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

} catch (ApiException $e) {
    throw $e;
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log($e->getMessage());
    Response::internalError();
}
