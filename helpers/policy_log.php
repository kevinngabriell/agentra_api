<?php

require_once __DIR__ . '/db.php';

/**
 * Append one event to policy_logs.
 * Silent on failure — never let audit writes break the main operation.
 */
function insertPolicyLog(
    $conn,
    $policy_id,
    $company_id,
    $event_type,
    $description,
    $username,
    $old_value      = null,
    $new_value      = null,
    $reference_type = null,
    $reference_id   = null,
    $metadata       = null
) {
    // Guard json_encode against non-UTF-8 bytes (legacy data, Windows-1252 names).
    // json_encode returns false on error — without this guard the audit row would
    // store the literal string "false" instead of structured metadata.
    $meta = null;
    if ($metadata !== null) {
        $meta = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($meta === false) {
            $meta = json_encode(['__encode_error' => json_last_error_msg()]);
        }
    }

    try {
        dbInsert($conn, 'policy_logs', [
            // Use random_bytes for the ID — a time-based ID is microsecond-predictable.
            'log_id' => dbNewId('plog'), 'policy_id' => $policy_id, 'company_id' => $company_id, 'event_type' => $event_type,
            'reference_type' => $reference_type, 'reference_id' => $reference_id, 'old_value' => $old_value, 'new_value' => $new_value,
            'description' => $description, 'metadata' => $meta, 'created_by' => $username, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    } catch (mysqli_sql_exception $e) {
        // A deadlock or lock timeout already rolled back the caller's work: swallowing it would report success.
        if (in_array($e->getCode(), [1205, 1213], true)) throw $e;
        error_log("insertPolicyLog failed for policy $policy_id: " . $e->getMessage());
    }
}
