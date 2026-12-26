<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

// --- UPDATE RENEWAL STATUS (PO-007) ---
function updateRenewalStatus($conn, string $policy_id, string $company_id, array $input, string $username): void {
    $status = is_string($input['renewal_status'] ?? null) ? $input['renewal_status'] : '';
    if (!in_array($status, ['pending', 'renewed', 'lapsed', 'cancelled'], true)) {
        jsonError('ERR_POLICY_062', 422, 'renewal_status wajib diisi dan harus: pending, renewed, lapsed, atau cancelled');
    }

    $policy = dbOne($conn, "SELECT renewal_status FROM {app}.policies WHERE policy_id = ? AND company_id = ? LIMIT 1", [$policy_id, $company_id]);
    if ($policy === null) jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    $old = $policy['renewal_status'] ?? 'pending';

    // AM-03: manual changes only move pending <-> lapsed. 'renewed' is set by renew.php and 'cancelled'
    // by the cancel endpoint, since those flows also write the new policy, ledger and commission records.
    if ($old === $status) jsonResponse(200, 'Status perpanjangan tidak berubah');
    $allowedNext = ['pending' => ['lapsed'], 'lapsed' => ['pending']];
    if (!in_array($status, $allowedNext[$old] ?? [], true)) {
        jsonError('ERR_COMMON_008', 409, "Status perpanjangan tidak bisa berubah dari $old ke $status. Gunakan alur perpanjangan atau pembatalan.");
    }

    // AM-27: policies.renewal_status and renewal_workflows.stage describe the same renewal, so both move in one transaction.
    // "lapsed" means the workflow is 'declined'. Reopening a lapsed renewal goes through the workflow (declined → terms_requested),
    // because that is the only move that leaves 'declined' there. A refusal below rolls back with the request.
    dbTransaction($conn, function () use ($conn, $policy_id, $company_id, $input, $username, $status, $old) {
        $w = rwfEnsure($conn, $company_id, $policy_id, $username);
        if ($status === 'pending' && $w['stage'] === 'declined') {
            jsonError('ERR_POLICY_063', 409, 'Perpanjangan ditolak di alur perpanjangan. Buka kembali dari alur perpanjangan.');
        }
        // The WHERE on the old status makes this an atomic check-and-set: a concurrent change returns 409.
        $changed = dbExec($conn, "UPDATE {app}.policies SET renewal_status = ?, updated_by = ?, updated_at = ?
            WHERE policy_id = ? AND company_id = ? AND COALESCE(renewal_status, 'pending') = ?",
            [$status, $username, date('Y-m-d H:i:s'), $policy_id, $company_id, $old]);
        if ($changed === 0) {
            jsonError('ERR_POLICY_064', 409, 'Status perpanjangan diubah oleh permintaan lain. Muat ulang lalu coba lagi.');
        }
        if ($status === 'lapsed' && $w['stage'] !== 'declined') {
            if ($w['stage'] === 'issued') {
                jsonError('ERR_POLICY_065', 409, 'Perpanjangan sudah diterbitkan. Tidak bisa ditandai lapsed.');
            }
            $lost = in_array($input['lost_reason'] ?? null, RWF_LOST_REASONS, true) ? $input['lost_reason'] : 'no_response';
            dbExec($conn, "UPDATE {app}.renewal_workflows
                SET stage = 'declined', stage_changed_at = NOW(), lost_reason = ?, lost_note = 'Ditandai lapsed dari status polis', updated_by = ?
                WHERE workflow_id = ?", [$lost, $username, $w['workflow_id']]);
            rwfAddEvent($conn, $w['workflow_id'], $w['stage'], 'declined', 'Status polis diubah menjadi lapsed', $username);
        }
    });
    insertPolicyLog($conn, $policy_id, $company_id, 'renewal_status_changed',
        "Status renewal diubah: $old → $status", $username, $old, $status);
    jsonResponse(200, 'Status perpanjangan berhasil diperbarui');
}

// --- ADD FOLLOW-UP (PO-008) ---
function addFollowUp($conn, string $policy_id, string $company_id, array $input, string $username): void {
    requirePolicy($conn, $policy_id, $company_id);

    $date = isset($input['follow_up_date']) ? trim((string)$input['follow_up_date']) : date('Y-m-d');
    if (!isYmd($date)) jsonError('ERR_POLICY_066', 422, 'follow_up_date harus berformat YYYY-MM-DD');

    $statuses = ['not_contacted', 'contacted', 'customer_confirmed', 'customer_declined', 'no_response'];
    $status   = in_array($input['followup_status'] ?? null, $statuses, true) ? $input['followup_status'] : 'not_contacted';
    $channel  = trim((string)($input['channel'] ?? ''));
    $notes    = trim((string)($input['notes'] ?? ''));

    $followup_id = dbNewId('fu'); // AC-39
    dbInsert($conn, 'follow_up_logs', [
        'followup_id' => $followup_id, 'policy_id' => $policy_id, 'followup_status' => $status,
        'channel' => $channel === '' ? null : $channel, 'notes' => $notes === '' ? null : $notes,
        'followup_date' => $date, 'created_by' => $username, 'created_at' => date('Y-m-d H:i:s'),
    ]);
    insertPolicyLog($conn, $policy_id, $company_id, 'followup_logged',
        'Follow-up dicatat' . ($channel !== '' ? " via $channel" : '') . ": $status", $username,
        null, null, 'follow_up_logs', $followup_id);
    jsonResponse(201, 'Tindak lanjut berhasil dicatat', ['followup_id' => $followup_id]);
}

// --- UPDATE PAYMENT STATUS (PO-009, Main Agent only) ---
function updatePaymentStatus($conn, string $policy_id, string $company_id, array $input, string $username): void {
    $status = is_string($input['payment_status'] ?? null) ? $input['payment_status'] : '';
    if (!in_array($status, ['unpaid', 'paid', 'confirmed'], true)) {
        jsonError('ERR_POLICY_067', 422, 'payment_status wajib diisi dan harus: unpaid, paid, atau confirmed');
    }

    $policy = dbOne($conn, "SELECT payment_status FROM {app}.policies WHERE policy_id = ? AND company_id = ? LIMIT 1", [$policy_id, $company_id]);
    if ($policy === null) jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    $old = $policy['payment_status'] ?? 'unpaid';

    // AM-25: one step at a time. Forward: unpaid → paid → confirmed. Back: unpaid, or confirmed → paid, needs a reason.
    if ($old === $status) jsonResponse(200, 'Status pembayaran tidak berubah');
    $allowedNext = ['unpaid' => ['paid'], 'paid' => ['confirmed', 'unpaid'], 'confirmed' => ['paid', 'unpaid']];
    if (!in_array($status, $allowedNext[$old] ?? [], true)) {
        jsonError('ERR_COMMON_008', 409, "Status pembayaran tidak bisa berubah dari $old ke $status");
    }
    $reason   = mb_substr(trim((string)($input['reason'] ?? '')), 0, 300);
    $backward = $status === 'unpaid' || ($old === 'confirmed' && $status === 'paid');
    if ($backward && $reason === '') {
        jsonError('ERR_POLICY_068', 422, 'reason wajib diisi saat membatalkan status pembayaran');
    }

    // AM-25: for instalment policies, paid/unpaid follow the instalment schedule, not a manual flag.
    // "paid" and "confirmed" need every instalment paid (payments.php sets "paid" through the last one); "unpaid" is refused while any instalment is paid.
    $inst = dbOne($conn, "SELECT COALESCE(SUM(paid_date IS NULL), 0) AS open_n, COALESCE(SUM(paid_date IS NOT NULL), 0) AS paid_n
        FROM {app}.policy_installments WHERE policy_id = ?", [$policy_id]);
    if (in_array($status, ['paid', 'confirmed'], true) && (int)$inst['open_n'] > 0) throw ApiException::from('ERR_PAY_011');
    if ($status === 'unpaid' && (int)$inst['paid_n'] > 0) {
        jsonError('ERR_POLICY_069', 409, 'Polis memiliki cicilan yang sudah dibayar. Batalkan pembayaran cicilan terlebih dahulu.');
    }

    // Payment date and transfer reference belong to "paid": unpaid → paid records them, going unpaid clears them,
    // and confirming or correcting back to paid keeps the original date.
    $set = ['payment_status' => $status, 'updated_by' => $username, 'updated_at' => date('Y-m-d H:i:s')];
    if ($status === 'paid' && $old === 'unpaid') {
        $set['payment_date'] = isset($input['payment_date']) && $input['payment_date'] !== '' ? payPastDate($input['payment_date'], 'payment_date') : date('Y-m-d');
        $ref = mb_substr(trim((string)($input['payment_reference'] ?? '')), 0, 100);
        $set['payment_reference'] = $ref === '' ? null : $ref;
    } elseif ($status === 'unpaid') {
        $set['payment_date'] = null;
        $set['payment_reference'] = null;
    }

    // The WHERE on the old status makes this an atomic check-and-set (same pattern as updateRenewalStatus, AM-03).
    if (dbUpdate($conn, 'policies', $set, ['policy_id' => $policy_id, 'company_id' => $company_id, 'payment_status' => $old]) === 0) {
        jsonError('ERR_POLICY_070', 409, 'Status pembayaran diubah oleh permintaan lain. Muat ulang lalu coba lagi.');
    }
    insertPolicyLog($conn, $policy_id, $company_id, 'payment_status_changed',
        "Status pembayaran diubah: $old → $status" . ($backward ? " (alasan: $reason)" : ''), $username, $old, $status);
    jsonResponse(200, 'Status pembayaran berhasil diperbarui');
}
