<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../../helpers/policy_input.php';

/** 404 unless the policy belongs to the company. */
function requirePolicy($conn, string $policy_id, string $company_id): void {
    if (!dbOne($conn, "SELECT 1 FROM {app}.policies WHERE policy_id = ? AND company_id = ? LIMIT 1", [$policy_id, $company_id])) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }
}

// --- GET DETAIL (PO-003) ---
function getDetailPolicy($conn, string $policy_id, string $company_id): void {
    $row = dbOne($conn, "SELECT p.*,
            c.display_name AS customer_name, c.customer_type,
            i.name AS insurer_name, i.short_name AS insurer_short_name, i.assistance_phone AS insurer_assistance_phone,
            c.personal_whatsapp AS customer_whatsapp, c.pic_whatsapp AS customer_pic_whatsapp
        FROM {app}.policies p
        LEFT JOIN {app}.customers c ON c.customer_id = p.customer_id
        LEFT JOIN {app}.insurers  i ON i.insurer_id  = p.insurer_id
        WHERE p.policy_id = ? AND p.company_id = ? LIMIT 1", [$policy_id, $company_id]);
    if ($row === null) jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    $row = dbStringRow($row);

    // [v2.1.0] Name as printed with banks / leasing ("Bank X QQ PT ABC") and the billing ledger summary.
    require_once __DIR__ . '/../../helpers/schedules.php';
    $row['qq_name'] = policyQqName($conn, $company_id, $row['policy_id'], $row['insured_name'] ?: $row['customer_name']);
    $row['billing'] = endPolicySummary($conn, $row);
    $row['coassurance_total'] = coassuranceTotal($conn, $company_id, $row['policy_id']);
    $row['schedule_counts'] = array_map('intval', dbOne($conn, "SELECT
            (SELECT COUNT(*) FROM {app}.policy_locations WHERE policy_id = ?) AS locations,
            (SELECT COUNT(*) FROM {app}.policy_vehicles WHERE policy_id = ?) AS vehicles,
            (SELECT COUNT(*) FROM {app}.policy_parties WHERE policy_id = ?) AS parties,
            (SELECT COUNT(*) FROM {app}.policy_year_schedule WHERE policy_id = ?) AS years,
            (SELECT COUNT(*) FROM {app}.policy_risk_recommendations WHERE policy_id = ? AND status = 'open') AS open_recommendations",
        array_fill(0, 5, $row['policy_id'])));
    jsonResponse(200, 'Polis ditemukan', $row);
}

// PUT /policies/{id}/admin — covernote, policy document, renewal lead time, currency. No premium moves.
function updatePolicyAdmin($conn, string $policy_id, string $company_id, array $input, string $username): void {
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
