<?php

// Audit trail for personal data (PII), compliance decisions and access to KYC documents (AM-31).
// Table: audit_logs (migrations/v2.3.0/20261223_v2.3.0_audit_logs.sql).

/**
 * Masks identifiers before they are written to the trail: an audit row proves who changed what,
 * it should not become a second copy of NIK / NPWP. Keeps the last 4 characters.
 */
function auditMaskValue(string $field, mixed $value): mixed {
    if (!is_string($value) || $value === '') return $value;
    if (!preg_match('/nik|npwp|id_number/i', $field)) return $value;
    return str_repeat('*', max(0, strlen($value) - 4)) . substr($value, -4);
}

/** Only the fields whose value changed, as [field => value] with identifiers masked. */
function auditDiff(?array $before, ?array $after): array {
    $before = $before ?? [];
    $after  = $after ?? [];
    $keys   = array_unique(array_merge(array_keys($before), array_keys($after)));
    $out    = ['before' => [], 'after' => []];
    foreach ($keys as $k) {
        if (in_array($k, ['updated_at', 'updated_by'], true)) continue;
        $b = $before[$k] ?? null;
        $a = $after[$k] ?? null;
        if ((string)($b ?? '') === (string)($a ?? '')) continue;
        $out['before'][$k] = auditMaskValue($k, $b);
        $out['after'][$k]  = auditMaskValue($k, $a);
    }
    return $out;
}

/**
 * Appends one audit row. Never throws: a failed audit write must not undo the change it describes
 * (same rule as insertPolicyLog). $before / $after are stored as JSON; pass null when there is none.
 */
function insertAuditLog($conn, string $company_id, string $entity, string $entity_id, string $action,
                        ?array $before, ?array $after, string $username): void {
    try {
        $row = [
            'audit_id'    => dbNewId('aud'),
            'company_id'  => $company_id,
            'entity'      => $entity,
            'entity_id'   => $entity_id,
            'action'      => $action,
            'before_json' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'after_json'  => $after  === null ? null : json_encode($after,  JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'actor'       => $username,
            'created_at'  => date('Y-m-d H:i:s'),
        ];
        dbInsert($conn, 'audit_logs', $row);
    } catch (\Throwable $e) {
        error_log('insertAuditLog: ' . $e->getMessage());
    }
}
