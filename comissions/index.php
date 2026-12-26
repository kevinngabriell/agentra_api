<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/product_types.php';
require_once __DIR__ . '/../helpers/access.php';

// Product types come from the single source in helpers/product_types.php (AM-56). The old
// hardcoded list (fire, motorcycle, car...) never matched master_products, which uses PRODUCT_TYPES (AM-49).

// --- GET ALL ---
function getAllCommissionRates($conn, $company_id, $insurer_id = null) {
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $where = "i.company_id = '$company_id'";
    if ($insurer_id !== null) {
        $insurer_id = mysqli_real_escape_string($conn, $insurer_id);
        $where .= " AND r.insurer_id = '$insurer_id'";
    }

    $result = mysqli_query($conn,
        "SELECT r.rate_id, r.insurer_id, i.name AS insurer_name, i.short_name AS insurer_short_name,
                r.product_type, r.rate_percent, r.created_by, r.created_at, r.updated_by, r.updated_at
         FROM " . APP_SCHEMA . ".insurer_commission_rates r
         JOIN " . APP_SCHEMA . ".insurers i ON i.insurer_id = r.insurer_id
         WHERE $where
         ORDER BY i.name ASC, r.product_type ASC"
    );

    // An empty list is a 200 with an empty array, not a 404 (AM-54).
    $rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    jsonResponse(200, $rows ? 'Commission rates found' : 'No commission rates', ['data' => $rows]);
}

