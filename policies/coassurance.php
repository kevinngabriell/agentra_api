<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// [NEW v1.1] Co-assurance endpoints.
// Routes (all scoped under /api/v1/policies/{policy_id}/coassurance):
//   GET    /coassurance                          — list participants
//   POST   /coassurance                          — add a participant
//   PUT    /coassurance/{coassurance_id}         — update a participant
//   DELETE /coassurance/{coassurance_id}         — remove a participant
//
// $policy_id and $conn are already available from the parent policies/index.php scope.

require_once __DIR__ . '/../helpers/audit.php';

$coassurance_id = $parts[5] ?? '';

// ── Helpers ───────────────────────────────────────────────────────────────────

function verifyPolicyForCoassurance($conn, $policy_id, $company_id) {
    $pid = mysqli_real_escape_string($conn, $policy_id);
    $cid = mysqli_real_escape_string($conn, $company_id);
    $res = mysqli_query($conn,
        "SELECT policy_id FROM " . APP_SCHEMA . ".policies
         WHERE policy_id = '$pid' AND company_id = '$cid' LIMIT 1"
    );
    return $res && mysqli_num_rows($res) > 0;
}

// ── LIST ─────────────────────────────────────────────────────────────────────

function listCoassurance($conn, $policy_id, $company_id) {
    if (!verifyPolicyForCoassurance($conn, $policy_id, $company_id)) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    $pid = mysqli_real_escape_string($conn, $policy_id);

    $res = mysqli_query($conn,
        "SELECT ca.coassurance_id, ca.policy_id, ca.co_insurer_id, ca.co_insurer_name,
                ca.is_leader, ca.share_percent, ca.sum_insured_share, ca.premium_share,
                ca.commission_rate, ca.commission_amount, ca.notes,
                ca.created_by, ca.created_at, ca.updated_by, ca.updated_at,
                i.short_name AS co_insurer_short_name
         FROM " . APP_SCHEMA . ".policy_coassurance ca
         LEFT JOIN " . APP_SCHEMA . ".insurers i ON i.insurer_id = ca.co_insurer_id
         WHERE ca.policy_id = '$pid'
         ORDER BY ca.is_leader DESC, ca.share_percent DESC"
    );

    $data = $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
    jsonResponse(200, 'Peserta koasuransi ditemukan', ['data' => $data]);
}

// ── ADD ───────────────────────────────────────────────────────────────────────

/**
 * AM-17: rejects a panel whose total share goes over 100% or that has more than one leader.
 * Runs inside the transaction after the policy row is locked, so two edits cannot both pass.
 */
function coassurancePanelCheck($conn, string $pid, string $exclude_id, float $share, bool $is_leader): void {
    $others = dbAll($conn, "SELECT is_leader, share_percent FROM {app}.policy_coassurance WHERE policy_id = ? AND coassurance_id <> ?", [$pid, $exclude_id]);
    $total  = array_sum(array_map(fn($r) => (float)$r['share_percent'], $others)) + $share;
    if ($total > 100.0001) {
        throw ApiException::from('ERR_V21_026', ['total' => rtrim(rtrim(number_format($total, 2, '.', ''), '0'), '.')]);
    }
    $leaders = count(array_filter($others, fn($r) => (int)$r['is_leader'] === 1)) + ($is_leader ? 1 : 0);
    if ($leaders > 1) throw ApiException::from('ERR_V21_027');
}

/** AM-17: a money or count field that must not be negative. Null when absent or empty. */
function coassuranceNonNeg(array $in, string $field): ?int {
    if (!array_key_exists($field, $in) || $in[$field] === null || $in[$field] === '') return null;
    if (!is_numeric($in[$field]) || (float)$in[$field] < 0) throw ApiException::from('ERR_V21_028', ['field' => $field]);
    return (int)$in[$field];
}

/** Commission rate in percent, 0 to 100. */
function coassuranceRate($v): float {
    $r = round((float)$v, 2);
    if (!is_numeric($v) || $r < 0 || $r > 100) throw ApiException::from('ERR_V21_001', ['field' => 'commission_rate']);
    return $r;
}

