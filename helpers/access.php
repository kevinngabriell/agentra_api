<?php
require_once __DIR__ . '/db.php';

// Role gate for sub-agent logins. A sub-agent is an app_user linked through
// sub_agents.user_id (migration_sub_agents_login.sql). Every module trusts company_id from the
// token, so instead of scoping each query this gate lets a sub-agent reach only its own
// read-only portal and rejects everything else before the module runs.
//
//   GET  /sub-agents/me[/customers|policies|summary|performance]
//   GET  /users/me            PUT /users/me            PUT /users/me/password
//
// Anything else is 403. The link is looked up in the database on every request, so deactivating
// the sub-agent or disabling the account takes effect immediately, not when the token expires.

const SUB_AGENT_PORTAL_ROUTES = ['', 'customers', 'policies', 'summary', 'performance'];

/** Whether a sub-agent login may call this route at all (the allow-list above). */
function subAgentMayAccess(string $module, string $action, string $sub_action, string $method): bool {
    $portal = $module === 'sub-agents' && $method === 'GET' && $action === 'me'
        && in_array($sub_action, SUB_AGENT_PORTAL_ROUTES, true);
    $profile = $module === 'users' && $action === 'me'
        && (($sub_action === '' && in_array($method, ['GET', 'PUT'], true)) || ($sub_action === 'password' && $method === 'PUT'));
    return $portal || $profile;
}

/** The sub-agent row for a login token, or null when the user is not a sub-agent. */
function findSubAgentLogin($conn, array $auth): ?array {
    $uid = trim((string)($auth['sub'] ?? ''));
    if ($uid === '') return null;
    return dbOne($conn, "SELECT sa.sub_agent_id, sa.company_id, sa.status, u.account_status
        FROM {app}.sub_agents sa
        JOIN " . CORE_SCHEMA . ".app_user u ON u.user_id COLLATE utf8mb4_unicode_ci = sa.user_id
        WHERE sa.user_id = ? LIMIT 1", [$uid]);
}

// Peran di dalam perusahaan (AC-13, AM-12). Dibaca dari app_role.role_name untuk app ini lewat
// app_user.app_role_id setiap kali dibutuhkan, bukan dari JWT, supaya perubahan peran langsung berlaku.
//   Owner -> owner, Staff -> staff, Sub Agent -> sub_agent, User -> user (default).
// 'user' adalah peran default pendaftar mandiri, yaitu pemilik perusahaan (lihat checkout.php),
// jadi diperlakukan setara owner. Nama peran yang tidak dikenal dianggap tidak punya peran.
const ROLES_OWNER = ['owner', 'user'];

function currentRole($conn, array $auth): ?string {
    $uid = trim((string)($auth['sub'] ?? ''));
    if ($uid === '') return null;

    $row = dbOne($conn, "SELECT r.role_name FROM " . CORE_SCHEMA . ".app_user u
        JOIN " . CORE_SCHEMA . ".app_role r ON r.app_role_id = u.app_role_id AND r.app_id = ?
        WHERE u.user_id = ? AND u.app_id = ? LIMIT 1", [AGENTRA_APP_ID, $uid, AGENTRA_APP_ID]);
    if (!$row) return null;

    return match (strtolower(trim((string)$row['role_name']))) {
        'owner'     => 'owner',
        'staff'     => 'staff',
        'sub agent' => 'sub_agent',
        'user'      => 'user',
        default     => null,
    };
}

/** 403 kecuali peran user termasuk $allowed. Sub-agent login selalu ditolak, apa pun peran di DB. */
function requireRole($conn, array $auth, array $allowed): void {
    if (findSubAgentLogin($conn, $auth) !== null) Response::forbidden();
    $role = currentRole($conn, $auth);
    if ($role === null || !in_array($role, $allowed, true)) Response::forbidden();
}

/**
 * Per-request gate for every non-public route (AC-08, AC-44). One query reads the user's token_version,
 * account status and sub-agent link together, instead of one query per check.
 *
 * - A sub-agent login may reach only its own read-only portal (subAgentMayAccess), and its link must still
 *   match the token's company, be active, and sit on an active account. This is checked on every request,
 *   so deactivating a sub-agent takes effect at once.
 * - An access token must match app_user.token_version (`tv` claim) and the account must be active, so a
 *   password reset or disable revokes the 15-minute token immediately, not when it expires.
 *
 * Tokens without a user (service tokens such as the cron token) pass. The cron token skips the version check.
 */
function enforceSessionGate($conn, string $module, string $action, string $sub_action, string $method): void {
    try {
        $auth = JWT::fromRequest();
    } catch (\Throwable $e) {
        return; // no valid user token: the module's own requireAuth() answers
    }

    $uid = trim((string)($auth['sub'] ?? ''));
    if ($uid === '') return;
    $isCron = ($auth['service'] ?? null) === 'cron';

    $row = dbOne($conn, "SELECT u.token_version, u.account_status, sa.sub_agent_id, sa.company_id AS sub_company_id, sa.status AS sub_status,
            s.session_id AS session_id, s.revoked_at AS session_revoked_at
        FROM " . CORE_SCHEMA . ".app_user u
        LEFT JOIN {app}.sub_agents sa ON u.user_id COLLATE utf8mb4_unicode_ci = sa.user_id
        LEFT JOIN {app}.user_session s ON s.session_id = ? AND s.user_id = ?
        WHERE u.user_id = ? AND u.app_id = ? LIMIT 1", [(string)($auth['sid'] ?? ''), $uid, $uid, AGENTRA_APP_ID]);
    if (!$row) {
        if ($isCron) return;
        throw ApiException::from('ERR_AUTH_002');
    }

    if ($row['sub_agent_id'] !== null) {
        if (($auth['company_id'] ?? null) !== $row['sub_company_id']
            || $row['sub_status'] !== 'active'
            || !accountIsActive($row['account_status'])) {
            throw ApiException::from('ERR_AUTH_003');
        }
        if (!subAgentMayAccess($module, $action, $sub_action, $method)) throw ApiException::from('ERR_COMMON_003');
    }

    if ($isCron) return;
    if ((int)($auth['tv'] ?? 0) !== (int)$row['token_version']) throw ApiException::from('ERR_AUTH_002');
    if (!accountIsActive($row['account_status'])) throw ApiException::from('ERR_AUTH_003');
    // FI-02: logout langsung berlaku untuk access token sesi itu. Token tanpa `sid` terbit sebelum tabel
    // sesi ada dan habis sendiri dalam 15 menit.
    if (!empty($auth['sid']) && ($row['session_id'] === null || $row['session_revoked_at'] !== null)) {
        throw ApiException::from('ERR_AUTH_002');
    }
}
