<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/access.php';
require_once __DIR__ . '/../helpers/policy_log.php';
require_once __DIR__ . '/../helpers/renewal_workflow.php'; // AM-27: renewal status also moves the workflow
require_once __DIR__ . '/../helpers/commission.php';
require_once __DIR__ . '/../helpers/coverage.php';
require_once __DIR__ . '/export.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/import.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/risk_details.php';
require_once __DIR__ . '/terms.php';
// [v2.1.0] Large-account modules.
require_once __DIR__ . '/endorsements.php';
require_once __DIR__ . '/locations.php';
require_once __DIR__ . '/vehicles.php';
require_once __DIR__ . '/parties.php';
require_once __DIR__ . '/../helpers/policy_change.php';
require_once __DIR__ . '/../helpers/endorsements.php';

// Looks up commission rate and tax rate from master_products.
// Matches first by product_code (= product_type), then by policy number prefix via policy_prefixes.
// [NEW v1.1] Returns ['rate' => float, 'tax_rate' => float, 'product_name' => string] or null if no match.
function resolveCommissionRateFromDB($conn, $company_id, $product_type, $policy_number, $insurer_id = null) {
    // [v2.1.0] The insurer's default rate for the product's line (Settings → Asuransi → Produk) wins when set.
    if ($insurer_id) {
        require_once __DIR__ . '/../helpers/db.php';
        require_once __DIR__ . '/../helpers/product_types.php';
        $line = productTypeOf($conn, (string)$company_id, (string)$product_type);
        if ($line !== null) {
            $ins = dbOne($conn, "SELECT r.rate_percent, mp.default_tax_rate, mp.product_name
                FROM {app}.insurer_commission_rates r
                JOIN {app}.insurers i ON i.insurer_id = r.insurer_id AND i.company_id = ?
                LEFT JOIN {app}.master_products mp ON mp.company_id = i.company_id AND mp.product_code = ?
                WHERE r.insurer_id = ? AND r.product_type = ? AND r.is_active = 1 LIMIT 1",
                [(string)$company_id, strtolower(trim((string)$product_type)), (string)$insurer_id, $line]);
            if ($ins) {
                return ['rate' => (float)$ins['rate_percent'], 'tax_rate' => (float)($ins['default_tax_rate'] ?? 0), 'product_name' => $ins['product_name'] ?? $line];
            }
        }
    }
    $company_id   = mysqli_real_escape_string($conn, $company_id);
    $product_code = strtolower(trim(mysqli_real_escape_string($conn, $product_type)));

    $res = mysqli_query($conn,
        "SELECT commission_rate, default_tax_rate, product_name FROM " . APP_SCHEMA . ".master_products
         WHERE company_id = '$company_id' AND product_code = '$product_code' AND is_active = 1 LIMIT 1"
    );
    if ($res && mysqli_num_rows($res) > 0) {
        $row = mysqli_fetch_assoc($res);
        return [
            'rate'         => (float)$row['commission_rate'],
            'tax_rate'     => (float)$row['default_tax_rate'],
            'product_name' => $row['product_name'],
        ];
    }

    // Fall back: match by policy number prefix stored in policy_prefixes
    $prefix = substr(preg_replace('/\s+/', '', $policy_number), 0, 2);
    $prefix = mysqli_real_escape_string($conn, $prefix);
    $res = mysqli_query($conn,
        "SELECT commission_rate, default_tax_rate, product_name FROM " . APP_SCHEMA . ".master_products
         WHERE company_id = '$company_id' AND is_active = 1
         AND FIND_IN_SET('$prefix', REPLACE(policy_prefixes, ' ', '')) > 0 LIMIT 1"
    );
    if ($res && mysqli_num_rows($res) > 0) {
        $row = mysqli_fetch_assoc($res);
        return [
            'rate'         => (float)$row['commission_rate'],
            'tax_rate'     => (float)$row['default_tax_rate'],
            'product_name' => $row['product_name'],
        ];
    }

    return null;
}

// [NEW v1.2.0] Validates a policy_number change for PUT/PATCH and returns the trimmed new number.
// Responds 400 if empty/invalid, or 409 if another policy in the same company already uses it.
// Skips the duplicate check when the number is unchanged so a full-form resubmit doesn't conflict with itself.
function validatePolicyNumberChange($conn, $policy_id, $company_id, $raw, $current_number) {
    if (!is_string($raw) && !is_int($raw)) {
        jsonError('ERR_POLICY_038', 422, 'policy_number harus berupa teks yang tidak kosong');
    }
    $new_number = trim((string)$raw);
    if ($new_number === '') {
        jsonError('ERR_POLICY_039', 422, 'policy_number tidak boleh kosong');
    }

    if ($new_number !== $current_number) {
        $escaped = mysqli_real_escape_string($conn, $new_number);
        $dup = mysqli_query($conn,
            "SELECT 1 FROM " . APP_SCHEMA . ".policies
             WHERE company_id = '$company_id' AND policy_number = '$escaped' AND policy_id <> '$policy_id' LIMIT 1"
        );
        if (!$dup || mysqli_num_rows($dup) > 0) {
            jsonError('ERR_POLICY_040', 409, 'Nomor polis sudah ada untuk perusahaan ini');
        }
    }

    return $new_number;
}

// Body fields the code reads as scalars. An array here used to reach mysqli_real_escape_string()/trim()
// and end as a TypeError (500). coverages and terms are arrays by design and are not listed (AM-59).
const POLICY_SCALAR_FIELDS = [
    'insurer_id', 'customer_id', 'policy_number', 'product_type', 'policy_year', 'issuing_agent_id',
    'previous_policy_id', 'coverage_start', 'coverage_end', 'object_insured', 'insured_name',
    'coverage_notes', 'notes', 'construction_class', 'risk_address', 'risk_village', 'risk_district',
    'risk_city', 'risk_province', 'risk_postal_code', 'risk_latitude', 'risk_longitude',
    'sum_insured', 'premium_amount', 'materai_amount', 'biaya_polis', 'diskon', 'commission_rate',
    'commission_tax_rate', 'is_coassurance', 'renewal_status', 'payment_status', 'payment_date',
    'payment_reference', 'follow_up_date', 'followup_status', 'channel', 'change_kind',
];

/** Request body of the policies module, with its scalar fields checked (400 on an array). */
function policyBodyInput(): array {
    $in = json_decode(file_get_contents('php://input'), true);
    $in = is_array($in) ? $in : [];
    requireScalarFields($in, POLICY_SCALAR_FIELDS);
    return $in;
}

