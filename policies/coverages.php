<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/policy_log.php';
require_once __DIR__ . '/../helpers/coverage.php';
require_once __DIR__ . '/../helpers/endorsements.php';

// syncPolicyTotals() lives in helpers/coverage.php; endorsements bill through helpers/endorsements.php.

// --- GET ALL coverages for a policy ---
function getCoverages($conn, $policy_id, $company_id) {
    $policy_id  = mysqli_real_escape_string($conn, $policy_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $policy = mysqli_query($conn,
        "SELECT policy_id FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1"
    );
    if (!$policy || mysqli_num_rows($policy) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    $result = mysqli_query($conn,
        "SELECT coverage_id, coverage_type, coverage_label, sum_insured, rate_permille, premium_amount, count_in_tsi, location_id, created_at, updated_at
         FROM " . APP_SCHEMA . ".policy_coverages
         WHERE policy_id = '$policy_id'
         ORDER BY location_id IS NULL, location_id, FIELD(coverage_type, 'bangunan','stok','invenisi','mesin','kendaraan','berharga','dll'), coverage_label ASC"
    );

    $rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    foreach ($rows as &$row) {
        $row['count_in_tsi'] = (bool)(int)$row['count_in_tsi'];
    }
    unset($row);

    $totals = mysqli_query($conn,
        "SELECT SUM(CASE WHEN count_in_tsi = 1 THEN sum_insured ELSE 0 END) AS total_sum_insured, SUM(premium_amount) AS total_premium
         FROM " . APP_SCHEMA . ".policy_coverages WHERE policy_id = '$policy_id'"
    );
    $t = $totals ? mysqli_fetch_assoc($totals) : [];

    jsonResponse(200, 'Pertanggungan ditemukan', [
        'items'               => $rows,
        'total_sum_insured'   => (int)($t['total_sum_insured']  ?? 0),
        'total_premium'       => (int)($t['total_premium']      ?? 0),
    ]);
}

require_once __DIR__ . '/../helpers/policy_change.php';

// --- ADD a coverage item ---
function addCoverage($conn, $policy_id, $input, $username, $company_id) {
    assertPolicyEditable($conn, $company_id, $policy_id);
    $policy_id  = mysqli_real_escape_string($conn, $policy_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $policy = mysqli_query($conn,
        "SELECT policy_id FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1"
    );
    if (!$policy || mysqli_num_rows($policy) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    $parsed = parseCoverageInput($input);
    if (isset($parsed['error'])) {
        jsonError('ERR_COMMON_007', 422, $parsed['error']);
    }
    $row = $parsed['row'];

    $change = policyChangeParse($input);
    policyChangeGuard($conn, $policy_id, $company_id, $change);
    endAssertNotCancelled($conn, $company_id, $policy_id);
    coverageAssertLocation($conn, $company_id, $policy_id, $row['location_id']);
    $billing = endBillingParse($input);
    $before  = policyContractTotals($conn, $company_id, $policy_id);

    // AM-08: the coverage row, the totals, the ledger note and the log commit together.
    $added = dbTransaction($conn, function () use ($conn, $policy_id, $company_id, $row, $username, $change, $billing, $before) {
        $coverage_id = insertCoverageRow($conn, $company_id, $policy_id, $row, $username, date('Y-m-d H:i:s'));
        if ($coverage_id === null) return null;
        syncPolicyTotals($conn, $company_id, $policy_id, $change['kind']);
        $label_text0 = $row['coverage_label'] !== null ? " ({$row['coverage_label']})" : '';
        $ledger = endFromContractChange($conn, $company_id, $policy_id, $change, $billing, $before, policyContractTotals($conn, $company_id, $policy_id),
            'add_item', "Tambah item {$row['coverage_type']}{$label_text0}", 'coverage', $username, 'policy_coverages', $coverage_id);
        $label_text = $row['coverage_label'] !== null ? " ({$row['coverage_label']})" : '';
        // The policy already exists here, so this is a change after issuance → endorsement.
        // Coverages supplied in POST /policies are inserted there and never reach this log.
        policyChangeLog($conn, $policy_id, $company_id, $change,
            "item pertanggungan ditambahkan — {$row['coverage_type']}{$label_text}", $username,
            'policy_coverages', $coverage_id,
            ['coverage_type' => $row['coverage_type'], 'sum_insured' => $row['sum_insured'],
             'rate_permille' => (float)$row['rate_permille'], 'premium_amount' => $row['premium_amount'],
             'count_in_tsi' => (bool)$row['count_in_tsi']]);
        return ['coverage_id' => $coverage_id, 'ledger' => $ledger];
    });

    if ($added !== null) {
        jsonResponse(201, 'Item pertanggungan ditambahkan', ['coverage_id' => $added['coverage_id'], 'premium_amount' => $row['premium_amount'], 'endorsement' => $added['ledger']]);
    } else {
        error_log('addCoverage DB error: ' . mysqli_error($conn));
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
    }
}

// --- UPDATE a coverage item ---
function updateCoverage($conn, $policy_id, $coverage_id, $input, $username, $company_id) {
    assertPolicyEditable($conn, $company_id, $policy_id);
    $policy_id   = mysqli_real_escape_string($conn, $policy_id);
    $coverage_id = mysqli_real_escape_string($conn, $coverage_id);
    $company_id  = mysqli_real_escape_string($conn, $company_id);

    $check = mysqli_query($conn,
        "SELECT c.sum_insured, c.rate_permille, c.count_in_tsi
         FROM " . APP_SCHEMA . ".policy_coverages c
         JOIN " . APP_SCHEMA . ".policies p ON p.policy_id = c.policy_id
         WHERE c.coverage_id = '$coverage_id' AND c.policy_id = '$policy_id' AND p.company_id = '$company_id'
         LIMIT 1"
    );
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_POLICY_078', 404, 'Item coverage tidak ditemukan');
    }

    $current = mysqli_fetch_assoc($check);
    $updates = [];

    // Moving an item to another risk location changes no money: data maintenance, not a correction or endorsement.
    $contract_keys = array_diff(array_keys($input), ['location_id', 'change_kind', 'reason', 'endorsement_number', 'effective_date',
        'calc_method', 'premium_delta', 'endorsement_materai', 'endorsement_biaya_polis', 'due_date', 'skip_billing']);
    $location_only = array_key_exists('location_id', $input) && !$contract_keys;
    $change = $location_only
        ? ['kind' => 'correction', 'reason' => 'Pindah lokasi risiko', 'endorsement_number' => null, 'effective_date' => null]
        : policyChangeParse($input);
    if (!$location_only) policyChangeGuard($conn, $policy_id, $company_id, $change);
    endAssertNotCancelled($conn, $company_id, $policy_id);
    $billing = endBillingParse($input);
    $before  = policyContractTotals($conn, $company_id, $policy_id);

    if (array_key_exists('location_id', $input)) {
        $loc = is_string($input['location_id']) && trim($input['location_id']) !== '' ? trim($input['location_id']) : null;
        coverageAssertLocation($conn, $company_id, $policy_id, $loc);
        $updates[] = "location_id = " . ($loc !== null ? "'" . mysqli_real_escape_string($conn, $loc) . "'" : 'NULL');
    }

    if (isset($input['count_in_tsi'])) {
        // Use filter_var so string "false" is treated as false. PHP's truthiness
        // would otherwise treat the string "false" as true and inflate the TSI.
        $updates[] = "count_in_tsi = " . (filter_var($input['count_in_tsi'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
    }
    if (isset($input['coverage_type'])) {
        $ct = strtolower(trim(mysqli_real_escape_string($conn, $input['coverage_type'])));
        if (!in_array($ct, COVERAGE_TYPES, true)) {
            jsonError('ERR_COMMON_001', 422, 'coverage_type harus salah satu dari: ' . implode(', ', COVERAGE_TYPES), ['fields' => ['coverage_type' => 'tidak valid']]);
        }
        $updates[] = "coverage_type = '$ct'";
    }
    if (isset($input['coverage_label'])) {
        $label     = trim(mysqli_real_escape_string($conn, $input['coverage_label']));
        $updates[] = "coverage_label = " . ($label !== '' ? "'$label'" : 'NULL');
    }

    $new_sum  = isset($input['sum_insured'])   ? (int)$input['sum_insured']               : null;
    $new_rate = isset($input['rate_permille'])  ? (float)$input['rate_permille']           : null;

    if ($new_sum !== null) {
        if ($new_sum < 0) { jsonError('ERR_POLICY_047', 422, 'sum_insured tidak boleh negatif'); return; }
        $updates[] = "sum_insured = $new_sum";
    }
    if ($new_rate !== null) {
        if ($new_rate < 0) { jsonError('ERR_POLICY_079', 422, 'rate_permille tidak boleh negatif'); return; }
        $new_rate  = number_format($new_rate, 4, '.', '');
        $updates[] = "rate_permille = $new_rate";
    }

    if (empty($updates)) {
        jsonError('ERR_POLICY_036', 422, 'Tidak ada field yang diubah');
    }

    // Recompute premium
    $final_sum  = $new_sum  ?? (int)$current['sum_insured'];
    $final_rate = $new_rate ?? (float)$current['rate_permille'];
    $premium    = (int)round($final_sum * $final_rate / 1000);
    $updates[]  = "premium_amount = $premium";

    $now       = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    // Defense in depth: scope the UPDATE by policy_id as well as coverage_id,
    // so a future refactor that removes the ownership SELECT can't turn this
    // into a cross-policy write. Same applies to DELETE below.
    // AM-08: the update, the totals, the ledger note and the log commit together.
    $result = dbTransaction($conn, function () use ($conn, $policy_id, $company_id, $updates, $coverage_id, $location_only, $change, $billing, $before, $current, $final_sum, $final_rate, $premium, $username) {
        if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".policy_coverages SET " . implode(', ', $updates) . " WHERE coverage_id = '$coverage_id' AND policy_id = '$policy_id'")) {
            return null;
        }
        if ($location_only) {
            // No figures moved: leave the totals, the commission and the original debit note alone.
            insertPolicyLog($conn, $policy_id, $company_id, 'policy_updated', 'Item pertanggungan dipindah ke lokasi lain', $username,
                null, null, 'policy_coverages', $coverage_id);
            return ['endorsement' => null];
        }
        syncPolicyTotals($conn, $company_id, $policy_id, $change['kind']);
        $ledger = endFromContractChange($conn, $company_id, $policy_id, $change, $billing, $before, policyContractTotals($conn, $company_id, $policy_id),
            'sum_insured_change', 'Perubahan item pertanggungan', 'coverage', $username, 'policy_coverages', $coverage_id);
        $logBefore = ['sum_insured' => (int)$current['sum_insured'], 'rate_permille' => (float)$current['rate_permille']];
        $logAfter  = ['sum_insured' => $final_sum, 'rate_permille' => (float)$final_rate, 'premium_amount' => $premium];
        policyChangeLog($conn, $policy_id, $company_id, $change,
            'item pertanggungan diperbarui', $username,
            'policy_coverages', $coverage_id,
            ['before' => $logBefore, 'after' => $logAfter]);
        return ['endorsement' => $ledger];
    });

    if ($result === null) {
        error_log('updateCoverage DB error: ' . mysqli_error($conn));
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
    }
    jsonResponse(200, 'Item pertanggungan diperbarui', ['premium_amount' => $premium, 'endorsement' => $result['endorsement']]);
}

// --- DELETE a coverage item ---
function deleteCoverage($conn, $policy_id, $coverage_id, $company_id, $username, array $input = []) {
    assertPolicyEditable($conn, $company_id, $policy_id);
    $policy_id   = mysqli_real_escape_string($conn, $policy_id);
    $coverage_id = mysqli_real_escape_string($conn, $coverage_id);
    $company_id  = mysqli_real_escape_string($conn, $company_id);

    $check = mysqli_query($conn,
        "SELECT c.coverage_type, c.coverage_label, c.sum_insured, c.premium_amount
         FROM " . APP_SCHEMA . ".policy_coverages c
         JOIN " . APP_SCHEMA . ".policies p ON p.policy_id = c.policy_id
         WHERE c.coverage_id = '$coverage_id' AND c.policy_id = '$policy_id' AND p.company_id = '$company_id'
         LIMIT 1"
    );
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_POLICY_078', 404, 'Item coverage tidak ditemukan');
    }
    $cov = mysqli_fetch_assoc($check);

    $change = policyChangeParse($input);
    policyChangeGuard($conn, $policy_id, $company_id, $change);
    endAssertNotCancelled($conn, $company_id, $policy_id);
    $billing = endBillingParse($input);
    $before  = policyContractTotals($conn, $company_id, $policy_id);

    // Defense in depth: scope the DELETE by policy_id as well as coverage_id.
    // AM-08: the delete, the totals, the ledger note and the log commit together.
    $result = dbTransaction($conn, function () use ($conn, $policy_id, $company_id, $coverage_id, $cov, $change, $billing, $before, $username) {
        if (!mysqli_query($conn, "DELETE FROM " . APP_SCHEMA . ".policy_coverages WHERE coverage_id = '$coverage_id' AND policy_id = '$policy_id'")) {
            return null;
        }
        syncPolicyTotals($conn, $company_id, $policy_id, $change['kind']);
        $label_text0 = $cov['coverage_label'] ? ' (' . $cov['coverage_label'] . ')' : '';
        $ledger = endFromContractChange($conn, $company_id, $policy_id, $change, $billing, $before, policyContractTotals($conn, $company_id, $policy_id),
            'remove_item', "Hapus item {$cov['coverage_type']}{$label_text0}", 'coverage', $username, 'policy_coverages', $coverage_id);
        $label_text = $cov['coverage_label'] ? ' (' . $cov['coverage_label'] . ')' : '';
        policyChangeLog($conn, $policy_id, $company_id, $change,
            "item pertanggungan dihapus — {$cov['coverage_type']}{$label_text}", $username,
            'policy_coverages', $coverage_id,
            ['coverage_type' => $cov['coverage_type'], 'coverage_label' => $cov['coverage_label'],
             'sum_insured' => (int)$cov['sum_insured'], 'premium_amount' => (int)$cov['premium_amount']]);
        return ['endorsement' => $ledger];
    });

    if ($result === null) {
        error_log('deleteCoverage DB error: ' . mysqli_error($conn));
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
    }
    jsonResponse(200, 'Item pertanggungan dihapus', ['endorsement' => $result['endorsement']]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = authUserId($authUser);
// $policy_id is passed in from the parent dispatcher via $action
// $coverage_id is $parts[5] from the parent dispatcher
$coverage_id = $parts[5] ?? '';

if (!$company_id) {
    jsonError('ERR_POLICY_074', 422, 'company_id wajib diisi');
    exit;
}

try {
    $conn = getConn();

    if ($coverage_id !== '') {
        switch ($method) {
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateCoverage($conn, $policy_id, $coverage_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                deleteCoverage($conn, $policy_id, $coverage_id, $company_id, $username, $input);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }
    } else {
        switch ($method) {
            case 'GET':
                getCoverages($conn, $policy_id, $company_id);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                addCoverage($conn, $policy_id, $input, $username, $company_id);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }
    }

} catch (ApiException $e) {
    throw $e; // handled by the policies router
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log($e->getMessage());
    Response::internalError();
}
