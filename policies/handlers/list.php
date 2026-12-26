<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../../helpers/policy_search.php';

// --- GET ALL (PO-001) ---
function getAllPolicies($conn, string $company_id, array $params): void {
    $page   = max(1, (int)($params['page']   ?? 1));
    $limit  = min(100, max(1, (int)($params['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;
    $text   = fn(string $k) => is_scalar($params[$k] ?? null) ? (string)$params[$k] : '';

    $join  = '';
    $args  = [];
    // `params` is the keyword name of the other list endpoints; `search` stays for existing clients (AM-51).
    $search = $text('search') !== '' ? $text('search') : $text('params');
    if ($search !== '') [$join, $args] = policySearchJoin($company_id, $search);

    $where  = ['p.company_id = ?'];
    $args[] = $company_id;
    foreach (['customer_id' => 'p.customer_id', 'product_type' => 'p.product_type', 'insurer_id' => 'p.insurer_id', 'agent_id' => 'p.issuing_agent_id'] as $key => $column) {
        if ($text($key) !== '') { $where[] = "$column = ?"; $args[] = $text($key); }
    }
    if (in_array($text('renewal_status'), ['pending', 'renewed', 'lapsed', 'cancelled'], true)) {
        $where[] = 'p.renewal_status = ?';
        $args[]  = $text('renewal_status');
    }
    if (preg_match('/^\d{4}-\d{2}$/', $text('expiry_month'))) {
        // A date range instead of DATE_FORMAT(): the column stays indexable (AM-57).
        $start   = $text('expiry_month') . '-01';
        $where[] = 'p.coverage_end >= ? AND p.coverage_end < ?';
        array_push($args, $start, date('Y-m-d', strtotime($start . ' +1 month')));
    }
    $from = "FROM {app}.policies p$join";
    $cond = 'WHERE ' . implode(' AND ', $where);

    $total = (int)dbValue($conn, "SELECT COUNT(*) $from $cond", $args);
    $rows  = dbAll($conn, "SELECT p.policy_id, p.policy_number, p.product_type, p.policy_year,
            p.renewal_status, p.payment_status, p.coverage_start, p.coverage_end,
            p.sum_insured, p.premium_amount, p.materai_amount, p.biaya_polis, p.diskon,
            p.commission_rate, p.commission_amount, p.commission_tax_rate, p.commission_tax_amount,
            p.net_commission_amount, p.customer_premium_amount, p.is_coassurance,
            p.customer_id, c.display_name AS customer_name,
            p.insurer_id, i.short_name AS insurer_short_name,
            p.issuing_agent_id, p.created_at,
            r.plate_number, r.chassis_number, r.bl_awb_number
        $from
        LEFT JOIN {app}.customers c ON c.customer_id = p.customer_id
        LEFT JOIN {app}.insurers  i ON i.insurer_id  = p.insurer_id
        LEFT JOIN {app}.policy_risk_details r ON r.policy_id = p.policy_id
        $cond ORDER BY p.created_at DESC, p.policy_id LIMIT $limit OFFSET $offset", $args);

    // An empty list is a 200 with an empty array, not a 404 (AM-54).
    jsonResponse(200, $rows ? 'Polis ditemukan' : 'Polis tidak ditemukan', [
        'data'       => dbStringRows($rows),
        'pagination' => ['total' => $total, 'page' => $page, 'limit' => $limit, 'total_pages' => (int)ceil($total / $limit)],
    ]);
}
