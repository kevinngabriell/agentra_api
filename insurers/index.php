<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/product_types.php';

// --- GET ALL ---
function getAllInsurers($conn, $company_id, $is_active = null){
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $where = "company_id = '$company_id'";

    if ($is_active !== null) {
        $where .= " AND is_active = " . ($is_active ? 1 : 0);
    }

    $result = mysqli_query($conn, "SELECT insurer_id, name, short_name, agent_code, is_primary, is_active, notes, assistance_phone, created_at FROM " . APP_SCHEMA . ".insurers WHERE $where ORDER BY is_primary DESC, name ASC");

    // An empty list is a 200 with an empty array, not a 404 (AM-54).
    $data = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    jsonResponse(200, $data ? 'Asuransi ditemukan' : 'Asuransi tidak ditemukan', ['data' => $data]);
}

// ── [v2.1.0] Default commission per product line at this insurer (insurer_commission_rates) ──
//   GET  /insurers/{id}/products   one row per line in PRODUCT_TYPES (rows not yet set come back inactive at 0%)
//   POST /insurers/{id}/products   upsert {product_type, commission_rate, is_active}
// When a row is active its rate is used for new policies of that line at this insurer (policies/index.php).

function insurerProductsFind($conn, string $company_id, string $insurer_id): void {
    if (!dbOne($conn, "SELECT 1 FROM {app}.insurers WHERE insurer_id = ? AND company_id = ?", [$insurer_id, $company_id])) throw ApiException::from('ERR_INS_001');
}

function getInsurerProducts($conn, string $company_id, string $insurer_id): void {
    insurerProductsFind($conn, $company_id, $insurer_id);
    $rows = dbAll($conn, "SELECT rate_id, product_type, rate_percent, is_active FROM {app}.insurer_commission_rates WHERE insurer_id = ?", [$insurer_id]);
    $by = array_column($rows, null, 'product_type');
    $out = [];
    foreach (PRODUCT_TYPES as $code => $t) {
        $r = $by[$code] ?? null;
        $out[] = ['insurer_product_id' => $r['rate_id'] ?? null, 'insurer_id' => $insurer_id, 'product_type' => $code, 'label' => $t['label'],
                  'commission_rate' => $r ? (float)$r['rate_percent'] : 0.0, 'is_active' => $r ? (bool)(int)$r['is_active'] : false];
    }
    jsonResponse(200, 'Produk asuransi', ['data' => $out]);
}

function upsertInsurerProduct($conn, string $company_id, string $insurer_id, array $in, string $username): void {
    insurerProductsFind($conn, $company_id, $insurer_id);
    $type = inEnum($in, 'product_type', array_keys(PRODUCT_TYPES), true);
    $rate = inNumber($in, 'commission_rate', 0, 100, true);
    $active = inBool($in, 'is_active') ?? 1;
    dbExec($conn, "INSERT INTO {app}.insurer_commission_rates (rate_id, insurer_id, product_type, rate_percent, is_active, created_by)
                   VALUES (?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE rate_percent = VALUES(rate_percent), is_active = VALUES(is_active), updated_by = VALUES(created_by)",
        [dbNewId('icr'), $insurer_id, $type, round($rate, 2), $active, $username]);
    getInsurerProducts($conn, $company_id, $insurer_id);
}

// --- CREATE ---
function createInsurer($conn, $input, $username, $company_id){
    foreach (['name', 'short_name'] as $field) {
        if (empty($input[$field])) {
            jsonError('ERR_COMMON_001', 422, "$field wajib diisi", ['fields' => [$field => 'wajib diisi']]);
        }
    }
    requireScalarFields($input, ['name', 'short_name', 'agent_code', 'notes']);

    $name       = trim(mysqli_real_escape_string($conn, $input['name']));
    $short_name = strtoupper(trim(mysqli_real_escape_string($conn, $input['short_name'])));
    $agent_code = isset($input['agent_code']) ? trim(mysqli_real_escape_string($conn, $input['agent_code'])) : null;
    $notes      = isset($input['notes'])      ? trim(mysqli_real_escape_string($conn, $input['notes']))      : null;
    $is_primary = !empty($input['is_primary']) ? 1 : 0;
    $username   = mysqli_real_escape_string($conn, (string)$username);

    // Duplicate check with bound values: the raw short_name, not the escaped copy above.
    $dup = dbOne($conn, "SELECT 1 FROM {app}.insurers WHERE company_id = ? AND short_name = ? LIMIT 1",
        [$company_id, strtoupper(trim((string)$input['short_name']))]);
    if ($dup !== null) {
        jsonError('ERR_INS_012', 409, 'Insurer dengan short_name ini sudah ada untuk perusahaan Anda');
    }

    if ($is_primary) {
        // Wrap the primary-flag reset + new INSERT in a transaction — if the
        // INSERT fails after the reset, the company is left with NO primary
        // insurer, which breaks downstream business logic that assumes one.
        mysqli_begin_transaction($conn);
        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".insurers SET is_primary = 0 WHERE company_id = '$company_id'");
    }

    $insurer_id     = 'ins_' . bin2hex(random_bytes(10));
    $now            = date('Y-m-d H:i:s');
    $agent_code_sql = $agent_code ? "'$agent_code'" : 'NULL';
    $notes_sql      = $notes      ? "'$notes'"      : 'NULL';

    $sql = "INSERT INTO " . APP_SCHEMA . ".insurers (insurer_id, company_id, name, short_name, agent_code, is_primary, is_active, notes, created_by, created_at)
        VALUES ('$insurer_id', '$company_id', '$name', '$short_name', $agent_code_sql, $is_primary, 1, $notes_sql, '$username', '$now')";

    if (mysqli_query($conn, $sql)) {
        if ($is_primary) mysqli_commit($conn);
        jsonResponse(201, 'Asuransi berhasil dibuat', ['insurer_id' => $insurer_id]);
    } else {
        if ($is_primary) mysqli_rollback($conn);
        error_log('createInsurer DB error: ' . mysqli_error($conn));
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
    }
}

