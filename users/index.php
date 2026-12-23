<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/phone.php';

// --- US-001: GET /api/v1/users/me ---
function getMe($conn, $user_id) {
    $user_id = mysqli_real_escape_string($conn, $user_id);
    $result = mysqli_query($conn, "SELECT user_id, username, first_name, email, phone_number, language, app_role_id, account_status, created_at, updated_at FROM " . CORE_SCHEMA . ".app_user WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");

    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'User not found');
        return;
    }

    jsonResponse(200, 'User profile retrieved', mysqli_fetch_assoc($result));
}

// --- US-002: PUT /api/v1/users/me ---
function updateMe($conn, $user_id, $input) {
    $user_id = mysqli_real_escape_string($conn, $user_id);

    $check = mysqli_query($conn, "SELECT phone_number FROM " . CORE_SCHEMA . ".app_user WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'User not found');
        return;
    }
    $current = mysqli_fetch_assoc($check);

    $updates = [];

    if (isset($input['first_name'])) {
        $first_name = trim(mysqli_real_escape_string($conn, $input['first_name']));
        if ($first_name === '') {
            jsonResponse(400, 'first_name cannot be empty');
            return;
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
            jsonResponse(400, 'phone_number is not a valid Indonesian mobile number');
            return;
        }

        if ($newPhone !== $oldPhone) {
            $currentPassword = (string)($input['current_password'] ?? '');
            if ($currentPassword === '') {
                jsonResponse(422, 'current_password is required to change phone_number');
                return;
            }
            $pw = mysqli_query($conn, "SELECT password FROM " . CORE_SCHEMA . ".app_user WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");
            $pwRow = $pw ? mysqli_fetch_assoc($pw) : null;
            if (!$pwRow || !password_verify($currentPassword, $pwRow['password'])) {
                jsonResponse(401, 'Current password is incorrect');
                return;
            }

            if ($newPhone !== null) {
                $newEsc = mysqli_real_escape_string($conn, $newPhone);
                $dup = mysqli_query($conn, "SELECT 1 FROM " . CORE_SCHEMA . ".app_user WHERE app_id = '" . AGENTRA_APP_ID . "' AND phone_number = '$newEsc' AND user_id <> '$user_id' LIMIT 1");
                if ($dup && mysqli_num_rows($dup) > 0) {
                    jsonResponse(409, 'Nomor telepon sudah digunakan akun lain');
                    return;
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
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $updates[] = "updated_by = '$user_id'";

    if (mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET " . implode(', ', $updates) . " WHERE user_id = '$user_id'")) {
        jsonResponse(200, 'Profile updated successfully');
    } else {
        jsonResponse(500, 'Failed to update profile', ['error' => mysqli_error($conn)]);
    }
}

// --- US-003: PUT /api/v1/users/me/password ---
function changePassword($conn, $user_id, $input) {
    $user_id = mysqli_real_escape_string($conn, $user_id);

    // Tidak di-trim (AC-26): spasi di awal/akhir adalah bagian dari password, sama dengan login.
    $current_password = (string)($input['current_password'] ?? '');
    $new_password     = (string)($input['new_password'] ?? '');

    if ($current_password === '' || $new_password === '') {
        jsonResponse(400, 'current_password and new_password are required');
        return;
    }

    if (strlen($new_password) < PASSWORD_MIN_LENGTH) {
        jsonResponse(400, 'new_password must be at least ' . PASSWORD_MIN_LENGTH . ' characters');
        return;
    }

    // AC-07: a stolen access token must not be able to brute-force current_password.
    require_once __DIR__ . '/../helpers/rate_limit.php';
    require_once __DIR__ . '/../helpers/password.php';
    rateLimitHit($conn, 'changepw:user:' . $user_id, 10, 900);

    $result = mysqli_query($conn, "SELECT password, email FROM " . CORE_SCHEMA . ".app_user WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "' LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'User not found');
        return;
    }

    $user = mysqli_fetch_assoc($result);
    if (!password_verify($current_password, $user['password'])) {
        jsonResponse(401, 'Current password is incorrect');
        return;
    }

    // Aturan yang sama dengan register dan reset: password tidak boleh memuat localpart email (AC-26).
    if (passwordContainsEmailLocalpart($new_password, (string)($user['email'] ?? ''))) {
        jsonResponse(400, 'Password must not contain your email localpart');
        return;
    }

    $hashed = password_hash($new_password, PASSWORD_DEFAULT);
    $hashed = mysqli_real_escape_string($conn, $hashed);

    // token_version + 1 revokes every issued token, including this session's (AC-08). The client
    // has to sign in again after a password change.
    if (mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET password = '$hashed', token_version = token_version + 1, updated_by = '$user_id' WHERE user_id = '$user_id' AND app_id = '" . AGENTRA_APP_ID . "'")) {
        jsonResponse(200, 'Password changed successfully');
    } else {
        jsonResponse(500, 'Failed to change password', ['error' => mysqli_error($conn)]);
    }
}

// --- US-004b: GET /api/v1/users/me/notification-settings [NEW v1.1] ---
function getNotificationSettings($conn, $company_id) {
    $company_id = mysqli_real_escape_string($conn, $company_id);

    $result = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".notification_settings WHERE company_id = '$company_id' LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Notification settings not configured yet');
        return;
    }

    $row = mysqli_fetch_assoc($result);
    $row['daily_digest_enabled']   = (bool)(int)$row['daily_digest_enabled'];
    $row['monthly_digest_enabled'] = (bool)(int)$row['monthly_digest_enabled'];
    $row['renewal_reminder_days']  = (int)$row['renewal_reminder_days'];

    jsonResponse(200, 'Notification settings retrieved', $row);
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
        jsonResponse(500, 'Database error', ['error' => mysqli_error($conn)]);
        return;
    }

    // AC-46: "false" sebagai string dulu dibaca true karena `? 1 : 0`. Sekarang di-parse dan ditolak
    // jika bukan boolean, dan dipakai sama untuk jalur update maupun setup pertama.
    $flags = [];
    foreach (['daily_digest_enabled', 'monthly_digest_enabled'] as $flag) {
        if (!isset($input[$flag])) continue;
        $b = notifBool($input[$flag]);
        if ($b === null) {
            jsonResponse(400, "$flag must be a boolean");
            return;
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
            jsonResponse(400, 'daily_digest_time must be in HH:MM or HH:MM:SS format');
            return;
        }
        $updates[] = "daily_digest_time = '$t'";
    }

    if (isset($input['daily_days_of_week'])) {
        $days = trim(mysqli_real_escape_string($conn, $input['daily_days_of_week']));
        if (!preg_match('/^[1-7](,[1-7])*$/', $days)) {
            jsonResponse(400, 'daily_days_of_week must be comma-separated values between 1 and 7');
            return;
        }
        $updates[] = "daily_days_of_week = '$days'";
    }

    if (isset($flags['monthly_digest_enabled'])) {
        $updates[] = "monthly_digest_enabled = {$flags['monthly_digest_enabled']}";
    }

    if (isset($input['monthly_digest_day'])) {
        $day = (int)$input['monthly_digest_day'];
        if ($day < 1 || $day > 28) {
            jsonResponse(400, 'monthly_digest_day must be between 1 and 28');
            return;
        }
        $updates[] = "monthly_digest_day = $day";
    }

    if (isset($input['monthly_digest_time'])) {
        $t = trim(mysqli_real_escape_string($conn, $input['monthly_digest_time']));
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $t)) {
            jsonResponse(400, 'monthly_digest_time must be in HH:MM or HH:MM:SS format');
            return;
        }
        $updates[] = "monthly_digest_time = '$t'";
    }

    // AC-46: nomor disimpan dalam bentuk 62xxxxxxxxxx yang sama dengan profil (helpers/phone.php).
    if (isset($input['whatsapp_target_number'])) {
        $wa = normalizeIdPhone(trim((string)$input['whatsapp_target_number']));
        if ($wa === null) {
            jsonResponse(400, 'whatsapp_target_number is not a valid Indonesian mobile number');
            return;
        }
        $updates[] = "whatsapp_target_number = '$wa'";
    }

    // [NEW v1.1] Days before coverage_end to trigger the automatic renewal WA reminder to the agent.
    if (isset($input['renewal_reminder_days'])) {
        $days = (int)$input['renewal_reminder_days'];
        if ($days < 1 || $days > 90) {
            jsonResponse(400, 'renewal_reminder_days must be between 1 and 90');
            return;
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
            jsonResponse(400, 'No fields provided for update');
            return;
        }

        $updates[] = "updated_by = '$user_id'";

        if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".notification_settings SET " . implode(', ', $updates) . " WHERE company_id = '$company_id'")) {
            jsonResponse(200, 'Notification settings updated successfully');
        } else {
            jsonResponse(500, 'Failed to update notification settings', ['error' => mysqli_error($conn)]);
        }
    } else {
        // First-time setup — whatsapp_target_number is mandatory
        if (!isset($input['whatsapp_target_number']) || trim((string)$input['whatsapp_target_number']) === '') {
            jsonResponse(400, 'whatsapp_target_number is required for initial setup');
            return;
        }
        $wa = normalizeIdPhone(trim((string)$input['whatsapp_target_number']));
        if ($wa === null) {
            jsonResponse(400, 'whatsapp_target_number is not a valid Indonesian mobile number');
            return;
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

        $sql = "INSERT INTO " . APP_SCHEMA . ".notification_settings
            (setting_id, company_id, user_id, daily_digest_enabled, daily_digest_time, daily_days_of_week, monthly_digest_enabled, monthly_digest_day, monthly_digest_time, whatsapp_target_number, renewal_reminder_days, renewal_wa_message_template, updated_by)
            VALUES
            ('$setting_id', '$company_id', '$user_id', $daily_enabled, '$daily_time', '$daily_days', $monthly_enabled, $monthly_day, '$monthly_time', '$wa', $reminder_days, $wa_template, '$user_id')";

        if (mysqli_query($conn, $sql)) {
            jsonResponse(201, 'Notification settings created successfully');
        } else {
            jsonResponse(500, 'Failed to create notification settings', ['error' => mysqli_error($conn)]);
        }
    }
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
    jsonResponse(404, 'Route not found');
}

try {
    $conn = getConn();

    if ($sub_action === 'password') {
        if ($method !== 'PUT') { jsonResponse(405, 'Method Not Allowed'); }
        $input = input();
        changePassword($conn, $user_id, $input);

    } elseif ($sub_action === 'notification-settings') {
        if (!$company_id) { jsonResponse(400, 'company_id is required'); }
        if ($method === 'GET') {
            getNotificationSettings($conn, $company_id);
        } elseif ($method === 'PUT') {
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updateNotificationSettings($conn, $user_id, $company_id, $input);
        } else {
            jsonResponse(405, 'Method Not Allowed');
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
                jsonResponse(405, 'Method Not Allowed');
        }

    } else {
        jsonResponse(404, 'Route not found');
    }

} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log($e->getMessage());
    Response::internalError();
}
