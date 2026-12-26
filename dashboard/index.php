<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/claims.php';

// --- DB-001: GET /api/v1/dashboard/stats ---
function getDashboardStats($conn, $company_id) {
    $cid = $company_id;

    // AM-39: month boundaries are computed by MySQL as date ranges (NOW() is fixed within a statement), so the
    // filters stay sargable instead of wrapping the column in DATE_FORMAT().
    $tS = "DATE_FORMAT(NOW(), '%Y-%m-01')";
    $tE = "DATE_FORMAT(NOW() + INTERVAL 1 MONTH, '%Y-%m-01')";
    $lS = "DATE_FORMAT(NOW() - INTERVAL 1 MONTH, '%Y-%m-01')";

    // Policy totals and the created-this / created-last month trend: one query.
    $r = mysqli_query($conn, "SELECT
            SUM(renewal_status NOT IN ('lapsed', 'cancelled')) AS total_active,
            SUM(created_at >= $tS AND created_at < $tE) AS pol_this,
            SUM(created_at >= $lS AND created_at < $tS) AS pol_last
        FROM " . APP_SCHEMA . ".policies WHERE company_id = '$cid'");
    $c1 = $r ? mysqli_fetch_assoc($r) : [];
    $total_active = (int)($c1['total_active'] ?? 0);
    $pol_this     = (int)($c1['pol_this'] ?? 0);
    $pol_last     = (int)($c1['pol_last'] ?? 0);

    $pol_diff = $pol_this - $pol_last;
    $pol_pct  = $pol_last > 0 ? round(($pol_diff / $pol_last) * 100, 1) : 0;
    $pol_trend = ($pol_pct >= 0 ? '+' : '') . $pol_pct . '%';

    $pending_commissions = 0;
    $r = mysqli_query($conn, "SELECT SUM(expected_amount) AS total FROM " . APP_SCHEMA . ".commissions
        WHERE company_id = '$cid' AND status = 'pending'");
    if ($r) {
        $row = mysqli_fetch_assoc($r);
        $pending_commissions = (int)($row['total'] ?? 0);
    }

    $r = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM " . APP_SCHEMA . ".policies
        WHERE company_id = '$cid'
          AND coverage_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
          AND renewal_status = 'pending'");
    $expiring_this_week = $r ? (int)mysqli_fetch_assoc($r)['cnt'] : 0;

    // Renewal breakdown for this month, and the renewals that fell due last month: one pass over both months.
    $r = mysqli_query($conn, "SELECT
            SUM(CASE WHEN coverage_end >= $tS THEN 1 ELSE 0 END) AS total,
            SUM(CASE WHEN coverage_end >= $tS AND renewal_status = 'renewed'   THEN 1 ELSE 0 END) AS renewed,
            SUM(CASE WHEN coverage_end >= $tS AND renewal_status = 'pending'   THEN 1 ELSE 0 END) AS in_progress,
            SUM(CASE WHEN coverage_end >= $tS AND renewal_status = 'lapsed'    THEN 1 ELSE 0 END) AS lapsed,
            SUM(CASE WHEN coverage_end >= $tS AND renewal_status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled,
            SUM(CASE WHEN coverage_end >= $tS AND renewal_status = 'renewed'   THEN premium_amount ELSE 0 END) AS achieved_omzet,
            SUM(CASE WHEN coverage_end < $tS AND renewal_status IN ('renewed', 'pending', 'lapsed') THEN 1 ELSE 0 END) AS last_month_renewals
        FROM " . APP_SCHEMA . ".policies
        WHERE company_id = '$cid' AND coverage_end >= $lS AND coverage_end < $tE");

    $bd = $r ? mysqli_fetch_assoc($r) : [];
    $renewals_this_month = (int)($bd['in_progress'] ?? 0); // renewal_status = pending, coverage ending this month
    $ren_last  = (int)($bd['last_month_renewals'] ?? 0);
    $ren_diff  = $renewals_this_month - $ren_last;
    $ren_trend = ($ren_diff >= 0 ? '+' : '') . $ren_diff . ' polis';
    $bd_total = (int)($bd['total'] ?? 0);
    $renewal_breakdown = [
        'total'          => $bd_total,
        'renewed'        => (int)($bd['renewed']     ?? 0),
        'in_progress'    => (int)($bd['in_progress'] ?? 0),
        'lapsed'         => (int)($bd['lapsed']      ?? 0),
        'cancelled'      => (int)($bd['cancelled']   ?? 0),
        'achieved_omzet' => (int)($bd['achieved_omzet'] ?? 0),
        'renewed_pct'    => $bd_total > 0 ? round(((int)($bd['renewed']     ?? 0) / $bd_total) * 100, 1) : 0,
        'in_progress_pct'=> $bd_total > 0 ? round(((int)($bd['in_progress'] ?? 0) / $bd_total) * 100, 1) : 0,
        'lapsed_pct'     => $bd_total > 0 ? round(((int)($bd['lapsed']      ?? 0) / $bd_total) * 100, 1) : 0,
    ];

    $r = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM " . APP_SCHEMA . ".claims
        WHERE company_id = '$cid' AND is_deleted = 0 AND status IN ('" . implode("','", CLAIM_OPEN_STATUSES) . "')");
    $open_claims = $r ? (int)mysqli_fetch_assoc($r)['cnt'] : 0;

    jsonResponse(200, 'OK', [
        'total_active_policies'      => $total_active,
        'open_claims'                => $open_claims,
        'claims_pending_documents'   => claimsPendingDocumentsCount($conn, $cid),
        'renewals_this_month'        => $renewals_this_month,
        'expiring_this_week'         => $expiring_this_week,
        'pending_commissions_amount' => $pending_commissions,
        'renewal_breakdown'          => $renewal_breakdown,
        'trends' => [
            'policies_vs_last_month'  => $pol_trend,
            'renewals_vs_last_month'  => $ren_trend,
        ],
    ]);
}

// --- DB-002: GET /api/v1/dashboard/activity ---
function getDashboardActivity($conn, $company_id, $limit) {
    $items = [];
    $r = mysqli_query($conn, "SELECT activity_id, company_id, user_id, action, resource_type, resource_id, description, metadata, created_at
        FROM " . APP_SCHEMA . ".activity_logs
        WHERE company_id = '$company_id'
        ORDER BY created_at DESC
        LIMIT $limit");
    if ($r) {
        $items = mysqli_fetch_all($r, MYSQLI_ASSOC);
    }

    jsonResponse(200, 'OK', ['items' => $items]);
}

// --- DB-003: GET /api/v1/dashboard/today-actions ---
function getDashboardTodayActions($conn, $company_id, $limit) {
    $r = mysqli_query($conn, "SELECT
            p.policy_id, p.policy_number, p.product_type,
            p.coverage_end, p.renewal_status,
            DATEDIFF(p.coverage_end, CURDATE()) AS days_until_expiry,
            c.display_name   AS customer_name,
            c.personal_whatsapp AS customer_whatsapp,
            i.short_name     AS insurer_name,
            (SELECT fl.followup_status
             FROM " . APP_SCHEMA . ".follow_up_logs fl
             WHERE fl.policy_id = p.policy_id
             ORDER BY fl.followup_date DESC, fl.created_at DESC
             LIMIT 1) AS last_follow_up_status
        FROM " . APP_SCHEMA . ".policies p
        LEFT JOIN " . APP_SCHEMA . ".customers c ON c.customer_id = p.customer_id
        LEFT JOIN " . APP_SCHEMA . ".insurers  i ON i.insurer_id  = p.insurer_id
        WHERE p.company_id = '$company_id'
          AND p.coverage_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
          AND p.renewal_status = 'pending'
        ORDER BY p.coverage_end ASC
        LIMIT $limit");

    $items = $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : [];

    $rt = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM " . APP_SCHEMA . ".policies
        WHERE company_id = '$company_id' AND coverage_end = CURDATE() AND renewal_status = 'pending'");
    $total_today = $rt ? (int)mysqli_fetch_assoc($rt)['cnt'] : 0;

    $rw = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM " . APP_SCHEMA . ".policies
        WHERE company_id = '$company_id'
          AND coverage_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
          AND renewal_status = 'pending'");
    $total_week = $rw ? (int)mysqli_fetch_assoc($rw)['cnt'] : 0;

    jsonResponse(200, 'OK', [
        'items'       => $items,
        'total_today' => $total_today,
        'total_week'  => $total_week,
    ]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────
$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;

if (!$company_id) {
    jsonError('ERR_DASH_001', 422, 'company_id wajib diisi');
    exit;
}

if ($method !== 'GET') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
    exit;
}

try {
    $conn = getConn();

    switch ($action) {
        case 'stats':
            getDashboardStats($conn, $company_id);
            break;
        case 'activity':
            $limit = min(15, max(1, (int)($_GET['limit'] ?? 15)));
            getDashboardActivity($conn, $company_id, $limit);
            break;
        case 'today-actions':
            $limit = min(15, max(1, (int)($_GET['limit'] ?? 15)));
            getDashboardTodayActions($conn, $company_id, $limit);
            break;
        default:
            jsonError('ERR_COMMON_002', 404, 'Rute tidak ditemukan');
    }

} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log($e->getMessage());
    Response::internalError();
}