function coassuranceCoInsurerOk($conn, string $company_id, string $insurer_id): void {
    $ok = dbValue($conn, "SELECT 1 FROM {app}.insurers WHERE insurer_id = ? AND company_id = ? LIMIT 1", [$insurer_id, $company_id]);
    if (!$ok) throw ApiException::from('ERR_POLICY_020');
}

function addCoassurance($conn, $policy_id, $company_id, $input, $username) {
    assertPolicyEditable($conn, $company_id, $policy_id);
    if (!verifyPolicyForCoassurance($conn, $policy_id, $company_id)) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    if (empty($input['co_insurer_name']) || trim($input['co_insurer_name']) === '') {
        jsonError('ERR_POLICY_032', 422, 'co_insurer_name wajib diisi');
    }
    if (!isset($input['share_percent']) || $input['share_percent'] === '') {
        jsonError('ERR_POLICY_033', 422, 'share_percent wajib diisi');
    }

    $share = (float)$input['share_percent'];
    if ($share <= 0 || $share > 100) {
        jsonError('ERR_POLICY_034', 422, 'share_percent harus antara 0,01 dan 100');
    }

    $co_insurer_name   = trim((string)$input['co_insurer_name']);
    $co_insurer_id     = !empty($input['co_insurer_id']) ? (string)$input['co_insurer_id'] : null;
    $is_leader         = !empty($input['is_leader']) ? 1 : 0;
    $sum_insured_share = coassuranceNonNeg($input, 'sum_insured_share') ?? 0;   // AM-17: negatives rejected
    $premium_share     = coassuranceNonNeg($input, 'premium_share') ?? 0;
    $commission_rate   = coassuranceRate($input['commission_rate'] ?? 0);
    $commission_amount = (int)round($premium_share * $commission_rate / 100);
    $notes             = !empty($input['notes']) ? trim((string)$input['notes']) : null;
    $coassurance_id    = 'ca_' . bin2hex(random_bytes(10)); // AC-39
    $now               = date('Y-m-d H:i:s');

    // Validate co_insurer_id belongs to this company if provided.
    if ($co_insurer_id !== null) coassuranceCoInsurerOk($conn, $company_id, $co_insurer_id);

    dbTransaction($conn, function () use ($conn, $policy_id, $company_id, $username, $coassurance_id, $co_insurer_id, $co_insurer_name, $is_leader,
        $share, $sum_insured_share, $premium_share, $commission_rate, $commission_amount, $notes, $now) {
        // AM-17: the policy row is the lock for its panel. Read it first, then check and write in one transaction.
        $lock = dbValue($conn, "SELECT policy_id FROM {app}.policies WHERE policy_id = ? AND company_id = ? FOR UPDATE", [$policy_id, $company_id]);
        if (!$lock) throw ApiException::from('ERR_POLICY_001');
        coassurancePanelCheck($conn, $policy_id, '', $share, (bool)$is_leader);

        dbInsert($conn, 'policy_coassurance', [
            'coassurance_id' => $coassurance_id, 'policy_id' => $policy_id, 'co_insurer_id' => $co_insurer_id,
            'co_insurer_name' => $co_insurer_name, 'is_leader' => $is_leader, 'share_percent' => $share,
            'sum_insured_share' => $sum_insured_share, 'premium_share' => $premium_share,
            'commission_rate' => $commission_rate, 'commission_amount' => $commission_amount,
            'notes' => $notes, 'created_by' => $username, 'created_at' => $now,
        ]);
        // Mark the policy as co-assurance so FE can show the co-assurance badge.
        dbExec($conn, "UPDATE {app}.policies SET is_coassurance = 1, updated_by = ?, updated_at = ? WHERE policy_id = ?", [$username, $now, $policy_id]);
        insertPolicyLog($conn, $policy_id, $company_id, 'policy_updated',
            "Koasuransi ditambahkan: $co_insurer_name (" . rtrim(rtrim(number_format($share, 2, '.', ''), '0'), '.') . "%)" . ($is_leader ? ', leader' : ''),
            $username, null, null, 'policy_coassurance', $coassurance_id,
            ['share_percent' => $share, 'premium_share' => $premium_share, 'is_leader' => (bool)$is_leader]);
        insertAuditLog($conn, (string)$company_id, 'policy_coassurance', $coassurance_id, 'created', null, [
            'policy_id' => $policy_id, 'co_insurer_name' => $co_insurer_name, 'share_percent' => $share, 'is_leader' => $is_leader,
            'sum_insured_share' => $sum_insured_share, 'premium_share' => $premium_share, 'commission_rate' => $commission_rate,
        ], $username);
    });

    jsonResponse(201, 'Peserta koasuransi ditambahkan', ['coassurance_id' => $coassurance_id]);
}

