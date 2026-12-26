<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/policy_log.php';
require_once __DIR__ . '/statements.php';
require_once __DIR__ . '/../helpers/subscription.php';

// ─── CM-001: List all commissions ────────────────────────────────────────────
function getAllCommissions($conn, $company_id, $params) {
    $page    = max(1, (int)($params['page']   ?? 1));
    $limit   = min(100, max(1, (int)($params['limit'] ?? 15)));
    $offset  = ($page - 1) * $limit;

    $where = "cm.company_id = '" . mysqli_real_escape_string($conn, $company_id) . "'";

    if (!empty($params['insurer_id'])) {
        $where .= " AND cm.insurer_id = '" . mysqli_real_escape_string($conn, $params['insurer_id']) . "'";
    }
    if (!empty($params['status']) && in_array($params['status'], ['pending', 'received', 'discrepancy', 'cancelled'], true)) {
        $where .= " AND cm.status = '" . $params['status'] . "'";
    }
    if (!empty($params['commission_type']) && in_array($params['commission_type'], ['direct', 'override'], true)) {
        $where .= " AND cm.commission_type = '" . $params['commission_type'] . "'";
    }
    if (!empty($params['month']) && preg_match('/^\d{4}-\d{2}$/', $params['month'])) {
        $where .= " AND DATE_FORMAT(p.coverage_start, '%Y-%m') = '" . $params['month'] . "'";
    }
    if (!empty($params['product_type'])) {
        $where .= " AND p.product_type = '" . mysqli_real_escape_string($conn, $params['product_type']) . "'";
    }
    // [NEW v1.8.0] Only commissions not yet matched to an insurer statement.
    if (!empty($params['unmatched'])) {
        $where .= " AND NOT EXISTS (SELECT 1 FROM " . APP_SCHEMA . ".commission_statement_items csi WHERE csi.commission_id = cm.commission_id)";
    }

    $rows = mysqli_query($conn,
        "SELECT
            cm.commission_id, cm.policy_id, cm.insurer_id,
            cm.commission_type, cm.premium_amount, cm.commission_rate,
            cm.expected_amount, cm.commission_tax_rate, cm.commission_tax_amount,
            cm.net_expected_amount, cm.received_amount, cm.status,
            cm.expected_date, cm.received_date, cm.reference_number,
            cm.discrepancy_notes, cm.marked_by, cm.marked_at,
            cm.created_at, cm.updated_at,
            p.policy_number, p.product_type, p.coverage_start, p.coverage_end,
            c.display_name AS customer_name,
            i.name         AS insurer_name,
            i.short_name   AS insurer_short_name
        FROM "  . APP_SCHEMA . ".commissions cm
        LEFT JOIN " . APP_SCHEMA . ".policies  p ON p.policy_id   = cm.policy_id
        LEFT JOIN " . APP_SCHEMA . ".customers c ON c.customer_id = p.customer_id
        LEFT JOIN " . APP_SCHEMA . ".insurers  i ON i.insurer_id  = cm.insurer_id
        WHERE $where
        ORDER BY cm.created_at DESC
        LIMIT $limit OFFSET $offset"
    );

    $count = mysqli_query($conn,
        "SELECT COUNT(*) AS total
         FROM " . APP_SCHEMA . ".commissions cm
         LEFT JOIN " . APP_SCHEMA . ".policies p ON p.policy_id = cm.policy_id
         WHERE $where"
    );

    $total = $count ? (int)mysqli_fetch_assoc($count)['total'] : 0;

    jsonResponse(200, 'Commissions found', [
        'data'       => $rows ? mysqli_fetch_all($rows, MYSQLI_ASSOC) : [],
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => $limit > 0 ? (int)ceil($total / $limit) : 0,
        ],
    ]);
}

