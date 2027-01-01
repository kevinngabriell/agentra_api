<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

// Everything policyCreate() needs, so other modules (quotes) can require this file alone.
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/policy_log.php';
require_once __DIR__ . '/../../helpers/commission.php';
require_once __DIR__ . '/../../helpers/coverage.php';
require_once __DIR__ . '/../../helpers/subscription.php';
require_once __DIR__ . '/../../helpers/endorsements.php';
require_once __DIR__ . '/../../helpers/policy_input.php';
require_once __DIR__ . '/../../helpers/policy_rate.php';
require_once __DIR__ . '/../risk_details.php';
require_once __DIR__ . '/../terms.php';

/**
 * [v2.6.0] Property policies (kebakaran / gempa) keep their risk address on the policy row only, but the Lokasi
 * Risiko panel reads policy_locations. This creates that first location from the policy's address, and links the
 * policy's coverage items that have no location yet (kendaraan excluded) to it. Runs inside policyCreate's
 * transaction. Same rule as the backfill in migrations/v2.6.0/20261230_v2.6.0_backfill_risk_location.sql.
 */
function policyCreateRiskLocation($conn, string $company_id, string $policy_id, array $row, string $username): void {
    $pt = productTypeOf($conn, $company_id, (string)$row['product_type']);
    if ($pt === null || (PRODUCT_TYPES[$pt]['risk_group'] ?? null) !== 'fire') return;
    if (trim((string)($row['risk_address'] ?? '')) === '') return;

    $location_id = dbNewId('loc');
    dbInsert($conn, 'policy_locations', [
        'location_id' => $location_id, 'company_id' => $company_id, 'policy_id' => $policy_id, 'seq' => 1,
        'address' => $row['risk_address'], 'village' => $row['risk_village'], 'district' => $row['risk_district'],
        'city' => $row['risk_city'], 'province' => $row['risk_province'], 'postal_code' => $row['risk_postal_code'],
        'latitude' => $row['risk_latitude'], 'longitude' => $row['risk_longitude'],
        'construction_class' => $row['construction_class'],
        'created_by' => $username,
    ]);
    dbExec($conn, "UPDATE {app}.policy_coverages SET location_id = ? WHERE policy_id = ? AND location_id IS NULL AND coverage_type <> 'kendaraan'",
        [$location_id, $policy_id]);
    insertPolicyLog($conn, $policy_id, $company_id, 'policy_updated', 'Lokasi risiko dibuat dari alamat polis', $username,
        null, null, 'policy_locations', $location_id);
}

/**
 * Validates and stores a new policy with its coverages, terms, risk details, commission, debit note and log,
 * as one transaction. Returns the new policy_id. Invalid input ends the request with the matching error.
 *
 * $after($policy_id) runs inside the same transaction, before the commit: POST /quotes/{id}/issue links the
 * quote there, so a policy is never created without its link (AM-28).
 */
