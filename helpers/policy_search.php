<?php

// Free-text search over policies, shared by the list and the export (AM-37).
//
// Matches policy number, customer name, plate, chassis, engine and B/L / AWB numbers. A substring search
// cannot seek an index, so each source is scanned once within the company (company_id index first) and the
// matching ids are joined back to `p`. The earlier form ran EXISTS subqueries once for every policy row.

require_once __DIR__ . '/db.php';

/** `%term%` with `%`, `_` and `\` typed by the user matching literally. For bound parameters. */
function likePattern(string $term): string {
    return '%' . addcslashes($term, '%_\\') . '%';
}

/** [join SQL, params] limiting alias `p` to the policies of the company that match $term. */
function policySearchJoin(string $company_id, string $term): array {
    $like  = likePattern($term);
    // Plates ignore spaces and dashes on both sides ("B1234XYZ" finds "B 1234 XYZ").
    $plate = str_replace([' ', '-'], '', $term);

    $selects = [
        ["SELECT policy_id FROM {app}.policies WHERE company_id = ? AND policy_number LIKE ?", [$company_id, $like]],
        ["SELECT p2.policy_id FROM {app}.customers c2 JOIN {app}.policies p2 ON p2.customer_id = c2.customer_id AND p2.company_id = c2.company_id
            WHERE c2.company_id = ? AND (c2.display_name LIKE ? OR c2.company_legal_name LIKE ?)", [$company_id, $like, $like]],
        ["SELECT policy_id FROM {app}.policy_risk_details WHERE company_id = ? AND (chassis_number LIKE ? OR engine_number LIKE ? OR bl_awb_number LIKE ?)",
            [$company_id, $like, $like, $like]],
        ["SELECT policy_id FROM {app}.policy_cargo_declarations WHERE company_id = ? AND bl_awb_number LIKE ?", [$company_id, $like]],
        ["SELECT policy_id FROM {app}.policy_vehicles WHERE company_id = ? AND (chassis_number LIKE ? OR engine_number LIKE ?)", [$company_id, $like, $like]],
    ];
    if ($plate !== '') {
        foreach (['policy_risk_details', 'policy_vehicles'] as $table) {
            $selects[] = ["SELECT policy_id FROM {app}.$table WHERE company_id = ? AND REPLACE(REPLACE(plate_number, ' ', ''), '-', '') LIKE ?",
                [$company_id, likePattern($plate)]];
        }
    }

    $sql    = ' JOIN (' . implode(' UNION ', array_column($selects, 0)) . ') hit ON hit.policy_id = p.policy_id';
    $params = array_merge(...array_column($selects, 1));
    return [$sql, $params];
}
