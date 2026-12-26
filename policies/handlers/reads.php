<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

// --- PAYMENT SUMMARY (PO-010, Main Agent only) ---
// The totals cover every matching policy; the policy list is paginated (AM-43).
function getPaymentSummary($conn, string $company_id, array $params): void {
    $insurer_id = is_string($params['insurer_id'] ?? null) ? $params['insurer_id'] : '';
    if ($insurer_id === '') jsonError('ERR_POLICY_071', 422, 'insurer_id wajib diisi');

    $insurer = dbOne($conn, "SELECT name, short_name, agent_code FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? LIMIT 1", [$insurer_id, $company_id]);
    if ($insurer === null) jsonError('ERR_POLICY_072', 404, 'Insurer tidak ditemukan');

    $where = ['p.company_id = ?', 'p.insurer_id = ?'];
    $args  = [$company_id, $insurer_id];
    $month = is_string($params['month'] ?? null) ? $params['month'] : '';
    if (preg_match('/^\d{4}-\d{2}$/', $month)) {
        $where[] = 'p.coverage_start >= ? AND p.coverage_start < ?';
        array_push($args, "$month-01", date('Y-m-d', strtotime("$month-01 +1 month")));
    }
    if (in_array($params['payment_status'] ?? null, ['unpaid', 'paid', 'confirmed'], true)) {
        $where[] = 'p.payment_status = ?';
        $args[]  = $params['payment_status'];
    }
    $cond = implode(' AND ', $where);

    $summary = dbOne($conn, "SELECT
            COUNT(*) AS total_policies,
            SUM(p.premium_amount) AS total_premium,
            SUM(p.commission_amount) AS total_commission,
            SUM(CASE WHEN p.payment_status = 'unpaid'    THEN p.premium_amount ELSE 0 END) AS unpaid_premium,
            SUM(CASE WHEN p.payment_status = 'paid'      THEN p.premium_amount ELSE 0 END) AS paid_premium,
            SUM(CASE WHEN p.payment_status = 'confirmed' THEN p.premium_amount ELSE 0 END) AS confirmed_premium,
            COUNT(CASE WHEN p.payment_status = 'unpaid'    THEN 1 END) AS unpaid_count,
            COUNT(CASE WHEN p.payment_status = 'paid'      THEN 1 END) AS paid_count,
            COUNT(CASE WHEN p.payment_status = 'confirmed' THEN 1 END) AS confirmed_count
        FROM {app}.policies p WHERE $cond", $args);
    $summary = array_map('intval', $summary);

    $page  = max(1, (int)($params['page'] ?? 1));
    $limit = min(500, max(1, (int)($params['limit'] ?? 100)));
    $rows  = dbAll($conn, "SELECT p.policy_id, p.policy_number, p.product_type, p.payment_status,
            p.premium_amount, p.commission_amount, p.coverage_start, p.coverage_end,
            c.display_name AS customer_name
        FROM {app}.policies p
        LEFT JOIN {app}.customers c ON c.customer_id = p.customer_id
        WHERE $cond ORDER BY p.coverage_start DESC, p.policy_id
        LIMIT $limit OFFSET " . (($page - 1) * $limit), $args);

    jsonResponse(200, 'Ringkasan pembayaran dimuat', [
        'insurer'    => $insurer,
        'summary'    => $summary,
        'policies'   => dbStringRows($rows),
        'pagination' => ['total' => $summary['total_policies'], 'page' => $page, 'limit' => $limit,
                         'total_pages' => (int)ceil($summary['total_policies'] / $limit)],
    ]);
}

// --- GET COMMISSION (PO-011) ---
function getCommission($conn, string $policy_id, string $company_id): void {
    requirePolicy($conn, $policy_id, $company_id);
    $row = dbOne($conn, "SELECT cm.*, i.name AS insurer_name, i.short_name AS insurer_short_name,
            p.policy_number, p.product_type, p.coverage_start, p.coverage_end
        FROM {app}.commissions cm
        LEFT JOIN {app}.insurers i ON i.insurer_id = cm.insurer_id
        LEFT JOIN {app}.policies p ON p.policy_id = cm.policy_id
        WHERE cm.policy_id = ? LIMIT 1", [$policy_id]);
    if ($row === null) jsonError('ERR_POLICY_073', 404, 'Tidak ada catatan komisi untuk polis ini');
    jsonResponse(200, 'Komisi ditemukan', dbStringRow($row));
}

// --- GET POLICY LOGS (PO-012) ---
function getPolicyLogs($conn, string $policy_id, string $company_id, array $params): void {
    requirePolicy($conn, $policy_id, $company_id);

    $page  = max(1, (int)($params['page']  ?? 1));
    $limit = min(15, max(1, (int)($params['limit'] ?? 15)));
    $rows  = dbAll($conn, "SELECT log_id, event_type, reference_type, reference_id,
            old_value, new_value, description, metadata, created_by, created_at
        FROM {app}.policy_logs WHERE policy_id = ?
        ORDER BY created_at DESC LIMIT $limit OFFSET " . (($page - 1) * $limit), [$policy_id]);
    $total = (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.policy_logs WHERE policy_id = ?", [$policy_id]);

    jsonResponse(200, 'Riwayat polis dimuat', [
        'data'       => dbStringRows($rows),
        'pagination' => ['total' => $total, 'page' => $page, 'limit' => $limit, 'total_pages' => (int)ceil($total / $limit)],
    ]);
}
