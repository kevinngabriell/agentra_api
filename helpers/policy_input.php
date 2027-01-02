<?php

// Parsing and validation of policy fields, shared by create, endorsement (PUT) and correction (PATCH).
// One rule per field lives here, so the three paths cannot drift apart again (AM-26).

require_once __DIR__ . '/db.php';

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

const POLICY_CONSTRUCTION_CLASSES = ['I', 'II', 'III'];
const POLICY_MONEY_FIELDS = ['sum_insured', 'premium_amount', 'materai_amount', 'biaya_polis', 'diskon', 'commission_rate', 'commission_tax_rate'];

/** Labels of the changed fields, in the order they are listed in the policy log. */
const POLICY_FIELD_LABELS = [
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
    'customer_id'         => 'nasabah',
];

/** Request body of the policies module, with its scalar fields checked (400 on an array). */
function policyBodyInput(): array {
    $in = input();
    requireScalarFields($in, POLICY_SCALAR_FIELDS);
    return $in;
}

/** Trimmed text of a field, or null when empty. */
function policyText(array $in, string $key): ?string {
    $v = trim((string)($in[$key] ?? ''));
    return $v === '' ? null : $v;
}

/**
 * [NEW v1.2.0] Validates a policy_number change and returns the trimmed new number. 422 if empty/invalid,
 * 409 if another policy in the same company already uses it. An unchanged number skips the duplicate check,
 * so a full-form resubmit does not conflict with itself.
 */
function validatePolicyNumberChange($conn, string $policy_id, string $company_id, mixed $raw, string $current_number): string {
    if (!is_string($raw) && !is_int($raw)) {
        jsonError('ERR_POLICY_038', 422, 'policy_number harus berupa teks yang tidak kosong');
    }
    $number = trim((string)$raw);
    if ($number === '') {
        jsonError('ERR_POLICY_039', 422, 'policy_number tidak boleh kosong');
    }
    if ($number !== $current_number
        && dbOne($conn, "SELECT 1 FROM {app}.policies WHERE company_id = ? AND policy_number = ? AND policy_id <> ? LIMIT 1", [$company_id, $number, $policy_id])) {
        jsonError('ERR_POLICY_040', 409, 'Nomor polis sudah ada untuk perusahaan ini');
    }
    return $number;
}

/** Five-digit Indonesian postal code, or null when empty. */
function policyPostalCode(array $in): ?string {
    $v = policyText($in, 'risk_postal_code');
    if ($v !== null && !preg_match('/^\d{5}$/', $v)) {
        jsonError('ERR_POLICY_054', 422, 'risk_postal_code harus kode pos Indonesia 5 digit (mis. "17530")');
    }
    return $v;
}

/** [latitude, longitude] of the risk location, or [null, null] when both are empty. Both or neither. */
function policyCoordinates(array $in): array {
    $lat = $in['risk_latitude'] ?? null;
    $lng = $in['risk_longitude'] ?? null;
    $has_lat = $lat !== null && $lat !== '';
    $has_lng = $lng !== null && $lng !== '';
    if ($has_lat xor $has_lng) {
        jsonError('ERR_POLICY_055', 422, 'risk_latitude dan risk_longitude harus diisi bersama');
    }
    if (!$has_lat) return [null, null];
    if (!is_numeric($lat) || !is_numeric($lng)) {
        jsonError('ERR_POLICY_056', 422, 'risk_latitude dan risk_longitude harus berupa angka');
    }
    if ((float)$lat < -90 || (float)$lat > 90) {
        jsonError('ERR_POLICY_057', 422, 'risk_latitude harus antara -90 dan 90');
    }
    if ((float)$lng < -180 || (float)$lng > 180) {
        jsonError('ERR_POLICY_058', 422, 'risk_longitude harus antara -180 dan 180');
    }
    return [sprintf('%.7f', (float)$lat), sprintf('%.7f', (float)$lng)];
}

/**
 * Derived amounts of a policy:
 *   commission_amount       = premium × rate / 100                           (gross, before tax)
 *   commission_tax_amount   = commission_amount × tax_rate                   (PPh withheld)
 *   net_commission_amount   = commission_amount − tax_amount                 (agent nets this)
 *   customer_premium_amount = premium + materai + biaya_polis − commission − diskon (billed to customer)
 */
