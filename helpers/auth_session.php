<?php
// Sesi login yang bisa dicabut (FI-02). Satu baris {app}.user_session per login.
//
// Refresh token membawa `sid` (sesi) dan `jti` (generasi). Setiap refresh mengganti jti. Token lama yang
// dipakai lagi berarti ada salinan di tempat lain, jadi seluruh sesi dicabut. Access token membawa `sid`,
// sehingga logout langsung berlaku lewat enforceSessionGate().
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/jwt.php';

// Dua tab atau satu retry bisa mengirim token yang sama hampir bersamaan; itu bukan pencurian.
const SESSION_ROTATION_GRACE_SEC = 30;

/** Sesi baru untuk satu login. Mengembalikan [session_id, jti]. */
function sessionStart($conn, string $userId): array {
    $sid = bin2hex(random_bytes(16));
    $jti = bin2hex(random_bytes(16));
    dbExec($conn, "DELETE FROM {app}.user_session WHERE user_id = ? AND expires_at < NOW()", [$userId]);
    dbExec($conn, "INSERT INTO {app}.user_session (session_id, user_id, current_jti, expires_at)
        VALUES (?, ?, ?, NOW() + INTERVAL ? SECOND)", [$sid, $userId, $jti, JWT::REFRESH_TTL]);
    return [$sid, $jti];
}

/**
 * [session_id, jti] milik sebuah refresh token. Token yang terbit sebelum tabel sesi ada tidak punya
 * keduanya: id sesinya diturunkan dari token itu sendiri, sehingga hanya bisa ditukar satu kali.
 */
function sessionIdentity(array $payload, string $refreshToken): array {
    if (!empty($payload['sid']) && !empty($payload['jti'])) return [(string)$payload['sid'], (string)$payload['jti']];
    return ['legacy_' . substr(hash('sha256', $refreshToken), 0, 48), 'legacy'];
}

/**
 * Menukar jti yang dibawa token dengan jti berikutnya. Null kalau sesi tidak ada, sudah dicabut, milik
 * user lain, atau token lama dipakai ulang (sesi ikut dicabut).
 */
function sessionRotate($conn, string $userId, string $sid, string $jti): ?string {
    if ($jti === 'legacy') {
        dbExec($conn, "INSERT IGNORE INTO {app}.user_session (session_id, user_id, current_jti, expires_at)
            VALUES (?, ?, 'legacy', NOW() + INTERVAL ? SECOND)", [$sid, $userId, JWT::REFRESH_TTL]);
    }

    return dbTransaction($conn, function () use ($conn, $userId, $sid, $jti) {
        $row = dbOne($conn, "SELECT user_id, current_jti, previous_jti, revoked_at,
                rotated_at >= NOW() - INTERVAL ? SECOND AS in_grace
            FROM {app}.user_session WHERE session_id = ? FOR UPDATE", [SESSION_ROTATION_GRACE_SEC, $sid]);
        if (!$row || $row['user_id'] !== $userId || $row['revoked_at'] !== null) return null;

        if (hash_equals((string)$row['current_jti'], $jti)) {
            $next = bin2hex(random_bytes(16));
            dbExec($conn, "UPDATE {app}.user_session SET previous_jti = current_jti, current_jti = ?, rotated_at = NOW(),
                expires_at = NOW() + INTERVAL ? SECOND WHERE session_id = ?", [$next, JWT::REFRESH_TTL, $sid]);
            return $next;
        }
        if ($row['previous_jti'] === $jti && (int)$row['in_grace'] === 1) return $row['current_jti'];

        // Dikembalikan sebagai null (bukan exception) supaya pencabutan ini ikut ter-commit.
        sessionRevoke($conn, $sid, 'reuse_detected');
        return null;
    });
}

function sessionRevoke($conn, string $sid, string $reason): void {
    dbExec($conn, "UPDATE {app}.user_session SET revoked_at = NOW(), revoke_reason = ?
        WHERE session_id = ? AND revoked_at IS NULL", [$reason, $sid]);
}
