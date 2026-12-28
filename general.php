<?php
require_once __DIR__ . '/config.php';

require_once __DIR__ . '/helpers/ErrorCode.php';
require_once __DIR__ . '/helpers/ApiException.php';
require_once __DIR__ . '/helpers/RequestLogger.php';
require_once __DIR__ . '/helpers/Response.php';

// ── CORS ────────────────────────────────────────────────────────────────────
if (APP_ENV === 'development') {
    $allowedDevOrigins = ['http://localhost:3000', 'http://localhost:5173', 'http://127.0.0.1:3000', 'http://127.0.0.1:5173'];
    $requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($requestOrigin !== '' && in_array($requestOrigin, $allowedDevOrigins, true)) {
        header('Access-Control-Allow-Origin: ' . $requestOrigin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Request-ID, Idempotency-Key');
        header('Access-Control-Expose-Headers: X-Request-ID');
        header('Access-Control-Max-Age: 86400');
    }

    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
// AC-40: header keamanan dasar untuk semua response API. Response berisi token, jadi tidak boleh di-cache.
header('Cache-Control: no-store');
header('Pragma: no-cache');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
if (APP_ENV === 'production') {
    header('Strict-Transport-Security: max-age=31536000');
}
// Produksi/staging sengaja tanpa header CORS: FE memanggil API same-origin lewat proxy. Kalau nanti
// FE pindah origin, tambahkan allowlist dari env di sini (AC-40).

require_once __DIR__ . '/connection/db.php';
require_once __DIR__ . '/helpers/jwt.php';

// ── Request logging init ─────────────────────────────────────────────────────
// Derive an endpoint pattern from the URI for log_request (e.g. api/v1/customers/{id}).
$_endpointPattern = '/';
if (isset($_SERVER['REQUEST_URI'])) {
    $_uri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/', '/');
    $_segs = explode('/', $_uri);
    // Replace UUID-like or long hex segments with {id} so logs group by route, not by row.
    foreach ($_segs as &$_seg) {
        if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $_seg)
            || preg_match('/^[a-zA-Z0-9_]{10,}$/', $_seg)) {
            $_seg = '{id}';
        }
    }
    unset($_seg);
    $_endpointPattern = implode('/', $_segs) ?: '/';
}
RequestLogger::init($_endpointPattern);

