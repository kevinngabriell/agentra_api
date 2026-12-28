<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/phone.php';
require_once __DIR__ . '/../helpers/access.php';

// --- US-001: GET /api/v1/users/me ---
function getMe($conn, $user_id) {
    $user_id = mysqli_real_escape_string($conn, $user_id);
    $result = mysqli_query($conn, "SELECT user_id, username, first_name, email, phone_number, language, app_role_id, account_status, created_at, updated_at FROM " . CORE_SCHEMA . ".app_user WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");

    if (!$result || mysqli_num_rows($result) === 0) {
        jsonError('ERR_USER_019', 404, 'User tidak ditemukan');
    }

    jsonResponse(200, 'Profil pengguna dimuat', mysqli_fetch_assoc($result));
}

// --- US-002: PUT /api/v1/users/me ---
function updateMe($conn, $user_id, $input) {
    $user_id = mysqli_real_escape_string($conn, $user_id);

    $check = mysqli_query($conn, "SELECT phone_number FROM " . CORE_SCHEMA . ".app_user WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonError('ERR_USER_019', 404, 'User tidak ditemukan');
    }
    $current = mysqli_fetch_assoc($check);

    $updates = [];

    if (isset($input['first_name'])) {
        $first_name = trim(mysqli_real_escape_string($conn, $input['first_name']));
        if ($first_name === '') {
            jsonError('ERR_USER_020', 422, 'first_name tidak boleh kosong');
        }
        $updates[] = "first_name = '$first_name'";
    }

    // AC-09 + AC-11: the phone number is the reset-password channel, so changing it requires the
    // current password, must be a valid Indonesian mobile number (stored as 62xxxxxxxxxx), and must
    // not belong to another Agentra account.
    if (isset($input['phone_number'])) {
        $rawPhone = trim((string)$input['phone_number']);
        $newPhone = $rawPhone === '' ? null : normalizeIdPhone($rawPhone);
        // Compare normalised: legacy rows may still hold "08..." while the form sends "62...".
        $oldPhone = $current['phone_number'] ? normalizeIdPhone($current['phone_number']) : null;

        if ($rawPhone !== '' && $newPhone === null) {
            jsonError('ERR_USER_021', 422, 'phone_number bukan nomor HP Indonesia yang valid');
        }

        if ($newPhone !== $oldPhone) {
            $currentPassword = (string)($input['current_password'] ?? '');
            if ($currentPassword === '') {
                jsonError('ERR_USER_022', 422, 'current_password wajib diisi untuk mengubah phone_number');
            }
            $pw = mysqli_query($conn, "SELECT password FROM " . CORE_SCHEMA . ".app_user WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");
            $pwRow = $pw ? mysqli_fetch_assoc($pw) : null;
            if (!$pwRow || !password_verify($currentPassword, $pwRow['password'])) {
                jsonError('ERR_USER_023', 401, 'Password saat ini salah');
            }

            if ($newPhone !== null) {
                $newEsc = mysqli_real_escape_string($conn, $newPhone);
                $dup = mysqli_query($conn, "SELECT 1 FROM " . CORE_SCHEMA . ".app_user WHERE app_id = '" . AGENTRA_APP_ID . "' AND phone_number = '$newEsc' AND user_id <> '$user_id' LIMIT 1");
                if ($dup && mysqli_num_rows($dup) > 0) {
                    jsonError('ERR_USER_024', 409, 'Nomor telepon sudah digunakan akun lain');
                }
            }
        }

        $updates[] = "phone_number = " . ($newPhone !== null ? "'" . mysqli_real_escape_string($conn, $newPhone) . "'" : "NULL");
    }

    if (isset($input['language'])) {
        $lang = trim(mysqli_real_escape_string($conn, $input['language']));
        if ($lang !== '') {
            $updates[] = "language = '$lang'";
        }
    }

    if (empty($updates)) {
        jsonError('ERR_USER_025', 422, 'Tidak ada field yang diubah');
    }

    $updates[] = "updated_by = '$user_id'";

    if (mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET " . implode(', ', $updates) . " WHERE user_id = '$user_id'")) {
        jsonResponse(200, 'Profil berhasil diperbarui');
    } else {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
}

// --- US-003: PUT /api/v1/users/me/password ---
function changePassword($conn, $user_id, $input) {
    $user_id = mysqli_real_escape_string($conn, $user_id);

    // Tidak di-trim (AC-26): spasi di awal/akhir adalah bagian dari password, sama dengan login.
    $current_password = (string)($input['current_password'] ?? '');
    $new_password     = (string)($input['new_password'] ?? '');

    if ($current_password === '' || $new_password === '') {
        jsonError('ERR_USER_026', 422, 'current_password dan new_password wajib diisi');
    }

    if (strlen($new_password) < PASSWORD_MIN_LENGTH) {
        jsonError('ERR_AUTH_007', 422, 'Password minimal ' . PASSWORD_MIN_LENGTH . ' karakter');
    }

    // AC-07: a stolen access token must not be able to brute-force current_password.
    require_once __DIR__ . '/../helpers/rate_limit.php';
    require_once __DIR__ . '/../helpers/password.php';
    rateLimitHit($conn, 'changepw:user:' . $user_id, 10, 900);

    $result = mysqli_query($conn, "SELECT password, email FROM " . CORE_SCHEMA . ".app_user WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonError('ERR_USER_019', 404, 'User tidak ditemukan');
    }

    $user = mysqli_fetch_assoc($result);
    if (!password_verify($current_password, $user['password'])) {
        jsonError('ERR_USER_023', 401, 'Password saat ini salah');
    }

    // Aturan yang sama dengan register dan reset: password tidak boleh memuat localpart email (AC-26).
    if (passwordContainsEmailLocalpart($new_password, (string)($user['email'] ?? ''))) {
        jsonError('ERR_USER_027', 422, 'Password tidak boleh memuat bagian email Anda');
    }

    $hashed = password_hash($new_password, PASSWORD_DEFAULT);
    $hashed = mysqli_real_escape_string($conn, $hashed);

    // token_version + 1 revokes every issued token, including this session's (AC-08). The client
    // has to sign in again after a password change.
    if (mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET password = '$hashed', token_version = token_version + 1, updated_by = '$user_id' WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "'")) {
        jsonResponse(200, 'Password berhasil diubah');
    } else {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }
}

