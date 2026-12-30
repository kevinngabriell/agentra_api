<?php
// Bulk policy import, the parts shared by the synchronous import (policies/import.php) and the async job
// worker (helpers/policy_import_job.php). No HTTP here: callers decide how to answer.
require_once __DIR__ . '/import.php';
require_once __DIR__ . '/subscription.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/policy_rate.php';
require_once __DIR__ . '/commission.php';
require_once __DIR__ . '/endorsements.php';
require_once __DIR__ . '/policy_log.php';

function policyImportLookups($conn, string $company_id): array {
    $ins = [];
    foreach (dbAll($conn, "SELECT insurer_id, name, short_name, agent_code FROM {app}.insurers WHERE company_id = ? AND is_active = 1", [$company_id]) as $r) {
        foreach (['short_name', 'agent_code', 'name'] as $k) {
            $key = strtolower(trim((string)$r[$k]));
            if ($key !== '') $ins[$key][$r['insurer_id']] = $r;
        }
    }
    $prods = [];
    foreach (dbAll($conn, "SELECT product_code FROM {app}.master_products WHERE company_id = ? AND is_active = 1", [$company_id]) as $r) {
        $prods[strtolower($r['product_code'])] = true;
    }
    return ['insurers' => $ins, 'products' => $prods];
}

/**
 * AM-42: everything a row is checked against is loaded once per file, not once per row.
 * Adds 'existing' (policy numbers of the file that are already taken), 'customers' and an empty 'rates' cache.
 */
function policyImportPreload($conn, string $company_id, array $rows, array $lookups): array {
    $numbers = array_values(array_unique(array_filter(
        array_map(fn($r) => trim((string)($r['data']['policy_number'] ?? '')), $rows), fn($n) => $n !== '')));
    $existing = [];
    foreach (array_chunk($numbers, 1000) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (dbAll($conn, "SELECT policy_number FROM {app}.policies WHERE company_id = ? AND policy_number IN ($in)",
            array_merge([$company_id], $chunk)) as $r) {
            $existing[policyImportKey($r['policy_number'])] = true;
        }
    }

    // Keyed by customer_id so one customer matching on two columns counts once.
    $customers = ['ident' => [], 'npwp' => [], 'name' => []];
    foreach (dbAll($conn, "SELECT customer_id, display_name, nik, npwp_company, npwp_personal FROM {app}.customers WHERE company_id = ?", [$company_id]) as $c) {
        $hit = ['customer_id' => $c['customer_id'], 'display_name' => $c['display_name']];
        foreach (['nik', 'npwp_company', 'npwp_personal'] as $k) {
            $v = policyImportKey((string)$c[$k]);
            if ($v === '') continue;
            $customers['ident'][$v][$c['customer_id']] = $hit;
            if ($k !== 'nik') $customers['npwp'][str_replace(['.', '-', ' '], '', $v)][$c['customer_id']] = $hit;
        }
        $customers['name'][policyImportKey((string)$c['display_name'])][$c['customer_id']] = $hit;
    }

    return $lookups + ['existing' => $existing, 'customers' => $customers, 'rates' => []];
}

/** Comparison key matching the database's case-insensitive collation. */
function policyImportKey(string $v): string {
    return mb_strtolower(trim($v));
}

function policyImportFindCustomer(array $customers, string $ident, string $name): array {
    if ($ident !== '') {
        $digits = preg_replace('/\D/', '', $ident);
        $rows = ($customers['ident'][policyImportKey($ident)] ?? []) + ($digits !== '' ? ($customers['npwp'][$digits] ?? []) : []);
        if (count($rows) === 1) return ['customer' => reset($rows)];
        if (count($rows) > 1)   return ['error' => "NIK/NPWP \"$ident\" cocok dengan lebih dari satu nasabah"];
        if ($name === '')       return ['error' => "Tidak ada nasabah dengan NIK/NPWP \"$ident\""];
    }
    if ($name !== '') {
        $rows = $customers['name'][policyImportKey($name)] ?? [];
        if (count($rows) === 1) return ['customer' => reset($rows)];
        return ['error' => count($rows) > 1 ? "Nama nasabah \"$name\" cocok dengan lebih dari satu nasabah; gunakan NIK/NPWP (customer_identifier)" : "Tidak ada nasabah bernama \"$name\""];
    }
    return ['error' => 'NIK/NPWP atau nama nasabah wajib diisi'];
}