// --- GET DETAIL ---
function getDetailInsurer($conn, $insurer_id, $company_id){
    if (!$insurer_id) {
        jsonError('ERR_INS_013', 422, 'insurer_id wajib diisi');
    }

    $row = dbOne($conn, "SELECT * FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? LIMIT 1", [$insurer_id, $company_id]);
    if ($row === null) {
        jsonError('ERR_INS_014', 404, 'Insurer tidak ditemukan');
    }

    jsonResponse(200, 'Asuransi ditemukan', $row);
}

// --- UPDATE ---
function updateInsurer($conn, $insurer_id, $input, $username, $company_id){
    if (!$insurer_id) {
        jsonError('ERR_INS_013', 422, 'insurer_id wajib diisi');
    }
    requireScalarFields($input, ['name', 'short_name', 'agent_code', 'notes', 'is_primary']);

    // Read the current row first: the primary rules below need its is_active / is_primary (AM-58).
    $current = dbOne($conn, "SELECT is_active, is_primary FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? LIMIT 1", [$insurer_id, $company_id]);
    if ($current === null) {
        jsonError('ERR_INS_014', 404, 'Insurer tidak ditemukan');
    }

    $cid   = mysqli_real_escape_string($conn, $company_id);
    $sqlId = mysqli_real_escape_string($conn, $insurer_id);
    $uid   = mysqli_real_escape_string($conn, (string)$username);

    $updates = [];

    if (isset($input['name'])) {
        $name = trim((string)$input['name']);
        if ($name === '') {
            jsonError('ERR_INS_015', 422, 'name tidak boleh kosong');
        }
        $updates[] = "name = '" . mysqli_real_escape_string($conn, $name) . "'";
    }

    if (isset($input['short_name'])) {
        $short_name = strtoupper(trim((string)$input['short_name']));
        if ($short_name === '') {
            jsonError('ERR_INS_016', 422, 'short_name tidak boleh kosong');
        }
        $dup = dbOne($conn, "SELECT 1 FROM {app}.insurers WHERE company_id = ? AND short_name = ? AND insurer_id <> ? LIMIT 1", [$company_id, $short_name, $insurer_id]);
        if ($dup !== null) {
            jsonError('ERR_INS_012', 409, 'Insurer dengan short_name ini sudah ada untuk perusahaan Anda');
        }
        $updates[] = "short_name = '" . mysqli_real_escape_string($conn, $short_name) . "'";
    }

    if (isset($input['agent_code'])) {
        $agent_code = trim((string)$input['agent_code']);
        $updates[] = "agent_code = " . ($agent_code !== '' ? "'" . mysqli_real_escape_string($conn, $agent_code) . "'" : 'NULL');
    }

    if (isset($input['notes'])) {
        $notes = trim((string)$input['notes']);
        $updates[] = "notes = " . ($notes !== '' ? "'" . mysqli_real_escape_string($conn, $notes) . "'" : 'NULL');
    }

    // [v2.1.0] 24-hour emergency assistance number (travel / motor), printed on certificates and sent before departure.
    if (array_key_exists('assistance_phone', $input)) {
        $ap = inText($input, 'assistance_phone', 40);
        $updates[] = "assistance_phone = " . ($ap !== null ? "'" . mysqli_real_escape_string($conn, $ap) . "'" : 'NULL');
    }

    $setPrimary = false;
    if (isset($input['is_primary'])) {
        $wantPrimary = !empty($input['is_primary']);
        // AM-58: the company must keep exactly one active primary insurer.
        if ($wantPrimary && !(int)$current['is_active']) {
            jsonError('ERR_INS_017', 400, 'Insurer nonaktif tidak bisa dijadikan primary.');
        }
        if (!$wantPrimary && (int)$current['is_primary'] === 1) {
            jsonError('ERR_INS_018', 400, 'Insurer ini primary. Jadikan insurer lain sebagai primary terlebih dahulu.');
        }
        $setPrimary = $wantPrimary;
        $updates[]  = "is_primary = " . ($wantPrimary ? 1 : 0);
    }

    if (empty($updates)) {
        jsonError('ERR_INS_019', 422, 'Tidak ada field yang diubah');
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$uid'";
    $updates[] = "updated_at = '$now'";

    $sql = "UPDATE " . APP_SCHEMA . ".insurers SET " . implode(', ', $updates) . " WHERE insurer_id = '$sqlId' AND company_id = '$cid'";

    try {
        if ($setPrimary) {
            // The transaction opens only now, after every check. A failed UPDATE rolls back the primary reset,
            // so the company never ends up without a primary insurer.
            dbTransaction($conn, function () use ($conn, $cid, $sql) {
                mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".insurers SET is_primary = 0 WHERE company_id = '$cid'");
                if (!mysqli_query($conn, $sql)) throw new RuntimeException('update insurer: ' . mysqli_error($conn));
            });
        } elseif (!mysqli_query($conn, $sql)) {
            throw new RuntimeException('update insurer: ' . mysqli_error($conn));
        }
    } catch (RuntimeException $e) {
        error_log('updateInsurer DB error: ' . $e->getMessage());
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
    }

    jsonResponse(200, 'Asuransi berhasil diperbarui');
}

