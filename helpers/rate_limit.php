<?php
require_once __DIR__ . '/db.php';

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
    $w = max(1, $windowSec);

    // hits is assigned before window_start on purpose: MySQL evaluates ON DUPLICATE KEY UPDATE
    // assignments left to right, so the window check still sees the old window_start.
    try {
        dbExec($conn, "INSERT INTO {app}.rate_limit (bucket, window_start, hits) VALUES (?, NOW(), 1)
            ON DUPLICATE KEY UPDATE
                hits         = IF(window_start <= NOW() - INTERVAL $w SECOND, 1, hits + 1),
                window_start = IF(window_start <= NOW() - INTERVAL $w SECOND, NOW(), window_start)", [$bucket]);
        $row = dbOne($conn, "SELECT hits, TIMESTAMPDIFF(SECOND, window_start, NOW()) AS age
            FROM {app}.rate_limit WHERE bucket = ? LIMIT 1", [$bucket]);
    } catch (\Throwable $e) {
        error_log('rate limit failed, failing open: ' . $e->getMessage());
        return;
    }
    if (!$row) return;

    if ((int)$row['hits'] > $max) {
        $retry = max(1, $w - (int)$row['age']);
        Response::tooManyRequests($retry);
    }
}

/** Opaque, PII-free bucket fragment for an email address (case-insensitive). */
function rateLimitKeyPart(string $value): string {
    return hash('sha256', strtolower(trim($value)));
}