/** AM-21 resolution as in the manual form, cached: it depends on insurer, product and the number's prefix only. */
function policyImportRate($conn, string $company_id, string $product, string $policy_number, ?string $insurer_id, array &$cache): ?array {
    $key = $insurer_id . '|' . $product . '|' . substr(preg_replace('/\s+/', '', $policy_number), 0, 2);
    if (!array_key_exists($key, $cache)) {
        $cache[$key] = resolveCommissionRateFromDB($conn, $company_id, $product, $policy_number, $insurer_id);
    }
    return $cache[$key];
}

/** Nama kolom dalam bahasa Indonesia untuk pesan error impor polis. */
const POLICY_IMPORT_LABELS = [
    'sum_insured' => 'Nilai pertanggungan', 'premium_amount' => 'Premi', 'materai_amount' => 'Materai',
    'biaya_polis' => 'Biaya polis', 'diskon' => 'Diskon',
];

/** Validates a row. Returns ['errors' => [], 'row' => [...]] where row carries the resolved values and display info. */
function validatePolicyImportRow($conn, string $company_id, array $d, array &$lookups, array &$seenNumbers, int $rowNum): array {
    $errors = [];
    $policy_number = trim((string)($d['policy_number'] ?? ''));
    if ($policy_number === '') $errors[] = 'Nomor polis kosong';
    elseif (isset($seenNumbers[strtolower($policy_number)])) $errors[] = "Nomor polis ganda dalam file (sama dengan baris {$seenNumbers[strtolower($policy_number)]})";
    elseif (isset($lookups['existing'][policyImportKey($policy_number)])) $errors[] = 'Nomor polis sudah ada';

    $cust = policyImportFindCustomer($lookups['customers'], trim((string)($d['customer_identifier'] ?? '')), trim((string)($d['customer_name'] ?? '')));
    if (isset($cust['error'])) $errors[] = $cust['error'];

    $insRef = trim((string)($d['insurer'] ?? ''));
    $insurer = null;
    if ($insRef === '') $errors[] = 'Penanggung wajib diisi';
    else {
        $matches = $lookups['insurers'][strtolower($insRef)] ?? [];
        if (count($matches) === 1) $insurer = reset($matches);
        else $errors[] = count($matches) > 1 ? "Penanggung \"$insRef\" cocok dengan lebih dari satu penanggung" : "Penanggung \"$insRef\" tidak dikenal atau tidak aktif";
    }

    $product = strtolower(trim((string)($d['product_type'] ?? '')));
    if ($product === '') $errors[] = 'Jenis produk wajib diisi';
    elseif (!isset($lookups['products'][$product])) $errors[] = "Jenis produk \"$product\" tidak dikenal";

    $start = importNormalizeDate($d['coverage_start'] ?? '');
    $end   = importNormalizeDate($d['coverage_end'] ?? '');
    if ($start === null) $errors[] = 'Tanggal mulai pertanggungan harus berformat YYYY-MM-DD';
    if ($end === null)   $errors[] = 'Tanggal akhir pertanggungan harus berformat YYYY-MM-DD';
    if ($start && $end && $end <= $start) $errors[] = 'Tanggal akhir pertanggungan harus setelah tanggal mulai';

    $int = function (string $key, bool $required) use ($d, &$errors): int {
        $v = trim((string)($d[$key] ?? ''));
        if ($v === '') { if ($required) $errors[] = (POLICY_IMPORT_LABELS[$key] ?? $key) . ' wajib diisi'; return 0; }
        $clean = preg_replace('/[.,\s]/', '', $v);
        if (!preg_match('/^\d+$/', $clean)) { $errors[] = (POLICY_IMPORT_LABELS[$key] ?? $key) . ' harus bilangan bulat tidak negatif'; return 0; }
        return (int)$clean;
    };
    $sum_insured = $int('sum_insured', true);
    $premium     = $int('premium_amount', true);
    $materai     = $int('materai_amount', false);
    $biaya       = $int('biaya_polis', false);
    $diskon      = $int('diskon', false);

    $rate = null;
    $rateRaw = trim((string)($d['commission_rate'] ?? ''));
    if ($rateRaw !== '') {
        if (!is_numeric($rateRaw) || (float)$rateRaw < 0 || (float)$rateRaw > 100) $errors[] = 'Komisi harus persentase antara 0 dan 100';
        else $rate = round((float)$rateRaw, 2);
    }
    $taxRate = null;
    $taxRaw = trim((string)($d['commission_tax_rate'] ?? ''));
    if ($taxRaw !== '') {
        if (!is_numeric($taxRaw) || (float)$taxRaw < 0 || (float)$taxRaw > 1) $errors[] = 'Pajak komisi harus desimal antara 0 dan 1 (0,025 = 2,5%)';
        else $taxRate = round((float)$taxRaw, 4);
    }
    if (!$errors && ($rate === null || $taxRate === null)) {
        $resolved = policyImportRate($conn, $company_id, $product, $policy_number, $insurer['insurer_id'] ?? null, $lookups['rates']);
        if ($rate === null) {
            if ($resolved === null) $errors[] = 'Komisi wajib diisi: tidak ada aturan komisi untuk produk atau awalan nomor polis ini';
            else $rate = $resolved['rate'];
        }
        if ($taxRate === null) $taxRate = $resolved ? round((float)$resolved['tax_rate'], 4) : 0.0;
    }

    return ['errors' => $errors, 'row' => [
        'policy_number' => $policy_number, 'customer_id' => $cust['customer']['customer_id'] ?? null,
        'customer_name' => $cust['customer']['display_name'] ?? null,
        'insurer_id' => $insurer['insurer_id'] ?? null, 'insurer_name' => $insurer ? ($insurer['short_name'] ?: $insurer['name']) : null,
        'agent_code' => $insurer['agent_code'] ?? null,
        'product_type' => $product, 'coverage_start' => $start, 'coverage_end' => $end,
        'sum_insured' => $sum_insured, 'premium_amount' => $premium, 'materai_amount' => $materai, 'biaya_polis' => $biaya, 'diskon' => $diskon,
        'commission_rate' => $rate, 'commission_tax_rate' => $taxRate,
        'object_insured' => trim((string)($d['object_insured'] ?? '')), 'insured_name' => trim((string)($d['insured_name'] ?? '')),
        'notes' => trim((string)($d['notes'] ?? '')),
    ]];
}

