<?php

require_once __DIR__ . '/sub_agents.php';
require_once __DIR__ . '/db.php';

// [NEW v1.1] tax_rate parameter added (decimal 0–1, e.g. 0.0250 = 2.5% PPh).
// Defaults to 0 so any caller not yet updated won't break.
// A failed query throws, so the caller's transaction rolls back.
function insertCommission(
    $conn, $policy_id, $company_id, $insurer_id,
    $premium_amount, $commission_rate, $commission_amount,
    $issuing_agent_id = null, $tax_rate = 0.0
): bool {
    $commission_id = dbNewId('com');
    $now           = date('Y-m-d H:i:s');
    $commission_type = $issuing_agent_id ? 'override' : 'direct';

    // Cast numerics defensively at the helper boundary — never trust callers.
    // A future caller that passes an untrusted string would otherwise inject SQL.
    $premium_amount    = (int)$premium_amount;
    $commission_rate   = round((float)$commission_rate, 2);
    $commission_amount = (int)$commission_amount;
    $tax_rate          = round((float)$tax_rate, 4);
    $tax_amount        = (int)round($commission_amount * $tax_rate);
    $net_expected      = $commission_amount - $tax_amount;

    // Share passed on to the sub-agent, snapshotted like the rate. NULL columns = main agent's own policy.
    $splitRate = $issuing_agent_id ? resolveSubAgentSplitRate($conn, $company_id, $issuing_agent_id, $insurer_id) : null;
    $subAmount = subAgentCommissionAmount($commission_amount, $splitRate);

    dbInsert($conn, 'commissions', [
        'commission_id' => $commission_id, 'policy_id' => $policy_id, 'company_id' => $company_id, 'insurer_id' => $insurer_id,
        'commission_type' => $commission_type, 'premium_amount' => $premium_amount, 'commission_rate' => $commission_rate,
        'commission_tax_rate' => $tax_rate, 'expected_amount' => $commission_amount, 'commission_tax_amount' => $tax_amount,
        'net_expected_amount' => $net_expected, 'sub_agent_id' => $splitRate === null ? null : $issuing_agent_id,
        'sub_agent_split_rate' => $splitRate === null ? null : number_format($splitRate, 2, '.', ''), 'sub_agent_amount' => $subAmount,
        'received_amount' => 0, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
    ]);
    return true;
}

// [NEW v1.1] tax_rate parameter added; keeps tax breakdown in sync whenever
// premium or commission_rate changes via endorsement or coverage edits.
// Only updates rows still in 'pending' status — never touches received/discrepancy rows.
// Returns true on success, false on failure.
function syncCommission(
    $conn, $policy_id,
    $premium_amount, $commission_rate, $commission_amount, $tax_rate = 0.0
): bool {

    // Cast numerics defensively at the helper boundary.
    $premium_amount    = (int)$premium_amount;
    $commission_rate   = round((float)$commission_rate, 2);
    $commission_amount = (int)$commission_amount;
    $tax_rate          = round((float)$tax_rate, 4);
    $tax_amount        = (int)round($commission_amount * $tax_rate);
    $net_expected      = $commission_amount - $tax_amount;

    dbExec($conn, "UPDATE {app}.commissions
        SET premium_amount = ?, commission_rate = ?, commission_tax_rate = ?, expected_amount = ?, commission_tax_amount = ?,
            net_expected_amount = ?, sub_agent_amount = ROUND(? * COALESCE(sub_agent_split_rate, 0) / 100), updated_at = NOW()
        WHERE policy_id = ? AND status = 'pending'",
        [$premium_amount, $commission_rate, $tax_rate, $commission_amount, $tax_amount, $net_expected, $commission_amount, $policy_id]);
    return true;
}