// ─── CM-002: Summary stats ────────────────────────────────────────────────────
function getCommissionSummary($conn, $company_id, $params) {
    $where = "cm.company_id = '" . mysqli_real_escape_string($conn, $company_id) . "'";

    if (!empty($params['insurer_id'])) {
        $where .= " AND cm.insurer_id = '" . mysqli_real_escape_string($conn, $params['insurer_id']) . "'";
    }
    if (!empty($params['month']) && preg_match('/^\d{4}-\d{2}$/', $params['month'])) {
        $where .= " AND DATE_FORMAT(p.coverage_start, '%Y-%m') = '" . $params['month'] . "'";
    }
    if (!empty($params['product_type'])) {
        $where .= " AND p.product_type = '" . mysqli_real_escape_string($conn, $params['product_type']) . "'";
    }

    $result = mysqli_query($conn,
        "SELECT
            COUNT(*)                                                          AS total_count,
            COALESCE(SUM(cm.expected_amount), 0)                              AS total_expected,
            SUM(CASE WHEN cm.status = 'pending'     THEN 1    ELSE 0 END)    AS pending_count,
            COALESCE(SUM(CASE WHEN cm.status = 'pending'     THEN cm.expected_amount  ELSE 0 END), 0) AS pending_amount,
            SUM(CASE WHEN cm.status = 'received'    THEN 1    ELSE 0 END)    AS received_count,
            COALESCE(SUM(CASE WHEN cm.status = 'received'    THEN cm.received_amount  ELSE 0 END), 0) AS received_amount,
            SUM(CASE WHEN cm.status = 'discrepancy' THEN 1    ELSE 0 END)    AS discrepancy_count,
            COALESCE(SUM(CASE WHEN cm.status = 'discrepancy' THEN cm.expected_amount  ELSE 0 END), 0) AS discrepancy_expected,
            COALESCE(SUM(CASE WHEN cm.status = 'discrepancy' THEN cm.received_amount  ELSE 0 END), 0) AS discrepancy_received
        FROM " . APP_SCHEMA . ".commissions cm
        LEFT JOIN " . APP_SCHEMA . ".policies p ON p.policy_id = cm.policy_id
        WHERE $where"
    );

    if (!$result) {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }

    $r = mysqli_fetch_assoc($result);

    jsonResponse(200, 'Commission summary retrieved', [
        'total_count'    => (int)$r['total_count'],
        'total_expected' => (int)$r['total_expected'],
        'pending' => [
            'count'  => (int)$r['pending_count'],
            'amount' => (int)$r['pending_amount'],
        ],
        'received' => [
            'count'  => (int)$r['received_count'],
            'amount' => (int)$r['received_amount'],
        ],
        'discrepancy' => [
            'count'    => (int)$r['discrepancy_count'],
            'expected' => (int)$r['discrepancy_expected'],
            'received' => (int)$r['discrepancy_received'],
        ],
    ]);
}

// ─── CM-003: Get single commission ───────────────────────────────────────────
function getCommissionDetail($conn, $commission_id, $company_id) {
    $cid = mysqli_real_escape_string($conn, $commission_id);
    $cmp = mysqli_real_escape_string($conn, $company_id);

    $result = mysqli_query($conn,
        "SELECT
            cm.commission_id, cm.policy_id, cm.insurer_id,
            cm.commission_type, cm.premium_amount, cm.commission_rate,
            cm.expected_amount, cm.commission_tax_rate, cm.commission_tax_amount,
            cm.net_expected_amount, cm.received_amount, cm.status,
            cm.expected_date, cm.received_date, cm.reference_number,
            cm.discrepancy_notes, cm.marked_by, cm.marked_at,
            cm.created_at, cm.updated_at,
            p.policy_number, p.product_type, p.coverage_start, p.coverage_end,
            c.display_name AS customer_name,
            i.name         AS insurer_name,
            i.short_name   AS insurer_short_name
        FROM " . APP_SCHEMA . ".commissions cm
        LEFT JOIN " . APP_SCHEMA . ".policies  p ON p.policy_id   = cm.policy_id
        LEFT JOIN " . APP_SCHEMA . ".customers c ON c.customer_id = p.customer_id
        LEFT JOIN " . APP_SCHEMA . ".insurers  i ON i.insurer_id  = cm.insurer_id
        WHERE cm.commission_id = '$cid' AND cm.company_id = '$cmp'
        LIMIT 1"
    );

    if (!$result || mysqli_num_rows($result) === 0) {
        jsonError('ERR_COMM_014', 404, 'Komisi tidak ditemukan');
    }

    jsonResponse(200, 'Commission found', mysqli_fetch_assoc($result));
}