// --- SOFT DELETE ---
function deleteInsurer($conn, $insurer_id, $username, $company_id){
    if (!$insurer_id) {
        jsonError('ERR_INS_013', 422, 'insurer_id wajib diisi');
    }

    $insurer_id = mysqli_real_escape_string($conn, $insurer_id);

    $row = dbOne($conn, "SELECT is_active, is_primary FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? LIMIT 1", [$insurer_id, $company_id]);
    if ($row === null) {
        jsonError('ERR_INS_014', 404, 'Insurer tidak ditemukan');
    }

    if (!$row['is_active']) {
        jsonError('ERR_INS_020', 400, 'Insurer sudah nonaktif');
    }
    if ($row['is_primary']) {
        jsonError('ERR_INS_021', 400, 'Insurer primary tidak bisa dinonaktifkan. Jadikan insurer lain sebagai primary terlebih dahulu.');
    }

    $now = date('Y-m-d H:i:s');
    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".insurers SET is_active = 0, updated_by = '$username', updated_at = '$now' WHERE insurer_id = '$insurer_id' AND company_id = '$company_id'")) {
        jsonResponse(200, 'Asuransi berhasil dinonaktifkan');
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
    jsonError('ERR_INS_022', 422, 'company_id wajib diisi');
    exit;
}

$insurer_id = !empty($action) ? $action : null;

try {
    $conn = getConn();

    if ($insurer_id && ($parts[4] ?? '') === 'products') {
        if ($method === 'GET') getInsurerProducts($conn, $company_id, $insurer_id);
        elseif ($method === 'POST') upsertInsurerProduct($conn, $company_id, $insurer_id, input(), $username);
        else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
    } elseif ($insurer_id) {
        switch ($method) {
            case 'GET':
                getDetailInsurer($conn, $insurer_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateInsurer($conn, $insurer_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteInsurer($conn, $insurer_id, $username, $company_id);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }
    } else {
        switch ($method) {
            case 'GET':
                $is_active = isset($_GET['is_active'])
                    ? filter_var($_GET['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                    : null;
                getAllInsurers($conn, $company_id, $is_active);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createInsurer($conn, $input, $username, $company_id);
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
