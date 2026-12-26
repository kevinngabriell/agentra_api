<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// [NEW v1.1] Revenue / production report — how much premium was produced in a
// given month, broken down by week and by agent, so commission can be
// cross-checked manually against insurer statements.

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';

// --- RV-001: GET /api/v1/revenue/summary?month=YYYY-MM ---
function getRevenueSummary($conn, $company_id, $month) {
    $cid   = mysqli_real_escape_string($conn, $company_id);
    // AM-45: month is a validated YYYY-MM; the filter is a date range so the index on coverage_start can be used.
    if (!preg_match('/^\d{4}-\d{2}$/', $month) || !checkdate((int)substr($month, 5, 2), 1, (int)substr($month, 0, 4))) {
        $month = date('Y-m');
    }
    $monthFirst = $month . '-01';
    $nextMonth  = (new DateTime($monthFirst))->modify('+1 month')->format('Y-m-d');
    $where = "p.company_id = '$cid' AND p.coverage_start >= '$monthFirst' AND p.coverage_start < '$nextMonth'";

    // ── Month totals ────────────────────────────────────────────────────────
    $totRes = mysqli_query($conn, "SELECT
            COUNT(*) AS policies_count,
            COALESCE(SUM(p.premium_amount), 0)         AS total_premium,
            COALESCE(SUM(p.commission_amount), 0)       AS total_commission_amount,
            COALESCE(SUM(p.net_commission_amount), 0)   AS total_net_commission_amount,
            COALESCE(SUM(p.customer_premium_amount), 0) AS total_customer_premium_amount
        FROM " . APP_SCHEMA . ".policies p
        WHERE $where");
    $totals = $totRes ? mysqli_fetch_assoc($totRes) : [];

    // ── Weekly breakdown (Mon–Sun weeks, clipped to the month) ─────────────
    $monthStart = new DateTime($month . '-01');
    $monthEnd   = (clone $monthStart)->modify('last day of this month');

    // AM-45: one grouped query for the month, then bucket the days into weeks in PHP (was one query per week).
    $weekly = [];
    $cursor = clone $monthStart;
    while ($cursor <= $monthEnd) {
        $weekStart = clone $cursor;
        $weekEnd   = (clone $cursor)->modify('sunday this week');
        if ($weekEnd > $monthEnd) { $weekEnd = clone $monthEnd; }
        $weekly[] = [
            'week_start'                  => $weekStart->format('Y-m-d'),
            'week_end'                    => $weekEnd->format('Y-m-d'),
            'policies_count'              => 0,
            'total_premium'               => 0,
            'total_commission_amount'     => 0,
            'total_net_commission_amount' => 0,
        ];
        $cursor = (clone $weekEnd)->modify('+1 day');
    }

    $dayRes = mysqli_query($conn, "SELECT p.coverage_start AS d,
            COUNT(*) AS policies_count,
            COALESCE(SUM(p.premium_amount), 0)       AS total_premium,
            COALESCE(SUM(p.commission_amount), 0)     AS total_commission_amount,
            COALESCE(SUM(p.net_commission_amount), 0) AS total_net_commission_amount
        FROM " . APP_SCHEMA . ".policies p
        WHERE p.company_id = '$cid' AND p.coverage_start >= '$monthFirst' AND p.coverage_start < '$nextMonth'
        GROUP BY p.coverage_start");
    if ($dayRes) {
        while ($day = mysqli_fetch_assoc($dayRes)) {
            $d = substr((string)$day['d'], 0, 10);
            foreach ($weekly as &$wk) {
                if ($d >= $wk['week_start'] && $d <= $wk['week_end']) {
                    $wk['policies_count']              += (int)$day['policies_count'];
                    $wk['total_premium']               += (int)$day['total_premium'];
                    $wk['total_commission_amount']     += (int)$day['total_commission_amount'];
                    $wk['total_net_commission_amount'] += (int)$day['total_net_commission_amount'];
                    break;
                }
            }
            unset($wk);
        }
    }

    // ── Per-agent breakdown ──────────────────────────────────────────────────
    $agentRes = mysqli_query($conn, "SELECT
            p.issuing_agent_id,
            COALESCE(sa.full_name, u.first_name, 'Main Agent') AS agent_name,
            COUNT(*) AS policies_count,
            COALESCE(SUM(p.premium_amount), 0)       AS total_premium,
            COALESCE(SUM(p.commission_amount), 0)     AS total_commission_amount,
            COALESCE(SUM(p.net_commission_amount), 0) AS total_net_commission_amount
        FROM " . APP_SCHEMA . ".policies p
        LEFT JOIN " . APP_SCHEMA . ".sub_agents sa ON sa.sub_agent_id = p.issuing_agent_id
        LEFT JOIN " . CORE_SCHEMA . ".app_user u ON u.user_id COLLATE utf8mb4_unicode_ci = p.issuing_agent_id
        WHERE $where
        GROUP BY p.issuing_agent_id, sa.full_name, u.first_name
        ORDER BY total_premium DESC");

    $byAgent = [];
    if ($agentRes) {
        foreach (mysqli_fetch_all($agentRes, MYSQLI_ASSOC) as $a) {
            $byAgent[] = [
                'agent_id'                     => $a['issuing_agent_id'],
                'agent_name'                   => $a['agent_name'],
                'policies_count'                => (int)$a['policies_count'],
                'total_premium'                 => (int)$a['total_premium'],
                'total_commission_amount'       => (int)$a['total_commission_amount'],
                'total_net_commission_amount'   => (int)$a['total_net_commission_amount'],
            ];
        }
    }

    jsonResponse(200, 'Ringkasan pendapatan dimuat', [
        'month' => $month,
        'totals' => [
            'policies_count'                => (int)($totals['policies_count'] ?? 0),
            'total_premium'                  => (int)($totals['total_premium'] ?? 0),
            'total_commission_amount'        => (int)($totals['total_commission_amount'] ?? 0),
            'total_net_commission_amount'    => (int)($totals['total_net_commission_amount'] ?? 0),
            'total_customer_premium_amount'  => (int)($totals['total_customer_premium_amount'] ?? 0),
        ],
        'weekly'   => $weekly,
        'by_agent' => $byAgent,
    ]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────
$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;

if (!$company_id) {
    jsonError('ERR_REV_001', 422, 'company_id wajib diisi');
    exit;
}

if ($method !== 'GET') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
    exit;
}

$month = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month'])
    ? $_GET['month']
    : date('Y-m');

try {
    $conn = getConn();

    if ($action === 'summary') {
        getRevenueSummary($conn, $company_id, $month);
    } else {
        jsonError('ERR_COMMON_002', 404, 'Rute tidak ditemukan');
    }

} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log($e->getMessage());
    Response::internalError();
}
