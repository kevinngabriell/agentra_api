<?php

final class RequestLogger
{
    private static string $requestId;
    private static string $clientRequestId;
    private static float $startTime;
    private static ?array $actor = null;
    private static ?int $httpCode = 200;
    private static ?string $errorCode = null;
    private static ?string $errorMessage = null;
    private static ?string $endpoint = null;
    private static ?array $exceptionData = null;
    private static bool $flushed = false;

    public static function init(string $endpointPattern): void
    {
        self::$startTime = microtime(true);
        self::$requestId = self::uuidV7();
        self::$clientRequestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
        self::$endpoint = $endpointPattern;
        // AC-34: X-Request-ID dari client hanya diterima jika formatnya wajar (bukan teks bebas).
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/', self::$clientRequestId)) {
            self::$clientRequestId = '';
        }

        // AC-44: answer the client first, then write the log row. fastcgi_finish_request() ends the
        // response on PHP-FPM, so the INSERT into log_request no longer adds to the request's latency.
        register_shutdown_function(static function (): void {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            self::flush();
        });
    }

    public static function requestId(): string
    {
        return self::$requestId ?? '';
    }

    public static function setActor(array $payload): void
    {
        self::$actor = $payload;
    }

    public static function setOutcome(int $httpCode, ?string $errorCode = null, ?string $errorMessage = null): void
    {
        self::$httpCode = $httpCode;
        if ($errorCode !== null) {
            self::$errorCode = $errorCode;
        }
        if ($errorMessage !== null) {
            self::$errorMessage = $errorMessage;
        }
    }

    public static function setException(\Throwable $e): void
    {
        self::$exceptionData = [
            'class'   => $e::class,
            'message' => self::redact($e->getMessage()),
            'file'    => $e->getFile(),
            'line'    => $e->getLine(),
            'trace'   => self::redact($e->getTraceAsString()),
        ];
    }

    /**
     * AC-34: pesan exception dan trace sering memuat data user (pesan mysqli dari query hasil
     * interpolasi, argumen fungsi, email, NIK). Literal string dan pola sensitif diganti sebelum disimpan.
     */
    public static function redact(string $text): string
    {
        // Nama kolom/tabel dari error schema (mis. "Unknown column 'notification_settings.x'") bukan data user,
        // dan tanpanya log hanya berisi '?' sehingga penyebabnya (kolom belum dimigrasi) tidak terlihat.
        // Disimpan dulu sebagai placeholder, dikembalikan setelah redaksi literal.
        $kept = [];
        $text = preg_replace_callback(
            "/(?:Unknown column|Table) '[A-Za-z0-9_.]+'(?: in '[A-Za-z0-9_ ]+')?/",
            function (array $m) use (&$kept): string {
                $kept[] = $m[0];
                return "\x01" . (count($kept) - 1) . "\x01";
            },
            $text
        ) ?? $text;

        // Literal SQL/string: 'nilai' dan "nilai" -> '?' / "?"
        $text = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'?'", $text) ?? $text;
        $text = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '"?"', $text) ?? $text;
        // Email
        $text = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $text) ?? $text;
        // NIK / nomor kartu panjang (16 digit)
        $text = preg_replace('/\b\d{16}\b/', '[digits]', $text) ?? $text;
        // Pasangan kunci-nilai yang kelihatan seperti rahasia
        $text = preg_replace('/\b(password|passwd|token|secret|refresh_token|access_token)\s*[=:]\s*\S+/i', '$1=[redacted]', $text) ?? $text;
        // Kembalikan nama kolom/tabel yang disimpan di atas.
        return preg_replace_callback("/\x01(\d+)\x01/", fn (array $m): string => $kept[(int) $m[1]] ?? '', $text) ?? $text;
    }

    private static function uuidV7(): string
    {
        $now = microtime(true);
        $ms = (int) ($now * 1000);
        $tsHigh = $ms >> 16;
        $tsLow = $ms & 0xFFFF;

        $rand = random_bytes(10);
        $rand[0] = chr((ord($rand[0]) & 0x0F) | 0x70);
        $rand[2] = chr((ord($rand[2]) & 0x3F) | 0x80);

        $hex = sprintf('%08x%04x', $tsHigh, $tsLow)
             . bin2hex(substr($rand, 0, 2))
             . bin2hex(substr($rand, 2, 2))
             . bin2hex(substr($rand, 4, 6));

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }

    public static function flush(): void
    {
        if (self::$flushed) {
            return;
        }
        self::$flushed = true;

        $durationMs = (int) round((microtime(true) - self::$startTime) * 1000);
        $outcome = self::$httpCode < 400 ? 'success' : 'error';
        $level = match (true) {
            self::$httpCode >= 500 => 'error',
            self::$httpCode >= 400 => 'warning',
            default => 'info',
        };

        $identityId = self::$actor['sub'] ?? null;
        $companyId  = self::$actor['company_id'] ?? null;
        $username   = self::$actor['username'] ?? null;

        $ip = self::clientIp();
        $ua = mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $memoryPeak = (int) round(memory_get_peak_usage(true) / 1024);

        global $conn;
        $schema = defined('MOVIRA_CORE_SCHEMA') ? MOVIRA_CORE_SCHEMA : 'movira_core_dev';

        try {
            if (!$conn instanceof \mysqli) {
                throw new \RuntimeException('No DB connection');
            }

            $stmt = $conn->prepare(
                "INSERT INTO `{$schema}`.log_request
                    (request_id, client_request_id, timestamp, api_version, endpoint, http_method,
                     status_code, outcome, level, error_code, error_message, retryable,
                     client_type, client_id, identity_id, username, customer_id, app_id,
                     ip_address, user_agent, duration_ms, db_connected, memory_peak_kb,
                     exception_class, exception_message, exception_file, exception_line, stack_trace)
                 VALUES
                    (?, ?, NOW(3), 'v1', ?, ?, ?, ?, ?, ?, ?, ?, 'portal_web', NULL, ?, ?, ?, NULL, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)"
            );

            $requestId       = self::$requestId ?? '';
            $clientRequestId = self::$clientRequestId ?: null;
            $endpoint        = self::$endpoint ?? '/';
            $errorCode       = self::$errorCode;
            $errorMessage    = self::$errorMessage ? mb_substr(self::$errorMessage, 0, 500) : null;
        $retryable = (self::$httpCode === 429 || self::$httpCode >= 500) ? 1 : 0;
            $excClass        = self::$exceptionData['class'] ?? null;
            $excMessage      = mb_substr(self::$exceptionData['message'] ?? '', 0, 65535);
            $excFile         = self::$exceptionData['file'] ?? null;
            $excLine         = self::$exceptionData['line'] ?? null;
            $stackTrace      = mb_substr(self::$exceptionData['trace'] ?? '', 0, 65535);

            $types = 'ssssissssisssssiisssis';

            $stmt->bind_param(
                $types,
                $requestId,       // 1  s  request_id
                $clientRequestId, // 2  s  client_request_id
                $endpoint,        // 3  s  endpoint
                $method,          // 4  s  http_method
                self::$httpCode,  // 5  i  status_code
                $outcome,         // 6  s  outcome
                $level,           // 7  s  level
                $errorCode,       // 8  s  error_code
                $errorMessage,    // 9  s  error_message
                $retryable,       // 10 i  retryable
                $identityId,      // 11 s  identity_id
                $username,        // 12 s  username
                $companyId,       // 13 s  customer_id (agentra maps company_id → customer_id)
                $ip,              // 14 s  ip_address
                $ua,              // 15 s  user_agent
                $durationMs,      // 16 i  duration_ms
                $memoryPeak,      // 17 i  memory_peak_kb
                $excClass,        // 18 s  exception_class
                $excMessage,      // 19 s  exception_message
                $excFile,         // 20 s  exception_file
                $excLine,         // 21 i  exception_line
                $stackTrace,      // 22 s  stack_trace
            );
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            $row = [
                'request_id'  => self::$requestId ?? '',
                'endpoint'    => self::$endpoint ?? '/',
                'status_code' => self::$httpCode,
                'error_code'  => self::$errorCode,
                'duration_ms' => $durationMs,
                'ip'          => $ip,
            ];
            // Fallback ke PHP error log (di luar webroot, tidak ter-commit). Dulu ditulis ke
            // storage/logs/*.jsonl di dalam app dir: ikut ter-commit dan berisi IP (AC-19).
            error_log('log_request fallback: ' . json_encode($row, JSON_UNESCAPED_UNICODE));
        }
    }

    private static function clientIp(): string
    {
        return getUserIP(); // satu implementasi, di general.php (AC-18)
    }
}
