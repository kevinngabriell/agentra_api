<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

// POST /quotes/{id}/issue — creates the policy an accepted quote leads to, in one transaction with the link
// (AM-28). Required: policy_number. Optional: customer_id (only when the prospect has none), coverage_start,
// coverage_end, and the other policy fields of POST /policies. Insurer, product, premium, fees, items, terms
// and the co-insurance panel come from the quote and cannot be overridden.

require_once __DIR__ . '/../policies/handlers/create.php';

/** Policy fields the caller may add to what the quote already decides. */
const QUOTE_ISSUE_FIELDS = [
    'policy_number', 'coverage_start', 'coverage_end', 'customer_id', 'object_insured', 'insured_name', 'issuing_agent_id',
    'notes', 'coverage_notes', 'commission_rate', 'commission_tax_rate', 'construction_class', 'risk_address', 'risk_village',
    'risk_district', 'risk_city', 'risk_province', 'risk_postal_code', 'risk_latitude', 'risk_longitude', 'diskon',
    'risk_details', 'members', 'covernote_number', 'covernote_date', 'covernote_expiry', 'renewal_lead_days',
];

/**
 * Coverage rows from an itemised quote, or [] when the items cannot reproduce the quoted premium (a premium typed
 * in by hand, or a coverage type policies do not have). The policy then keeps the quoted totals without items.
 */
function quoteIssueCoverages(array $items, array $option): array {
    if (!$items || count($option['item_rates']) !== count($items)) return [];
    $rates = array_column($option['item_rates'], null, 'item_id');
    $rows  = [];
    $sum   = 0;
    foreach ($items as $item) {
        $rate = $rates[$item['item_id']] ?? null;
        if ($rate === null || !in_array($item['coverage_type'], COVERAGE_TYPES, true)) return [];
        $rows[] = ['coverage_type' => $item['coverage_type'], 'coverage_label' => $item['label'], 'sum_insured' => $item['sum_insured'],
            'rate_permille' => $rate['rate_permille'], 'count_in_tsi' => $item['count_in_tsi'] ? 1 : 0];
        $sum += (int)round($item['sum_insured'] * $rate['rate_permille'] / 1000);
    }
    return $sum === (int)$option['premium_amount'] ? $rows : [];
}

/** Co-insurance participants of the accepted panel, written with the new policy. */
function quoteIssuePanel($conn, string $company_id, string $policy_id, array $options, int $sum_insured, int $premium, string $username): void {
    $now = date('Y-m-d H:i:s');
    foreach ($options as $o) {
        $share = (float)$o['share_percent'];
        dbInsert($conn, 'policy_coassurance', [
            'coassurance_id' => dbNewId('ca'), 'policy_id' => $policy_id, 'co_insurer_id' => $o['insurer_id'],
            'co_insurer_name' => (string)$o['insurer_name'], 'is_leader' => $o['is_leader'] ? 1 : 0, 'share_percent' => $share,
            'sum_insured_share' => (int)round($sum_insured * $share / 100), 'premium_share' => (int)round($premium * $share / 100),
            'commission_rate' => 0, 'commission_amount' => 0, 'notes' => null, 'created_by' => $username, 'created_at' => $now,
        ]);
    }
    insertPolicyLog($conn, $policy_id, $company_id, 'policy_updated', 'Panel koasuransi disalin dari penawaran (' . count($options) . ' peserta)', $username);
}

function issueQuotePolicy($conn, string $company_id, string $quote_id, array $input, string $username): void {
    $quote = quoteWithOptions($conn, $quote_id, $company_id);
    if ($quote['status'] !== 'accepted') throw ApiException::from('ERR_QUOTE_014');
    if ($quote['policy_id'] !== null) throw ApiException::from('ERR_QUOTE_015');
    $option = array_column($quote['options'], null, 'option_id')[(string)$quote['accepted_option_id']] ?? null;
    if ($option === null) throw ApiException::from('ERR_QUOTE_013');

    requireScalarFields($input, POLICY_SCALAR_FIELDS);
    $policy = array_intersect_key($input, array_flip(QUOTE_ISSUE_FIELDS));
    if ($quote['customer_id'] !== null && ($policy['customer_id'] ?? $quote['customer_id']) !== $quote['customer_id']) {
        throw ApiException::from('ERR_QUOTE_019');
    }
    $policy += [
        'customer_id' => $quote['customer_id'], 'coverage_start' => $quote['coverage_start'],
        'coverage_end' => $quote['coverage_end'], 'object_insured' => $quote['object_description'],
    ];

    $coverages = quoteIssueCoverages($quote['items'], $option);
    // Terms refer to quote items by position; without coverage rows they apply to the whole policy.
    $terms = array_map(function ($t) use ($coverages) {
        if (!$coverages) $t['coverage_index'] = null;
        return $t;
    }, $option['terms']);

    $policy = [
        'insurer_id'     => $option['insurer_id'],
        'product_type'   => $quote['product_type'],
        'sum_insured'    => $quote['sum_insured'],
        'premium_amount' => $option['premium_amount'],
        'biaya_polis'    => $option['biaya_polis'],
        'materai_amount' => $option['materai_amount'],
        'terms'          => $terms ?: null,
    ] + $policy;
    if ($coverages) $policy['coverages'] = $coverages;
    if ($quote['currency'] && $quote['currency'] !== 'IDR') {
        $policy += ['currency' => $quote['currency'], 'exchange_rate' => $quote['exchange_rate']];
    }

    $panel = [];
    if ($quote['accepted_panel']) {
        $panel = array_values(array_intersect_key(array_column($quote['options'], null, 'option_id'), array_flip($quote['accepted_panel'])));
        $policy['is_coassurance'] = true;
    }

    $policy_id = policyCreate($conn, array_filter($policy, fn($v) => $v !== null), $username, $company_id,
        function (string $policy_id) use ($conn, $company_id, $quote, $policy, $panel, $username) {
            if ($panel) quoteIssuePanel($conn, $company_id, $policy_id, $panel, (int)$policy['sum_insured'], (int)$policy['premium_amount'], $username);
            quoteAttachPolicy($conn, $company_id, $quote, $policy_id, (string)$policy['customer_id'], $username);
        });

    jsonResponse(201, 'Polis diterbitkan dari penawaran', ['policy_id' => $policy_id, 'quote' => quoteWithOptions($conn, $quote_id, $company_id)]);
}
