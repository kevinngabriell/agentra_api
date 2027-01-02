<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// [NEW v1.1] Renew a policy — creates the next policy_year record from an existing one.
// Route: POST /api/v1/policies/{policy_id}/renew
// $conn, $policy_id (= source policy), $company_id, $username, $method are already
// available from the parent policies/index.php dispatcher scope.

if ($method !== 'POST') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];

if (empty($input['policy_number']) || trim($input['policy_number']) === '') {
    jsonError('ERR_POLICY_075', 422, 'policy_number wajib diisi (nomor polis baru untuk periode perpanjangan)');
}

$policy_id = mysqli_real_escape_string($conn, $policy_id);

$srcRes = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' LIMIT 1");
if (!$srcRes || mysqli_num_rows($srcRes) === 0) {
    jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
}
$src = mysqli_fetch_assoc($srcRes);

if (in_array($src['renewal_status'], ['renewed', 'cancelled'], true)) {
    jsonError('ERR_COMMON_008', 409, "Polis sudah berstatus {$src['renewal_status']} dan tidak bisa diperpanjang lagi");
}

// [v2.1.0] A co-insured policy only renews with a complete panel (shares totalling 100%).
require_once __DIR__ . '/../helpers/schedules.php';
require_once __DIR__ . '/../helpers/endorsements.php';
$coassTotal = coassuranceTotal($conn, $company_id, $policy_id);
if ($coassTotal !== null && abs($coassTotal - 100) > 0.01) {
    throw ApiException::from('ERR_V21_007', ['total' => rtrim(rtrim(number_format($coassTotal, 2, '.', ''), '0'), '.')]);
}
$new_policy_number = trim(mysqli_real_escape_string($conn, $input['policy_number']));
$dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".policies WHERE company_id = '$company_id' AND policy_number = '$new_policy_number' LIMIT 1");
if (!$dup) {
    error_log('renew duplicate-check DB error: ' . mysqli_error($conn));
    jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
}
if ($dup && mysqli_num_rows($dup) > 0) {
    jsonError('ERR_POLICY_040', 409, 'Nomor polis sudah ada untuk perusahaan ini');
}

// ── Periode: defaults to contiguous with the expiring policy, auto +365 days ──
$coverage_start = isset($input['coverage_start']) && trim($input['coverage_start']) !== ''
    ? trim(mysqli_real_escape_string($conn, $input['coverage_start']))
    : date('Y-m-d', strtotime($src['coverage_end'] . ' +1 day'));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $coverage_start)) {
    jsonError('ERR_POLICY_076', 422, 'coverage_start harus berformat YYYY-MM-DD');
}

// [Auto +365] Only applied when coverage_end is not explicitly provided —
// this is the "customer agrees to renew as-is" default.
// AM-18: +1 year rather than +365 days, so a leap day inside the term does not shift the end date by one day.
$coverage_end = isset($input['coverage_end']) && trim($input['coverage_end']) !== ''
    ? trim(mysqli_real_escape_string($conn, $input['coverage_end']))
    : (new DateTime($coverage_start))->modify('+1 year')->format('Y-m-d');

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $coverage_end)) {
    jsonError('ERR_POLICY_077', 422, 'coverage_end harus berformat YYYY-MM-DD');
}
// AM-18: the format regex accepts 2026-02-31; check that both dates exist.
foreach (['coverage_start' => $coverage_start, 'coverage_end' => $coverage_end] as $field => $value) {
    $dt = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$dt || $dt->format('Y-m-d') !== $value) jsonError('ERR_COMMON_001', 422, "$field harus tanggal valid berformat YYYY-MM-DD", ['fields' => [$field => 'tanggal tidak valid']]);
}
if ($coverage_end <= $coverage_start) {
    jsonError('ERR_POLICY_044', 422, 'coverage_end harus setelah coverage_start');
}

// ── Rate: defaults to the expiring policy's snapshot ──
// AM-18: overrides are validated (inNumber/inMoney throw on bad values) instead of coerced with (int)/max(0, …).
$rate_override       = inNumber($input, 'commission_rate', 0, 100);
$tax_rate_override   = inNumber($input, 'commission_tax_rate', 0, 1);
$commission_rate     = $rate_override !== null ? round($rate_override, 2) : (float)$src['commission_rate'];
$commission_tax_rate = $tax_rate_override !== null ? round($tax_rate_override, 4) : (float)$src['commission_tax_rate'];

