<?php

require_once __DIR__ . '/../config.php';

/**
 * Returns the WAHA session name a message should be sent through.
 *
 *   $appId = null        -> Movira system message (forgot-password, PIC digests) on the
 *                           company's default Movira session (movira_prod).
 *   $appId = <app id>    -> app message to a customer/client (e.g. AGENTRA_APP_ID) on the
 *                           company's default session for that app.
 *
 * Falls back to the WAHA_SESSION env value when there is no matching default row, so
 * companies without a waha_session row keep today's behaviour.
 */
function resolveWahaSession(mysqli $conn, ?string $companyId, ?string $appId): string {
    if ($companyId === null || $companyId === '') {
        return WAHA_SESSION;
    }

    $schema = MOVIRA_CORE_SCHEMA;
    $stmt   = $conn->prepare(
        "SELECT session_name FROM `{$schema}`.waha_session
         WHERE company_id = ? AND app_id <=> ? AND is_default = 1 AND is_active = 1
         LIMIT 1"
    );
    if (!$stmt) {
        error_log('resolveWahaSession prepare failed: ' . $conn->error);
        return WAHA_SESSION;
    }

    $stmt->bind_param('ss', $companyId, $appId);
    $stmt->execute();
    $stmt->bind_result($sessionName);
    $found = $stmt->fetch();
    $stmt->close();

    if ($found && $sessionName !== '') {
        return $sessionName;
    }
    return WAHA_SESSION;
}