function policyCreate($conn, array $input, string $username, string $company_id, ?callable $after = null): string {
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

    // [v2.1.0] Currency, covernote, renewal lead time: validated now, stored with the policy.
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

    $insurer_id    = (string)$input['insurer_id'];
    $customer_id   = (string)$input['customer_id'];
    $policy_number = trim((string)$input['policy_number']);
    $product_type  = strtolower(trim((string)$input['product_type']));

    // v2.5.0: the product is the insurer's own, or a legacy product without insurer (insurer_id NULL).
    if (!dbOne($conn, "SELECT 1 FROM {app}.master_products WHERE company_id = ? AND product_code = ? AND is_active = 1 AND (insurer_id = ? OR insurer_id IS NULL) ORDER BY (insurer_id IS NULL) ASC LIMIT 1", [$company_id, $product_type, $insurer_id])) {
        jsonError('ERR_POLICY_042', 422, 'product_type tidak valid. Harus cocok dengan kode produk aktif di master products untuk perusahaan asuransi ini.');
    }

    $coverage_start = trim((string)$input['coverage_start']);
    $coverage_end   = trim((string)$input['coverage_end']);
    if (!isYmd($coverage_start) || !isYmd($coverage_end)) {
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
        if ($sum_insured < 0)    jsonError('ERR_POLICY_047', 422, 'sum_insured tidak boleh negatif');
        if ($premium_amount < 0) jsonError('ERR_POLICY_048', 422, 'premium_amount tidak boleh negatif');
    }

    // Always resolve master product to get both commission rate and default tax rate.
    $resolved = resolveCommissionRateFromDB($conn, $company_id, $product_type, $policy_number, $insurer_id);

    if (isset($input['commission_rate']) && $input['commission_rate'] !== '') {
        $commission_rate = round(inNumber($input, 'commission_rate', 0, 100) ?? 0, 2); // AM-19: 0-100, not coerced
    } elseif ($resolved !== null) {
        $commission_rate = $resolved['rate'];
    } else {
        jsonError('ERR_POLICY_049', 422, 'commission_rate wajib: tidak ada aturan komisi untuk tipe produk atau prefix nomor polis ini');
    }

    // [NEW v1.1] Tax rate as decimal 0–1 (0.025 = 2.5% PPh): explicit input, else the master product default.
    if (isset($input['commission_tax_rate']) && $input['commission_tax_rate'] !== '') {
        $commission_tax_rate = round((float)$input['commission_tax_rate'], 4);
        if ($commission_tax_rate < 0 || $commission_tax_rate > 1) {
            jsonError('ERR_POLICY_050', 422, 'commission_tax_rate harus desimal antara 0 dan 1 (mis. 0.025 = 2.5%)');
        }
    } else {
        $commission_tax_rate = $resolved ? round((float)$resolved['tax_rate'], 4) : 0.0;
    }

    $materai_amount = inMoney($input, 'materai_amount') ?? 0;
    $biaya_polis    = inMoney($input, 'biaya_polis') ?? 0;
    $diskon         = inMoney($input, 'diskon') ?? 0;
    $amounts        = policyAmounts($premium_amount, (float)$commission_rate, $commission_tax_rate, $materai_amount, $biaya_polis, $diskon);

    // Friendly answer for the usual case. The authoritative guard is UNIQUE(company_id, policy_number),
    // caught as error 1062 on INSERT below.
    if (dbOne($conn, "SELECT 1 FROM {app}.policies WHERE company_id = ? AND policy_number = ? LIMIT 1", [$company_id, $policy_number])) {
        jsonError('ERR_POLICY_040', 409, 'Nomor polis sudah ada untuk perusahaan ini');
    }

    $insurer = dbOne($conn, "SELECT agent_code FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? AND is_active = 1 LIMIT 1", [$insurer_id, $company_id]);
    if ($insurer === null) {
        jsonError('ERR_POLICY_051', 404, 'Insurer tidak ditemukan atau nonaktif');
    }
    if (!dbOne($conn, "SELECT 1 FROM {app}.customers WHERE customer_id = ? AND company_id = ? LIMIT 1", [$customer_id, $company_id])) {
        jsonError('ERR_POLICY_052', 404, 'Customer tidak ditemukan');
    }

    $policy_id    = dbNewId('pol'); // AC-39
    $now          = date('Y-m-d H:i:s');
    $sub_agent_id = requireActiveSubAgentId($conn, $company_id, $input['issuing_agent_id'] ?? null);

    // AM-11: the previous policy must belong to the same company. Without this check an
    // attacker could link a foreign policy_id and read its policy_number through the export JOIN.
    $previous = isset($input['previous_policy_id']) && is_string($input['previous_policy_id']) ? trim($input['previous_policy_id']) : '';
    if ($previous !== '' && !dbOne($conn, "SELECT 1 FROM {app}.policies WHERE policy_id = ? AND company_id = ? LIMIT 1", [$previous, $company_id])) {
        jsonError('ERR_POLICY_053', 404, 'Polis sebelumnya tidak ditemukan');
    }

    $class = strtoupper(trim((string)($input['construction_class'] ?? '')));
    [$latitude, $longitude] = policyCoordinates($input);

    $row = [
        'policy_id' => $policy_id, 'company_id' => $company_id, 'insurer_id' => $insurer_id, 'customer_id' => $customer_id,
        'issuing_agent_id' => $sub_agent_id, 'policy_number' => $policy_number, 'agent_code_used' => $insurer['agent_code'] ?: null,
        'product_type' => $product_type,
        'policy_year' => isset($input['policy_year']) ? max(1, (int)$input['policy_year']) : 1,
        'previous_policy_id' => $previous === '' ? null : $previous,
        'object_insured' => policyText($input, 'object_insured'),
        // [NEW v1.1] optional "nama tertanggung" override, falls back to customer.display_name when NULL.
        'insured_name' => policyText($input, 'insured_name'),
        'sum_insured' => $sum_insured,
        'coverage_notes' => policyText($input, 'coverage_notes'),
        'construction_class' => in_array($class, POLICY_CONSTRUCTION_CLASSES, true) ? $class : null,
        // [NEW v1.2.0] Risk location: structured address + coordinates for the insured property.
        'risk_address' => policyText($input, 'risk_address'),
        'risk_village' => policyText($input, 'risk_village'),
        'risk_district' => policyText($input, 'risk_district'),
        'risk_city' => policyText($input, 'risk_city'),
        'risk_province' => policyText($input, 'risk_province'),
        'risk_postal_code' => policyPostalCode($input),
        'risk_latitude' => $latitude, 'risk_longitude' => $longitude,
        'coverage_start' => $coverage_start, 'coverage_end' => $coverage_end,
        'premium_amount' => $premium_amount, 'materai_amount' => $materai_amount, 'biaya_polis' => $biaya_polis, 'diskon' => $diskon,
        'renewal_status' => 'pending', 'payment_status' => 'unpaid',
        'commission_rate' => (float)$commission_rate, 'commission_tax_rate' => $commission_tax_rate,
        // [NEW v1.1] Co-assurance flag: FE sets this to true when adding co-insurers after creation.
        'is_coassurance' => !empty($input['is_coassurance']),
        'notes' => policyText($input, 'notes'),
        'created_by' => $username, 'created_at' => $now,
    ] + $amounts;

    // Policy + coverages + commission + log are one unit.
    dbTransaction($conn, function () use ($conn, $company_id, $policy_id, $row, $coverage_rows, $term_rows, $risk, $extras, $sub_agent_id, $username, $now, $after) {
        // AC-43: kuota polis dicek di transaksi yang sama dengan insert, setelah baris company dikunci.
        lockCompanyForQuota($conn, $company_id);
        assertPolicyQuota($conn, $company_id);

        try {
            dbInsert($conn, 'policies', $row);
        } catch (mysqli_sql_exception $e) {
            // Concurrent duplicate that passed the check above.
            if ($e->getCode() === 1062) throw ApiException::from('ERR_POLICY_003');
            throw $e;
        }

        $coverage_ids = [];
        foreach ($coverage_rows as $coverage) {
            $id = insertCoverageRow($conn, $company_id, $policy_id, $coverage, $username, $now);
            if ($id === null) throw new RuntimeException('policyCreate: coverage insert failed');
            $coverage_ids[] = $id;
        }
        if (!termInsertRows($conn, $policy_id, $company_id, $term_rows, $coverage_ids, $username)) {
            throw new RuntimeException('policyCreate: terms insert failed');
        }
        if (!insertCommission($conn, $policy_id, $company_id, $row['insurer_id'], $row['premium_amount'], $row['commission_rate'],
                $row['commission_amount'], $sub_agent_id, $row['commission_tax_rate'])) {
            throw new RuntimeException('policyCreate: commission insert failed');
        }
        if ($risk !== null) {
            $ok = ($risk['details'] === null || riskUpsertDetails($conn, $policy_id, $company_id, $risk['details'], $username))
               && ($risk['members'] === null || riskReplaceMembers($conn, $policy_id, $company_id, $risk['members'], $username));
            if (!$ok) throw new RuntimeException('policyCreate: risk details insert failed');
        }
        policyCreateRiskLocation($conn, $company_id, $policy_id, $row, $username);
        if ($extras) dbUpdate($conn, 'policies', $extras, ['policy_id' => $policy_id]);
        // [v2.1.0] Freeze the original debit note; endorsements are billed on their own notes.
        snapshotIssuedPremium($conn, $company_id, $policy_id);
        ensurePolicyDebitNote($conn, $company_id, $policy_id);
        insertPolicyLog($conn, $policy_id, $company_id, 'policy_created', 'Polis dibuat', $username);
        if ($after !== null) $after($policy_id);
    });

    return $policy_id;
}

// --- CREATE (PO-002) ---
function createPolicy($conn, array $input, string $username, string $company_id): void {
    $policy_id = policyCreate($conn, $input, $username, $company_id);
    jsonResponse(201, 'Polis berhasil dibuat', ['policy_id' => $policy_id]);
}
