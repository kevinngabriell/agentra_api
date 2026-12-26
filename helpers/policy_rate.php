<?php

// Commission and tax rate of a new policy. Shared by the manual form (POST /policies) and the import (AM-21).

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/product_types.php';

/**
 * Looks up commission rate and tax rate.
 *   1. [v2.1.0] the insurer's default rate for the product's line (Settings → Asuransi → Produk);
 *   2. master_products by product_code (= product_type);
 *   3. master_products by policy number prefix (policy_prefixes).
 * Returns ['rate' => float, 'tax_rate' => float, 'product_name' => string] or null if no rule matches.
 */
function resolveCommissionRateFromDB($conn, $company_id, $product_type, $policy_number, $insurer_id = null): ?array {
    $company_id = (string)$company_id;
    $code       = strtolower(trim((string)$product_type));
    $shape      = fn(array $r, string $rate, string $name) => ['rate' => (float)$r[$rate], 'tax_rate' => (float)($r['default_tax_rate'] ?? 0), 'product_name' => $name];

    if ($insurer_id) {
        $line = productTypeOf($conn, $company_id, (string)$product_type);
        if ($line !== null) {
            $ins = dbOne($conn, "SELECT r.rate_percent, mp.default_tax_rate, mp.product_name
                FROM {app}.insurer_commission_rates r
                JOIN {app}.insurers i ON i.insurer_id = r.insurer_id AND i.company_id = ?
                LEFT JOIN {app}.master_products mp ON mp.company_id = i.company_id AND mp.product_code = ?
                WHERE r.insurer_id = ? AND r.product_type = ? AND r.is_active = 1 LIMIT 1",
                [$company_id, $code, (string)$insurer_id, $line]);
            if ($ins) return $shape($ins, 'rate_percent', $ins['product_name'] ?? $line);
        }
    }

    $row = dbOne($conn, "SELECT commission_rate, default_tax_rate, product_name FROM {app}.master_products
        WHERE company_id = ? AND product_code = ? AND is_active = 1 LIMIT 1", [$company_id, $code]);
    if ($row) return $shape($row, 'commission_rate', (string)$row['product_name']);

    $prefix = substr(preg_replace('/\s+/', '', (string)$policy_number), 0, 2);
    $row = dbOne($conn, "SELECT commission_rate, default_tax_rate, product_name FROM {app}.master_products
        WHERE company_id = ? AND is_active = 1 AND FIND_IN_SET(?, REPLACE(policy_prefixes, ' ', '')) > 0 LIMIT 1", [$company_id, $prefix]);
    return $row ? $shape($row, 'commission_rate', (string)$row['product_name']) : null;
}