function insertImportedPolicy($conn, string $company_id, string $username, array $r): bool {
    require_once __DIR__ . '/../helpers/endorsements.php'; // nextNoteNumber()
    $policy_id = dbNewId('pol');
    $now = date('Y-m-d H:i:s');
    $nz  = fn($v) => $v === '' ? null : $v; // empty text is stored as NULL, as the form does

    // Same derivations as createPolicy.
    $commission_amount = (int)round($r['premium_amount'] * $r['commission_rate'] / 100);
    $tax_amount        = (int)round($commission_amount * $r['commission_tax_rate']);
    $net_commission    = $commission_amount - $tax_amount;
    $customer_premium  = $r['premium_amount'] + $r['materai_amount'] + $r['biaya_polis'] - $commission_amount - $r['diskon'];

    // AM-42: the issued snapshot and the debit note number used to be written by two more statements right after
    // this INSERT (snapshotIssuedPremium, ensurePolicyDebitNote). They are part of the same INSERT now: same values, one round trip less.
    dbInsert($conn, 'policies', [
        'policy_id' => $policy_id, 'company_id' => $company_id, 'insurer_id' => $r['insurer_id'], 'customer_id' => $r['customer_id'],
        'policy_number' => $r['policy_number'], 'agent_code_used' => $nz($r['agent_code'] ?? ''), 'product_type' => $r['product_type'], 'policy_year' => 1,
        'object_insured' => $nz($r['object_insured']), 'insured_name' => $nz($r['insured_name']), 'sum_insured' => $r['sum_insured'],
        'coverage_start' => $r['coverage_start'], 'coverage_end' => $r['coverage_end'],
        'premium_amount' => $r['premium_amount'], 'materai_amount' => $r['materai_amount'], 'biaya_polis' => $r['biaya_polis'], 'diskon' => $r['diskon'],
        'renewal_status' => 'pending', 'payment_status' => 'unpaid',
        'commission_rate' => $r['commission_rate'], 'commission_amount' => $commission_amount, 'commission_tax_rate' => $r['commission_tax_rate'],
        'commission_tax_amount' => $tax_amount, 'net_commission_amount' => $net_commission, 'customer_premium_amount' => $customer_premium,
        'issued_premium_amount' => $r['premium_amount'], 'issued_customer_premium' => $customer_premium,
        'debit_note_number' => nextNoteNumber($conn, $company_id, 'DN'),
        'is_coassurance' => 0, 'notes' => $nz($r['notes']), 'created_by' => $username, 'created_at' => $now,
    ]);

    if (!insertCommission($conn, $policy_id, $company_id, $r['insurer_id'], $r['premium_amount'], $r['commission_rate'], $commission_amount, null, $r['commission_tax_rate'])) return false;
    insertPolicyLog($conn, $policy_id, $company_id, 'policy_created', 'Polis dibuat (import)', $username);
    return true;
}

