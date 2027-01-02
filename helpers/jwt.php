<?php
require_once __DIR__ . '/../config.php';

class JWT {
    public const ACCESS_TTL  = 900;     // 15 minutes (was 36000 / 10h — too long for an unrevokable stateless token)
    public const REFRESH_TTL = 604800;  // 7 days
    private const LEEWAY = 5;           // seconds of clock-skew tolerance for exp/nbf

    public static function encode(array $payload, int $expireSeconds = self::ACCESS_TTL): string {
        $header = self::base64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));

        $payload['iat'] = time();
        $payload['exp'] = time() + $expireSeconds;
        $payload['iss'] = 'agentra';
        $payload['aud'] = 'agentra';

        $body = self::base64url(json_encode($payload));
        $sig  = self::base64url(hash_hmac('sha256', "$header.$body", JWT_SECRET, true));

        return "$header.$body.$sig";
    }

    public static function encodeRefresh(array $payload): string {
        return self::encode(array_merge($payload, ['type' => 'refresh']), self::REFRESH_TTL);
    }

    public static function decode(string $token, bool $allowRefresh = false): array {
        $token = trim($token);
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new Exception('Invalid token format', 401);
        }

        [$header, $body, $sig] = $parts;

        // Defense in depth: pin the algorithm explicitly so a future refactor
        // that branches on `alg` cannot open the classic alg-confusion / `none` attack.
        $hdr = json_decode(self::base64urlDecode($header), true);
        if (!is_array($hdr) || ($hdr['alg'] ?? '') !== 'HS256' || ($hdr['typ'] ?? '') !== 'JWT') {
            throw new Exception('Invalid token header', 401);
        }

        $expected = self::base64url(hash_hmac('sha256', "$header.$body", JWT_SECRET, true));
        if (!hash_equals($expected, $sig)) {
            throw new Exception('Invalid token signature', 401);
        }

        $payload = json_decode(self::base64urlDecode($body), true);
        if (!$payload || !isset($payload['exp'])) {
            throw new Exception('Malformed token payload', 401);
        }

        // Issuer / audience — shared-secret apps must not validate each other's tokens.
        if (($payload['iss'] ?? null) !== 'agentra' || ($payload['aud'] ?? null) !== 'agentra') {
            throw new Exception('Invalid token issuer or audience', 401);
        }

        if (time() - self::LEEWAY > $payload['exp']) {
            throw new Exception('Token expired', 401);
        }
        if (isset($payload['nbf']) && time() + self::LEEWAY < $payload['nbf']) {
            throw new Exception('Token not yet valid', 401);
        }

        $isRefresh = ($payload['type'] ?? '') === 'refresh';
        if ($allowRefresh && !$isRefresh) {
            throw new Exception('Expected a refresh token', 401);
        }
        if (!$allowRefresh && $isRefresh) {
            throw new Exception('Cannot use refresh token as access token', 401);
        }

        return $payload;
    }

    /**
     * Payload dari header Authorization. Hasilnya di-memo per request (AC-44): gate sub-agent,
     * token-version, dan requireAuth() memanggil ini berulang, tetapi signature hanya dihitung sekali.
     */
    public static function fromRequest(): array {
        static $memo = null;
        $auth = self::authorizationHeader();
        if ($memo !== null && $memo['header'] === $auth) {
            return $memo['payload'];
        }
        if (!str_starts_with($auth, 'Bearer ')) {
            throw new Exception('Authorization header missing or malformed', 401);
        }
        $payload = self::decode(substr($auth, 7));
        $memo = ['header' => $auth, 'payload' => $payload];
        return $payload;
    }

    /**
     * AC-48: Apache + PHP-FPM/CGI sering tidak meneruskan Authorization ke $_SERVER. Cek
     * REDIRECT_ (diisi mod_rewrite) dan apache_request_headers() sebagai cadangan.
     */
    private static function authorizationHeader(): string {
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($auth === '' && function_exists('apache_request_headers')) {
            foreach ((array)apache_request_headers() as $name => $value) {
                if (strcasecmp((string)$name, 'Authorization') === 0) {
                    $auth = (string)$value;
                    break;
                }
            }
        }
        return (string)$auth;
    }

    private static function base64url(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64urlDecode(string $data): string {
        return base64_decode(strtr($data, '-_', '+/'));
    }
}
