<?php
// Minimal S3-compatible object storage client (AWS Signature V4, path-style) for
// the Cloudeka object storage. No SDK dependency — uses curl only.
// Ported from erpAPI v2 (v2/helpers/object_storage.php); same bucket as xlab-backend.
// Config comes from .env (never hard-code credentials):
//   S3_ENDPOINT, S3_REGION, S3_BUCKET, S3_ACCESS_KEY_ID, S3_SECRET_ACCESS_KEY
//
// The bucket is shared with other apps, so every Agentra key lives under
// "agentra/" (production) or "agentra-dev/" (development/staging) — see s3Key().

function s3Config(): array {
    $cfg = [
        'endpoint' => rtrim($_ENV['S3_ENDPOINT'] ?? '', '/'),
        'region'   => $_ENV['S3_REGION'] ?? '',
        'bucket'   => $_ENV['S3_BUCKET'] ?? '',
        'key'      => $_ENV['S3_ACCESS_KEY_ID'] ?? '',
        'secret'   => $_ENV['S3_SECRET_ACCESS_KEY'] ?? '',
    ];
    foreach ($cfg as $v) {
        if ($v === '') throw new RuntimeException('Object storage is not configured');
    }
    return $cfg;
}

// Builds the full object key for a path relative to this app's prefix.
// Path ditolak kalau berisi segmen "..", NUL, backslash, atau karakter kontrol (AC-27). Bucket dipakai
// bersama app lain, jadi satu path yang keluar dari prefix "agentra/" tidak boleh lolos.
function s3Key(string $path): string {
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $path) || in_array('..', explode('/', $path), true)) {
        throw new InvalidArgumentException('Object key tidak valid');
    }
    return s3Prefix() . '/' . ltrim($path, '/');
}

// Folder (prefix) untuk semua object Agentra. Diatur lewat S3_KEY_PREFIX; kalau kosong,
// pakai default berdasarkan APP_ENV (agentra di production, agentra-dev selain itu).
function s3Prefix(): string {
    $custom = trim((string)($_ENV['S3_KEY_PREFIX'] ?? ''));
    if ($custom === '') {
        return APP_ENV === 'production' ? 'agentra' : 'agentra-dev';
    }
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $custom)) {
        throw new RuntimeException('S3_KEY_PREFIX tidak valid (huruf kecil, angka, tanda hubung)');
    }
    return $custom;
}

function s3EncodePath(string $key): string {
    return implode('/', array_map('rawurlencode', explode('/', $key)));
}

function s3SigningKey(array $c, string $date): string {
    $kDate = hash_hmac('sha256', $date, 'AWS4' . $c['secret'], true);
    $kReg  = hash_hmac('sha256', $c['region'], $kDate, true);
    $kSvc  = hash_hmac('sha256', 's3', $kReg, true);
    return hash_hmac('sha256', 'aws4_request', $kSvc, true);
}

// Returns [url, headers[]] for a signed request. $payload is the raw body ('' for none).
function s3SignRequest(string $method, string $key, string $payload = '', array $extraHeaders = []): array {
    $c        = s3Config();
    $host     = parse_url($c['endpoint'], PHP_URL_HOST);
    $port     = parse_url($c['endpoint'], PHP_URL_PORT);
    $hostHdr  = $port ? "$host:$port" : $host;
    $path     = '/' . rawurlencode($c['bucket']) . '/' . s3EncodePath($key);
    $amzDate  = gmdate('Ymd\THis\Z');
    $date     = gmdate('Ymd');
    $payHash  = hash('sha256', $payload);

    $headers = array_change_key_case($extraHeaders, CASE_LOWER);
    $headers['host']                 = $hostHdr;
    $headers['x-amz-content-sha256'] = $payHash;
    $headers['x-amz-date']           = $amzDate;
    ksort($headers);

    $canonHeaders = '';
    foreach ($headers as $k => $v) $canonHeaders .= $k . ':' . trim($v) . "\n";
    $signedHeaders = implode(';', array_keys($headers));
    $canonical = "$method\n$path\n\n$canonHeaders\n$signedHeaders\n$payHash";

    $scope  = "$date/{$c['region']}/s3/aws4_request";
    $toSign = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canonical);
    $sig    = hash_hmac('sha256', $toSign, s3SigningKey($c, $date));

    $headers['authorization'] = "AWS4-HMAC-SHA256 Credential={$c['key']}/$scope, SignedHeaders=$signedHeaders, Signature=$sig";
    $lines = [];
    foreach ($headers as $k => $v) $lines[] = "$k: $v";
    return [$c['endpoint'] . $path, $lines];
}

function s3Request(string $method, string $key, string $payload = '', array $extraHeaders = []): array {
    [$url, $headers] = s3SignRequest($method, $key, $payload, $extraHeaders);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,   // AC-27: gagal konek cepat, jangan menahan worker
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,   // AC-27: hanya HTTPS
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    if ($payload !== '') curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) throw new RuntimeException("Object storage request failed: $err");
    return [$code, (string)$body];
}

function s3PutObject(string $key, string $content, string $contentType): void {
    // Cloudeka's gateway intermittently returns 5xx under load; a retry usually succeeds.
    $code = 0;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        [$code, $body] = s3Request('PUT', $key, $content, ['content-type' => $contentType]);
        if ($code >= 200 && $code < 300) return;
        error_log("S3 PUT $key failed ($code, attempt $attempt): $body");
        if ($code < 500) break;
        if ($attempt < 3) usleep(500000 * $attempt);
    }
    throw new RuntimeException("Failed to upload file to object storage (HTTP $code)");
}

function s3DeleteObject(string $key): void {
    [$code, $body] = s3Request('DELETE', $key);
    if ($code !== 204 && $code !== 200 && $code !== 404) {
        error_log("S3 DELETE $key failed ($code): $body");
        throw new RuntimeException('Failed to delete file from object storage');
    }
}

// Time-limited GET link (query-string SigV4) so the browser can fetch directly.
// $responseHeaders overrides response headers via the signed query string, e.g.
// ['response-content-disposition' => 'inline; filename="polis.pdf"'].
function s3PresignGetUrl(string $key, int $expires = 300, array $responseHeaders = []): string {
    $c       = s3Config();
    $host    = parse_url($c['endpoint'], PHP_URL_HOST);
    $port    = parse_url($c['endpoint'], PHP_URL_PORT);
    $hostHdr = $port ? "$host:$port" : $host;
    $path    = '/' . rawurlencode($c['bucket']) . '/' . s3EncodePath($key);
    $amzDate = gmdate('Ymd\THis\Z');
    $date    = gmdate('Ymd');
    $scope   = "$date/{$c['region']}/s3/aws4_request";

    $q = array_merge($responseHeaders, [
        'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
        'X-Amz-Credential'    => "{$c['key']}/$scope",
        'X-Amz-Date'          => $amzDate,
        'X-Amz-Expires'       => (string)$expires,
        'X-Amz-SignedHeaders' => 'host',
    ]);
    ksort($q, SORT_STRING);
    $qs = http_build_query($q, '', '&', PHP_QUERY_RFC3986);

    $canonical = "GET\n$path\n$qs\nhost:$hostHdr\n\nhost\nUNSIGNED-PAYLOAD";
    $toSign    = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canonical);
    $sig       = hash_hmac('sha256', $toSign, s3SigningKey($c, $date));

    return $c['endpoint'] . $path . '?' . $qs . '&X-Amz-Signature=' . $sig;
}
