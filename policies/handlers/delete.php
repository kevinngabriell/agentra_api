<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

// --- DELETE (PO-004) ---
// AM-10: why a policy must not be hard-deleted, or null when it has no financial, claim or settled-commission history.
function policyDeleteBlocker($conn, string $policy_id, ?string $payment_status): ?string {
    if ($payment_status !== null && $payment_status !== 'unpaid') return 'recorded payments';
    $checks = [
        'claims'            => "SELECT 1 FROM {app}.claims WHERE policy_id = ? LIMIT 1",
        'endorsement notes' => "SELECT 1 FROM {app}.policy_endorsements WHERE policy_id = ? LIMIT 1",
        'paid installments' => "SELECT 1 FROM {app}.policy_installments WHERE policy_id = ? AND paid_date IS NOT NULL LIMIT 1",
        'settled commissions' => "SELECT 1 FROM {app}.commissions WHERE policy_id = ? AND status <> 'pending' LIMIT 1",
        'commission statement items' => "SELECT 1 FROM {app}.commission_statement_items si
            JOIN {app}.commissions c ON c.commission_id = si.commission_id WHERE c.policy_id = ? LIMIT 1",
    ];
    foreach ($checks as $label => $sql) {
        if (dbOne($conn, $sql, [$policy_id])) return $label;
    }
    return null;
}

function deletePolicy($conn, string $policy_id, string $company_id): void {
    requirePolicy($conn, $policy_id, $company_id);

    // Documents are an audit trail (and FK-bound to the policy), so a policy
    // that has any — even soft-deleted ones — cannot be hard-deleted.
    if (dbOne($conn, "SELECT 1 FROM {app}.documents WHERE policy_id = ? LIMIT 1", [$policy_id])) {
        jsonError('ERR_POLICY_060', 409, 'Polis yang memiliki dokumen tidak bisa dihapus. Batalkan polis sebagai gantinya.');
    }

    // The cascade and the parent delete are one unit; a refusal inside rolls back with the request.
    try {
        dbTransaction($conn, function () use ($conn, $policy_id, $company_id) {
            // AM-10: lock the policy row while its financial history is checked, so a payment or claim cannot be
            // added between the check and the delete. A policy with money, claims or settled commission is a
            // financial record and is never deleted: cancel it instead.
            $state   = dbOne($conn, "SELECT payment_status FROM {app}.policies WHERE policy_id = ? AND company_id = ? FOR UPDATE", [$policy_id, $company_id]);
            $blocker = policyDeleteBlocker($conn, $policy_id, $state['payment_status'] ?? null);
            if ($blocker !== null) {
                jsonError('ERR_COMMON_008', 409, "Polis tidak bisa dihapus karena masih memiliki $blocker. Batalkan polis sebagai gantinya.");
            }
            // policy_logs stay: they are the audit trail, and nothing references them by foreign key.
            foreach (['follow_up_logs', 'policy_coverages', 'policy_coassurance', 'commissions'] as $table) {
                dbExec($conn, "DELETE FROM {app}.$table WHERE policy_id = ?", [$policy_id]);
            }
            dbExec($conn, "DELETE FROM {app}.policies WHERE policy_id = ? AND company_id = ?", [$policy_id, $company_id]);
        });
    } catch (mysqli_sql_exception $e) {
        RequestLogger::setException($e);
        error_log('deletePolicy failed: ' . $e->getMessage());
        Response::error('ERR_POLICY_024', 'Gagal menghapus polis', 500);
    }
    jsonResponse(200, 'Polis berhasil dihapus');
}