// --- US-004b: GET /api/v1/users/me/notification-settings [NEW v1.1] ---
function getNotificationSettings($conn, $company_id) {
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $result = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".notification_settings WHERE company_id = '$company_id' LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonError('ERR_USER_028', 404, 'Pengaturan notifikasi belum dikonfigurasi');
    }

    $row = mysqli_fetch_assoc($result);
    $row['daily_digest_enabled']   = (bool)(int)$row['daily_digest_enabled'];
    $row['monthly_digest_enabled'] = (bool)(int)$row['monthly_digest_enabled'];
    $row['renewal_reminder_days']  = (int)$row['renewal_reminder_days'];
    $row['customer_renewal_wa_enabled'] = (bool)(int)$row['customer_renewal_wa_enabled']; // [v2.4.0]

    jsonResponse(200, 'Pengaturan notifikasi dimuat', $row);
}

/** Boolean dari JSON/form: true/false, 1/0, "true"/"false" (AC-46). Null jika bukan boolean. */
function notifBool(mixed $v): ?int {
    $b = filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $b === null ? null : ($b ? 1 : 0);
}

// --- US-004: PUT /api/v1/users/me/notification-settings ---
function updateNotificationSettings($conn, $user_id, $company_id, $input) {
    $user_id    = mysqli_real_escape_string($conn, $user_id);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $check = mysqli_query($conn, "SELECT setting_id FROM " . APP_SCHEMA . ".notification_settings WHERE company_id = '$company_id' LIMIT 1");
    if (!$check) {
        jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
    }

    // AC-46: "false" sebagai string dulu dibaca true karena `? 1 : 0`. Sekarang di-parse dan ditolak
    // jika bukan boolean, dan dipakai sama untuk jalur update maupun setup pertama.
    $flags = [];
    foreach (['daily_digest_enabled', 'monthly_digest_enabled', 'customer_renewal_wa_enabled'] as $flag) {
        if (!isset($input[$flag])) continue;
        $b = notifBool($input[$flag]);
        if ($b === null) {
            jsonError('ERR_COMMON_001', 422, "$flag harus berupa boolean", ['fields' => [$flag => 'harus boolean']]);
        }
        $flags[$flag] = $b;
    }

    $updates = [];

    if (isset($flags['daily_digest_enabled'])) {
        $updates[] = "daily_digest_enabled = {$flags['daily_digest_enabled']}";
    }

    if (isset($input['daily_digest_time'])) {
        $t = trim(mysqli_real_escape_string($conn, $input['daily_digest_time']));
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $t)) {
            jsonError('ERR_USER_029', 422, 'daily_digest_time harus berformat HH:MM atau HH:MM:SS');
        }
        $updates[] = "daily_digest_time = '$t'";
    }

    if (isset($input['daily_days_of_week'])) {
        $days = trim(mysqli_real_escape_string($conn, $input['daily_days_of_week']));
        if (!preg_match('/^[1-7](,[1-7])*$/', $days)) {
            jsonError('ERR_USER_030', 422, 'daily_days_of_week harus daftar angka 1 sampai 7 dipisah koma');
        }
        $updates[] = "daily_days_of_week = '$days'";
    }

    if (isset($flags['monthly_digest_enabled'])) {
        $updates[] = "monthly_digest_enabled = {$flags['monthly_digest_enabled']}";
    }

    // [v2.4.0] Pengingat perpanjangan ke nasabah. Default mati; hanya berlaku bila fitur WhatsApp paket aktif.
    if (isset($flags['customer_renewal_wa_enabled'])) {
        $updates[] = "customer_renewal_wa_enabled = {$flags['customer_renewal_wa_enabled']}";
    }

    if (isset($input['monthly_digest_day'])) {
        $day = (int)$input['monthly_digest_day'];
        if ($day < 1 || $day > 28) {
            jsonError('ERR_USER_031', 422, 'monthly_digest_day harus antara 1 dan 28');
        }
        $updates[] = "monthly_digest_day = $day";
    }

    if (isset($input['monthly_digest_time'])) {
        $t = trim(mysqli_real_escape_string($conn, $input['monthly_digest_time']));
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $t)) {
            jsonError('ERR_USER_032', 422, 'monthly_digest_time harus berformat HH:MM atau HH:MM:SS');
        }
        $updates[] = "monthly_digest_time = '$t'";
    }

    // AC-46: nomor disimpan dalam bentuk 62xxxxxxxxxx yang sama dengan profil (helpers/phone.php).
    if (isset($input['whatsapp_target_number'])) {
        $wa = normalizeIdPhone(trim((string)$input['whatsapp_target_number']));
        if ($wa === null) {
            jsonError('ERR_USER_033', 422, 'whatsapp_target_number bukan nomor HP Indonesia yang valid');
        }
        $updates[] = "whatsapp_target_number = '$wa'";
    }

    // [NEW v1.1] Days before coverage_end to trigger the automatic renewal WA reminder to the agent.
    if (isset($input['renewal_reminder_days'])) {
        $days = (int)$input['renewal_reminder_days'];
        if ($days < 1 || $days > 90) {
            jsonError('ERR_USER_034', 422, 'renewal_reminder_days harus antara 1 dan 90');
        }
        $updates[] = "renewal_reminder_days = $days";
    }

    // [NEW v1.1] Agent-editable default message for the manual "Send WhatsApp" renewal action.
    // Placeholders: {customer_name} {policy_number} {product_type} {insurer_name} {coverage_end} {days_until_expiry}
    if (isset($input['renewal_wa_message_template'])) {
        $tpl = trim($input['renewal_wa_message_template']);
        $updates[] = $tpl !== ''
            ? "renewal_wa_message_template = '" . mysqli_real_escape_string($conn, $tpl) . "'"
            : "renewal_wa_message_template = NULL";
    }

    if (mysqli_num_rows($check) > 0) {
        if (empty($updates)) {
            jsonError('ERR_USER_025', 422, 'Tidak ada field yang diubah');
        }

        $updates[] = "updated_by = '$user_id'";

        if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".notification_settings SET " . implode(', ', $updates) . " WHERE company_id = '$company_id'")) {
            jsonResponse(200, 'Pengaturan notifikasi berhasil diperbarui');
        } else {
            jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
        }
    } else {
        // First-time setup — whatsapp_target_number is mandatory
        if (!isset($input['whatsapp_target_number']) || trim((string)$input['whatsapp_target_number']) === '') {
            jsonError('ERR_USER_035', 422, 'whatsapp_target_number wajib diisi untuk pengaturan awal');
        }
        $wa = normalizeIdPhone(trim((string)$input['whatsapp_target_number']));
        if ($wa === null) {
            jsonError('ERR_USER_033', 422, 'whatsapp_target_number bukan nomor HP Indonesia yang valid');
        }

        $setting_id      = 'notif_' . bin2hex(random_bytes(10)); // AC-39
        $daily_enabled   = $flags['daily_digest_enabled']   ?? 1;
        $daily_time      = isset($input['daily_digest_time'])     ? trim(mysqli_real_escape_string($conn, $input['daily_digest_time']))  : '08:00:00';
        $daily_days      = isset($input['daily_days_of_week'])    ? trim(mysqli_real_escape_string($conn, $input['daily_days_of_week'])) : '1,2,3,4,5,6';
        $monthly_enabled = $flags['monthly_digest_enabled'] ?? 1;
        $monthly_day     = isset($input['monthly_digest_day'])    ? (int)$input['monthly_digest_day'] : 1;
        $monthly_time    = isset($input['monthly_digest_time'])   ? trim(mysqli_real_escape_string($conn, $input['monthly_digest_time'])) : '08:00:00';
        // [NEW v1.1]
        $reminder_days   = isset($input['renewal_reminder_days'])     ? max(1, min(90, (int)$input['renewal_reminder_days'])) : 30;
        $wa_template     = isset($input['renewal_wa_message_template']) && trim($input['renewal_wa_message_template']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['renewal_wa_message_template'])) . "'"
            : 'NULL';

        $customer_renewal_enabled = $flags['customer_renewal_wa_enabled'] ?? 0; // [v2.4.0]

        $sql = "INSERT INTO " . APP_SCHEMA . ".notification_settings
            (setting_id, company_id, user_id, daily_digest_enabled, daily_digest_time, daily_days_of_week, monthly_digest_enabled, monthly_digest_day, monthly_digest_time, whatsapp_target_number, renewal_reminder_days, renewal_wa_message_template, customer_renewal_wa_enabled, updated_by)
            VALUES
            ('$setting_id', '$company_id', '$user_id', $daily_enabled, '$daily_time', '$daily_days', $monthly_enabled, $monthly_day, '$monthly_time', '$wa', $reminder_days, $wa_template, $customer_renewal_enabled, '$user_id')";

        if (mysqli_query($conn, $sql)) {
            jsonResponse(201, 'Pengaturan notifikasi berhasil dibuat');
        } else {
            jsonError('ERR_COMMON_005', 500, 'Terjadi kesalahan pada server. Tim kami telah diberi notifikasi.', ['error' => mysqli_error($conn)]);
        }
    }
}

