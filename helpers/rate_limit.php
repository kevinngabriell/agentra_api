<?php

// Fixed-window rate limiter backed by the `rate_limit` table (migrations/v2.3.0/).
// Used by the public auth endpoints (AC-07). Buckets are opaque keys, so callers hash any
// email/PII into the key instead of storing it.
//
// Fails OPEN on a database error: a broken limiter must not lock every user out of login.
// The error is logged, and the limiter comes back as soon as the table is reachable.

/**
 * Counts one hit on $bucket and throws 429 once more than $max hits land in the current
 * $windowSec window. Returns normally otherwise.
 */
function rateLimitHit($conn, string $bucket, int $max, int $windowSec): void {
    $b = mysqli_real_escape_string($conn, $bucket);
    $w = max(1, $windowSec);
    $table = APP_SCHEMA . '.rate_limit';

    // hits is assigned before window_start on purpose: MySQL evaluates ON DUPLICATE KEY UPDATE
    // assignments left to right, so the window check still sees the old window_start.
    $sql = "INSERT INTO $table (bucket, window_start, hits) VALUES ('$b', NOW(), 1)
        ON DUPLICATE KEY UPDATE
            hits         = IF(window_start <= NOW() - INTERVAL $w SECOND, 1, hits + 1),
            window_start = IF(window_start <= NOW() - INTERVAL $w SECOND, NOW(), window_start)";

    if (!mysqli_query($conn, $sql)) {
        error_log('rate limit (write) failed, failing open: ' . mysqli_error($conn));
        return;
    }

    $res = mysqli_query($conn, "SELECT hits, TIMESTAMPDIFF(SECOND, window_start, NOW()) AS age
        FROM $table WHERE bucket = '$b' LIMIT 1");
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row) {
        error_log('rate limit (read) failed, failing open: ' . mysqli_error($conn));
        return;
    }

    if ((int)$row['hits'] > $max) {
        $retry = max(1, $w - (int)$row['age']);
        Response::tooManyRequests($retry);
    }
}

/** Opaque, PII-free bucket fragment for an email address (case-insensitive). */
function rateLimitKeyPart(string $value): string {
    return hash('sha256', strtolower(trim($value)));
}
