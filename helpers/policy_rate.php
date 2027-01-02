<?php

// Commission and tax rate of a new policy. Shared by the manual form (POST /policies) and the import (AM-21).

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/product_types.php';

/**
 * Looks up commission rate and tax rate from master_products (v2.5.0: per insurer).
 *   1. the insurer's own product with this code (product_code = product_type);
 *   2. a legacy product with this code and no insurer (insurer_id NULL);
 *   3. by policy number prefix, the insurer's own product first, then a legacy one.
 * Returns ['rate' => float, 'tax_rate' => float, 'product_name' => string] or null if no rule matches.
 */
function resolveCommissionRateFromDB($conn, $company_id, $product_type, $policy_number, $insurer_id = null): ?array {
    $company_id = (string)$company_id;
    $code       = strtolower(trim((string)$product_type));
    $insurer_id = $insurer_id ? (string)$insurer_id : null;
    $shape      = fn(array $r) => ['rate' => (float)$r['commission_rate'], 'tax_rate' => (float)($r['default_tax_rate'] ?? 0), 'product_name' => (string)$r['product_name']];

    // Insurer's own row first (only when an insurer is given), then the legacy row without insurer.
    if ($insurer_id) {
        $row = dbOne($conn, "SELECT commission_rate, default_tax_rate, product_name FROM {app}.master_products
            WHERE company_id = ? AND insurer_id = ? AND product_code = ? AND is_active = 1 LIMIT 1",
            [$company_id, $insurer_id, $code]);
        if ($row) return $shape($row);
    }
    $row = dbOne($conn, "SELECT commission_rate, default_tax_rate, product_name FROM {app}.master_products
        WHERE company_id = ? AND insurer_id IS NULL AND product_code = ? AND is_active = 1 LIMIT 1", [$company_id, $code]);
    if ($row) return $shape($row);

    // Prefix rule: the insurer's own product first (insurer_id IS NULL sorts last), then any legacy one.
    $prefix = substr(preg_replace('/\s+/', '', (string)$policy_number), 0, 2);
    $row = dbOne($conn, "SELECT commission_rate, default_tax_rate, product_name FROM {app}.master_products
        WHERE company_id = ? AND is_active = 1 AND (insurer_id = ? OR insurer_id IS NULL)
          AND FIND_IN_SET(?, REPLACE(policy_prefixes, ' ', '')) > 0
        ORDER BY (insurer_id IS NULL) ASC LIMIT 1", [$company_id, $insurer_id ?? '', $prefix]);
    return $row ? $shape($row) : null;
}