// ── Nama tertanggung (optional override) ──
$insured_name = isset($input['insured_name'])
    ? (trim($input['insured_name']) !== '' ? "'" . mysqli_real_escape_string($conn, trim($input['insured_name'])) . "'" : 'NULL')
    : ($src['insured_name'] !== null ? "'" . mysqli_real_escape_string($conn, $src['insured_name']) . "'" : 'NULL');

// ── Fields carried forward, individually overridable ──
$object_insured    = isset($input['object_insured']) ? trim($input['object_insured']) : $src['object_insured'];
$coverage_notes    = isset($input['coverage_notes']) ? trim($input['coverage_notes']) : $src['coverage_notes'];
$notes             = isset($input['notes'])          ? trim($input['notes'])          : $src['notes'];
$construction_class = $src['construction_class'];
if (isset($input['construction_class'])) {
    $cc = strtoupper(trim((string)$input['construction_class']));
    $construction_class = in_array($cc, ['I', 'II', 'III'], true) ? $cc : null;
}

// [NEW v1.2.0] Risk location — carried forward from the source policy (the insured
// building essentially never changes on renewal), individually overridable.
$risk_address  = isset($input['risk_address'])  ? trim($input['risk_address'])  : $src['risk_address'];
$risk_village  = isset($input['risk_village'])  ? trim($input['risk_village'])  : $src['risk_village'];
$risk_district = isset($input['risk_district']) ? trim($input['risk_district']) : $src['risk_district'];
$risk_city     = isset($input['risk_city'])     ? trim($input['risk_city'])     : $src['risk_city'];
$risk_province = isset($input['risk_province']) ? trim($input['risk_province']) : $src['risk_province'];

$risk_postal_code = isset($input['risk_postal_code']) ? trim($input['risk_postal_code']) : $src['risk_postal_code'];
if ($risk_postal_code !== null && $risk_postal_code !== '' && !preg_match('/^\d{5}$/', $risk_postal_code)) {
    jsonError('ERR_POLICY_054', 422, 'risk_postal_code harus kode pos Indonesia 5 digit (mis. "17530")');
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
        $risk_latitude  = (float)$risk_lat_raw;
        $risk_longitude = (float)$risk_lng_raw;
        if ($risk_latitude < -90 || $risk_latitude > 90) {
            jsonError('ERR_POLICY_057', 422, 'risk_latitude harus antara -90 dan 90');
        }
        if ($risk_longitude < -180 || $risk_longitude > 180) {
            jsonError('ERR_POLICY_058', 422, 'risk_longitude harus antara -180 dan 180');
        }
    } else {
        $risk_latitude  = null;
        $risk_longitude = null;
    }
} else {
    $risk_latitude  = $src['risk_latitude']  !== null ? (float)$src['risk_latitude']  : null;
    $risk_longitude = $src['risk_longitude'] !== null ? (float)$src['risk_longitude'] : null;
}

$materai_amount = inMoney($input, 'materai_amount') ?? (int)$src['materai_amount'];
$biaya_polis    = inMoney($input, 'biaya_polis')    ?? (int)$src['biaya_polis'];
$diskon         = inMoney($input, 'diskon')         ?? (int)$src['diskon'];