// --- CREATE ---
function createCommissionRate($conn, $input, $username, $company_id) {
    foreach (['insurer_id', 'product_type', 'rate_percent'] as $field) {
        if (!isset($input[$field]) || $input[$field] === '') {
            jsonError('ERR_COMMON_001', 422, "$field wajib diisi", ['fields' => [$field => 'wajib diisi']]);
        }
    }
    requireScalarFields($input, ['insurer_id', 'product_type']);

    $insurer_id   = mysqli_real_escape_string($conn, $input['insurer_id']);
    $product_type = strtolower(trim($input['product_type']));
    $rate_percent = $input['rate_percent'];
    $username     = mysqli_real_escape_string($conn, (string)$username);

    if (!isValidProductType($product_type)) {
        jsonError('ERR_COMMON_001', 422, 'product_type harus salah satu dari: ' . implode(', ', array_keys(PRODUCT_TYPES)), ['fields' => ['product_type' => 'tidak valid']]);
    }

    if (!is_numeric($rate_percent) || $rate_percent < 0 || $rate_percent > 100) {
        jsonError('ERR_COMM_029', 422, 'rate_percent harus angka antara 0 dan 100');
    }

    $rate_percent = number_format((float)$rate_percent, 2, '.', '');

    // Verify insurer belongs to this company
    $ins = dbOne($conn, "SELECT 1 FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? LIMIT 1", [$input['insurer_id'], $company_id]);
    if ($ins === null) {
        jsonError('ERR_COMM_026', 404, 'Insurer tidak ditemukan');
    }

    // Unique constraint check
    $dup = dbOne($conn, "SELECT 1 FROM {app}.insurer_commission_rates WHERE insurer_id = ? AND product_type = ? LIMIT 1", [$input['insurer_id'], $product_type]);
    if ($dup !== null) {
        jsonError('ERR_COMM_030', 409, 'Tarif komisi untuk insurer dan tipe produk ini sudah ada');
    }

    $rate_id = 'rate_' . bin2hex(random_bytes(10)); // AC-39
    $now     = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".insurer_commission_rates
                (rate_id, insurer_id, product_type, rate_percent, created_by, created_at)
            VALUES ('$rate_id', '$insurer_id', '$product_type', $rate_percent, '$username', '$now')";

    if (mysqli_query($conn, $sql)) {
        jsonResponse(201, 'Commission rate created successfully', ['rate_id' => $rate_id]);
    } else {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
}

// --- GET DETAIL ---
function getDetailCommissionRate($conn, $rate_id, $company_id) {
    $row = dbOne($conn,
        "SELECT r.rate_id, r.insurer_id, i.name AS insurer_name, i.short_name AS insurer_short_name,
                r.product_type, r.rate_percent, r.created_by, r.created_at, r.updated_by, r.updated_at
         FROM {app}.insurer_commission_rates r
         JOIN {app}.insurers i ON i.insurer_id = r.insurer_id
         WHERE r.rate_id = ? AND i.company_id = ?
         LIMIT 1",
        [$rate_id, $company_id]
    );

    if ($row === null) {
        jsonError('ERR_COMM_031', 404, 'Tarif komisi tidak ditemukan');
    }

    jsonResponse(200, 'Commission rate found', $row);
}

// --- UPDATE ---
function updateCommissionRate($conn, $rate_id, $input, $username, $company_id) {
    requireScalarFields($input, ['product_type']);
    $rate_id    = mysqli_real_escape_string($conn, $rate_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username   = mysqli_real_escape_string($conn, (string)$username);

    $current = dbOne($conn,
        "SELECT r.insurer_id, r.product_type FROM {app}.insurer_commission_rates r
         JOIN {app}.insurers i ON i.insurer_id = r.insurer_id
         WHERE r.rate_id = ? AND i.company_id = ? LIMIT 1",
        [$rate_id, $company_id]
    );
    if ($current === null) {
        jsonError('ERR_COMM_031', 404, 'Tarif komisi tidak ditemukan');
    }

    $updates    = [];

    if (isset($input['product_type'])) {
        $product_type = strtolower(trim($input['product_type']));
        if (!isValidProductType($product_type)) {
            jsonError('ERR_COMMON_001', 422, 'product_type harus salah satu dari: ' . implode(', ', array_keys(PRODUCT_TYPES)), ['fields' => ['product_type' => 'tidak valid']]);
        }
        // Check uniqueness if product_type changes
        if ($product_type !== $current['product_type']) {
            $dup = dbOne($conn,
                "SELECT 1 FROM {app}.insurer_commission_rates
                 WHERE insurer_id = ? AND product_type = ? AND rate_id != ? LIMIT 1",
                [$current['insurer_id'], $product_type, $rate_id]
            );
            if ($dup !== null) {
                jsonError('ERR_COMM_030', 409, 'Tarif komisi untuk insurer dan tipe produk ini sudah ada');
            }
        }
        $pt = mysqli_real_escape_string($conn, $product_type);
        $updates[] = "product_type = '$pt'";
    }

    if (isset($input['rate_percent'])) {
        $rate_percent = $input['rate_percent'];
        if (!is_numeric($rate_percent) || $rate_percent < 0 || $rate_percent > 100) {
            jsonError('ERR_COMM_029', 422, 'rate_percent harus angka antara 0 dan 100');
        }
        $rate_percent = number_format((float)$rate_percent, 2, '.', '');
        $updates[] = "rate_percent = $rate_percent";
    }

    if (empty($updates)) {
        jsonError('ERR_COMM_032', 422, 'Tidak ada field yang diubah');
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".insurer_commission_rates SET " . implode(', ', $updates) . " WHERE rate_id = '$rate_id'")) {
        jsonResponse(200, 'Commission rate updated successfully');
    } else {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
}

// --- DELETE ---
function deleteCommissionRate($conn, $rate_id, $company_id) {
    $rate_id    = mysqli_real_escape_string($conn, $rate_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $check = dbOne($conn,
        "SELECT r.rate_id FROM {app}.insurer_commission_rates r
         JOIN {app}.insurers i ON i.insurer_id = r.insurer_id
         WHERE r.rate_id = ? AND i.company_id = ? LIMIT 1",
        [$rate_id, $company_id]
    );
    if ($check === null) {
        jsonError('ERR_COMM_031', 404, 'Tarif komisi tidak ditemukan');
    }

    if (mysqli_query($conn, "DELETE FROM " . APP_SCHEMA . ".insurer_commission_rates WHERE rate_id = '$rate_id'")) {
        jsonResponse(200, 'Commission rate deleted successfully');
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
    jsonError('ERR_COMM_020', 422, 'company_id wajib diisi');
    exit;
}

$rate_id = !empty($action) ? $action : null;

try {
    $conn = getConn();

    // AM-12: tarif komisi hanya bisa diubah owner/user. GET tetap terbuka untuk semua user perusahaan.
    if ($method !== 'GET') requireRole($conn, $authUser, ROLES_OWNER);

    if ($rate_id) {
        switch ($method) {
            case 'GET':
                getDetailCommissionRate($conn, $rate_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateCommissionRate($conn, $rate_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteCommissionRate($conn, $rate_id, $company_id);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }
    } else {
        switch ($method) {
            case 'GET':
                $insurer_id = isset($_GET['insurer_id']) && $_GET['insurer_id'] !== '' ? $_GET['insurer_id'] : null;
                getAllCommissionRates($conn, $company_id, $insurer_id);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createCommissionRate($conn, $input, $username, $company_id);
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
