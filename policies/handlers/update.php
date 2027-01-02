<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../../helpers/policy_input.php';

/**
 * The stored row an endorsement or correction starts from. 404 when missing; a cancelled policy cannot be
 * changed on either path (AM-26). With coverage items, sum_insured and premium_amount are derived from them,
 * so they are removed from $input (change the items instead).
 */
function policyLoadForChange($conn, string $policy_id, string $company_id, array &$input): array {
    $current = dbOne($conn, "SELECT customer_id, issuing_agent_id, policy_number, premium_amount, customer_premium_amount,
            commission_rate, commission_tax_rate, materai_amount, biaya_polis, diskon,
            object_insured, insured_name, sum_insured, coverage_notes, construction_class,
            risk_address, risk_village, risk_district, risk_city, risk_province, risk_postal_code, risk_latitude, risk_longitude,
            coverage_start, coverage_end, notes, issued_premium_amount, renewal_status
        FROM {app}.policies WHERE policy_id = ? AND company_id = ? LIMIT 1", [$policy_id, $company_id]);
    if ($current === null) jsonError('ERR_POLICY_031', 404, 'Polis tidak ditemukan');
    // Same string form the log's "before" values have always had.
    $current = dbStringRow($current);
    if ($current['renewal_status'] === 'cancelled') throw ApiException::from('ERR_V21_014');

    if ((int)dbValue($conn, "SELECT COUNT(*) FROM {app}.policy_coverages WHERE policy_id = ?", [$policy_id]) > 0) {
        unset($input['sum_insured'], $input['premium_amount']);
    }
    return $current;
}

/** Writes the changed columns of a policy. */
function policyWriteChanges($conn, string $policy_id, string $company_id, array $set, string $username): void {
    dbUpdate($conn, 'policies', $set + ['updated_by' => $username, 'updated_at' => date('Y-m-d H:i:s')],
        ['policy_id' => $policy_id, 'company_id' => $company_id]);
}

// --- UPDATE (PO-005): the endorsement path ---
function updatePolicy($conn, string $policy_id, array $input, string $username, string $company_id): void {
    $current = policyLoadForChange($conn, $policy_id, $company_id, $input);

    // [FF-01] Item changes drafted in the dialog, saved together with the rest of this change.
    $ops = coverageOpsParse($conn, $company_id, $policy_id, $input);
    if ($ops) unset($input['sum_insured'], $input['premium_amount']); // derived from the items

    // The insurer's endorsement number and effective date go in the log.
    $change = policyChangeParse($input);
    $change['kind'] = 'endorsement';
    // [v2.1.0] The premium difference is billed through its own debit / credit note (helpers/endorsements.php).
    $billing = endBillingParse($input);
    $contract_before = ['sum_insured' => (int)$current['sum_insured'], 'premium' => (int)$current['premium_amount']];

    $set = [];
    // [NEW v1.7.0] Sub-agent: '' / null clears it (main agent). The pending commission is re-snapshotted after the update.
    $agent_changed = false;
    if (array_key_exists('issuing_agent_id', $input)) {
        $agent = requireActiveSubAgentId($conn, $company_id, $input['issuing_agent_id']);
        if ($agent !== ($current['issuing_agent_id'] ?: null)) {
            $agent_changed = true;
            $set['issuing_agent_id'] = $agent;
        }
        $input['issuing_agent_id'] = $agent;
    }
    $set += policyParseChanges($conn, $policy_id, $company_id, $input, $current);
    if (!$set && !$ops) jsonError('ERR_POLICY_036', 422, 'Tidak ada field yang diubah');

    // AM-08: the policy row, its log, the commission and the ledger note commit together or not at all.
    $ledger = dbTransaction($conn, function () use ($conn, $policy_id, $company_id, $input, $username, $set, $current, $change, $billing, $contract_before, $agent_changed, $ops) {
        policyWriteChanges($conn, $policy_id, $company_id, $set, $username);

        // Endorsement when financial or date fields change.
        $is_endorsement = $ops || array_intersect([...POLICY_MONEY_FIELDS, 'coverage_start', 'coverage_end'], array_keys($input));
        [$labels, $before, $after] = policyChangedFields(array_diff_key($input, ['customer_id' => 1]), $current, $agent_changed ? ['issuing_agent_id'] : []);
        $items = $ops ? coverageOpsSummary($ops) : null;
        if ($items) $labels[] = $items['text'];
        $desc = ($is_endorsement ? 'Endorsemen' : 'Polis diperbarui') . ($labels ? ': ' . implode(', ', $labels) : '');

        $meta = ['before' => $before, 'after' => $after];
        if ($items) $meta['coverage_ops'] = $items['detail'];
        if ($is_endorsement) {
            $meta['kind'] = 'endorsement';
            foreach (['endorsement_number', 'effective_date'] as $k) {
                if ($change[$k] !== null) $meta[$k] = $change[$k];
            }
        }
        insertPolicyLog($conn, $policy_id, $company_id, $is_endorsement ? 'endorsement' : 'policy_updated', $desc, $username,
            null, null, null, null, $meta);

        if ($agent_changed) reassignCommissionSubAgent($conn, $company_id, $policy_id, $input['issuing_agent_id']);

        // [v2.1.0] The policy's commission record stays on the original debit note. A new rate or tax rate
        // still applies to it; the premium difference earns its commission on the endorsement note below.
        if (isset($set['commission_rate']) || isset($set['commission_tax_rate'])) {
            $issued = (int)($current['issued_premium_amount'] ?? $current['premium_amount']);
            $rate   = (float)($set['commission_rate'] ?? $current['commission_rate']);
            $tax    = (float)($set['commission_tax_rate'] ?? $current['commission_tax_rate']);
            syncCommission($conn, $policy_id, $issued, $rate, (int)round($issued * $rate / 100), $tax);
        }

        if ($ops) {
            coverageOpsApply($conn, $company_id, $policy_id, $ops, $username);
            syncPolicyTotals($conn, $company_id, $policy_id, 'endorsement');
        }

        // One note for the whole change: fields and items together.
        return endFromContractChange($conn, $company_id, $policy_id, $change, $billing, $contract_before,
            policyContractTotals($conn, $company_id, $policy_id), $items['type'] ?? 'sum_insured_change',
            $desc, 'policy_update', $username, 'policies', $policy_id);
    });

    jsonResponse(200, 'Polis berhasil diperbarui', ['endorsement' => $ledger]);
}

// --- DIRECT UPDATE WITHOUT ENDORSEMENT (PO-006): a correction of the agent's own entry ---
function directUpdatePolicy($conn, string $policy_id, array $input, string $username, string $company_id): void {
    $current = policyLoadForChange($conn, $policy_id, $company_id, $input);

    // [FF-01] Item changes drafted in the dialog, saved together with the rest of this correction.
    $ops = coverageOpsParse($conn, $company_id, $policy_id, $input);
    if ($ops) unset($input['sum_insured'], $input['premium_amount']); // derived from the items

    // A reason is required, no endorsement is created.
    $input['change_kind'] = 'correction';
    $change = policyChangeParse($input);

    // Drop values that equal what is stored, so only real changes reach the log and the lock check below.
    foreach (['sum_insured', 'premium_amount', 'materai_amount', 'biaya_polis', 'diskon'] as $f) {
        if (isset($input[$f]) && (int)$input[$f] === (int)$current[$f]) unset($input[$f]);
    }
    foreach (['commission_rate' => 2, 'commission_tax_rate' => 4] as $f => $dp) {
        if (isset($input[$f]) && round((float)$input[$f], $dp) === round((float)$current[$f], $dp)) unset($input[$f]);
    }

    // Wrong nasabah chosen at creation. Only allowed while nothing else depends on the policy.
    $customer = null;
    if (isset($input['customer_id'])) {
        $new = trim((string)$input['customer_id']);
        if ($new === $current['customer_id']) {
            unset($input['customer_id']);
        } else {
            $customer = dbOne($conn, "SELECT customer_id, display_name FROM {app}.customers WHERE customer_id = ? AND company_id = ? LIMIT 1", [$new, $company_id]);
            if ($customer === null) throw ApiException::from('ERR_CHG_006');
        }
    }

    // Money and the customer are locked once the policy is paid, has a claim, or was renewed.
    if ($ops || $customer !== null || array_intersect(POLICY_MONEY_FIELDS, array_keys($input))) {
        policyChangeGuard($conn, $policy_id, $company_id, $change);
    }

    // The correction path does not move the sub-agent.
    unset($input['issuing_agent_id']);
    $set = $customer === null ? [] : ['customer_id' => $customer['customer_id']];
    $set += policyParseChanges($conn, $policy_id, $company_id, $input, $current);
    if (!$set && !$ops) jsonError('ERR_POLICY_036', 422, 'Tidak ada field yang diubah');

    // AM-08: the policy row, its log, the debit-note shift and the commission commit together.
    dbTransaction($conn, function () use ($conn, $policy_id, $company_id, $input, $username, $set, $current, $change, $customer, $ops) {
        policyWriteChanges($conn, $policy_id, $company_id, $set, $username);

        [$labels, $before, $after] = policyChangedFields($input, $current);
        $meta = ['before' => $before, 'after' => $after];
        if ($customer !== null) {
            $old = dbOne($conn, "SELECT display_name FROM {app}.customers WHERE customer_id = ? LIMIT 1", [$current['customer_id']]);
            $meta['customer_from'] = $old['display_name'] ?? $current['customer_id'];
            $meta['customer_to']   = $customer['display_name'];
            // Documents carry the policy's customer; keep them with the policy.
            dbUpdate($conn, 'documents', ['customer_id' => $customer['customer_id']], ['policy_id' => $policy_id, 'company_id' => $company_id]);
        }
        if ($ops) {
            $items = coverageOpsSummary($ops);
            $labels[] = $items['text'];
            $meta['coverage_ops'] = $items['detail'];
        }
        policyChangeLog($conn, $policy_id, $company_id, $change, $labels ? implode(', ', $labels) : 'polis diperbarui', $username, null, null, $meta);

        // [v2.1.0] A correction fixes the original entry: the original debit note moves by the correction's own
        // difference (endorsement notes stay as billed), and the pending commission follows the original note.
        correctionShiftIssued($conn, $company_id, $policy_id, (int)$current['premium_amount'], (int)$current['customer_premium_amount']);
        if (array_intersect_key($set, array_flip(['premium_amount', 'commission_rate', 'materai_amount', 'commission_tax_rate']))) {
            $issued = (int)dbValue($conn, "SELECT issued_premium_amount FROM {app}.policies WHERE policy_id = ?", [$policy_id]);
            $rate   = (float)($set['commission_rate'] ?? $current['commission_rate']);
            $tax    = (float)($set['commission_tax_rate'] ?? $current['commission_tax_rate']);
            syncCommission($conn, $policy_id, $issued, $rate, (int)round($issued * $rate / 100), $tax);
        }
        // After the field changes: syncPolicyTotals moves the original note by the items' own difference.
        if ($ops) {
            coverageOpsApply($conn, $company_id, $policy_id, $ops, $username);
            syncPolicyTotals($conn, $company_id, $policy_id, 'correction');
        }
    });

    jsonResponse(200, 'Polis berhasil diperbarui');
}
