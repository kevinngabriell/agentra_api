<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// POST /api/v1/services/renewal-reminder
//
// Pemicu MANUAL dari FE ("Kirim reminder sekarang"). Hanya token user; run dibatasi ke company user.
//
// AC-22: token service/cron sudah dihapus. Cron harian berjalan lewat CLI (cron/renewal_reminder.php)
// dan tidak lagi memanggil endpoint ini. Lintas-tenant hanya ada di CLI.
//
// Setiap polis hanya ikut sekali: renewal_reminder_sent_at distempel setelah kirim berhasil.
// Kirim gagal = tetap NULL, sehingga run berikutnya mencoba lagi.

require_once __DIR__ . '/../helpers/renewal_message.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/access.php';
require_once __DIR__ . '/../helpers/renewal_reminder.php';
require_once __DIR__ . '/../notification/notification.php';

$authUser = requireAuth();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
}

$companyId = $authUser['company_id'] ?? null;
if (!$companyId) {
    jsonError('ERR_SVC_002', 403, 'Anda tidak berwenang memicu pengingat perpanjangan');
}

$conn = getConn();

// Sub-agent (portal read-only) tidak boleh memicu blast WA ke seluruh company (AC-13).
if (findSubAgentLogin($conn, $authUser) !== null) {
    jsonError('ERR_SVC_003', 403, 'Sub-agent tidak dapat memicu pengingat perpanjangan.');
}
// Peran dari app_role: hanya owner/user (AC-13). Staff tidak boleh memicu blast WA.
if (!$isService) requireRole($conn, $authUser, ROLES_OWNER);

// Lock dulu, baru rate limit: cek dan kirim tidak boleh balapan (AC-21).
if (!renewalReminderAcquireLock($conn)) {
    jsonError('ERR_SVC_004', 409, 'Pengingat perpanjangan sedang diproses. Coba lagi beberapa saat.');
}

// Rate limit: satu run per company per 10 menit.
$cidChk = mysqli_real_escape_string($conn, $companyId);
$recent = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".whatsapp_digest_logs
    WHERE company_id = '$cidChk' AND digest_type = 'renewal_reminder'
      AND sent_at > (NOW() - INTERVAL 10 MINUTE) LIMIT 1");
if ($recent && mysqli_num_rows($recent) > 0) {
    renewalReminderReleaseLock($conn);
    jsonError('ERR_SVC_005', 429, 'Pengingat perpanjangan baru saja dikirim. Tunggu sebentar sebelum mencoba lagi.');
}

$summary = renewalReminderRun($conn, [$companyId]);
renewalReminderReleaseLock($conn);
jsonResponse(200, 'Pengingat perpanjangan selesai dijalankan', $summary);