// ─── CM-004: Mark commission as received ─────────────────────────────────────
function markCommissionReceived($conn, $commission_id, $company_id, $input, $username) {
    $cid = mysqli_real_escape_string($conn, $commission_id);
    $cmp = mysqli_real_escape_string($conn, $company_id);

    // Input checks run before any lock is taken.
    if (!isset($input['received_amount']) || $input['received_amount'] === '' || !is_numeric($input['received_amount'])) {
        jsonError('ERR_COMM_015', 422, 'received_amount wajib diisi dan harus angka');
    }
    $received_amount = (int)$input['received_amount'];
    if ($received_amount < 0) {
        jsonError('ERR_COMM_016', 422, 'received_amount harus bilangan bulat tidak negatif');
    }

    // AM-15: received_date was spliced unchecked. Strict mode turned a bad date into a 500, non-strict stored 0000-00-00.
    $received_date = date('Y-m-d');
    if (!empty($input['received_date'])) {
        $rd = is_string($input['received_date']) ? trim($input['received_date']) : '';
        $d  = DateTime::createFromFormat('!Y-m-d', $rd);
        if (!$d || $d->format('Y-m-d') !== $rd) {
            jsonError('ERR_COMM_017', 422, 'received_date harus tanggal valid berformat YYYY-MM-DD');
        }
        $received_date = $rd;
    }

    $reference_number  = !empty($input['reference_number']) ? trim((string)$input['reference_number']) : null;
    $discrepancy_notes = !empty($input['discrepancy_notes']) ? trim((string)$input['discrepancy_notes']) : null;
    // AM-15: an already-received commission is only overwritten on an explicit override. The old amount is kept in the log.
    $override = !empty($input['override']) && filter_var($input['override'], FILTER_VALIDATE_BOOLEAN);

    mysqli_begin_transaction($conn);

    // AM-15: lock the commission row and read its statement link in the same transaction.
    // matchCommissionsToStatement locks the same row, so the two paths can no longer interleave.
    $check = mysqli_query($conn,
        "SELECT cm.commission_id, cm.policy_id, cm.expected_amount, cm.net_expected_amount, cm.received_amount,
                cm.status, it.statement_id AS matched_to
         FROM " . APP_SCHEMA . ".commissions cm
         LEFT JOIN " . APP_SCHEMA . ".commission_statement_items it ON it.commission_id = cm.commission_id
         WHERE cm.commission_id = '$cid' AND cm.company_id = '$cmp'
         LIMIT 1 FOR UPDATE"
    );

    if (!$check || mysqli_num_rows($check) === 0) {
        mysqli_rollback($conn);
        jsonError('ERR_COMM_014', 404, 'Komisi tidak ditemukan');
    }

    $current = mysqli_fetch_assoc($check);

    if ($current['status'] === 'cancelled') {
        mysqli_rollback($conn);
        jsonError('ERR_COMM_018', 400, 'Komisi yang sudah dibatalkan tidak bisa ditandai diterima');
    }

    if ($current['matched_to'] !== null) {
        mysqli_rollback($conn);
        jsonError('ERR_COMM_019', 400, 'Komisi ini sudah dicocokkan dengan statement insurer; lepas pencocokan dari statement terlebih dahulu');
    }

    if ($current['status'] === 'received' && !$override) {
        mysqli_rollback($conn);
        jsonError('ERR_COMMON_008', 409, 'Komisi sudah ditandai diterima (Rp ' . number_format((int)$current['received_amount'], 0, ',', '.')
            . '). Kirim override=true untuk mengubahnya.');
        return;
    }

    $old_received = $current['received_amount'] !== null ? (int)$current['received_amount'] : null;
    $expected_amount = (int)$current['expected_amount'];
    // AM-22: insurers may pay gross (the expected_amount) or net of PPh (net_expected_amount). Both count as received,
    // so neither a gross nor a net payment is flagged as a discrepancy. Only the amount outside both is a discrepancy.
    $net_expected = $current['net_expected_amount'] !== null ? (int)$current['net_expected_amount'] : null;
    $matches_gross = abs($received_amount - $expected_amount) <= 1;
    $matches_net   = $net_expected !== null && abs($received_amount - $net_expected) <= 1;
    $new_status    = ($matches_gross || $matches_net) ? 'received' : 'discrepancy';
    $now           = date('Y-m-d H:i:s');
    $uname         = mysqli_real_escape_string($conn, $username);

    $esc = function ($v) use ($conn) { return $v === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, $v) . "'"; };

    $ok = mysqli_query($conn,
        "UPDATE " . APP_SCHEMA . ".commissions
         SET received_amount   = $received_amount,
             received_date     = " . $esc($received_date) . ",
             reference_number  = " . $esc($reference_number) . ",
             discrepancy_notes = " . $esc($discrepancy_notes) . ",
             status            = '$new_status',
             marked_by         = '$uname',
             marked_at         = '$now',
             updated_at        = '$now'
         WHERE commission_id = '$cid' AND company_id = '$cmp'"
    );

    if (!$ok) {
        mysqli_rollback($conn);
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }

    $policy_id  = $current['policy_id'];
    $event_type = $new_status === 'received' ? 'commission_marked_received' : 'commission_discrepancy';
    $diff       = $received_amount - $expected_amount;

    if ($new_status === 'received') {
        $desc = "Komisi diterima: Rp " . number_format($received_amount, 0, ',', '.');
    } else {
        $sign = $diff > 0 ? '+' : '';
        $desc = "Selisih komisi: ekspektasi Rp " . number_format($expected_amount, 0, ',', '.') .
                ", diterima Rp " . number_format($received_amount, 0, ',', '.') .
                " (selisih {$sign}" . number_format($diff, 0, ',', '.') . ")";
    }
    if ($old_received !== null && $current['status'] === 'received') {
        $desc .= ". Nilai sebelumnya Rp " . number_format($old_received, 0, ',', '.') . " (override)";
    }

    insertPolicyLog($conn, $policy_id, $company_id, $event_type, $desc, $username,
        null, null, 'commissions', $commission_id,
        ['expected_amount' => $expected_amount, 'received_amount' => $received_amount, 'status' => $new_status,
         'previous_received_amount' => $old_received, 'previous_status' => $current['status']]);

    mysqli_commit($conn);

    jsonResponse(200, 'Commission marked as ' . $new_status, [
        'commission_id'   => $commission_id,
        'status'          => $new_status,
        'expected_amount' => $expected_amount,
        'received_amount' => $received_amount,
        'difference'      => $diff,
    ]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

// Wrap the entire dispatch in try/catch so an uncaught exception or DB
// connection failure returns a JSON 500 instead of an HTML error page,
// matching every other module's convention.
try {
    $authUser   = requireAuth();
    $method     = $_SERVER['REQUEST_METHOD'];
    $company_id = $authUser['company_id'] ?? null;
    $username   = authUserId($authUser);

    if (!$company_id) {
        jsonError('ERR_COMM_020', 422, 'company_id wajib diisi');
        exit;
    }

    // URL shape: /api/v1/commissions[/{commission_id}[/mark-received]]
    // $action     = $parts[3]  →  '' | 'summary' | commission_id
    // $sub_action = $parts[4]  →  '' | 'mark-received'
    $sub_action    = $parts[4] ?? '';
    $commission_id = (!empty($action) && !in_array($action, ['summary', 'statements'], true)) ? $action : null;

    if ($action === 'statements') {
        requirePlanFeature($conn, $company_id, 'commission_statements');
        // /commissions/statements[/{id}[/match | /items/{commission_id}]]
        $statement_id = $parts[4] ?? '';
        $stmt_sub     = $parts[5] ?? '';
        if ($statement_id === '') {
            if ($method === 'GET')       listStatements($conn, $company_id, $_GET);
            elseif ($method === 'POST')  createStatement($conn, $company_id, input(), $username);
            else                         jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        } elseif ($stmt_sub === 'match') {
            if ($method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
            matchStatement($conn, $statement_id, $company_id, input(), $username);
        } elseif ($stmt_sub === 'items' && !empty($parts[6])) {
            if ($method !== 'DELETE') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
            unmatchStatementItem($conn, $statement_id, $parts[6], $company_id, $username);
        } elseif ($stmt_sub === '') {
            if ($method === 'GET')         getStatementDetail($conn, $statement_id, $company_id);
            elseif ($method === 'DELETE')  deleteStatement($conn, $statement_id, $company_id, $username);
            else                           jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        } else {
            jsonError('ERR_COMMON_002', 404, 'Rute tidak ditemukan');
        }

    } elseif ($action === 'summary') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        getCommissionSummary($conn, $company_id, $_GET);

    } elseif ($commission_id && $sub_action === 'mark-received') {
        if ($method !== 'PATCH') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        $input = input();
        markCommissionReceived($conn, $commission_id, $company_id, $input, $username);

    } elseif ($commission_id) {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        getCommissionDetail($conn, $commission_id, $company_id);

    } else {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        getAllCommissions($conn, $company_id, $_GET);
    }
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log('commissions dispatch exception: ' . $e->getMessage());
    Response::internalError();
}