// --- GET / PUT /api/v1/users/me/agency-profile (FF-10): identity and bank account printed on invoices ---
const AGENCY_PROFILE_FIELDS = [
    'agency_name' => 150, 'address' => 300, 'phone' => 30, 'email' => 150,
    'bank_name' => 100, 'bank_account_number' => 40, 'bank_account_name' => 150,
];

function getAgencyProfile($conn, string $company_id): void {
    $cols = implode(', ', array_keys(AGENCY_PROFILE_FIELDS));
    $row  = dbOne($conn, "SELECT $cols FROM {app}.agency_profiles WHERE company_id = ?", [$company_id]);
    jsonResponse(200, 'Profil agensi dimuat', $row ?? array_fill_keys(array_keys(AGENCY_PROFILE_FIELDS), null));
}

// A full replace: a field left out or empty is stored as NULL.
function updateAgencyProfile($conn, string $user_id, string $company_id, array $input): void {
    $row = [];
    foreach (AGENCY_PROFILE_FIELDS as $field => $max) $row[$field] = inText($input, $field, $max);
    if ($row['email'] !== null && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
        throw ApiException::from('ERR_V21_001', ['field' => 'email']);
    }
    if ($row['bank_account_number'] !== null && !preg_match('/^[0-9][0-9 .-]*$/', $row['bank_account_number'])) {
        throw ApiException::from('ERR_V21_001', ['field' => 'bank_account_number']);
    }
    $cols = array_keys($row);
    dbExec($conn, 'INSERT INTO {app}.agency_profiles (company_id, ' . implode(', ', $cols) . ', updated_by) VALUES (' . implode(', ', array_fill(0, count($cols) + 2, '?')) . ')
        ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn($c) => "$c = VALUES($c)", [...$cols, 'updated_by'])),
        [$company_id, ...array_values($row), $user_id]);
    jsonResponse(200, 'Profil agensi disimpan', $row);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────