// --- GET ALL (PO-001) ---
function getAllPolicies($conn, $company_id, $params){
    $page           = max(1, (int)($params['page']   ?? 1));
    $limit          = min(100, max(1, (int)($params['limit'] ?? 15)));
    $offset         = ($page - 1) * $limit;
    $search         = isset($params['search'])         ? mysqli_real_escape_string($conn, $params['search'])         : '';
    $searchLike     = isset($params['search']) ? likeEscape($conn, (string)$params['search']) : '';
    $customer_id    = isset($params['customer_id'])    ? mysqli_real_escape_string($conn, $params['customer_id'])    : '';
    $product_type   = isset($params['product_type'])   ? mysqli_real_escape_string($conn, $params['product_type'])   : '';
    $insurer_id     = isset($params['insurer_id'])     ? mysqli_real_escape_string($conn, $params['insurer_id'])     : '';
    $renewal_status = isset($params['renewal_status']) ? mysqli_real_escape_string($conn, $params['renewal_status']) : '';
    $expiry_month   = isset($params['expiry_month'])   ? mysqli_real_escape_string($conn, $params['expiry_month'])   : '';
    $agent_id       = isset($params['agent_id'])       ? mysqli_real_escape_string($conn, $params['agent_id'])       : '';

    $where = "p.company_id = '$company_id'";

    if ($search) {
        // Also matches plate, chassis, engine and B/L / AWB numbers (policy_risk_details, policy_cargo_declarations).
        $where .= " AND (p.policy_number LIKE '%$searchLike%' OR c.display_name LIKE '%$searchLike%' OR c.company_legal_name LIKE '%$searchLike%' OR " . riskSearchCondition($searchLike) . ")";
    }
    if ($customer_id) {
        $where .= " AND p.customer_id = '$customer_id'";
    }
    if ($product_type) {
        $where .= " AND p.product_type = '$product_type'";
    }
    if ($insurer_id) {
        $where .= " AND p.insurer_id = '$insurer_id'";
    }
    if ($renewal_status && in_array($renewal_status, ['pending', 'renewed', 'lapsed', 'cancelled'], true)) {
        $where .= " AND p.renewal_status = '$renewal_status'";
    }
    if ($expiry_month && preg_match('/^\d{4}-\d{2}$/', $expiry_month)) {
        // A date range instead of DATE_FORMAT(): the column stays indexable (AM-57).
        $month_start = $expiry_month . '-01';
        $month_end   = date('Y-m-d', strtotime($month_start . ' +1 month'));
        $where .= " AND p.coverage_end >= '$month_start' AND p.coverage_end < '$month_end'";
    }
    if ($agent_id) {
        $where .= " AND p.issuing_agent_id = '$agent_id'";
    }

    $query = "SELECT p.policy_id, p.policy_number, p.product_type, p.policy_year,
                p.renewal_status, p.payment_status,
                p.coverage_start, p.coverage_end,
                p.sum_insured, p.premium_amount, p.materai_amount,
                p.biaya_polis, p.diskon,
                p.commission_rate, p.commission_amount,
                p.commission_tax_rate, p.commission_tax_amount,
                p.net_commission_amount, p.customer_premium_amount,
                p.is_coassurance,
                p.customer_id, c.display_name AS customer_name,
                p.insurer_id, i.short_name AS insurer_short_name,
                p.issuing_agent_id, p.created_at,
                r.plate_number, r.chassis_number, r.bl_awb_number
              FROM " . APP_SCHEMA . ".policies p
              LEFT JOIN " . APP_SCHEMA . ".customers c ON c.customer_id = p.customer_id
              LEFT JOIN " . APP_SCHEMA . ".insurers  i ON i.insurer_id  = p.insurer_id
              LEFT JOIN " . APP_SCHEMA . ".policy_risk_details r ON r.policy_id = p.policy_id
              WHERE $where
              ORDER BY p.created_at DESC
              LIMIT $limit OFFSET $offset";

    $countQuery = "SELECT COUNT(*) AS total
                   FROM " . APP_SCHEMA . ".policies p
                   LEFT JOIN " . APP_SCHEMA . ".customers c ON c.customer_id = p.customer_id
                   LEFT JOIN " . APP_SCHEMA . ".policy_risk_details r ON r.policy_id = p.policy_id
                   WHERE $where";

    $result      = mysqli_query($conn, $query);
    $countResult = mysqli_query($conn, $countQuery);
    $total       = $countResult ? (int)mysqli_fetch_assoc($countResult)['total'] : 0;

    // An empty list is a 200 with an empty array, not a 404 (AM-54).
    $rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    jsonResponse(200, $rows ? 'Policies found' : 'No policies found', [
        'data'       => $rows,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

// --- CREATE (PO-002) ---
function createPolicy($conn, $input, $username, $company_id){
    // [NEW v1.3.0] Optional inline item pertanggungan. These are part of the policy as issued, so they are
    // inserted here and logged only as 'policy_created' — never as endorsements (POST /policies/{id}/coverages
    // is the post-issuance path and still logs one). All rows are validated before anything is written.
    $coverage_rows = [];
    if (isset($input['coverages'])) {
        if (!is_array($input['coverages'])) {
            jsonError('ERR_POLICY_041', 422, 'coverages harus berupa array');
        }
        foreach (array_values($input['coverages']) as $i => $item) {
            $parsed = is_array($item) ? parseCoverageInput($item) : ['error' => 'must be an object'];
            if (isset($parsed['error'])) {
                jsonError('ERR_POLICY_004', 422, "coverages[$i]: " . $parsed['error']);
            }
            $coverage_rows[] = $parsed['row'];
        }
    }
    $has_coverages = !empty($coverage_rows);

    // Optional deductibles / clauses / extensions (migration_policy_terms.sql), part of the policy as issued like the coverages above.
    $term_rows = termsParseList($input['terms'] ?? null, count($coverage_rows));

    // [NEW v1.8.0] Optional product-specific risk details (and travellers / insured people), validated before anything is written.
    $risk = null;
    if (array_key_exists('risk_details', $input) || array_key_exists('members', $input)) {
        $risk = riskParseInput($input, (string)($input['product_type'] ?? ''), (string)($input['policy_number'] ?? ''), productTypeOf($conn, $company_id, (string)($input['product_type'] ?? '')));
    }

    // [v2.1.0] Currency, covernote, renewal lead time: validated now, stored after the insert.
    $extras = policyExtrasParse($input);

    // With a coverage breakdown, sum_insured and premium_amount are derived from it, so they are not required.
    $required = ['insurer_id', 'customer_id', 'policy_number', 'product_type', 'coverage_start', 'coverage_end'];
    if (!$has_coverages) {
        array_push($required, 'sum_insured', 'premium_amount');
    }
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonError('ERR_COMMON_001', 422, "$field wajib diisi", ['fields' => [$field => 'wajib diisi']]);
        }
    }

    $insurer_id    = mysqli_real_escape_string($conn, $input['insurer_id']);
    $customer_id   = mysqli_real_escape_string($conn, $input['customer_id']);
    $policy_number = trim(mysqli_real_escape_string($conn, $input['policy_number']));
    $product_type  = strtolower(trim(mysqli_real_escape_string($conn, $input['product_type'])));

    // Validate product_type against master_products
    $pt_check = mysqli_query($conn,
        "SELECT 1 FROM " . APP_SCHEMA . ".master_products
         WHERE company_id = '$company_id' AND product_code = '$product_type' AND is_active = 1 LIMIT 1"
    );
    if (!$pt_check || mysqli_num_rows($pt_check) === 0) {
        jsonError('ERR_POLICY_042', 422, 'product_type tidak valid. Harus cocok dengan kode produk aktif di master products.');
    }

    $coverage_start = trim(mysqli_real_escape_string($conn, $input['coverage_start']));
    $coverage_end   = trim(mysqli_real_escape_string($conn, $input['coverage_end']));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $coverage_start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $coverage_end)) {
        jsonError('ERR_POLICY_043', 422, 'coverage_start dan coverage_end harus berformat YYYY-MM-DD');
    }
    if ($coverage_end <= $coverage_start) {
        jsonError('ERR_POLICY_044', 422, 'coverage_end harus setelah coverage_start');
    }

    if ($has_coverages) {
        // Same rule as syncPolicyTotals: only count_in_tsi rows add to TSI, every row adds to premium.
        $sum_insured    = array_sum(array_column(array_filter($coverage_rows, fn($r) => $r['count_in_tsi'] === 1), 'sum_insured'));
        $premium_amount = array_sum(array_column($coverage_rows, 'premium_amount'));
    } else {
        // Strict integer validation — (int)"abc" yields 0 in PHP, which would
        // silently create a policy with no real coverage. Reject negatives too.
        $si = $input['sum_insured'];
        $pa = $input['premium_amount'];
        if (!is_int($si) && (!is_string($si) || !preg_match('/^-?\d+$/', $si))) {
            jsonError('ERR_POLICY_045', 422, 'sum_insured harus bilangan bulat');
        }
        if (!is_int($pa) && (!is_string($pa) || !preg_match('/^-?\d+$/', $pa))) {
            jsonError('ERR_POLICY_046', 422, 'premium_amount harus bilangan bulat');
        }
        $sum_insured    = (int)$si;
        $premium_amount = (int)$pa;
        if ($sum_insured < 0)    { jsonError('ERR_POLICY_047', 422, 'sum_insured tidak boleh negatif'); return; }
        if ($premium_amount < 0) { jsonError('ERR_POLICY_048', 422, 'premium_amount tidak boleh negatif'); return; }
    }

    // Always resolve master product to get both commission rate and default tax rate.
    $resolved = resolveCommissionRateFromDB($conn, $company_id, $product_type, $policy_number, $input['insurer_id'] ?? null);

    if (isset($input['commission_rate']) && $input['commission_rate'] !== '') {
        $commission_rate = round(inNumber($input, 'commission_rate', 0, 100) ?? 0, 2); // AM-19: 0-100, not coerced
    } elseif ($resolved !== null) {
        $commission_rate = $resolved['rate'];
    } else {
        jsonError('ERR_POLICY_049', 422, 'commission_rate wajib: tidak ada aturan komisi untuk tipe produk atau prefix nomor polis ini');
    }

    // [NEW v1.1] Tax rate: explicit input overrides master product default.
    // Input as decimal 0–1 (e.g. 0.025 = 2.5% PPh). Defaults to master product value or 0.
    if (isset($input['commission_tax_rate']) && $input['commission_tax_rate'] !== '') {
        $commission_tax_rate = round((float)$input['commission_tax_rate'], 4);
        if ($commission_tax_rate < 0 || $commission_tax_rate > 1) {
            jsonError('ERR_POLICY_050', 422, 'commission_tax_rate harus desimal antara 0 dan 1 (mis. 0.025 = 2.5%)');
        }
    } else {
        $commission_tax_rate = $resolved ? round((float)$resolved['tax_rate'], 4) : 0.0;
    }

    // [NEW v1.1] Materai: stamp duty in IDR, per-policy, optional.
    $materai_amount = inMoney($input, 'materai_amount') ?? 0;

    // Biaya polis: admin/policy fee in IDR, optional.
    $biaya_polis = inMoney($input, 'biaya_polis') ?? 0;

    // Diskon: discount in IDR, optional.
    $diskon = inMoney($input, 'diskon') ?? 0;

    // Derived commission breakdown:
    //   commission_amount       = premium × rate / 100                          (gross, before tax)
    //   commission_tax_amount   = commission_amount × tax_rate                  (PPh withheld)
    //   net_commission_amount   = commission_amount − tax_amount                (agent nets this)
    //   customer_premium_amount = premium + materai + biaya_polis − commission − diskon (billed to customer)
    $commission_amount       = (int)round($premium_amount * $commission_rate / 100);
    $commission_tax_amount   = (int)round($commission_amount * $commission_tax_rate);
    $net_commission_amount   = $commission_amount - $commission_tax_amount;
    $customer_premium_amount = $premium_amount + $materai_amount + $biaya_polis - $commission_amount - $diskon;

    // [NEW v1.1] Co-assurance flag: FE sets this to true when adding co-insurers after creation.
    $is_coassurance = !empty($input['is_coassurance']) ? 1 : 0;

    // Unique policy number per company.
    // NOTE: this is a TOCTOU check — two concurrent requests can both pass the
    // SELECT and both INSERT. The authoritative fix is a UNIQUE constraint on
    // (company_id, policy_number) in the schema; we catch MySQL duplicate-key
    // error 1062 on INSERT as a fallback.
    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".policies WHERE company_id = '$company_id' AND policy_number = '$policy_number' LIMIT 1");
    if (!$dup) {
        error_log('createPolicy dup-check DB error: ' . mysqli_error($conn));
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
    }
    if (!$dup || mysqli_num_rows($dup) > 0) {
        jsonError('ERR_POLICY_040', 409, 'Nomor polis sudah ada untuk perusahaan ini');
    }

    // Validate insurer (must belong to company and be active)
    $ins_row = dbOne($conn, "SELECT agent_code FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? AND is_active = 1 LIMIT 1", [$input['insurer_id'], $company_id]);
    if ($ins_row === null) {
        jsonError('ERR_POLICY_051', 404, 'Insurer tidak ditemukan atau nonaktif');
    }
    $agent_code_used    = $ins_row['agent_code'] ? "'" . mysqli_real_escape_string($conn, $ins_row['agent_code']) . "'" : 'NULL';

    // Validate customer
    $cust_row = dbOne($conn, "SELECT 1 FROM {app}.customers WHERE customer_id = ? AND company_id = ? LIMIT 1", [$input['customer_id'], $company_id]);
    if ($cust_row === null) {
        jsonError('ERR_POLICY_052', 404, 'Customer tidak ditemukan');
    }

    $policy_id          = 'pol_' . bin2hex(random_bytes(10)); // AC-39
    $now                = date('Y-m-d H:i:s');
    $policy_year        = isset($input['policy_year']) ? max(1, (int)$input['policy_year']) : 1;
    $sub_agent_id       = requireActiveSubAgentId($conn, $company_id, $input['issuing_agent_id'] ?? null);
    $issuing_agent_id   = $sub_agent_id !== null ? "'" . mysqli_real_escape_string($conn, $sub_agent_id) . "'" : 'NULL';
    // AM-11: the previous policy must belong to the same company. Without this check an
    // attacker could link a foreign policy_id and read its policy_number through the export JOIN.
    $prev_policy_raw = isset($input['previous_policy_id']) && is_string($input['previous_policy_id'])
                        ? trim($input['previous_policy_id']) : '';
    if ($prev_policy_raw !== '') {
        $prev_chk = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".policies WHERE policy_id = '" . mysqli_real_escape_string($conn, $prev_policy_raw) . "' AND company_id = '$company_id' LIMIT 1");
        if (!$prev_chk || mysqli_num_rows($prev_chk) === 0) {
            jsonError('ERR_POLICY_053', 404, 'Polis sebelumnya tidak ditemukan');
        }
    }
    $previous_policy_id = $prev_policy_raw !== ''
                            ? "'" . mysqli_real_escape_string($conn, $prev_policy_raw) . "'" : 'NULL';
    $object_insured     = isset($input['object_insured'])  && trim($input['object_insured'])  !== ''
                            ? "'" . mysqli_real_escape_string($conn, trim($input['object_insured'])) . "'"  : 'NULL';
    // [NEW v1.1] insured_name: optional "nama tertanggung" override, falls back to customer.display_name when NULL.
    $insured_name       = isset($input['insured_name']) && trim($input['insured_name']) !== ''
                            ? "'" . mysqli_real_escape_string($conn, trim($input['insured_name'])) . "'"     : 'NULL';
    $coverage_notes     = isset($input['coverage_notes']) && trim($input['coverage_notes']) !== ''
                            ? "'" . mysqli_real_escape_string($conn, trim($input['coverage_notes'])) . "'" : 'NULL';
    $notes              = isset($input['notes'])          && trim($input['notes'])          !== ''
                            ? "'" . mysqli_real_escape_string($conn, trim($input['notes'])) . "'"          : 'NULL';

    $valid_classes       = ['I', 'II', 'III'];
    $construction_class  = isset($input['construction_class']) && in_array(strtoupper(trim($input['construction_class'])), $valid_classes, true)
                            ? "'" . strtoupper(trim($input['construction_class'])) . "'" : 'NULL';

    // [NEW v1.2.0] Risk location: structured address + coordinates for the insured property.
    // Manual entry only for now — no geocoding. Feeds the future map/fire-proximity feature.
    $risk_address  = isset($input['risk_address'])  && trim($input['risk_address'])  !== ''
                        ? "'" . mysqli_real_escape_string($conn, trim($input['risk_address']))  . "'" : 'NULL';
    $risk_village  = isset($input['risk_village'])  && trim($input['risk_village'])  !== ''
                        ? "'" . mysqli_real_escape_string($conn, trim($input['risk_village']))  . "'" : 'NULL';
    $risk_district = isset($input['risk_district']) && trim($input['risk_district']) !== ''
                        ? "'" . mysqli_real_escape_string($conn, trim($input['risk_district'])) . "'" : 'NULL';
    $risk_city     = isset($input['risk_city'])     && trim($input['risk_city'])     !== ''
                        ? "'" . mysqli_real_escape_string($conn, trim($input['risk_city']))     . "'" : 'NULL';
    $risk_province = isset($input['risk_province']) && trim($input['risk_province']) !== ''
                        ? "'" . mysqli_real_escape_string($conn, trim($input['risk_province'])) . "'" : 'NULL';

    $risk_postal_code = 'NULL';
    if (isset($input['risk_postal_code']) && trim($input['risk_postal_code']) !== '') {
        $rpc = trim(mysqli_real_escape_string($conn, $input['risk_postal_code']));
        if (!preg_match('/^\d{5}$/', $rpc)) {
            jsonError('ERR_POLICY_054', 422, 'risk_postal_code harus kode pos Indonesia 5 digit (mis. "17530")');
        }
        $risk_postal_code = "'$rpc'";
    }

    $risk_latitude  = 'NULL';
    $risk_longitude = 'NULL';
    $has_risk_lat = isset($input['risk_latitude'])  && $input['risk_latitude']  !== '' && $input['risk_latitude']  !== null;
    $has_risk_lng = isset($input['risk_longitude']) && $input['risk_longitude'] !== '' && $input['risk_longitude'] !== null;
    if ($has_risk_lat xor $has_risk_lng) {
        jsonError('ERR_POLICY_055', 422, 'risk_latitude dan risk_longitude harus diisi bersama');
    }
    if ($has_risk_lat && $has_risk_lng) {
        if (!is_numeric($input['risk_latitude']) || !is_numeric($input['risk_longitude'])) {
            jsonError('ERR_POLICY_056', 422, 'risk_latitude dan risk_longitude harus berupa angka');
        }
        $risk_lat = (float)$input['risk_latitude'];
        $risk_lng = (float)$input['risk_longitude'];
        if ($risk_lat < -90 || $risk_lat > 90) {
            jsonError('ERR_POLICY_057', 422, 'risk_latitude harus antara -90 dan 90');
        }
        if ($risk_lng < -180 || $risk_lng > 180) {
            jsonError('ERR_POLICY_058', 422, 'risk_longitude harus antara -180 dan 180');
        }
        $risk_latitude  = sprintf('%.7f', $risk_lat);
        $risk_longitude = sprintf('%.7f', $risk_lng);
    }

    $sql = "INSERT INTO " . APP_SCHEMA . ".policies
        (policy_id, company_id, insurer_id, customer_id, issuing_agent_id, policy_number, agent_code_used,
         product_type, policy_year, previous_policy_id, object_insured, insured_name, sum_insured, coverage_notes, construction_class,
         risk_address, risk_village, risk_district, risk_city, risk_province, risk_postal_code, risk_latitude, risk_longitude,
         coverage_start, coverage_end,
         premium_amount, materai_amount, biaya_polis, diskon,
         renewal_status, payment_status,
         commission_rate, commission_amount,
         commission_tax_rate, commission_tax_amount, net_commission_amount, customer_premium_amount,
         is_coassurance, notes, created_by, created_at)
        VALUES
        ('$policy_id', '$company_id', '$insurer_id', '$customer_id', $issuing_agent_id, '$policy_number', $agent_code_used,
         '$product_type', $policy_year, $previous_policy_id, $object_insured, $insured_name, $sum_insured, $coverage_notes, $construction_class,
         $risk_address, $risk_village, $risk_district, $risk_city, $risk_province, $risk_postal_code, $risk_latitude, $risk_longitude,
         '$coverage_start', '$coverage_end',
         $premium_amount, $materai_amount, $biaya_polis, $diskon,
         'pending', 'unpaid',
         $commission_rate, $commission_amount,
         $commission_tax_rate, $commission_tax_amount, $net_commission_amount, $customer_premium_amount,
         $is_coassurance, $notes, '$username', '$now')";

    // Policy + coverages + commission + log are one unit. Always wrap in a
    // transaction (previously only the $has_coverages path was transactional,
    // so a failed commission insert on the no-coverages path silently left a
    // policy with no commission record — the agent's expected commission lost).
    mysqli_begin_transaction($conn);

    // AC-43: cek kuota polis di dalam transaksi yang sama dengan insert, setelah baris company dikunci.
    try {
        lockCompanyForQuota($conn, $company_id);
        assertPolicyQuota($conn, $company_id);
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        throw $e;
    }

    if (mysqli_query($conn, $sql)) {
        $coverage_ids = [];
        foreach ($coverage_rows as $row) {
            $new_cov_id = insertCoverageRow($conn, $company_id, $policy_id, $row, $username, $now);
            if ($new_cov_id === null) {
                $error = mysqli_error($conn);
                mysqli_rollback($conn);
                error_log('createPolicy coverage insert failed: ' . $error);
                jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
            }
            $coverage_ids[] = $new_cov_id;
        }
        if (!termInsertRows($conn, $policy_id, $company_id, $term_rows, $coverage_ids, $username)) {
            $error = mysqli_error($conn);
            mysqli_rollback($conn);
            error_log('createPolicy terms insert failed: ' . $error);
            jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
        }
        // insertCommission now returns bool — check it so a failed commission
        // insert rolls back instead of silently losing the commission record.
        $okCommission = insertCommission($conn, $policy_id, $company_id, $insurer_id, $premium_amount, $commission_rate, $commission_amount, $sub_agent_id, $commission_tax_rate);
        if (!$okCommission) {
            mysqli_rollback($conn);
            jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
        }
        if ($risk !== null) {
            $okRisk = ($risk['details'] === null || riskUpsertDetails($conn, $policy_id, $company_id, $risk['details'], $username))
                   && ($risk['members'] === null || riskReplaceMembers($conn, $policy_id, $company_id, $risk['members'], $username));
            if (!$okRisk) {
                $error = mysqli_error($conn);
                mysqli_rollback($conn);
                error_log('createPolicy risk details insert failed: ' . $error);
                jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
            }
        }
        if ($extras) dbUpdate($conn, 'policies', $extras, ['policy_id' => $policy_id]);
        // [v2.1.0] Freeze the original debit note; endorsements are billed on their own notes.
        snapshotIssuedPremium($conn, $company_id, $policy_id);
        ensurePolicyDebitNote($conn, $company_id, $policy_id);
        insertPolicyLog($conn, $policy_id, $company_id, 'policy_created', 'Polis dibuat', $username);
        mysqli_commit($conn);
        jsonResponse(201, 'Policy created successfully', ['policy_id' => $policy_id]);
    } else {
        $error = mysqli_error($conn);
        mysqli_rollback($conn);
        // Forward-compatible: if a UNIQUE(company_id, policy_number) constraint
        // is added to the schema, a concurrent duplicate INSERT surfaces as
        // MySQL error 1062 — return 409 Conflict instead of 500.
        if (mysqli_errno($conn) === 1062) {
            jsonError('ERR_POLICY_040', 409, 'Nomor polis sudah ada untuk perusahaan ini');
        }
        error_log('createPolicy insert failed: ' . $error);
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
    }
}