/**
 * Validates every row. Returns ['valid' => [row => resolved row], 'failed' => [['row','reason']], 'preview' => [...]].
 * $rows is the list shape of importReadUpload(): [['row' => int, 'data' => array]].
 */
function policyImportValidateRows($conn, string $company_id, array $rows, array $lookups): array {
    $lookups = policyImportPreload($conn, $company_id, $rows, $lookups);
    $seenNumbers = [];
    $valid = $failed = $preview = [];

    foreach ($rows as $r) {
        $res = validatePolicyImportRow($conn, $company_id, $r['data'], $lookups, $seenNumbers, $r['row']);
        if ($res['errors']) {
            $failed[] = ['row' => $r['row'], 'reason' => implode('; ', $res['errors'])];
        } else {
            $valid[$r['row']] = $res['row'];
            $seenNumbers[strtolower($res['row']['policy_number'])] = $r['row'];
        }
        if (count($preview) < IMPORT_PREVIEW_ROWS) {
            $x = $res['row'];
            $preview[] = [
                'row' => $r['row'], 'policy_number' => $x['policy_number'], 'customer_name' => $x['customer_name'],
                'insurer_name' => $x['insurer_name'], 'product_type' => $x['product_type'],
                'premium_amount' => $x['premium_amount'], 'errors' => $res['errors'],
            ];
        }
    }
    return ['valid' => $valid, 'failed' => $failed, 'preview' => $preview];
}

/**
 * Inserts each valid row under a savepoint, so one failing row does not discard the others. Failed rows are
 * appended to $failed. Must run inside a transaction opened by the caller. Returns the number inserted.
 */
function policyImportInsertBatch($conn, string $company_id, string $username, array $batch, array &$failed): int {
    $inserted = 0;
    foreach ($batch as $rowNum => $row) {
        mysqli_query($conn, 'SAVEPOINT import_row');
        try { // AM-50: mysqli throws, so a failing row is caught here instead of aborting the file.
            $ok = insertImportedPolicy($conn, $company_id, $username, $row);
        } catch (mysqli_sql_exception $e) {
            if (in_array($e->getCode(), [1205, 1213], true)) throw $e; // the transaction is already gone
            error_log("policyImportInsertBatch row $rowNum: " . $e->getMessage());
            $ok = false;
        }
        if ($ok) {
            mysqli_query($conn, 'RELEASE SAVEPOINT import_row');
            $inserted++;
        } else {
            mysqli_query($conn, 'ROLLBACK TO SAVEPOINT import_row');
            $failed[] = ['row' => $rowNum, 'reason' => 'Kesalahan database'];
        }
    }
    return $inserted;
}