function policyAmounts(int $premium, float $rate, float $tax_rate, int $materai, int $biaya_polis, int $diskon): array {
    $commission = (int)round($premium * $rate / 100);
    $tax        = (int)round($commission * $tax_rate);
    return [
        'commission_amount'       => $commission,
        'commission_tax_amount'   => $tax,
        'net_commission_amount'   => $commission - $tax,
        'customer_premium_amount' => $premium + $materai + $biaya_polis - $commission - $diskon,
    ];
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

/**
 * The column changes a PUT or PATCH asks for, validated: column => new value, including the derived amounts
 * when any money field changes. $current is the stored row. $input is updated in place: an unchanged
 * policy_number is dropped so it does not reach the audit log.
 */
function policyParseChanges($conn, string $policy_id, string $company_id, array &$input, array $current): array {
    $set = [];

    if (isset($input['policy_number'])) {
        $number = validatePolicyNumberChange($conn, $policy_id, $company_id, $input['policy_number'], (string)$current['policy_number']);
        if ($number !== $current['policy_number']) {
            $set['policy_number'] = $input['policy_number'] = $number;
        } else {
            unset($input['policy_number']);
        }
    }
    // These two are cleared by an explicit null as well.
    foreach (['object_insured', 'insured_name'] as $k) {
        if (array_key_exists($k, $input)) $set[$k] = policyText($input, $k);
    }
    foreach (['coverage_notes', 'risk_address', 'risk_village', 'risk_district', 'risk_city', 'risk_province', 'notes'] as $k) {
        if (isset($input[$k])) $set[$k] = policyText($input, $k);
    }
    if (isset($input['sum_insured'])) {
        $set['sum_insured'] = inMoney($input, 'sum_insured', true); // AM-19: negatives rejected
    }
    if (isset($input['construction_class'])) {
        $class = strtoupper(trim((string)$input['construction_class']));
        if ($class !== '' && !in_array($class, POLICY_CONSTRUCTION_CLASSES, true)) {
            jsonError('ERR_POLICY_061', 422, 'construction_class harus I, II, atau III');
        }
        $set['construction_class'] = $class === '' ? null : $class;
    }
    if (isset($input['risk_postal_code'])) {
        $set['risk_postal_code'] = policyPostalCode($input);
    }
    if (isset($input['risk_latitude']) || isset($input['risk_longitude'])) {
        [$set['risk_latitude'], $set['risk_longitude']] = policyCoordinates($input); // both empty → remove the pin
    }

    // AM-20: real calendar dates (inDate), and the end must be after the start. The check uses the effective
    // values: the new input where given, the stored value otherwise.
    foreach (['coverage_start', 'coverage_end'] as $k) {
        if (isset($input[$k])) $set[$k] = inDate($input, $k, true);
    }
    if (isset($set['coverage_start']) || isset($set['coverage_end'])) {
        if (($set['coverage_end'] ?? (string)$current['coverage_end']) <= ($set['coverage_start'] ?? (string)$current['coverage_start'])) {
            throw ApiException::from('ERR_POLICY_007');
        }
    }

    $money = [];
    foreach (['premium_amount', 'materai_amount', 'biaya_polis', 'diskon'] as $k) {
        if (isset($input[$k])) $money[$k] = inMoney($input, $k, true);
    }
    if (isset($input['commission_rate']))     $money['commission_rate']     = round(inNumber($input, 'commission_rate', 0, 100, true), 2);
    if (isset($input['commission_tax_rate'])) $money['commission_tax_rate'] = round(inNumber($input, 'commission_tax_rate', 0, 1, true), 4);
    if ($money) {
        $now = $money + $current;
        $set += $money + policyAmounts((int)$now['premium_amount'], (float)$now['commission_rate'], (float)$now['commission_tax_rate'],
            (int)$now['materai_amount'], (int)$now['biaya_polis'], (int)$now['diskon']);
    }

    return $set;
}

/** Changed fields of an update for the policy log: [labels, before, after]. */
function policyChangedFields(array $input, array $current, array $extra = []): array {
    $labels = $before = $after = [];
    foreach (POLICY_FIELD_LABELS as $field => $label) {
        if (isset($input[$field]) || in_array($field, $extra, true)) {
            $labels[]       = $label;
            $before[$field] = $current[$field] ?? null;
            $after[$field]  = $input[$field];
        }
    }
    return [$labels, $before, $after];
}
