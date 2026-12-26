<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// [NEW v1.8.0] Commission reconciliation per insurer statement.
//   GET    /commissions/statements                          list (filters: insurer_id, month, page, limit)
//   POST   /commissions/statements                          record a statement (optional `items` to match at once)
//   GET    /commissions/statements/{id}                     statement + matched commissions
//   POST   /commissions/statements/{id}/match               match commissions: items[{commission_id, allocated_amount?}]
//   DELETE /commissions/statements/{id}/items/{commission_id}   unmatch one commission (back to pending)
//   DELETE /commissions/statements/{id}                     delete the statement, unmatching everything
//
// Matching a commission marks it received with the statement's date and reference, using the same
// received/discrepancy rule as PATCH /commissions/{id}/mark-received (±1 IDR against expected_amount).

require_once __DIR__ . '/../helpers/policy_log.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/audit.php';

function statementSelectSql(): string {
    return "SELECT s.statement_id, s.insurer_id, s.statement_date, s.amount, s.reference_number, s.notes,
            s.created_by, s.created_at,
            i.name AS insurer_name, i.short_name AS insurer_short_name,
            COALESCE(m.matched_count, 0)      AS matched_count,
            COALESCE(m.matched_amount, 0)     AS matched_amount,
            COALESCE(m.expected_amount, 0)    AS matched_expected,
            COALESCE(m.discrepancy_count, 0)  AS discrepancy_count
        FROM {app}.commission_statements s
        LEFT JOIN {app}.insurers i ON i.insurer_id = s.insurer_id
        LEFT JOIN (
            SELECT it.statement_id,
                   COUNT(*)                  AS matched_count,
                   SUM(it.allocated_amount)  AS matched_amount,
                   SUM(cm.expected_amount)   AS expected_amount,
                   SUM(CASE WHEN ABS(it.allocated_amount - cm.expected_amount) > 1 THEN 1 ELSE 0 END) AS discrepancy_count
            FROM {app}.commission_statement_items it
            JOIN {app}.commissions cm ON cm.commission_id = it.commission_id
            GROUP BY it.statement_id
        ) m ON m.statement_id = s.statement_id";
}

function shapeStatement(array $r): array {
    $amount  = (int)$r['amount'];
    $matched = (int)$r['matched_amount'];
    return [
        'statement_id'      => $r['statement_id'],
        'insurer_id'        => $r['insurer_id'],
        'insurer_name'      => $r['insurer_name'],
        'insurer_short_name'=> $r['insurer_short_name'],
        'statement_date'    => $r['statement_date'],
        'amount'            => $amount,
        'reference_number'  => $r['reference_number'],
        'notes'             => $r['notes'],
        'created_by'        => $r['created_by'],
        'created_at'        => $r['created_at'],
        'matched_count'     => (int)$r['matched_count'],
        'matched_amount'    => $matched,
        'matched_expected'  => (int)$r['matched_expected'],
        'unmatched_amount'  => $amount - $matched,
        'discrepancy_count' => (int)$r['discrepancy_count'],
    ];
}

function loadStatement($conn, string $statement_id, string $company_id): ?array {
    $row = dbOne($conn, statementSelectSql() . " WHERE s.statement_id = ? AND s.company_id = ? LIMIT 1", [$statement_id, $company_id]);
    return $row ? shapeStatement(dbStringRow($row)) : null;
}