// ── UPDATE ────────────────────────────────────────────────────────────────────

function updateCoassurance($conn, $policy_id, $coassurance_id, $company_id, $input, $username) {
    assertPolicyEditable($conn, $company_id, $policy_id);
    if (!verifyPolicyForCoassurance($conn, $policy_id, $company_id)) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    $set = [];
    if (isset($input['co_insurer_name'])) {
        $val = trim((string)$input['co_insurer_name']);
        if ($val === '') { jsonError('ERR_POLICY_035', 422, 'co_insurer_name tidak boleh kosong'); return; }
        $set['co_insurer_name'] = $val;
    }
    if (array_key_exists('co_insurer_id', $input)) {
        // IDOR guard: a supplied co_insurer_id must belong to the requesting company (same check as addCoassurance).
        if ($input['co_insurer_id']) {
            coassuranceCoInsurerOk($conn, $company_id, (string)$input['co_insurer_id']);
            $set['co_insurer_id'] = (string)$input['co_insurer_id'];
        } else {
            $set['co_insurer_id'] = null;
        }
    }
    if (isset($input['is_leader'])) {
        // Use filter_var so string "false" is treated as false (PHP truthiness would treat it as true).
        $set['is_leader'] = filter_var($input['is_leader'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }
    if (isset($input['share_percent'])) {
        $share = (float)$input['share_percent'];
        if ($share <= 0 || $share > 100) {
            jsonError('ERR_POLICY_034', 422, 'share_percent harus antara 0,01 dan 100');
        }
        $set['share_percent'] = $share;
    }
    if (isset($input['sum_insured_share'])) {
        $set['sum_insured_share'] = coassuranceNonNeg($input, 'sum_insured_share') ?? 0;
    }
    if (isset($input['notes'])) {
        $val = trim((string)$input['notes']);
        $set['notes'] = $val !== '' ? $val : null;
    }
    $new_premium_share = isset($input['premium_share'])   ? coassuranceNonNeg($input, 'premium_share') : null;
    $new_commission    = isset($input['commission_rate']) ? coassuranceRate($input['commission_rate'])  : null;
    if ($new_premium_share !== null) $set['premium_share']   = $new_premium_share;
    if ($new_commission    !== null) $set['commission_rate'] = $new_commission;

    if (!$set) {
        jsonError('ERR_POLICY_036', 422, 'Tidak ada field yang diubah');
    }

    $now = date('Y-m-d H:i:s');
    dbTransaction($conn, function () use ($conn, $policy_id, $coassurance_id, $company_id, $username, $set, $new_premium_share, $new_commission, $now) {
        // AM-17: lock the policy (the panel's lock), then the participant row, then check the panel as it will look after this edit.
        $lock = dbValue($conn, "SELECT policy_id FROM {app}.policies WHERE policy_id = ? AND company_id = ? FOR UPDATE", [$policy_id, $company_id]);
        if (!$lock) throw ApiException::from('ERR_POLICY_001');
        $current = dbOne($conn, "SELECT * FROM {app}.policy_coassurance WHERE coassurance_id = ? AND policy_id = ? FOR UPDATE", [$coassurance_id, $policy_id]);
        if (!$current) throw ApiException::from('ERR_V21_004');

        $share     = isset($set['share_percent']) ? (float)$set['share_percent'] : (float)$current['share_percent'];
        $is_leader = array_key_exists('is_leader', $set) ? (bool)$set['is_leader'] : (bool)(int)$current['is_leader'];
        coassurancePanelCheck($conn, $policy_id, $coassurance_id, $share, $is_leader);

        $p = $new_premium_share ?? (int)$current['premium_share'];
        $r = $new_commission    ?? (float)$current['commission_rate'];
        $set['commission_amount'] = (int)round($p * $r / 100);
        $set['updated_by'] = $username;
        $set['updated_at'] = $now;
        dbUpdate($conn, 'policy_coassurance', $set, ['coassurance_id' => $coassurance_id, 'policy_id' => $policy_id]);

        $changed = array_values(array_diff(array_keys($set), ['commission_amount', 'updated_by', 'updated_at']));
        insertPolicyLog($conn, $policy_id, $company_id, 'policy_updated',
            'Koasuransi ' . $current['co_insurer_name'] . ' diubah: ' . implode(', ', $changed),
            $username, null, null, 'policy_coassurance', $coassurance_id, ['fields' => $changed]);
        $diff = auditDiff($current, array_merge($current, $set));
        insertAuditLog($conn, (string)$company_id, 'policy_coassurance', $coassurance_id, 'updated', $diff['before'], $diff['after'], $username);
    });

    jsonResponse(200, 'Peserta koasuransi diperbarui');
}

// ── DELETE ────────────────────────────────────────────────────────────────────

function deleteCoassurance($conn, $policy_id, $coassurance_id, $company_id, $username) {
    assertPolicyEditable($conn, $company_id, $policy_id);
    if (!verifyPolicyForCoassurance($conn, $policy_id, $company_id)) {
        jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    }

    $now = date('Y-m-d H:i:s');
    dbTransaction($conn, function () use ($conn, $policy_id, $coassurance_id, $company_id, $username, $now) {
        $lock = dbValue($conn, "SELECT policy_id FROM {app}.policies WHERE policy_id = ? AND company_id = ? FOR UPDATE", [$policy_id, $company_id]);
        if (!$lock) throw ApiException::from('ERR_POLICY_001');
        $current = dbOne($conn, "SELECT * FROM {app}.policy_coassurance WHERE coassurance_id = ? AND policy_id = ? FOR UPDATE", [$coassurance_id, $policy_id]);
        if (!$current) throw ApiException::from('ERR_V21_004');

        dbExec($conn, "DELETE FROM {app}.policy_coassurance WHERE coassurance_id = ? AND policy_id = ?", [$coassurance_id, $policy_id]);

        // Clear the flag if no participants remain.
        if (!dbValue($conn, "SELECT 1 FROM {app}.policy_coassurance WHERE policy_id = ? LIMIT 1", [$policy_id])) {
            dbExec($conn, "UPDATE {app}.policies SET is_coassurance = 0, updated_by = ?, updated_at = ? WHERE policy_id = ?", [$username, $now, $policy_id]);
        }
        // AM-17: removals were not logged before.
        insertPolicyLog($conn, $policy_id, $company_id, 'policy_updated',
            'Koasuransi dihapus: ' . $current['co_insurer_name'] . ' (' . rtrim(rtrim(number_format((float)$current['share_percent'], 2, '.', ''), '0'), '.') . '%)',
            $username, null, null, 'policy_coassurance', $coassurance_id, null);
        insertAuditLog($conn, (string)$company_id, 'policy_coassurance', $coassurance_id, 'deleted', $current, null, $username);
    });

    jsonResponse(200, 'Peserta koasuransi dihapus');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$input = in_array($method, ['POST', 'PUT', 'PATCH'])
    ? (json_decode(file_get_contents('php://input'), true) ?? [])
    : [];

if ($coassurance_id !== '') {
    switch ($method) {
        case 'PUT':
            updateCoassurance($conn, $policy_id, $coassurance_id, $company_id, $input, $username);
            break;
        case 'DELETE':
            deleteCoassurance($conn, $policy_id, $coassurance_id, $company_id, $username);
            break;
        default:
            jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
    }
} else {
    switch ($method) {
        case 'GET':
            listCoassurance($conn, $policy_id, $company_id);
            break;
        case 'POST':
            addCoassurance($conn, $policy_id, $company_id, $input, $username);
            break;
        default:
            jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
    }
}