$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$user_id    = authUserId($authUser);
$company_id = $authUser['company_id'] ?? null;

// $action  = $parts[3] (e.g. 'me')
// $parts[4] = sub-action (e.g. 'password', 'notification-settings')
$sub_action = $parts[4] ?? '';

if ($action !== 'me') {
    jsonError('ERR_COMMON_002', 404, 'Rute tidak ditemukan');
}

try {
    $conn = getConn();

    if ($sub_action === 'password') {
        if ($method !== 'PUT') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        $input = input();
        changePassword($conn, $user_id, $input);

    } elseif ($sub_action === 'agency-profile') {
        if (!$company_id) { jsonError('ERR_USER_036', 422, 'company_id wajib diisi'); }
        if ($method === 'GET') {
            getAgencyProfile($conn, $company_id);
        } elseif ($method === 'PUT') {
            requireRole($conn, $authUser, ROLES_OWNER); // the bank account customers are told to pay into
            updateAgencyProfile($conn, $user_id, $company_id, input());
        } else {
            jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }

    } elseif ($sub_action === 'notification-settings') {
        if (!$company_id) { jsonError('ERR_USER_036', 422, 'company_id wajib diisi'); }
        if ($method === 'GET') {
            getNotificationSettings($conn, $company_id);
        } elseif ($method === 'PUT') {
            requireRole($conn, $authUser, ROLES_OWNER); // AC-46: pengaturan notifikasi company hanya owner/user
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updateNotificationSettings($conn, $user_id, $company_id, $input);
        } else {
            jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }

    } elseif ($sub_action === '') {
        switch ($method) {
            case 'GET':
                getMe($conn, $user_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateMe($conn, $user_id, $input);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }

    } else {
        jsonError('ERR_COMMON_002', 404, 'Rute tidak ditemukan');
    }

} catch (ApiException $e) {
    throw $e; // validation errors keep their own status (global handler)
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log($e->getMessage());
    Response::internalError();
}