// --- GET DETAIL (PO-003) ---
function getDetailPolicy($conn, $policy_id, $company_id){
    if (!$policy_id) {
        jsonError('ERR_POLICY_059', 422, 'policy_id wajib diisi');
    }

    $policy_id = mysqli_real_escape_string($conn, $policy_id);

    $result = mysqli_query($conn, "SELECT p.*,
        c.display_name AS customer_name, c.customer_type,
        i.name AS insurer_name, i.short_name AS insurer_short_name, i.assistance_phone AS insurer_assistance_phone,
        c.personal_whatsapp AS customer_whatsapp, c.pic_whatsapp AS customer_pic_whatsapp
        FROM " . APP_SCHEMA . ".policies p
        LEFT JOIN " . APP_SCHEMA . ".customers c ON c.customer_id = p.customer_id
        LEFT JOIN " . APP_SCHEMA . ".insurers  i ON i.insurer_id  = p.insurer_id
        WHERE p.policy_id = '$policy_id' AND p.company_id = '$company_id'
        LIMIT 1");

    if (!$result || mysqli_num_rows($result) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    $row = mysqli_fetch_assoc($result);
    // [v2.1.0] Name as printed with banks / leasing ("Bank X QQ PT ABC") and the billing ledger summary.
    require_once __DIR__ . '/../helpers/schedules.php';
    $row['qq_name'] = policyQqName($conn, $company_id, $row['policy_id'], $row['insured_name'] ?: $row['customer_name']);
    $row['billing'] = endPolicySummary($conn, $row);
    $row['coassurance_total'] = coassuranceTotal($conn, $company_id, $row['policy_id']);
    $row['schedule_counts'] = dbOne($conn, "SELECT
            (SELECT COUNT(*) FROM {app}.policy_locations WHERE policy_id = ?) AS locations,
            (SELECT COUNT(*) FROM {app}.policy_vehicles WHERE policy_id = ?) AS vehicles,
            (SELECT COUNT(*) FROM {app}.policy_parties WHERE policy_id = ?) AS parties,
            (SELECT COUNT(*) FROM {app}.policy_year_schedule WHERE policy_id = ?) AS years,
            (SELECT COUNT(*) FROM {app}.policy_risk_recommendations WHERE policy_id = ? AND status = 'open') AS open_recommendations",
        array_fill(0, 5, $row['policy_id']));
    foreach ($row['schedule_counts'] as $k => $v) $row['schedule_counts'][$k] = (int)$v;
    jsonResponse(200, 'Policy found', $row);
}

/**
 * [v2.1.0] Policy fields that change no premium: currency and its originals, covernote, policy document
 * received, renewal lead time. Returns only the keys present in the request.
 */
function policyExtrasParse(array $input): array {
    $set = inCurrency($input);
    $set += inPresent($input, [
        'sum_insured_fc' => fn($i) => inNumber($i, 'sum_insured_fc', 0, 99_999_999_999_999),
        'premium_fc' => fn($i) => inNumber($i, 'premium_fc', 0, 99_999_999_999_999),
        'covernote_number' => fn($i) => inText($i, 'covernote_number', 60),
        'covernote_date' => fn($i) => inDate($i, 'covernote_date'),
        'covernote_expiry' => fn($i) => inDate($i, 'covernote_expiry'),
        'policy_doc_received_date' => fn($i) => inDate($i, 'policy_doc_received_date'),
        'renewal_lead_days' => fn($i) => inInt($i, 'renewal_lead_days', 1, 365),
    ]);
    if (($set['currency'] ?? null) === 'IDR') { $set['sum_insured_fc'] = null; $set['premium_fc'] = null; }
    return $set;
}

// PUT /policies/{id}/admin — covernote, policy document, renewal lead time, currency. No premium moves.
function updatePolicyAdmin($conn, $policy_id, $company_id, array $input, string $username): void {
    if (!dbOne($conn, "SELECT 1 FROM {app}.policies WHERE policy_id = ? AND company_id = ?", [$policy_id, $company_id])) throw ApiException::from('ERR_POLICY_001');
    $set = policyExtrasParse($input);
    if (!$set) throw ApiException::from('ERR_V21_002', ['field' => 'data']);
    dbUpdate($conn, 'policies', $set + ['updated_by' => $username], ['policy_id' => $policy_id, 'company_id' => $company_id]);
    $labels = ['currency' => 'mata uang', 'exchange_rate' => 'kurs', 'sum_insured_fc' => 'TSI valas', 'premium_fc' => 'premi valas',
        'covernote_number' => 'nomor covernote', 'covernote_date' => 'tanggal covernote', 'covernote_expiry' => 'masa berlaku covernote',
        'policy_doc_received_date' => 'polis diterima', 'renewal_lead_days' => 'jarak pengingat perpanjangan'];
    insertPolicyLog($conn, $policy_id, $company_id, 'policy_updated',
        'Data administrasi polis diperbarui: ' . implode(', ', array_map(fn($k) => $labels[$k] ?? $k, array_keys($set))), $username,
        null, null, null, null, ['after' => $set]);
    getDetailPolicy($conn, $policy_id, $company_id);
}

// --- DELETE (PO-004) ---
// AM-10: why a policy must not be hard-deleted, or null when it has no financial, claim or settled-commission history.
function policyDeleteBlocker($conn, string $policy_id, ?string $payment_status): ?string {
    $pid = mysqli_real_escape_string($conn, $policy_id);
    $count = function (string $sql) use ($conn): int {
        $res = mysqli_query($conn, $sql);
        if (!$res) throw new RuntimeException('policyDeleteBlocker: ' . mysqli_error($conn));
        return (int)mysqli_fetch_assoc($res)['n'];
    };
    $app = APP_SCHEMA;

    if ($payment_status !== null && $payment_status !== 'unpaid') return 'recorded payments';
    if ($count("SELECT COUNT(*) AS n FROM $app.claims WHERE policy_id = '$pid'") > 0) return 'claims';
    if ($count("SELECT COUNT(*) AS n FROM $app.policy_endorsements WHERE policy_id = '$pid'") > 0) return 'endorsement notes';
    if ($count("SELECT COUNT(*) AS n FROM $app.policy_installments WHERE policy_id = '$pid' AND paid_date IS NOT NULL") > 0) return 'paid installments';
    if ($count("SELECT COUNT(*) AS n FROM $app.commissions WHERE policy_id = '$pid' AND status <> 'pending'") > 0) return 'settled commissions';
    if ($count("SELECT COUNT(*) AS n FROM $app.commission_statement_items si JOIN $app.commissions c ON c.commission_id = si.commission_id
        WHERE c.policy_id = '$pid'") > 0) return 'commission statement items';
    return null;
}

function deletePolicy($conn, $policy_id, $company_id) {
    if (!$policy_id) {
        jsonError('ERR_POLICY_059', 422, 'policy_id wajib diisi');
    }

    $policy_id = mysqli_real_escape_string($conn, $policy_id);

    $check = mysqli_query($conn,
        "SELECT policy_id FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    // Documents are an audit trail (and FK-bound to the policy), so a policy
    // that has any — even soft-deleted ones — cannot be hard-deleted.
    $docCheck = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM " . APP_SCHEMA . ".documents WHERE policy_id = '$policy_id'");
    if ($docCheck && (int)mysqli_fetch_assoc($docCheck)['cnt'] > 0) {
        jsonError('ERR_POLICY_060', 409, 'Polis yang memiliki dokumen tidak bisa dihapus. Batalkan polis sebagai gantinya.');
    }

    // Wrap the cascade deletes + parent delete in a transaction. Previously
    // they ran as independent statements — if the final DELETE failed, all
    // child records were already gone, leaving an orphan policy with no
    // coverages/logs/commission. Best long-term fix is ON DELETE CASCADE FKs;
    // until then, the transaction keeps the cascade atomic.
    mysqli_begin_transaction($conn);
    try {
        // AM-10: lock the policy row while its financial history is checked, so a payment or claim cannot be
        // added between the check and the delete. A policy with money, claims or settled commission is a
        // financial record and is never deleted: cancel it instead.
        $state = mysqli_query($conn, "SELECT payment_status FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' FOR UPDATE");
        $payment_status = ($state && ($stateRow = mysqli_fetch_assoc($state))) ? $stateRow['payment_status'] : null;
        $blocker = policyDeleteBlocker($conn, $policy_id, $payment_status);
        if ($blocker !== null) {
            mysqli_rollback($conn);
            jsonError('ERR_COMMON_008', 409, "Polis tidak bisa dihapus karena masih memiliki $blocker. Batalkan polis sebagai gantinya.");
        }

        // policy_logs stay: they are the audit trail, and nothing references them by foreign key.
        $ok = true;
        $ok = $ok && mysqli_query($conn, "DELETE FROM " . APP_SCHEMA . ".follow_up_logs  WHERE policy_id = '$policy_id'");
        $ok = $ok && mysqli_query($conn, "DELETE FROM " . APP_SCHEMA . ".policy_coverages WHERE policy_id = '$policy_id'");
        $ok = $ok && mysqli_query($conn, "DELETE FROM " . APP_SCHEMA . ".policy_coassurance WHERE policy_id = '$policy_id'");
        $ok = $ok && mysqli_query($conn, "DELETE FROM " . APP_SCHEMA . ".commissions      WHERE policy_id = '$policy_id'");
        $ok = $ok && mysqli_query($conn, "DELETE FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id'");
        if (!$ok) throw new Exception(mysqli_error($conn));
        mysqli_commit($conn);
        jsonResponse(200, 'Policy deleted successfully');
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        RequestLogger::setException($e);
        error_log('deletePolicy failed: ' . $e->getMessage());
        Response::error('ERR_POLICY_024', 'Gagal menghapus polis', 500);
    }
}

// --- UPDATE (PO-005) ---
function updatePolicy($conn, $policy_id, $input, $username, $company_id){
    if (!$policy_id) {
        jsonError('ERR_POLICY_059', 422, 'policy_id wajib diisi');
    }

    $policy_id = mysqli_real_escape_string($conn, $policy_id);

    $check = mysqli_query($conn,
        "SELECT issuing_agent_id, policy_number, premium_amount, commission_rate, commission_tax_rate, materai_amount, biaya_polis, diskon,
                object_insured, insured_name, sum_insured, coverage_notes, construction_class,
                risk_address, risk_village, risk_district, risk_city, risk_province, risk_postal_code, risk_latitude, risk_longitude,
                coverage_start, coverage_end, notes, issued_premium_amount, renewal_status
         FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }
    $current = mysqli_fetch_assoc($check);
    if ($current['renewal_status'] === 'cancelled') throw ApiException::from('ERR_V21_014');

    // PUT is the endorsement path: the insurer's endorsement number and effective date go in the log.
    $change = policyChangeParse($input);
    $change['kind'] = 'endorsement';
    // [v2.1.0] The premium difference is billed through its own debit / credit note (helpers/endorsements.php).
    $billing = endBillingParse($input);
    $contract_before = ['sum_insured' => (int)$current['sum_insured'], 'premium' => (int)$current['premium_amount']];

    // With coverage items, sum_insured and premium_amount are derived from them (change the items instead).
    $cov_count = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".policy_coverages WHERE policy_id = '$policy_id'"))['n'];
    if ((int)$cov_count > 0) {
        unset($input['sum_insured'], $input['premium_amount']);
    }

    $updates = [];

    // [NEW v1.2.0] policy_number: correctable if entered wrong. Unique per company; unchanged values are dropped so they don't reach the audit log.
    if (isset($input['policy_number'])) {
        $new_policy_number = validatePolicyNumberChange($conn, $policy_id, $company_id, $input['policy_number'], $current['policy_number']);
        if ($new_policy_number !== $current['policy_number']) {
            $updates[] = "policy_number = '" . mysqli_real_escape_string($conn, $new_policy_number) . "'";
            $input['policy_number'] = $new_policy_number;
        } else {
            unset($input['policy_number']);
        }
    }
    // [NEW v1.7.0] Sub-agent: '' / null clears it (main agent). The pending commission is re-snapshotted after the update.
    $agent_changed = false;
    if (array_key_exists('issuing_agent_id', $input)) {
        $new_agent = requireActiveSubAgentId($conn, $company_id, $input['issuing_agent_id']);
        if ($new_agent !== ($current['issuing_agent_id'] ?: null)) {
            $agent_changed = true;
            $updates[] = "issuing_agent_id = " . ($new_agent !== null ? "'" . mysqli_real_escape_string($conn, $new_agent) . "'" : 'NULL');
        }
        $input['issuing_agent_id'] = $new_agent;
    }
    if (array_key_exists('object_insured', $input)) {
        $val = trim(mysqli_real_escape_string($conn, (string)$input['object_insured']));
        $updates[] = "object_insured = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    // [NEW v1.1] insured_name: optional "nama tertanggung" override, falls back to customer.display_name when NULL.
    if (array_key_exists('insured_name', $input)) {
        $val = trim(mysqli_real_escape_string($conn, (string)$input['insured_name']));
        $updates[] = "insured_name = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['sum_insured'])) {
        $updates[] = "sum_insured = " . inMoney($input, 'sum_insured', true); // AM-19: negatives rejected
    }
    if (isset($input['coverage_notes'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['coverage_notes']));
        $updates[] = "coverage_notes = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['construction_class'])) {
        $valid_classes = ['I', 'II', 'III'];
        $cc = strtoupper(trim($input['construction_class']));
        if ($input['construction_class'] === null || $input['construction_class'] === '') {
            $updates[] = "construction_class = NULL";
        } elseif (in_array($cc, $valid_classes, true)) {
            $updates[] = "construction_class = '$cc'";
        } else {
            jsonError('ERR_POLICY_061', 422, 'construction_class harus I, II, atau III');
        }
    }
    // [NEW v1.2.0] Risk location: structured address + coordinates for the insured property.
    if (isset($input['risk_address'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_address']));
        $updates[] = "risk_address = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_village'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_village']));
        $updates[] = "risk_village = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_district'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_district']));
        $updates[] = "risk_district = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_city'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_city']));
        $updates[] = "risk_city = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_province'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_province']));
        $updates[] = "risk_province = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_postal_code'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_postal_code']));
        if ($val !== '' && !preg_match('/^\d{5}$/', $val)) {
            jsonError('ERR_POLICY_054', 422, 'risk_postal_code harus kode pos Indonesia 5 digit (mis. "17530")');
        }
        $updates[] = "risk_postal_code = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_latitude']) || isset($input['risk_longitude'])) {
        $risk_lat_raw = $input['risk_latitude']  ?? null;
        $risk_lng_raw = $input['risk_longitude'] ?? null;
        $has_risk_lat = $risk_lat_raw !== null && $risk_lat_raw !== '';
        $has_risk_lng = $risk_lng_raw !== null && $risk_lng_raw !== '';
        if ($has_risk_lat xor $has_risk_lng) {
            jsonError('ERR_POLICY_055', 422, 'risk_latitude dan risk_longitude harus diisi bersama');
        }
        if ($has_risk_lat && $has_risk_lng) {
            if (!is_numeric($risk_lat_raw) || !is_numeric($risk_lng_raw)) {
                jsonError('ERR_POLICY_056', 422, 'risk_latitude dan risk_longitude harus berupa angka');
            }
            $risk_lat = (float)$risk_lat_raw;
            $risk_lng = (float)$risk_lng_raw;
            if ($risk_lat < -90 || $risk_lat > 90) {
                jsonError('ERR_POLICY_057', 422, 'risk_latitude harus antara -90 dan 90');
            }
            if ($risk_lng < -180 || $risk_lng > 180) {
                jsonError('ERR_POLICY_058', 422, 'risk_longitude harus antara -180 dan 180');
            }
            $updates[] = "risk_latitude = "  . sprintf('%.7f', $risk_lat);
            $updates[] = "risk_longitude = " . sprintf('%.7f', $risk_lng);
        } else {
            // Both explicitly cleared → remove the pin.
            $updates[] = "risk_latitude = NULL";
            $updates[] = "risk_longitude = NULL";
        }
    }
    // AM-20: real calendar dates (inDate), and the end must be after the start. The check uses the effective
    // values: the new input where given, the stored value otherwise.
    if (isset($input['coverage_start'])) {
        $updates[] = "coverage_start = '" . inDate($input, 'coverage_start', true) . "'";
    }
    if (isset($input['coverage_end'])) {
        $updates[] = "coverage_end = '" . inDate($input, 'coverage_end', true) . "'";
    }
    if (isset($input['coverage_start']) || isset($input['coverage_end'])) {
        $eff_start = inDate($input, 'coverage_start') ?? (string)$current['coverage_start'];
        $eff_end   = inDate($input, 'coverage_end')   ?? (string)$current['coverage_end'];
        if ($eff_end <= $eff_start) throw ApiException::from('ERR_POLICY_007');
    }
    if (isset($input['notes'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['notes']));
        $updates[] = "notes = " . ($val !== '' ? "'$val'" : 'NULL');
    }

    $new_premium    = isset($input['premium_amount']) ? inMoney($input, 'premium_amount', true) : null;
    $new_rate       = isset($input['commission_rate']) ? round(inNumber($input, 'commission_rate', 0, 100, true), 2) : null;
    $new_materai    = isset($input['materai_amount']) ? inMoney($input, 'materai_amount', true) : null;
    $new_tax_rate   = isset($input['commission_tax_rate']) ? round(inNumber($input, 'commission_tax_rate', 0, 1, true), 4) : null;
    $new_biaya      = isset($input['biaya_polis']) ? inMoney($input, 'biaya_polis', true) : null;
    $new_diskon     = isset($input['diskon']) ? inMoney($input, 'diskon', true) : null;

    if ($new_premium  !== null) { $updates[] = "premium_amount = $new_premium"; }
    if ($new_rate     !== null) { $updates[] = "commission_rate = $new_rate"; }
    if ($new_materai  !== null) { $updates[] = "materai_amount = $new_materai"; }
    if ($new_tax_rate !== null) { $updates[] = "commission_tax_rate = $new_tax_rate"; }
    if ($new_biaya    !== null) { $updates[] = "biaya_polis = $new_biaya"; }
    if ($new_diskon   !== null) { $updates[] = "diskon = $new_diskon"; }

    if ($new_premium !== null || $new_rate !== null || $new_materai !== null || $new_tax_rate !== null || $new_biaya !== null || $new_diskon !== null) {
        $premium     = $new_premium  ?? (int)$current['premium_amount'];
        $rate        = $new_rate     ?? (float)$current['commission_rate'];
        $materai     = $new_materai  ?? (int)$current['materai_amount'];
        $tax_rate    = $new_tax_rate ?? (float)$current['commission_tax_rate'];
        $biaya_polis = $new_biaya    ?? (int)$current['biaya_polis'];
        $diskon      = $new_diskon   ?? (int)$current['diskon'];

        $comm_amount  = (int)round($premium * $rate / 100);
        $tax_amount   = (int)round($comm_amount * $tax_rate);
        $net_comm     = $comm_amount - $tax_amount;
        $cust_premium = $premium + $materai + $biaya_polis - $comm_amount - $diskon;

        $updates[] = "commission_amount = $comm_amount";
        $updates[] = "commission_tax_amount = $tax_amount";
        $updates[] = "net_commission_amount = $net_comm";
        $updates[] = "customer_premium_amount = $cust_premium";
    }

    if (empty($updates)) {
        jsonError('ERR_POLICY_036', 422, 'Tidak ada field yang diubah');
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    // AM-08: the policy row, its log, the commission and the ledger note commit together or not at all.
    $ledger = dbTransaction($conn, function () use ($conn, $policy_id, $company_id, $input, $username, $updates, $current, $change, $billing, $contract_before, $agent_changed, $new_rate, $new_tax_rate) {
        if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".policies SET " . implode(', ', $updates) . " WHERE policy_id = '$policy_id' AND company_id = '$company_id'")) {
            throw new RuntimeException('updatePolicy UPDATE: ' . mysqli_error($conn));
        }
        // Determine event type: endorsement when financial or date fields change
        $financial_keys = ['sum_insured', 'premium_amount', 'commission_rate', 'commission_tax_rate', 'materai_amount', 'biaya_polis', 'diskon', 'coverage_start', 'coverage_end'];
        $is_endorsement = (bool)array_intersect($financial_keys, array_keys($input));
        $event_type     = $is_endorsement ? 'endorsement' : 'policy_updated';

        $changed_labels = [];
        $before = [];
        $after  = [];
        $label_map = [
            'policy_number'       => 'nomor polis',
            'issuing_agent_id'    => 'sub-agen',
            'object_insured'      => 'objek pertanggungan',
            'insured_name'        => 'nama tertanggung',
            'sum_insured'         => 'uang pertanggungan',
            'coverage_notes'      => 'catatan pertanggungan',
            'construction_class'  => 'kelas konstruksi',
            'risk_address'        => 'alamat lokasi risiko',
            'risk_village'        => 'kelurahan/desa',
            'risk_district'       => 'kecamatan',
            'risk_city'           => 'kota/kabupaten',
            'risk_province'       => 'provinsi',
            'risk_postal_code'    => 'kode pos',
            'risk_latitude'       => 'latitude lokasi risiko',
            'risk_longitude'      => 'longitude lokasi risiko',
            'coverage_start'      => 'mulai pertanggungan',
            'coverage_end'        => 'akhir pertanggungan',
            'premium_amount'      => 'premi',
            'materai_amount'      => 'materai',
            'biaya_polis'         => 'biaya polis',
            'diskon'              => 'diskon',
            'commission_rate'     => 'rate komisi',
            'commission_tax_rate' => 'rate pajak komisi',
            'notes'               => 'catatan',
        ];
        foreach ($label_map as $field => $label) {
            if (isset($input[$field]) || ($field === 'issuing_agent_id' && $agent_changed)) {
                $changed_labels[] = $label;
                $before[$field]   = $current[$field] ?? null;
                $after[$field]    = $input[$field];
            }
        }
        $desc = ($is_endorsement ? 'Endorsemen' : 'Polis diperbarui')
            . (!empty($changed_labels) ? ': ' . implode(', ', $changed_labels) : '');

        $log_meta = ['before' => $before, 'after' => $after];
        if ($is_endorsement) {
            $log_meta['kind'] = 'endorsement';
            foreach (['endorsement_number', 'effective_date'] as $k) {
                if ($change[$k] !== null) $log_meta[$k] = $change[$k];
            }
        }
        insertPolicyLog($conn, $policy_id, $company_id, $event_type, $desc, $username,
            null, null, null, null, $log_meta);

        if ($agent_changed) {
            reassignCommissionSubAgent($conn, $company_id, $policy_id, $input['issuing_agent_id']);
        }

        // [v2.1.0] The policy's commission record stays on the original debit note. A new rate or tax rate
        // still applies to it; the premium difference earns its commission on the endorsement note below.
        if ($new_rate !== null || $new_tax_rate !== null) {
            $issued_premium = (int)($current['issued_premium_amount'] ?? $current['premium_amount']);
            $final_rate     = $new_rate     ?? (float)$current['commission_rate'];
            $final_tax_rate = $new_tax_rate ?? (float)$current['commission_tax_rate'];
            syncCommission($conn, $policy_id, $issued_premium, $final_rate, (int)round($issued_premium * $final_rate / 100), $final_tax_rate);
        }

        return endFromContractChange($conn, $company_id, $policy_id, $change, $billing, $contract_before,
            policyContractTotals($conn, $company_id, $policy_id), 'sum_insured_change',
            $desc, 'policy_update', $username, 'policies', $policy_id);
    });

    jsonResponse(200, 'Policy updated successfully', ['endorsement' => $ledger]);
}

// --- DIRECT UPDATE WITHOUT ENDORSEMENT (PO-006) ---
function directUpdatePolicy($conn, $policy_id, $input, $username, $company_id) {
    if (!$policy_id) {
        jsonError('ERR_POLICY_059', 422, 'policy_id wajib diisi');
    }

    $policy_id = mysqli_real_escape_string($conn, $policy_id);

    $check = mysqli_query($conn,
        "SELECT customer_id, policy_number, premium_amount, customer_premium_amount, commission_rate, commission_tax_rate, materai_amount, biaya_polis, diskon,
                object_insured, insured_name, sum_insured, coverage_notes, construction_class,
                risk_address, risk_village, risk_district, risk_city, risk_province, risk_postal_code, risk_latitude, risk_longitude,
                coverage_start, coverage_end, notes, renewal_status
         FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }
    $current = mysqli_fetch_assoc($check);
    // AM-26: the correction path had no cancelled guard, so a cancelled policy could still be edited (updatePolicy has one).
    if ($current['renewal_status'] === 'cancelled') throw ApiException::from('ERR_V21_014');

    // PATCH is always a correction of the agent's own input: a reason is required, no endorsement is created.
    $input['change_kind'] = 'correction';
    $change = policyChangeParse($input);

    // With coverage items, sum_insured and premium_amount are derived from them (change the items instead).
    $cov_count = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".policy_coverages WHERE policy_id = '$policy_id'"))['n'];
    if ((int)$cov_count > 0) {
        unset($input['sum_insured'], $input['premium_amount']);
    }

    // Drop values that equal what is stored, so only real changes reach the log and the lock check below.
    foreach (['sum_insured', 'premium_amount', 'materai_amount', 'biaya_polis', 'diskon'] as $f) {
        if (isset($input[$f]) && (int)$input[$f] === (int)$current[$f]) unset($input[$f]);
    }
    foreach (['commission_rate' => 2, 'commission_tax_rate' => 4] as $f => $dp) {
        if (isset($input[$f]) && round((float)$input[$f], $dp) === round((float)$current[$f], $dp)) unset($input[$f]);
    }

    // [NEW] Wrong nasabah chosen at creation. Only allowed while nothing else depends on the policy.
    $customer_changed = false;
    if (isset($input['customer_id'])) {
        $new_customer = trim((string)$input['customer_id']);
        if ($new_customer === $current['customer_id']) {
            unset($input['customer_id']);
        } else {
            $cq = mysqli_query($conn, "SELECT display_name FROM " . APP_SCHEMA . ".customers WHERE customer_id = '" . mysqli_real_escape_string($conn, $new_customer) . "' AND company_id = '$company_id' LIMIT 1");
            $new_customer_row = $cq ? mysqli_fetch_assoc($cq) : null;
            if (!$new_customer_row) throw ApiException::from('ERR_CHG_006');
            $customer_changed = true;
        }
    }

    // Money and the customer are locked once the policy is paid, has a claim, or was renewed.
    $money_keys = ['sum_insured', 'premium_amount', 'materai_amount', 'biaya_polis', 'diskon', 'commission_rate', 'commission_tax_rate'];
    if ($customer_changed || array_intersect($money_keys, array_keys($input))) {
        policyChangeGuard($conn, $policy_id, $company_id, $change);
    }

    $updates = [];
    if ($customer_changed) {
        $updates[] = "customer_id = '" . mysqli_real_escape_string($conn, $new_customer) . "'";
    }

    // [NEW v1.2.0] policy_number: correctable if entered wrong. Unique per company; unchanged values are dropped so they don't reach the audit log.
    if (isset($input['policy_number'])) {
        $new_policy_number = validatePolicyNumberChange($conn, $policy_id, $company_id, $input['policy_number'], $current['policy_number']);
        if ($new_policy_number !== $current['policy_number']) {
            $updates[] = "policy_number = '" . mysqli_real_escape_string($conn, $new_policy_number) . "'";
            $input['policy_number'] = $new_policy_number;
        } else {
            unset($input['policy_number']);
        }
    }
    if (array_key_exists('object_insured', $input)) {
        $val = trim(mysqli_real_escape_string($conn, (string)$input['object_insured']));
        $updates[] = "object_insured = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    // [NEW v1.1] insured_name: optional "nama tertanggung" override, falls back to customer.display_name when NULL.
    if (array_key_exists('insured_name', $input)) {
        $val = trim(mysqli_real_escape_string($conn, (string)$input['insured_name']));
        $updates[] = "insured_name = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['sum_insured'])) {
        $updates[] = "sum_insured = " . inMoney($input, 'sum_insured', true); // AM-19: negatives rejected
    }
    if (isset($input['coverage_notes'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['coverage_notes']));
        $updates[] = "coverage_notes = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['construction_class'])) {
        $valid_classes = ['I', 'II', 'III'];
        $cc = strtoupper(trim($input['construction_class']));
        if ($input['construction_class'] === null || $input['construction_class'] === '') {
            $updates[] = "construction_class = NULL";
        } elseif (in_array($cc, $valid_classes, true)) {
            $updates[] = "construction_class = '$cc'";
        } else {
            jsonError('ERR_POLICY_061', 422, 'construction_class harus I, II, atau III');
        }
    }
    // [NEW v1.2.0] Risk location: structured address + coordinates for the insured property.
    if (isset($input['risk_address'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_address']));
        $updates[] = "risk_address = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_village'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_village']));
        $updates[] = "risk_village = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_district'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_district']));
        $updates[] = "risk_district = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_city'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_city']));
        $updates[] = "risk_city = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_province'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_province']));
        $updates[] = "risk_province = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_postal_code'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['risk_postal_code']));
        if ($val !== '' && !preg_match('/^\d{5}$/', $val)) {
            jsonError('ERR_POLICY_054', 422, 'risk_postal_code harus kode pos Indonesia 5 digit (mis. "17530")');
        }
        $updates[] = "risk_postal_code = " . ($val !== '' ? "'$val'" : 'NULL');
    }
    if (isset($input['risk_latitude']) || isset($input['risk_longitude'])) {
        $risk_lat_raw = $input['risk_latitude']  ?? null;
        $risk_lng_raw = $input['risk_longitude'] ?? null;
        $has_risk_lat = $risk_lat_raw !== null && $risk_lat_raw !== '';
        $has_risk_lng = $risk_lng_raw !== null && $risk_lng_raw !== '';
        if ($has_risk_lat xor $has_risk_lng) {
            jsonError('ERR_POLICY_055', 422, 'risk_latitude dan risk_longitude harus diisi bersama');
        }
        if ($has_risk_lat && $has_risk_lng) {
            if (!is_numeric($risk_lat_raw) || !is_numeric($risk_lng_raw)) {
                jsonError('ERR_POLICY_056', 422, 'risk_latitude dan risk_longitude harus berupa angka');
            }
            $risk_lat = (float)$risk_lat_raw;
            $risk_lng = (float)$risk_lng_raw;
            if ($risk_lat < -90 || $risk_lat > 90) {
                jsonError('ERR_POLICY_057', 422, 'risk_latitude harus antara -90 dan 90');
            }
            if ($risk_lng < -180 || $risk_lng > 180) {
                jsonError('ERR_POLICY_058', 422, 'risk_longitude harus antara -180 dan 180');
            }
            $updates[] = "risk_latitude = "  . sprintf('%.7f', $risk_lat);
            $updates[] = "risk_longitude = " . sprintf('%.7f', $risk_lng);
        } else {
            // Both explicitly cleared → remove the pin.
            $updates[] = "risk_latitude = NULL";
            $updates[] = "risk_longitude = NULL";
        }
    }
    // AM-20: real calendar dates (inDate), and the end must be after the start. The check uses the effective
    // values: the new input where given, the stored value otherwise.
    if (isset($input['coverage_start'])) {
        $updates[] = "coverage_start = '" . inDate($input, 'coverage_start', true) . "'";
    }
    if (isset($input['coverage_end'])) {
        $updates[] = "coverage_end = '" . inDate($input, 'coverage_end', true) . "'";
    }
    if (isset($input['coverage_start']) || isset($input['coverage_end'])) {
        $eff_start = inDate($input, 'coverage_start') ?? (string)$current['coverage_start'];
        $eff_end   = inDate($input, 'coverage_end')   ?? (string)$current['coverage_end'];
        if ($eff_end <= $eff_start) throw ApiException::from('ERR_POLICY_007');
    }
    if (isset($input['notes'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['notes']));
        $updates[] = "notes = " . ($val !== '' ? "'$val'" : 'NULL');
    }

    $new_premium  = isset($input['premium_amount']) ? inMoney($input, 'premium_amount', true) : null;
    $new_rate     = isset($input['commission_rate']) ? round(inNumber($input, 'commission_rate', 0, 100, true), 2) : null;
    $new_materai  = isset($input['materai_amount']) ? inMoney($input, 'materai_amount', true) : null;
    $new_tax_rate = isset($input['commission_tax_rate']) ? round(inNumber($input, 'commission_tax_rate', 0, 1, true), 4) : null;
    $new_biaya    = isset($input['biaya_polis']) ? inMoney($input, 'biaya_polis', true) : null;
    $new_diskon   = isset($input['diskon']) ? inMoney($input, 'diskon', true) : null;

    if ($new_premium  !== null) { $updates[] = "premium_amount = $new_premium"; }
    if ($new_rate     !== null) { $updates[] = "commission_rate = $new_rate"; }
    if ($new_materai  !== null) { $updates[] = "materai_amount = $new_materai"; }
    if ($new_tax_rate !== null) { $updates[] = "commission_tax_rate = $new_tax_rate"; }
    if ($new_biaya    !== null) { $updates[] = "biaya_polis = $new_biaya"; }
    if ($new_diskon   !== null) { $updates[] = "diskon = $new_diskon"; }

    if ($new_premium !== null || $new_rate !== null || $new_materai !== null || $new_tax_rate !== null || $new_biaya !== null || $new_diskon !== null) {
        $premium     = $new_premium  ?? (int)$current['premium_amount'];
        $rate        = $new_rate     ?? (float)$current['commission_rate'];
        $materai     = $new_materai  ?? (int)$current['materai_amount'];
        $tax_rate    = $new_tax_rate ?? (float)$current['commission_tax_rate'];
        $biaya_polis = $new_biaya    ?? (int)$current['biaya_polis'];
        $diskon      = $new_diskon   ?? (int)$current['diskon'];

        $comm_amount  = (int)round($premium * $rate / 100);
        $tax_amount   = (int)round($comm_amount * $tax_rate);
        $net_comm     = $comm_amount - $tax_amount;
        $cust_premium = $premium + $materai + $biaya_polis - $comm_amount - $diskon;

        $updates[] = "commission_amount = $comm_amount";
        $updates[] = "commission_tax_amount = $tax_amount";
        $updates[] = "net_commission_amount = $net_comm";
        $updates[] = "customer_premium_amount = $cust_premium";
    }

    if (empty($updates)) {
        jsonError('ERR_POLICY_036', 422, 'Tidak ada field yang diubah');
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    // AM-08: the policy row, its log, the debit-note shift and the commission commit together.
    $new_customer     = $new_customer ?? null;
    $new_customer_row = $new_customer_row ?? null;
    dbTransaction($conn, function () use ($conn, $policy_id, $company_id, $input, $username, $updates, $current, $change, $customer_changed, $new_customer, $new_customer_row, $new_premium, $new_rate, $new_materai, $new_tax_rate) {
        if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".policies SET " . implode(', ', $updates) . " WHERE policy_id = '$policy_id' AND company_id = '$company_id'")) {
            throw new RuntimeException('directUpdatePolicy UPDATE: ' . mysqli_error($conn));
        }
        $label_map = [
            'policy_number'       => 'nomor polis',
            'object_insured'      => 'objek pertanggungan',
            'insured_name'        => 'nama tertanggung',
            'sum_insured'         => 'uang pertanggungan',
            'coverage_notes'      => 'catatan pertanggungan',
            'construction_class'  => 'kelas konstruksi',
            'risk_address'        => 'alamat lokasi risiko',
            'risk_village'        => 'kelurahan/desa',
            'risk_district'       => 'kecamatan',
            'risk_city'           => 'kota/kabupaten',
            'risk_province'       => 'provinsi',
            'risk_postal_code'    => 'kode pos',
            'risk_latitude'       => 'latitude lokasi risiko',
            'risk_longitude'      => 'longitude lokasi risiko',
            'coverage_start'      => 'mulai pertanggungan',
            'coverage_end'        => 'akhir pertanggungan',
            'premium_amount'      => 'premi',
            'materai_amount'      => 'materai',
            'biaya_polis'         => 'biaya polis',
            'diskon'              => 'diskon',
            'commission_rate'     => 'rate komisi',
            'commission_tax_rate' => 'rate pajak komisi',
            'notes'               => 'catatan',
        ];
        $label_map['customer_id'] = 'nasabah';
        $changed_labels = [];
        $before = [];
        $after  = [];
        foreach ($label_map as $field => $label) {
            if (isset($input[$field])) {
                $changed_labels[] = $label;
                $before[$field]   = $current[$field] ?? null;
                $after[$field]    = $input[$field];
            }
        }

        $log_meta = ['before' => $before, 'after' => $after];
        if ($customer_changed) {
            $old_c = mysqli_fetch_assoc(mysqli_query($conn, "SELECT display_name FROM " . APP_SCHEMA . ".customers WHERE customer_id = '" . mysqli_real_escape_string($conn, $current['customer_id']) . "' LIMIT 1"));
            $log_meta['customer_from'] = $old_c['display_name'] ?? $current['customer_id'];
            $log_meta['customer_to']   = $new_customer_row['display_name'];
            // Documents carry the policy's customer; keep them with the policy.
            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".documents SET customer_id = '" . mysqli_real_escape_string($conn, $new_customer) . "' WHERE policy_id = '$policy_id' AND company_id = '$company_id'");
        }
        policyChangeLog($conn, $policy_id, $company_id, $change,
            !empty($changed_labels) ? implode(', ', $changed_labels) : 'polis diperbarui', $username, null, null, $log_meta);

        // [v2.1.0] A correction fixes the original entry: the original debit note moves by the correction's own
        // difference (endorsement notes stay as billed), and the pending commission follows the original note.
        correctionShiftIssued($conn, $company_id, $policy_id, (int)$current['premium_amount'], (int)$current['customer_premium_amount']);
        if ($new_premium !== null || $new_rate !== null || $new_materai !== null || $new_tax_rate !== null) {
            $issued         = (int)dbValue($conn, "SELECT issued_premium_amount FROM {app}.policies WHERE policy_id = ?", [$policy_id]);
            $final_rate     = $new_rate     ?? (float)$current['commission_rate'];
            $final_tax_rate = $new_tax_rate ?? (float)$current['commission_tax_rate'];
            syncCommission($conn, $policy_id, $issued, $final_rate, (int)round($issued * $final_rate / 100), $final_tax_rate);
        }
    });

    jsonResponse(200, 'Policy updated successfully');
}

// --- UPDATE RENEWAL STATUS (PO-007) ---
function updateRenewalStatus($conn, $policy_id, $company_id, $input, $username){
    if (!$policy_id) {
        jsonError('ERR_POLICY_059', 422, 'policy_id wajib diisi');
    }

    $raw_policy_id = $policy_id; // the renewal workflow helpers escape their own input
    $policy_id = mysqli_real_escape_string($conn, $policy_id);
    $status    = isset($input['renewal_status']) ? mysqli_real_escape_string($conn, $input['renewal_status']) : null;

    if (!$status || !in_array($status, ['pending', 'renewed', 'lapsed', 'cancelled'], true)) {
        jsonError('ERR_POLICY_062', 422, 'renewal_status wajib diisi dan harus: pending, renewed, lapsed, atau cancelled');
    }

    $check = mysqli_query($conn, "SELECT renewal_status FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }
    $old_status = mysqli_fetch_assoc($check)['renewal_status'] ?? 'pending';

    // AM-03: manual changes only move pending <-> lapsed. 'renewed' is set by renew.php and 'cancelled'
    // by the cancel endpoint, since those flows also write the new policy, ledger and commission records.
    if ($old_status === $status) {
        jsonResponse(200, 'Renewal status unchanged');
    }
    $allowedNext = ['pending' => ['lapsed'], 'lapsed' => ['pending']];
    if (!in_array($status, $allowedNext[$old_status] ?? [], true)) {
        jsonError('ERR_COMMON_008', 409, "Status perpanjangan tidak bisa berubah dari $old_status ke $status. Gunakan alur perpanjangan atau pembatalan.");
    }

    // AM-27: policies.renewal_status and renewal_workflows.stage describe the same renewal, so both move in one transaction.
    // "lapsed" means the workflow is 'declined'. Reopening a lapsed renewal goes through the workflow (declined → terms_requested),
    // because that is the only move that leaves 'declined' there.
    $now     = date('Y-m-d H:i:s');
    $old_esc = mysqli_real_escape_string($conn, $old_status);
    mysqli_begin_transaction($conn);
    try {
        $w = rwfEnsure($conn, $company_id, $raw_policy_id, $username);
        if ($status === 'pending' && $w['stage'] === 'declined') {
            mysqli_rollback($conn);
            jsonError('ERR_POLICY_063', 409, 'Perpanjangan ditolak di alur perpanjangan. Buka kembali dari alur perpanjangan.');
        }
        // The WHERE on the old status makes this an atomic check-and-set: a concurrent change returns 409.
        if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".policies SET renewal_status = '$status', updated_by = '$username', updated_at = '$now'
            WHERE policy_id = '$policy_id' AND company_id = '$company_id' AND COALESCE(renewal_status, 'pending') = '$old_esc'")) {
            throw new RuntimeException('updateRenewalStatus: ' . mysqli_error($conn));
        }
        if (mysqli_affected_rows($conn) === 0) {
            mysqli_rollback($conn);
            jsonError('ERR_POLICY_064', 409, 'Status perpanjangan diubah oleh permintaan lain. Muat ulang lalu coba lagi.');
        }
        if ($status === 'lapsed' && $w['stage'] !== 'declined') {
            if ($w['stage'] === 'issued') {
                mysqli_rollback($conn);
                jsonError('ERR_POLICY_065', 409, 'Perpanjangan sudah diterbitkan. Tidak bisa ditandai lapsed.');
            }
            $lost = in_array($input['lost_reason'] ?? null, RWF_LOST_REASONS, true) ? $input['lost_reason'] : 'no_response';
            $wid  = mysqli_real_escape_string($conn, $w['workflow_id']);
            $usr  = mysqli_real_escape_string($conn, $username);
            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".renewal_workflows
                SET stage = 'declined', stage_changed_at = NOW(), lost_reason = '$lost', lost_note = 'Ditandai lapsed dari status polis', updated_by = '$usr'
                WHERE workflow_id = '$wid'")) {
                throw new RuntimeException('updateRenewalStatus workflow: ' . mysqli_error($conn));
            }
            rwfAddEvent($conn, $w['workflow_id'], $w['stage'], 'declined', 'Status polis diubah menjadi lapsed', $username);
        }
        mysqli_commit($conn);
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        throw $e;
    }
    insertPolicyLog($conn, $policy_id, $company_id, 'renewal_status_changed',
        "Status renewal diubah: $old_status → $status", $username, $old_status, $status);
    jsonResponse(200, 'Renewal status updated successfully');
}

// --- ADD FOLLOW-UP (PO-008) ---
function addFollowUp($conn, $policy_id, $company_id, $input, $username){
    if (!$policy_id) {
        jsonError('ERR_POLICY_059', 422, 'policy_id wajib diisi');
    }

    $policy_id = mysqli_real_escape_string($conn, $policy_id);

    $policy_res = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1");
    if (!$policy_res || mysqli_num_rows($policy_res) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    $followup_date = isset($input['follow_up_date']) ? trim(mysqli_real_escape_string($conn, $input['follow_up_date'])) : date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $followup_date)) {
        jsonError('ERR_POLICY_066', 422, 'follow_up_date harus berformat YYYY-MM-DD');
    }

    $valid_statuses  = ['not_contacted', 'contacted', 'customer_confirmed', 'customer_declined', 'no_response'];
    $followup_status = isset($input['followup_status']) && in_array($input['followup_status'], $valid_statuses, true)
        ? mysqli_real_escape_string($conn, $input['followup_status'])
        : 'not_contacted';
    $channel = isset($input['channel']) ? trim(mysqli_real_escape_string($conn, $input['channel'])) : '';
    $notes   = isset($input['notes'])   ? trim(mysqli_real_escape_string($conn, $input['notes']))   : '';

    $followup_id = 'fu_' . bin2hex(random_bytes(10)); // AC-39
    $now         = date('Y-m-d H:i:s');
    $channel_sql = $channel !== '' ? "'$channel'" : 'NULL';
    $notes_sql   = $notes   !== '' ? "'$notes'"   : 'NULL';

    $sql = "INSERT INTO " . APP_SCHEMA . ".follow_up_logs (followup_id, policy_id, followup_status, channel, notes, followup_date, created_by, created_at)
        VALUES ('$followup_id', '$policy_id', '$followup_status', $channel_sql, $notes_sql, '$followup_date', '$username', '$now')";

    if (mysqli_query($conn, $sql)) {
        $channel_label = $channel !== '' ? " via $channel" : '';
        insertPolicyLog($conn, $policy_id, $company_id, 'followup_logged',
            "Follow-up dicatat{$channel_label}: $followup_status", $username,
            null, null, 'follow_up_logs', $followup_id);
        jsonResponse(201, 'Follow-up logged successfully', ['followup_id' => $followup_id]);
    } else {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
}

// --- UPDATE PAYMENT STATUS (PO-009, Main Agent only) ---
function updatePaymentStatus($conn, $policy_id, $company_id, $input, $username){
    if (!$policy_id) {
        jsonError('ERR_POLICY_059', 422, 'policy_id wajib diisi');
    }

    $policy_id = mysqli_real_escape_string($conn, $policy_id);
    $status    = isset($input['payment_status']) ? mysqli_real_escape_string($conn, $input['payment_status']) : null;

    if (!$status || !in_array($status, ['unpaid', 'paid', 'confirmed'], true)) {
        jsonError('ERR_POLICY_067', 422, 'payment_status wajib diisi dan harus: unpaid, paid, atau confirmed');
    }

    $check = mysqli_query($conn, "SELECT payment_status FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }
    $old_status = mysqli_fetch_assoc($check)['payment_status'] ?? 'unpaid';

    // AM-25: one step at a time. Forward: unpaid → paid → confirmed. Back: unpaid, or confirmed → paid, needs a reason.
    if ($old_status === $status) {
        jsonResponse(200, 'Payment status unchanged');
    }
    $allowedNext = ['unpaid' => ['paid'], 'paid' => ['confirmed', 'unpaid'], 'confirmed' => ['paid', 'unpaid']];
    if (!in_array($status, $allowedNext[$old_status] ?? [], true)) {
        jsonError('ERR_COMMON_008', 409, "Status pembayaran tidak bisa berubah dari $old_status ke $status");
    }
    $reason   = mb_substr(trim((string)($input['reason'] ?? '')), 0, 300);
    $backward = $status === 'unpaid' || ($old_status === 'confirmed' && $status === 'paid');
    if ($backward && $reason === '') {
        jsonError('ERR_POLICY_068', 422, 'reason wajib diisi saat membatalkan status pembayaran');
    }

    // AM-25: for instalment policies, paid/unpaid follow the instalment schedule, not a manual flag.
    // "paid" and "confirmed" need every instalment paid (payments.php sets "paid" through the last one); "unpaid" is refused while any instalment is paid.
    $inst = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COALESCE(SUM(paid_date IS NULL), 0) AS open_n, COALESCE(SUM(paid_date IS NOT NULL), 0) AS paid_n FROM " . APP_SCHEMA . ".policy_installments WHERE policy_id = '$policy_id'"));
    if (in_array($status, ['paid', 'confirmed'], true) && (int)$inst['open_n'] > 0) throw ApiException::from('ERR_PAY_011');
    if ($status === 'unpaid' && (int)$inst['paid_n'] > 0) {
        jsonError('ERR_POLICY_069', 409, 'Polis memiliki cicilan yang sudah dibayar. Batalkan pembayaran cicilan terlebih dahulu.');
    }

    // Payment date and transfer reference belong to "paid": unpaid → paid records them, going unpaid clears them,
    // and confirming or correcting back to paid keeps the original date.
    $pay_sets = '';
    if ($status === 'paid' && $old_status === 'unpaid') {
        $paid_on  = isset($input['payment_date']) && $input['payment_date'] !== '' ? payPastDate($input['payment_date'], 'payment_date') : date('Y-m-d');
        $pay_sets = ", payment_date = '$paid_on', payment_reference = " . payReference($conn, $input['payment_reference'] ?? '');
    } elseif ($status === 'unpaid') {
        $pay_sets = ", payment_date = NULL, payment_reference = NULL";
    }

    $now     = date('Y-m-d H:i:s');
    $old_esc = mysqli_real_escape_string($conn, $old_status);
    // The WHERE on the old status makes this an atomic check-and-set (same pattern as updateRenewalStatus, AM-03).
    if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".policies SET payment_status = '$status'$pay_sets, updated_by = '$username', updated_at = '$now'
        WHERE policy_id = '$policy_id' AND company_id = '$company_id' AND COALESCE(payment_status, 'unpaid') = '$old_esc'")) {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
    if (mysqli_affected_rows($conn) === 0) {
        jsonError('ERR_POLICY_070', 409, 'Status pembayaran diubah oleh permintaan lain. Muat ulang lalu coba lagi.');
    }
    $reason_note = $backward ? " (alasan: $reason)" : '';
    insertPolicyLog($conn, $policy_id, $company_id, 'payment_status_changed',
        "Status pembayaran diubah: $old_status → $status$reason_note", $username, $old_status, $status);
    jsonResponse(200, 'Payment status updated successfully');
}

// --- PAYMENT SUMMARY (PO-010, Main Agent only) ---
function getPaymentSummary($conn, $company_id, $params){
    $insurer_id     = isset($params['insurer_id']) ? mysqli_real_escape_string($conn, $params['insurer_id']) : '';
    $month          = isset($params['month'])      ? mysqli_real_escape_string($conn, $params['month'])      : '';
    $payment_filter = isset($params['payment_status']) ? mysqli_real_escape_string($conn, $params['payment_status']) : 'all';

    if (!$insurer_id) {
        jsonError('ERR_POLICY_071', 422, 'insurer_id wajib diisi');
    }

    $ins_res = mysqli_query($conn, "SELECT name, short_name, agent_code FROM " . APP_SCHEMA . ".insurers WHERE insurer_id = '$insurer_id' AND company_id = '$company_id' LIMIT 1");
    if (!$ins_res || mysqli_num_rows($ins_res) === 0) {
        jsonError('ERR_POLICY_072', 404, 'Insurer tidak ditemukan');
    }
    $insurer_data = mysqli_fetch_assoc($ins_res);

    $where = "p.company_id = '$company_id' AND p.insurer_id = '$insurer_id'";

    if ($month && preg_match('/^\d{4}-\d{2}$/', $month)) {
        $where .= " AND DATE_FORMAT(p.coverage_start, '%Y-%m') = '$month'";
    }
    if ($payment_filter !== 'all' && in_array($payment_filter, ['unpaid', 'paid', 'confirmed'], true)) {
        $where .= " AND p.payment_status = '$payment_filter'";
    }

    $summary_res = mysqli_query($conn, "SELECT
        COUNT(*) AS total_policies,
        SUM(p.premium_amount) AS total_premium,
        SUM(p.commission_amount) AS total_commission,
        SUM(CASE WHEN p.payment_status = 'unpaid'    THEN p.premium_amount ELSE 0 END) AS unpaid_premium,
        SUM(CASE WHEN p.payment_status = 'paid'      THEN p.premium_amount ELSE 0 END) AS paid_premium,
        SUM(CASE WHEN p.payment_status = 'confirmed' THEN p.premium_amount ELSE 0 END) AS confirmed_premium,
        COUNT(CASE WHEN p.payment_status = 'unpaid'    THEN 1 END) AS unpaid_count,
        COUNT(CASE WHEN p.payment_status = 'paid'      THEN 1 END) AS paid_count,
        COUNT(CASE WHEN p.payment_status = 'confirmed' THEN 1 END) AS confirmed_count
    FROM " . APP_SCHEMA . ".policies p WHERE $where");

    $policies_res = mysqli_query($conn, "SELECT
        p.policy_id, p.policy_number, p.product_type, p.payment_status,
        p.premium_amount, p.commission_amount, p.coverage_start, p.coverage_end,
        c.display_name AS customer_name
        FROM " . APP_SCHEMA . ".policies p
        LEFT JOIN " . APP_SCHEMA . ".customers c ON c.customer_id = p.customer_id
        WHERE $where
        ORDER BY p.coverage_start DESC");

    $summary       = mysqli_fetch_assoc($summary_res);
    $policies_list = $policies_res ? mysqli_fetch_all($policies_res, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'Payment summary retrieved', [
        'insurer' => $insurer_data,
        'summary' => [
            'total_policies'    => (int)$summary['total_policies'],
            'total_premium'     => (int)$summary['total_premium'],
            'total_commission'  => (int)$summary['total_commission'],
            'unpaid_premium'    => (int)$summary['unpaid_premium'],
            'paid_premium'      => (int)$summary['paid_premium'],
            'confirmed_premium' => (int)$summary['confirmed_premium'],
            'unpaid_count'      => (int)$summary['unpaid_count'],
            'paid_count'        => (int)$summary['paid_count'],
            'confirmed_count'   => (int)$summary['confirmed_count'],
        ],
        'policies' => $policies_list,
    ]);
}

// --- GET COMMISSION (PO-011) ---
function getCommission($conn, $policy_id, $company_id) {
    if (!$policy_id) {
        jsonError('ERR_POLICY_059', 422, 'policy_id wajib diisi');
    }

    $policy_id = mysqli_real_escape_string($conn, $policy_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    $result = mysqli_query($conn,
        "SELECT cm.*,
                i.name         AS insurer_name,
                i.short_name   AS insurer_short_name,
                p.policy_number, p.product_type, p.coverage_start, p.coverage_end
         FROM " . APP_SCHEMA . ".commissions cm
         LEFT JOIN " . APP_SCHEMA . ".insurers  i ON i.insurer_id  = cm.insurer_id
         LEFT JOIN " . APP_SCHEMA . ".policies   p ON p.policy_id   = cm.policy_id
         WHERE cm.policy_id = '$policy_id'
         LIMIT 1"
    );

    if (!$result || mysqli_num_rows($result) === 0) {
        jsonError('ERR_POLICY_073', 404, 'Tidak ada catatan komisi untuk polis ini');
    }

    jsonResponse(200, 'Commission found', mysqli_fetch_assoc($result));
}

// --- GET POLICY LOGS (PO-012) ---
function getPolicyLogs($conn, $policy_id, $company_id, $params) {
    if (!$policy_id) {
        jsonError('ERR_POLICY_059', 422, 'policy_id wajib diisi');
    }

    $policy_id = mysqli_real_escape_string($conn, $policy_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    $page   = max(1, (int)($params['page']  ?? 1));
    $limit  = min(15, max(1, (int)($params['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;

    $result = mysqli_query($conn,
        "SELECT log_id, event_type, reference_type, reference_id,
                old_value, new_value, description, metadata, created_by, created_at
         FROM " . APP_SCHEMA . ".policy_logs
         WHERE policy_id = '$policy_id'
         ORDER BY created_at DESC
         LIMIT $limit OFFSET $offset"
    );

    $countResult = mysqli_query($conn,
        "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".policy_logs WHERE policy_id = '$policy_id'"
    );

    $total = $countResult ? (int)mysqli_fetch_assoc($countResult)['total'] : 0;
    $data  = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'Policy logs retrieved', [
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => $limit > 0 ? (int)ceil($total / $limit) : 0,
        ],
    ]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = authUserId($authUser);

if (!$company_id) {
    jsonError('ERR_POLICY_074', 422, 'company_id wajib diisi');
    exit;
}

// $action     = $parts[3] — policy_id, 'payment-summary', 'export', or ''
// $sub_action = $parts[4] — 'renewal-status', 'follow-ups', 'payment-status', 'coverages', etc.
$policy_id  = (!empty($action) && !in_array($action, ['payment-summary', 'export', 'import', 'overdue-premiums', 'endorsements'], true)) ? $action : null;
$sub_action = $parts[4] ?? '';

try {
    $conn = getConn();

    // GET /api/v1/policies/payment-summary
    if ($action === 'payment-summary') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        getPaymentSummary($conn, $company_id, $_GET);

    // [v2.1.0] GET /api/v1/policies/endorsements — company-wide endorsement / credit note ledger
    } elseif ($action === 'endorsements') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        listCompanyEndorsements($conn, $company_id, $_GET);

    // GET /api/v1/policies/overdue-premiums
    } elseif ($action === 'overdue-premiums') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        listOverduePremiums($conn, $company_id, $_GET);

    // POST /api/v1/policies/import   GET /api/v1/policies/import/template
    } elseif ($action === 'import') {
        if ($sub_action === 'template') {
            if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
            importSendTemplate('TEMPLATE IMPORT POLIS', POLICY_IMPORT_TEMPLATE, ($_GET['format'] ?? 'xlsx') === 'csv' ? 'csv' : 'xlsx');
        }
        if ($method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        importPolicies($conn, $company_id, $username);

    // GET /api/v1/policies/export
    } elseif ($action === 'export') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        requirePlanFeature($conn, $company_id, 'export');
        exportPolicies($conn, $company_id, $_GET);

    // /api/v1/policies/{policy_id}/{sub-action}
    } elseif ($policy_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'])
            ? (policyBodyInput())
            : [];

        switch ($sub_action) {
            case 'renewal-status':
                if ($method !== 'PATCH') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                updateRenewalStatus($conn, $policy_id, $company_id, $input, $username);
                break;
            case 'follow-ups':
                if ($method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                addFollowUp($conn, $policy_id, $company_id, $input, $username);
                break;
            case 'payment-status':
                if ($method !== 'PATCH') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                requireRole($conn, $authUser, ROLES_OWNER); // AM-12: hanya owner/user (bukan staff)
                updatePaymentStatus($conn, $policy_id, $company_id, $input, $username);
                break;
            case 'coverages':
                require __DIR__ . '/coverages.php';
                break;
            case 'payments':
                $installment_id = $parts[5] ?? '';
                if ($installment_id !== '') {
                    if (($parts[6] ?? '') !== 'pay' || $method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                    payInstallment($conn, $policy_id, $company_id, $installment_id, $input, $username);
                } elseif ($method === 'GET') {
                    getPolicyPayments($conn, $policy_id, $company_id);
                } elseif ($method === 'PUT') {
                    savePolicyPayments($conn, $policy_id, $company_id, $input, $username);
                } else {
                    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                }
                break;
            // [NEW v1.8.0] Product-specific risk details (motor, cargo, travel, personal accident, fire).
            case 'risk-details':
                if ($method === 'GET') {
                    getRiskDetails($conn, $policy_id, $company_id);
                } elseif ($method === 'PUT') {
                    saveRiskDetails($conn, $policy_id, $company_id, $input, $username);
                } else {
                    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                }
                break;
            // [NEW v1.8.0] Cargo open cover: per-shipment declarations.
            case 'declarations':
                $declaration_id = $parts[5] ?? '';
                if ($declaration_id === '' && $method === 'GET') {
                    getDeclarations($conn, $policy_id, $company_id);
                } elseif ($declaration_id === '' && $method === 'POST') {
                    addDeclaration($conn, $policy_id, $company_id, $input, $username);
                } elseif ($declaration_id !== '' && $method === 'PUT') {
                    updateDeclaration($conn, $policy_id, $company_id, $declaration_id, $input, $username);
                } elseif ($declaration_id !== '' && $method === 'DELETE') {
                    deleteDeclaration($conn, $policy_id, $company_id, $declaration_id, $username);
                } else {
                    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                }
                break;
            // [NEW v1.9.0] Deductibles, clauses and extensions.
            case 'terms':
                $term_id = $parts[5] ?? '';
                if ($term_id === '' && $method === 'GET') {
                    getPolicyTerms($conn, $policy_id, $company_id);
                } elseif ($term_id === '' && $method === 'POST') {
                    addPolicyTerm($conn, $policy_id, $company_id, $input, $username);
                } elseif ($term_id !== '' && $method === 'PUT') {
                    updatePolicyTerm($conn, $policy_id, $company_id, $term_id, $input, $username);
                } elseif ($term_id !== '' && $method === 'DELETE') {
                    deletePolicyTerm($conn, $policy_id, $company_id, $term_id, $username, is_array($input) ? $input : []);
                } else {
                    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                }
                break;
            case 'commission':
                if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                getCommission($conn, $policy_id, $company_id);
                break;
            // ── [v2.1.0] Large-account modules ────────────────────────────────────
            case 'endorsements':
                $eid = $parts[5] ?? '';
                if ($eid === '' && $method === 'GET') listPolicyEndorsements($conn, $company_id, $policy_id);
                elseif ($eid === '' && $method === 'POST') addEndorsement($conn, $company_id, $policy_id, $input, $username);
                elseif ($eid === 'preview' && $method === 'POST') previewEndorsement($conn, $company_id, $policy_id, $input);
                elseif ($eid !== '' && $method === 'PUT') updateEndorsement($conn, $company_id, $policy_id, $eid, $input, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'cancel':
                if ($method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                if (($parts[5] ?? '') === 'preview') previewCancellation($conn, $company_id, $policy_id, $input);
                else cancelPolicy($conn, $company_id, $policy_id, $input, $username);
                break;
            case 'locations':
                $lid = $parts[5] ?? '';
                if ($lid === '' && $method === 'GET') listLocations($conn, $company_id, $policy_id);
                elseif ($lid === '' && $method === 'POST') saveLocation($conn, $company_id, $policy_id, null, $input, $username);
                elseif ($lid !== '' && ($parts[6] ?? '') === 'nearby' && $method === 'GET') nearbyLocations($conn, $company_id, $policy_id, $lid, $_GET);
                elseif ($lid !== '' && $method === 'PUT') saveLocation($conn, $company_id, $policy_id, $lid, $input, $username);
                elseif ($lid !== '' && $method === 'DELETE') deleteLocation($conn, $company_id, $policy_id, $lid, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'recommendations':
                $rid = $parts[5] ?? '';
                if ($rid === '' && $method === 'GET') listRecommendations($conn, $company_id, $policy_id);
                elseif ($rid === '' && $method === 'POST') saveRecommendation($conn, $company_id, $policy_id, null, $input, $username);
                elseif ($rid !== '' && $method === 'PUT') saveRecommendation($conn, $company_id, $policy_id, $rid, $input, $username);
                elseif ($rid !== '' && $method === 'DELETE') deleteRecommendation($conn, $company_id, $policy_id, $rid);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'stock-declarations':
                $did = $parts[5] ?? '';
                if ($did === '' && $method === 'GET') listStockDeclarations($conn, $company_id, $policy_id);
                elseif ($did === '' && $method === 'POST') saveStockDeclaration($conn, $company_id, $policy_id, null, $input, $username);
                elseif ($did === 'adjust' && $method === 'POST') adjustStockDeclarations($conn, $company_id, $policy_id, $input, $username);
                elseif ($did !== '' && $method === 'PUT') saveStockDeclaration($conn, $company_id, $policy_id, $did, $input, $username);
                elseif ($did !== '' && $method === 'DELETE') deleteStockDeclaration($conn, $company_id, $policy_id, $did);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'vehicles':
                $vid = $parts[5] ?? '';
                if ($vid === '' && $method === 'GET') listVehicles($conn, $company_id, $policy_id);
                elseif ($vid === '' && $method === 'POST') addVehicle($conn, $company_id, $policy_id, $input, $username);
                elseif ($vid === 'import' && $method === 'POST') importVehicles($conn, $company_id, $policy_id, $input, $username);
                elseif ($vid !== '' && $method === 'PUT') updateVehicle($conn, $company_id, $policy_id, $vid, $input, $username);
                elseif ($vid !== '' && $method === 'DELETE') deleteVehicle($conn, $company_id, $policy_id, $vid, $input, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'parties':
                $pid2 = $parts[5] ?? '';
                if ($pid2 === '' && $method === 'GET') listParties($conn, $company_id, $policy_id);
                elseif ($pid2 === '' && $method === 'POST') saveParty($conn, $company_id, $policy_id, null, $input, $username);
                elseif ($pid2 !== '' && $method === 'PUT') saveParty($conn, $company_id, $policy_id, $pid2, $input, $username);
                elseif ($pid2 !== '' && $method === 'DELETE') deleteParty($conn, $company_id, $policy_id, $pid2, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'years':
                $yid = $parts[5] ?? '';
                if ($yid === '' && $method === 'GET') listYears($conn, $company_id, $policy_id);
                elseif ($yid === '' && $method === 'DELETE') clearYears($conn, $company_id, $policy_id, $username);
                elseif ($yid === 'generate' && $method === 'POST') generateYears($conn, $company_id, $policy_id, $input, $username);
                elseif ($yid !== '' && $method === 'PUT') updateYear($conn, $company_id, $policy_id, $yid, $input, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'admin':
                if ($method !== 'PUT') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                updatePolicyAdmin($conn, $policy_id, $company_id, $input, $username);
                break;
            case 'debit-note':
                if ($method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                jsonResponse(200, 'Debit note number', ['debit_note_number' => ensurePolicyDebitNote($conn, $company_id, $policy_id)]);
                break;
            // [NEW v1.1] Co-assurance participants for this policy.
            case 'coassurance':
                require __DIR__ . '/coassurance.php';
                break;
            // [NEW v1.1] Renew — creates the next policy_year record from this one.
            case 'renew':
                require __DIR__ . '/renew.php';
                break;
            case 'logs':
                if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                getPolicyLogs($conn, $policy_id, $company_id, $_GET);
                break;
            default:
                jsonError('ERR_COMMON_002', 404, 'Rute tidak ditemukan');
        }

    // /api/v1/policies/{policy_id}
    } elseif ($policy_id) {
        switch ($method) {
            case 'GET':
                getDetailPolicy($conn, $policy_id, $company_id);
                break;
            case 'PUT':
                $input = policyBodyInput();
                updatePolicy($conn, $policy_id, $input, $username, $company_id);
                break;
            case 'PATCH':
                $input = policyBodyInput();
                directUpdatePolicy($conn, $policy_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                requireRole($conn, $authUser, ROLES_OWNER); // AM-12: hapus polis hanya owner/user
                deletePolicy($conn, $policy_id, $company_id);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }

    // /api/v1/policies
    } else {
        switch ($method) {
            case 'GET':
                getAllPolicies($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = policyBodyInput();
                createPolicy($conn, $input, $username, $company_id); // kuota dicek di dalam transaksinya (AC-43)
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