function listStatements($conn, string $company_id, array $params): void {
    $page   = max(1, (int)($params['page'] ?? 1));
    $limit  = min(100, max(1, (int)($params['limit'] ?? 20)));
    $offset = ($page - 1) * $limit;

    $where = ['s.company_id = ?'];
    $args  = [$company_id];
    if (!empty($params['insurer_id']) && is_string($params['insurer_id'])) {
        $where[] = 's.insurer_id = ?';
        $args[]  = $params['insurer_id'];
    }
    if (is_string($params['month'] ?? null) && preg_match('/^\d{4}-\d{2}$/', $params['month'])) {
        $start   = $params['month'] . '-01';
        $where[] = 's.statement_date >= ? AND s.statement_date < ?';
        array_push($args, $start, date('Y-m-d', strtotime("$start +1 month")));
    }
    $cond = implode(' AND ', $where);

    $rows  = dbAll($conn, statementSelectSql() . " WHERE $cond ORDER BY s.statement_date DESC, s.created_at DESC LIMIT $limit OFFSET $offset", $args);
    $total = (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.commission_statements s WHERE $cond", $args);

    jsonResponse(200, 'Statement ditemukan', [
        'data'       => array_map('shapeStatement', dbStringRows($rows)),
        'pagination' => ['total' => $total, 'page' => $page, 'limit' => $limit, 'total_pages' => (int)ceil($total / $limit)],
    ]);
}

function getStatementDetail($conn, string $statement_id, string $company_id): void {
    $statement = loadStatement($conn, $statement_id, $company_id);
    if (!$statement) { jsonError('ERR_COMM_021', 404, 'Statement tidak ditemukan'); return; }

    $items = [];
    foreach (dbStringRows(dbAll($conn, "SELECT cm.commission_id, cm.policy_id, cm.expected_amount, cm.net_expected_amount, cm.received_amount, cm.status,
                it.allocated_amount, p.policy_number, p.product_type, c.display_name AS customer_name
            FROM {app}.commission_statement_items it
            JOIN {app}.commissions cm ON cm.commission_id = it.commission_id
            LEFT JOIN {app}.policies  p ON p.policy_id   = cm.policy_id
            LEFT JOIN {app}.customers c ON c.customer_id = p.customer_id
            WHERE it.statement_id = ?
            ORDER BY it.created_at, cm.commission_id", [$statement_id])) as $r) {
        $r['expected_amount']  = (int)$r['expected_amount'];
        $r['received_amount']  = (int)$r['received_amount'];
        $r['allocated_amount'] = (int)$r['allocated_amount'];
        $r['difference']       = $r['allocated_amount'] - $r['expected_amount'];
        $items[] = $r;
    }
    jsonResponse(200, 'Statement ditemukan', $statement + ['items' => $items]);
}

/**
 * Matches commissions to a statement inside the caller's transaction.
 * Returns an error string, or null on success. Each item: commission_id, optional allocated_amount
 * (defaults to the commission's expected_amount).
 */
function matchCommissionsToStatement($conn, array $statement, string $company_id, array $items, string $username): ?string {
    $now = date('Y-m-d H:i:s');

    $remainder = (int)$statement['unmatched_amount'];
    $seen = [];

    foreach ($items as $item) {
        $commission_id = is_array($item) ? trim((string)($item['commission_id'] ?? '')) : '';
        if ($commission_id === '') return 'Setiap item harus punya commission_id';
        if (isset($seen[$commission_id])) return "Commission $commission_id is listed twice";
        $seen[$commission_id] = true;

        $cm = dbOne($conn, "SELECT cm.commission_id, cm.policy_id, cm.insurer_id, cm.expected_amount, cm.net_expected_amount, cm.status, it.statement_id AS matched_to
            FROM {app}.commissions cm
            LEFT JOIN {app}.commission_statement_items it ON it.commission_id = cm.commission_id
            WHERE cm.commission_id = ? AND cm.company_id = ? LIMIT 1 FOR UPDATE", [$commission_id, $company_id]);
        if (!$cm)                                        return "Commission $commission_id not found";
        if ($cm['insurer_id'] !== $statement['insurer_id']) return "Commission $commission_id belongs to a different insurer";
        if ($cm['status'] === 'cancelled')               return "Commission $commission_id is cancelled";
        if ($cm['matched_to'] !== null)                  return "Commission $commission_id is already matched to a statement";

        $expected  = (int)$cm['expected_amount'];
        $allocated = $expected;
        if (isset($item['allocated_amount']) && $item['allocated_amount'] !== '') {
            if (!is_numeric($item['allocated_amount']) || (int)$item['allocated_amount'] < 0) {
                return "allocated_amount for $commission_id must be a non-negative integer";
            }
            $allocated = (int)$item['allocated_amount'];
        }

        $remainder -= $allocated;
        if ($remainder < 0) return 'Total komisi yang dicocokkan melebihi jumlah statement';

        // AM-22: same rule as markCommissionReceived: a gross or a net (after PPh) amount both count as received.
        $net    = $cm['net_expected_amount'] !== null ? (int)$cm['net_expected_amount'] : null;
        $status = (abs($allocated - $expected) <= 1 || ($net !== null && abs($allocated - $net) <= 1)) ? 'received' : 'discrepancy';
        $reference = $statement['reference_number'] !== null && $statement['reference_number'] !== '' ? $statement['reference_number'] : null;
        $note      = $status === 'discrepancy' ? 'Selisih pada rekonsiliasi statement ' . ($statement['reference_number'] ?: $statement['statement_id']) : null;

        dbInsert($conn, 'commission_statement_items', [
            'statement_id' => $statement['statement_id'], 'commission_id' => $commission_id, 'allocated_amount' => $allocated, 'created_at' => $now,
        ]);
        dbUpdate($conn, 'commissions', [
            'received_amount' => $allocated, 'received_date' => $statement['statement_date'], 'reference_number' => $reference,
            'discrepancy_notes' => $note, 'status' => $status, 'marked_by' => $username, 'marked_at' => $now, 'updated_at' => $now,
        ], ['commission_id' => $commission_id, 'company_id' => $company_id]);

        $diff = $allocated - $expected;
        insertPolicyLog($conn, $cm['policy_id'], $company_id,
            $status === 'received' ? 'commission_marked_received' : 'commission_discrepancy',
            ($status === 'received' ? 'Komisi diterima' : 'Selisih komisi') . ' via statement: Rp ' . number_format($allocated, 0, ',', '.')
                . ($status === 'discrepancy' ? ' (selisih ' . ($diff > 0 ? '+' : '') . number_format($diff, 0, ',', '.') . ')' : ''),
            $username, null, null, 'commissions', $commission_id,
            ['expected_amount' => $expected, 'received_amount' => $allocated, 'status' => $status, 'statement_id' => $statement['statement_id']]);
    }
    return null;
}

/**
 * Resets commissions (all of a statement's, or one) back to pending and drops the match rows.
 * Runs inside the caller's transaction; a failed query throws so the caller rolls back.
 */
function unmatchStatementCommissions($conn, string $statement_id, string $company_id, ?string $commission_id = null): void {
    $one  = $commission_id !== null ? [$commission_id] : [];
    $now  = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE {app}.commissions cm
        JOIN {app}.commission_statement_items it ON it.commission_id = cm.commission_id
        SET cm.received_amount = 0, cm.received_date = NULL, cm.reference_number = NULL, cm.discrepancy_notes = NULL,
            cm.status = 'pending', cm.marked_by = NULL, cm.marked_at = NULL, cm.updated_at = ?
        WHERE it.statement_id = ? AND cm.company_id = ? AND cm.status <> 'cancelled'" . ($one ? ' AND it.commission_id = ?' : ''),
        [$now, $statement_id, $company_id, ...$one]);
    dbExec($conn, "DELETE FROM {app}.commission_statement_items WHERE statement_id = ?" . ($one ? ' AND commission_id = ?' : ''),
        [$statement_id, ...$one]);
}

function createStatement($conn, string $company_id, array $input, string $username): void {
    $insurer_id = trim((string)($input['insurer_id'] ?? ''));
    $date       = trim((string)($input['statement_date'] ?? ''));
    if ($insurer_id === '') { jsonError('ERR_COMM_022', 422, 'insurer_id wajib diisi'); return; }
    if (!isYmd($date)) { jsonError('ERR_COMM_023', 422, 'statement_date wajib diisi (YYYY-MM-DD)'); return; }
    if (!isset($input['amount']) || !is_numeric($input['amount']) || (int)$input['amount'] <= 0) { jsonError('ERR_COMM_024', 422, 'amount harus bilangan bulat positif'); return; }
    $amount = (int)$input['amount'];
    $items  = $input['items'] ?? [];
    if (!is_array($items)) { jsonError('ERR_COMM_025', 422, 'items harus berupa array'); return; }

    if (!dbOne($conn, "SELECT 1 FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? LIMIT 1", [$insurer_id, $company_id])) {
        jsonError('ERR_COMM_026', 404, 'Insurer tidak ditemukan');
    }

    $ref   = trim((string)($input['reference_number'] ?? ''));
    $notes = trim((string)($input['notes'] ?? ''));
    $statement_id = dbNewId('stm');

    mysqli_begin_transaction($conn);
    try {
        dbInsert($conn, 'commission_statements', [
            'statement_id' => $statement_id, 'company_id' => $company_id, 'insurer_id' => $insurer_id, 'statement_date' => $date,
            'amount' => $amount, 'reference_number' => $ref === '' ? null : $ref, 'notes' => $notes === '' ? null : $notes,
            'created_by' => $username,
        ]);

        if ($items) {
            $statement = loadStatement($conn, $statement_id, $company_id);
            $err = matchCommissionsToStatement($conn, $statement, $company_id, $items, $username);
            if ($err !== null) {
                mysqli_rollback($conn);
                jsonError('ERR_COMMON_001', 422, $err);
            }
        }
        mysqli_commit($conn);
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        RequestLogger::setException($e);
        error_log('createStatement failed: ' . $e->getMessage());
        Response::internalError();
    }

    jsonResponse(201, 'Statement dicatat', loadStatement($conn, $statement_id, $company_id));
}

function matchStatement($conn, string $statement_id, string $company_id, array $input, string $username): void {
    $items = $input['items'] ?? null;
    if (!is_array($items) || !$items) { jsonError('ERR_COMM_027', 422, 'items wajib diisi'); return; }

    mysqli_begin_transaction($conn);
    try {
        // Lock the statement row so concurrent matches can't both pass the remainder check.
        if (!dbOne($conn, "SELECT 1 FROM {app}.commission_statements WHERE statement_id = ? AND company_id = ? FOR UPDATE", [$statement_id, $company_id])) {
            jsonError('ERR_COMM_021', 404, 'Statement tidak ditemukan');
        }

        $statement = loadStatement($conn, $statement_id, $company_id);
        $err = matchCommissionsToStatement($conn, $statement, $company_id, $items, $username);
        if ($err !== null) { mysqli_rollback($conn); jsonError('ERR_COMMON_001', 422, $err); return; }
        mysqli_commit($conn);
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        RequestLogger::setException($e);
        error_log('matchStatement failed: ' . $e->getMessage());
        Response::internalError();
    }
    getStatementDetail($conn, $statement_id, $company_id);
}

function unmatchStatementItem($conn, string $statement_id, string $commission_id, string $company_id, string $username = ''): void {
    if (!loadStatement($conn, $statement_id, $company_id)) { jsonError('ERR_COMM_021', 404, 'Statement tidak ditemukan'); return; }
    if (!dbOne($conn, "SELECT 1 FROM {app}.commission_statement_items WHERE statement_id = ? AND commission_id = ? LIMIT 1", [$statement_id, $commission_id])) {
        jsonError('ERR_COMM_028', 404, 'Komisi ini tidak tercocok dengan statement ini');
    }

    mysqli_begin_transaction($conn);
    try {
        unmatchStatementCommissions($conn, $statement_id, $company_id, $commission_id);
        mysqli_commit($conn);
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        throw $e;
    }
    // AM-31: unmatching returns the commission to pending; that is a money-relevant change and is recorded.
    insertAuditLog($conn, $company_id, 'commission_statement', $statement_id, 'commission_unmatched', null,
        ['commission_id' => $commission_id], $username);
    getStatementDetail($conn, $statement_id, $company_id);
}

function deleteStatement($conn, string $statement_id, string $company_id, string $username = ''): void {
    if (!loadStatement($conn, $statement_id, $company_id)) { jsonError('ERR_COMM_021', 404, 'Statement tidak ditemukan'); return; }
    mysqli_begin_transaction($conn);
    try {
        unmatchStatementCommissions($conn, $statement_id, $company_id);
        dbExec($conn, "DELETE FROM {app}.commission_statements WHERE statement_id = ? AND company_id = ?", [$statement_id, $company_id]);
        mysqli_commit($conn);
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        throw $e;
    }
    insertAuditLog($conn, $company_id, 'commission_statement', $statement_id, 'deleted', null, null, $username);
    jsonResponse(200, 'Statement dihapus', ['statement_id' => $statement_id]);
}