// ── Item pertanggungan (policy_coverages): copy from source, recompute totals from the copy ──
$covRes = mysqli_query($conn, "SELECT coverage_id AS source_coverage_id, coverage_type, coverage_label, sum_insured, rate_permille, premium_amount, count_in_tsi, location_id
    FROM " . APP_SCHEMA . ".policy_coverages WHERE policy_id = '$policy_id'");
$sourceCoverages = $covRes ? mysqli_fetch_all($covRes, MYSQLI_ASSOC) : [];

if (!empty($sourceCoverages)) {
    $sum_insured    = 0;
    $premium_amount = 0;
} else {
    // No line-item breakdown on the source policy — fall back to its scalar totals (overridable).
    $sum_insured    = inMoney($input, 'sum_insured')    ?? (int)$src['sum_insured'];
    $premium_amount = inMoney($input, 'premium_amount') ?? (int)$src['premium_amount'];
}

$commission_amount       = (int)round($premium_amount * $commission_rate / 100);
$commission_tax_amount   = (int)round($commission_amount * $commission_tax_rate);
$net_commission_amount   = $commission_amount - $commission_tax_amount;
$customer_premium_amount = $premium_amount + $materai_amount + $biaya_polis - $commission_amount - $diskon;

$new_policy_id = 'pol_' . bin2hex(random_bytes(10));
$now           = date('Y-m-d H:i:s');
$policy_year   = (int)$src['policy_year'] + 1;

// Re-escape DB-sourced values before interpolating into the INSERT — they were
// written by the application originally, but a future code path (or direct DB
// edit) could introduce a quote and break the renewal INSERT.
// AM-18: the insurer must still be active. An optional insurer_id lets the user pick another one; an inactive
// insurer is rejected here rather than copied into the new year.
$renewInsurerId = isset($input['insurer_id']) && is_string($input['insurer_id']) && trim($input['insurer_id']) !== ''
    ? trim($input['insurer_id']) : $src['insurer_id'];
if (!dbValue($conn, "SELECT 1 FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? AND is_active = 1", [$renewInsurerId, $company_id])) {
    throw ApiException::from('ERR_POLICY_020');
}
$src_insurer = mysqli_real_escape_string($conn, $renewInsurerId);
$src_customer = mysqli_real_escape_string($conn, $src['customer_id']);
$src_product = mysqli_real_escape_string($conn, $src['product_type']);
$src_agent_code = $src['agent_code_used'] ? "'" . mysqli_real_escape_string($conn, $src['agent_code_used']) . "'" : 'NULL';

$oi  = $object_insured !== null && $object_insured !== '' ? "'" . mysqli_real_escape_string($conn, $object_insured) . "'" : 'NULL';
$cn  = $coverage_notes  !== null && $coverage_notes  !== '' ? "'" . mysqli_real_escape_string($conn, $coverage_notes)  . "'" : 'NULL';
$nt  = $notes           !== null && $notes           !== '' ? "'" . mysqli_real_escape_string($conn, $notes)           . "'" : 'NULL';
$cc  = $construction_class ? "'" . mysqli_real_escape_string($conn, $construction_class) . "'" : 'NULL';
// AM-18: a sub-agent who is no longer active is not carried over; its commission split would keep flowing to someone who left.
$renewAgentId = $src['issuing_agent_id'] ?: null;
if ($renewAgentId !== null && !findSubAgentRow($conn, $company_id, $renewAgentId, true)) $renewAgentId = null;
$iag = $renewAgentId ? "'" . mysqli_real_escape_string($conn, $renewAgentId) . "'" : 'NULL';

$ra   = $risk_address     !== null && $risk_address     !== '' ? "'" . mysqli_real_escape_string($conn, $risk_address)     . "'" : 'NULL';
$rv   = $risk_village     !== null && $risk_village     !== '' ? "'" . mysqli_real_escape_string($conn, $risk_village)     . "'" : 'NULL';
$rd   = $risk_district    !== null && $risk_district    !== '' ? "'" . mysqli_real_escape_string($conn, $risk_district)    . "'" : 'NULL';
$rc   = $risk_city        !== null && $risk_city        !== '' ? "'" . mysqli_real_escape_string($conn, $risk_city)        . "'" : 'NULL';
$rp   = $risk_province    !== null && $risk_province    !== '' ? "'" . mysqli_real_escape_string($conn, $risk_province)    . "'" : 'NULL';
$rpc  = $risk_postal_code !== null && $risk_postal_code !== '' ? "'" . mysqli_real_escape_string($conn, $risk_postal_code) . "'" : 'NULL';
$rlat = $risk_latitude    !== null ? sprintf('%.7f', $risk_latitude)  : 'NULL';
$rlng = $risk_longitude   !== null ? sprintf('%.7f', $risk_longitude) : 'NULL';

// Wrap the entire renewal sequence in a transaction. Renewal is the core
// revenue event for an insurance broker — a partial failure (new policy with
// no coverages, source policy not marked 'renewed' enabling duplicate
// renewals, missing commission record) is a financial-correctness disaster.
mysqli_begin_transaction($conn);
// AM-04: lock the source row and re-check its status. The check above runs before the transaction, so two
// concurrent renewals could both pass it; the second one waits here and then sees 'renewed'.
$locked = mysqli_query($conn, "SELECT renewal_status FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$policy_id' AND company_id = '$company_id' FOR UPDATE");
if (!$locked) {
    mysqli_rollback($conn);
    jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.');
}
$lockedStatus = mysqli_fetch_assoc($locked)['renewal_status'] ?? null;
if (in_array($lockedStatus, ['renewed', 'cancelled'], true)) {
    mysqli_rollback($conn);
    jsonError('ERR_COMMON_008', 409, "Polis sudah berstatus $lockedStatus dan tidak bisa diperpanjang lagi");
}
try {
    // AM-18: the package policy limit applies to renewals too. Same lock and check as an import (AC-43).
    lockCompanyForQuota($conn, $company_id);
    assertPolicyQuota($conn, $company_id, 1);

    $ok = mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".policies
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
        ('$new_policy_id', '$company_id', '$src_insurer', '$src_customer', $iag, '$new_policy_number',
         $src_agent_code,
         '$src_product', $policy_year, '$policy_id', $oi, $insured_name, $sum_insured, $cn, $cc,
         $ra, $rv, $rd, $rc, $rp, $rpc, $rlat, $rlng,
         '$coverage_start', '$coverage_end',
         $premium_amount, $materai_amount, $biaya_polis, $diskon,
         'pending', 'unpaid',
         $commission_rate, $commission_amount,
         $commission_tax_rate, $commission_tax_amount, $net_commission_amount, $customer_premium_amount,
         0, $nt, '$username', '$now')");
    if (!$ok) throw new Exception('renewed policy insert failed: ' . mysqli_error($conn));

    // [v2.1.0] Currency, renewal lead time and risk locations carry over (coverage items are re-linked below).
    dbExec($conn, "UPDATE {app}.policies SET currency = ?, exchange_rate = ?, renewal_lead_days = ? WHERE policy_id = ?",
        [$src['currency'] ?? 'IDR', (float)($src['exchange_rate'] ?? 1), $src['renewal_lead_days'] !== null ? (int)$src['renewal_lead_days'] : null, $new_policy_id]);
    $locationMap = scheduleCopyLocations($conn, $policy_id, $new_policy_id, $company_id, $username);

    // Copy coverage line items onto the new policy, then derive sum_insured/premium_amount from them.
    $coverageMap = [];
    foreach ($sourceCoverages as $cov) {
        $coverage_id = 'cov_' . bin2hex(random_bytes(10));
        $coverageMap[$cov['source_coverage_id']] = $coverage_id;
        $label = $cov['coverage_label'] !== null ? "'" . mysqli_real_escape_string($conn, $cov['coverage_label']) . "'" : 'NULL';
        $covType = mysqli_real_escape_string($conn, $cov['coverage_type']);
        $locSql = $cov['location_id'] !== null && isset($locationMap[$cov['location_id']]) ? "'" . $locationMap[$cov['location_id']] . "'" : 'NULL';
        if (!mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".policy_coverages
            (coverage_id, policy_id, coverage_type, coverage_label, sum_insured, rate_permille, premium_amount, count_in_tsi, location_id, created_by, created_at)
            VALUES ('$coverage_id', '$new_policy_id', '$covType', $label, {$cov['sum_insured']}, {$cov['rate_permille']}, {$cov['premium_amount']}, {$cov['count_in_tsi']}, $locSql, '$username', '$now')")) {
            throw new Exception('coverage copy insert failed: ' . mysqli_error($conn));
        }
    }

    if (!empty($sourceCoverages)) {
        if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".policies p
            SET p.sum_insured    = COALESCE((SELECT SUM(c.sum_insured)    FROM " . APP_SCHEMA . ".policy_coverages c WHERE c.policy_id = '$new_policy_id' AND c.count_in_tsi = 1), 0),
                p.premium_amount = COALESCE((SELECT SUM(c.premium_amount) FROM " . APP_SCHEMA . ".policy_coverages c WHERE c.policy_id = '$new_policy_id'), 0)
            WHERE p.policy_id = '$new_policy_id'")) {
            throw new Exception('totals update failed: ' . mysqli_error($conn));
        }

        // Re-derive commission breakdown from the coverage-sourced premium.
        $totRes = mysqli_query($conn, "SELECT premium_amount FROM " . APP_SCHEMA . ".policies WHERE policy_id = '$new_policy_id'");
        if (!$totRes) throw new Exception('premium re-fetch failed: ' . mysqli_error($conn));
        $finalPremium = (int)mysqli_fetch_assoc($totRes)['premium_amount'];
        $finalCommission = (int)round($finalPremium * $commission_rate / 100);
        $finalTax        = (int)round($finalCommission * $commission_tax_rate);
        $finalNet         = $finalCommission - $finalTax;
        $finalCustomer    = $finalPremium + $materai_amount + $biaya_polis - $finalCommission - $diskon;

        if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".policies
            SET commission_amount = $finalCommission, commission_tax_amount = $finalTax,
                net_commission_amount = $finalNet, customer_premium_amount = $finalCustomer
            WHERE policy_id = '$new_policy_id'")) {
            throw new Exception('commission breakdown update failed: ' . mysqli_error($conn));
        }

        $premium_amount     = $finalPremium;
        $commission_amount  = $finalCommission;
    }

    // [NEW v1.8.0] Vehicle / cargo / traveller / insured-person details carry over to the new policy year.
    if (!riskCopyToRenewal($conn, $policy_id, $new_policy_id, $company_id, $username)) {
        throw new Exception('risk details copy failed: ' . mysqli_error($conn));
    }

    // [NEW v1.9.0] Deductibles, clauses and extensions carry over to the new policy year.
    if (!termsCopyToRenewal($conn, $policy_id, $new_policy_id, $company_id, $username, $coverageMap)) {
        throw new Exception('policy terms copy failed: ' . mysqli_error($conn));
    }

    // insertCommission now returns bool — check it so a failed commission
    // insert rolls back instead of silently leaving the policy without commission tracking.
    $okCommission = insertCommission($conn, $new_policy_id, $company_id, $renewInsurerId, $premium_amount, $commission_rate, $commission_amount,
        $renewAgentId, $commission_tax_rate);
    if (!$okCommission) throw new Exception('commission insert failed');

    // [v2.1.0] Fleet vehicles, banks / leasing and the co-insurance panel carry over; the new policy's
    // original debit note is frozen at its figures.
    scheduleCopyVehicles($conn, $policy_id, $new_policy_id, $company_id, $username, $coverageMap);
    scheduleCopyParties($conn, $policy_id, $new_policy_id, $company_id, $username);
    scheduleCopyCoassurance($conn, $policy_id, $new_policy_id, $company_id, $username);
    snapshotIssuedPremium($conn, $company_id, $new_policy_id);
    ensurePolicyDebitNote($conn, $company_id, $new_policy_id);

    insertPolicyLog($conn, $new_policy_id, $company_id, 'policy_created',
        "Polis diperpanjang dari {$src['policy_number']}", $username,
        null, null, 'policies', $policy_id);

    // [NEW v1.11.0] The renewal workflow (if any) of the expiring policy is now issued.
    require_once __DIR__ . '/../helpers/renewal_workflow.php';
    rwfMarkIssued($conn, $company_id, $policy_id, $new_policy_id, $username);

    // Mark the expiring policy as renewed and link it forward.
    if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".policies
        SET renewal_status = 'renewed', updated_by = '$username', updated_at = '$now'
        WHERE policy_id = '$policy_id' AND company_id = '$company_id' AND renewal_status NOT IN ('renewed', 'cancelled')")) {
        throw new Exception('source policy status update failed: ' . mysqli_error($conn));
    }
    if (mysqli_affected_rows($conn) !== 1) {
        throw new Exception('source policy was renewed or cancelled concurrently');
    }

    insertPolicyLog($conn, $policy_id, $company_id, 'renewal_status_changed',
        "Status renewal diubah: {$src['renewal_status']} → renewed (diperpanjang menjadi {$new_policy_number})",
        $username, $src['renewal_status'], 'renewed', 'policies', $new_policy_id);

    mysqli_commit($conn);
} catch (ApiException $e) {
    // AM-18: quota and validation errors keep their own status; the catch-all below turned them into a 500.
    mysqli_rollback($conn);
    throw $e;
} catch (\Throwable $e) {
    mysqli_rollback($conn);
    RequestLogger::setException($e);
    error_log('renew failed: ' . $e->getMessage());
    Response::error('ERR_POLICY_022', 'Gagal memperbarui polis', 500);
}

jsonResponse(201, 'Polis berhasil diperpanjang', [
    'policy_id'          => $new_policy_id,
    'policy_number'      => $new_policy_number,
    'previous_policy_id' => $policy_id,
    'coverage_start'     => $coverage_start,
    'coverage_end'       => $coverage_end,
]);