// ── Global exception & error handlers ────────────────────────────────────────
set_exception_handler(function (\Throwable $e): void {
    if ($e instanceof ApiException) {
        Response::error($e->errCode, $e->getMessage(), $e->httpStatus, $e->details);
    }

    RequestLogger::setException($e);
    error_log('Unhandled exception: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    Response::internalError();
});

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

// ── Database connection (global) ──────────────────────────────────────────────
// Dibuka SETELAH handler terpasang, supaya kegagalan koneksi dibalas JSON envelope
// dan tidak menjadi fatal error HTML default PHP (AC-20).
$conn = getConn();

// ── Response ──────────────────────────────────────────────────────────────────
// Backward-compatible wrapper: maps the old (code, message, data) signature
// to the new standard envelope {success, data, meta, message, error}.
// For 2xx → success response; for 4xx/5xx → error envelope with request_id + error code.

function jsonResponse(int $code, string $message, mixed $data = []): void {
    if ($code >= 200 && $code < 300) {
        Response::success($data, null, $code, $message);
    }

    // For 4xx/5xx: if $data carries an 'error' detail (e.g. mysqli_error),
    // log it to log_request.exception_message so it's traceable by request_id,
    // but never send the raw detail to the client — the client only sees
    // the clean message + error code + request_id.
    if (is_array($data) && isset($data['error']) && is_string($data['error']) && $data['error'] !== '') {
        RequestLogger::setException(new \RuntimeException($data['error']));
    }

    Response::fromHttpStatus($code, $message);
}

/**
 * Standard list envelope: {data, pagination}. A list with no rows answers 404 ERR_COMMON_020 instead of 200 [],
 * so the client can tell "nothing matched" apart from a successful empty page. $pagination may be null for
 * lists that are not paginated.
 */
function listResponse(string $message, array $rows, ?array $pagination = null): void {
    if (!$rows) jsonError('ERR_COMMON_020', 404, 'Tidak ada data yang cocok');
    jsonResponse(200, $message, ['data' => array_values($rows), 'pagination' => $pagination]);
}

/**
 * Error response with a catalog code (AC-37). Same control flow as jsonResponse() (the response exits),
 * so it behaves the same inside try/catch blocks. $details['error'] is written to the server log only.
 */
function jsonError(string $code, int $status, string $message, array $details = []): never {
    $internal = $details['error'] ?? null;
    unset($details['error']);
    if (is_string($internal) && $internal !== '') {
        RequestLogger::setException(new \RuntimeException($internal));
    }
    Response::error($code, $message, $status, $details);
}

// ── Input ─────────────────────────────────────────────────────────────────────

function input(): array {
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function requireFields(array $body, array $fields): void {
    $errors = [];
    foreach ($fields as $field) {
        if (!isset($body[$field]) || (is_string($body[$field]) && trim($body[$field]) === '') || $body[$field] === null) {
            $errors[$field] = "$field wajib diisi";
        }
    }
    if ($errors) {
        Response::validationError($errors);
    }
}

// ── Auth ──────────────────────────────────────────────────────────────────────

/**
 * AC-47: satu aturan untuk login password, refresh, dan gate. Allow-list: hanya 'verified' yang aktif,
 * sama dengan arti "enabled" di sub-agents. Status lain ditolak.
 */
function accountIsActive(?string $status): bool {
    return $status === 'verified';
}

/**
 * Token user (access token) wajib lolos di sini. AC-22: token service (cron) sudah dihapus. Cron berjalan
 * sebagai CLI (cron/*.php) dan tidak memakai token. Token dengan klaim service/type=service ditolak di
 * semua endpoint, termasuk token lama yang masih berlaku sampai kedaluwarsa.
 */
function requireAuth(): array {
    try {
        $payload = JWT::fromRequest();
    } catch (Exception $e) {
        Response::unauthorized($e->getMessage());
    }

    if (isset($payload['service']) || ($payload['type'] ?? '') === 'service') {
        Response::unauthorized('Token service tidak lagi didukung. Cron berjalan lewat CLI.');
    }

    RequestLogger::setActor($payload);
    return $payload;
}

/**
 * Id of the user who made the request. The app issues tokens with `sub` only; `user_id` is read
 * as a fallback for older tokens. Every module uses this so created_by/updated_by always
 * hold the same identity (AM-55). Returns '' when the token carries neither.
 */
function authUserId(array $auth): string {
    $uid = $auth['sub'] ?? $auth['user_id'] ?? '';
    return is_scalar($uid) ? trim((string)$uid) : '';
}

/**
 * Rejects an array where the code expects a scalar. Without this check, mysqli_real_escape_string()
 * and trim() throw a TypeError and the request ends as a 500 (AM-59). Returns 400 instead.
 */
function requireScalarFields(array $in, array $fields): void {
    foreach ($fields as $field) {
        if (isset($in[$field]) && is_array($in[$field])) {
            throw ApiException::from('ERR_V21_001', ['field' => $field]);
        }
    }
}

// ── Utilities ─────────────────────────────────────────────────────────────────

function generateUUID(): string {
    return sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        random_int(0, 0xffff), random_int(0, 0xffff),
        random_int(0, 0xffff),
        random_int(0, 0x0fff) | 0x4000,
        random_int(0, 0x3fff) | 0x8000,
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
    );
}

/** Proxy yang boleh menulis X-Forwarded-For. Loopback + daftar tambahan dari TRUSTED_PROXIES (koma). */
function isTrustedProxy(string $ip): bool {
    $trusted = ['127.0.0.1', '::1'];
    foreach (explode(',', $_ENV['TRUSTED_PROXIES'] ?? '') as $p) {
        $p = trim($p);
        if ($p !== '') $trusted[] = $p;
    }
    return in_array($ip, $trusted, true);
}

/**
 * IP klien. X-Forwarded-For dipakai hanya jika request datang dari proxy tepercaya.
 * Entri paling KIRI ditulis klien sendiri (bisa dipalsukan); entri paling KANAN ditambahkan
 * proxy kita, jadi yang diambil adalah entri paling kanan yang bukan proxy tepercaya (AC-18).
 */
function getUserIP(): string {
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';

    if (isTrustedProxy($remoteAddr)) {
        $raw = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($raw !== '') {
            foreach (array_reverse(array_map('trim', explode(',', $raw))) as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP) === false) continue;
                if (isTrustedProxy($candidate)) continue;
                return $candidate;
            }
        }
        $realIp = trim($_SERVER['HTTP_X_REAL_IP'] ?? '');
        if (filter_var($realIp, FILTER_VALIDATE_IP) !== false) return $realIp;
    }

    return filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : '';
}

function nowJakarta(): string {
    return (new DateTime('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
}
