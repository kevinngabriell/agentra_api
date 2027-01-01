<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/sub_agents.php';
require_once __DIR__ . '/../helpers/access.php';
require_once __DIR__ . '/export.php';
require_once __DIR__ . '/../helpers/subscription.php';
define('CUSTOMER_GROUPS_AS_LIBRARY', true);
require_once __DIR__ . '/../customer-groups/index.php';
require_once __DIR__ . '/overview.php';
require_once __DIR__ . '/../helpers/import.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/audit.php';

/**
 * Display name of another customer in the company that already holds this NIK or NPWP, or null.
 * Shared by the manual create/update paths and the import, so all three apply the same rule (AM-30).
 */
function customerIdentityHolder($conn, string $company_id, string $column, string $value, ?string $exceptId = null): ?string {
    if (!in_array($column, ['nik', 'npwp_company'], true)) throw new InvalidArgumentException("customerIdentityHolder: $column");
    $sql    = "SELECT display_name FROM {app}.customers WHERE company_id = ? AND $column = ?";
    $params = [$company_id, $value];
    if ($exceptId !== null) { $sql .= " AND customer_id <> ?"; $params[] = $exceptId; }
    $row = dbOne($conn, $sql . ' LIMIT 1', $params);
    return $row ? (string)$row['display_name'] : null;
}

// Body fields read as text: an array here would end as a TypeError.
const CUSTOMER_TEXT_FIELDS = [
    'customer_type', 'display_name', 'status', 'source', 'notes', 'referred_by_agent_id', 'nik', 'date_of_birth',
    'personal_phone', 'personal_whatsapp', 'personal_email', 'personal_address', 'npwp_personal', 'company_legal_name',
    'business_type', 'npwp_company', 'nib', 'operational_address', 'legal_address', 'company_phone', 'company_email',
    'pic_name', 'pic_role', 'pic_phone', 'pic_whatsapp', 'pic_email',
];
const CUSTOMER_EMAIL_FIELDS = ['personal_email', 'company_email', 'pic_email'];
const CUSTOMER_INDIVIDUAL_FIELDS = ['date_of_birth', 'personal_phone', 'personal_whatsapp', 'personal_email', 'personal_address', 'npwp_personal'];
const CUSTOMER_COMPANY_FIELDS = ['company_legal_name', 'business_type', 'npwp_company', 'nib', 'operational_address', 'legal_address',
    'company_phone', 'company_email', 'pic_name', 'pic_role', 'pic_phone', 'pic_whatsapp', 'pic_email'];
// Company fields that may not be blanked, with the error of each.
const CUSTOMER_NOT_EMPTY = [
    'company_legal_name' => ['ERR_CUST_025', 'company_legal_name tidak boleh kosong'],
    'pic_name'           => ['ERR_CUST_027', 'pic_name tidak boleh kosong'],
    'pic_phone'          => ['ERR_CUST_028', 'pic_phone tidak boleh kosong'],
    'pic_whatsapp'       => ['ERR_CUST_029', 'pic_whatsapp tidak boleh kosong'],
];

/**
 * Format rule of one field, shared by create, update and import (AM-30). Returns the problem or null.
 * Empty values pass: whether a field is required depends on the path.
 */
function customerFieldError(string $field, string $value): ?string {
    if ($value === '') return null;
    if ($field === 'nik' && (strlen($value) !== 16 || !ctype_digit($value))) return 'NIK harus 16 digit';
    if ($field === 'date_of_birth' && !isYmd($value)) return 'date_of_birth harus berformat YYYY-MM-DD';
    if (in_array($field, CUSTOMER_EMAIL_FIELDS, true) && !filter_var($value, FILTER_VALIDATE_EMAIL)) return "$field bukan email yang valid";
    return null;
}

/** Trimmed text of a field; '' when absent. */
function customerText(array $in, string $field): string {
    return trim((string)($in[$field] ?? ''));
}

/** The column values of a new customer. Every value is already validated; empty optional fields become NULL. */
function customerRow(string $company_id, string $type, array $data, string $status, string $source, string $username, string $now): array {
    $row = [
        'customer_id' => dbNewId('cust'), // AC-39: bukan ID berbasis waktu yang bisa ditebak
        'company_id' => $company_id, 'customer_type' => $type, 'status' => $status, 'source' => $source,
        'display_name' => customerText($data, 'display_name'), 'notes' => customerText($data, 'notes') ?: null,
    ];
    foreach ($type === 'individual' ? ['nik', ...CUSTOMER_INDIVIDUAL_FIELDS] : CUSTOMER_COMPANY_FIELDS as $f) {
        $v = customerText($data, $f);
        $row[$f] = $v === '' ? null : $v;
    }
    return $row + ['created_by' => $username, 'created_at' => $now];
}

/** Inserts a customer; a duplicate NIK / NPWP that slipped past the check is caught by the unique index. */
function customerInsert($conn, array $row): void {
    try {
        dbInsert($conn, 'customers', $row);
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() === 1062) jsonError('ERR_COMMON_008', 409, 'NIK atau NPWP sudah terdaftar');
        throw $e;
    }
}

// Versi teks pemberitahuan PDP yang ditampilkan di form nasabah. Ganti nilai ini setiap teks pemberitahuan berubah,
// supaya persetujuan lama bisa dilacak terhadap teks yang benar-benar dilihat nasabah.
const PDP_NOTICE_VERSION = '2026-12';

/** Mencatat persetujuan PDP (waktu, agen, versi teks). Hanya dicatat sekali; sesudah ada, nilainya tidak ditimpa. */
function pdpConsentColumns(?int $consent, ?array $existing, string $username): array {
    if ($consent !== 1 || !empty($existing['pdp_consent_at'])) return [];
    return [
        'pdp_consent_at'      => date('Y-m-d H:i:s'),
        'pdp_consent_by'      => $username,
        'pdp_consent_version' => PDP_NOTICE_VERSION,
    ];
}

// --- CREATE ---
function createCustomer($conn, $input, $username, $company_id){
    requireScalarFields($input, CUSTOMER_TEXT_FIELDS);
    foreach (['customer_type', 'display_name'] as $field) {
        if (!isset($input[$field])) {
            jsonError('ERR_COMMON_001', 422, "Field $field wajib diisi", ['fields' => [$field => 'wajib diisi']]);
        }
    }

    $type = (string)$input['customer_type'];
    if (!in_array($type, ['individual', 'company'], true)) {
        jsonError('ERR_CUST_016', 422, 'customer_type harus individual atau company');
    }
    if (customerText($input, 'display_name') === '') {
        jsonError('ERR_CUST_017', 422, 'display_name tidak boleh kosong');
    }
    $status = in_array($input['status'] ?? null, ['active', 'inactive', 'lapsed'], true) ? $input['status'] : 'active';
    $source = in_array($input['source'] ?? null, ['direct', 'referral'], true) ? $input['source'] : 'direct';
    // [NEW v1.7.0] Referring sub-agent must be an active sub-agent of this company; naming one makes the customer a referral.
    $referred_by = requireActiveSubAgentId($conn, $company_id, $input['referred_by_agent_id'] ?? null);
    if ($referred_by !== null) $source = 'referral';

    if ($type === 'individual') {
        $nik = customerText($input, 'nik');
        if ($nik === '' || customerFieldError('nik', $nik)) jsonError('ERR_CUST_018', 422, 'NIK wajib untuk individual dan harus 16 digit');
        if ($problem = customerFieldError('date_of_birth', customerText($input, 'date_of_birth'))) jsonError('ERR_CUST_019', 422, $problem);
        $identity = ['nik', $nik, 'NIK'];
    } else {
        if (customerText($input, 'company_legal_name') === '') jsonError('ERR_CUST_020', 422, 'company_legal_name wajib untuk tipe company');
        foreach (['pic_name', 'pic_phone', 'pic_whatsapp'] as $f) {
            if (customerText($input, $f) === '') jsonError('ERR_CUST_022', 422, 'pic_name, pic_phone, dan pic_whatsapp wajib untuk tipe company');
        }
        // NPWP perusahaan opsional. Tanpa NPWP tidak ada cek duplikat; index unik membolehkan banyak NULL.
        $npwp = customerText($input, 'npwp_company');
        $identity = $npwp !== '' ? ['npwp_company', $npwp, 'NPWP'] : null;
    }
    foreach (CUSTOMER_EMAIL_FIELDS as $f) {
        if ($problem = customerFieldError($f, customerText($input, $f))) jsonError('ERR_COMMON_001', 422, $problem, ['fields' => [$f => $problem]]);
    }

    $row = customerRow($company_id, $type, $input, $status, $source, (string)$username, date('Y-m-d H:i:s'));
    $row['referred_by_agent_id'] = $referred_by;
    if (array_key_exists('wa_opt_out', $input)) $row['wa_opt_out'] = inBool($input, 'wa_opt_out');
    $row += pdpConsentColumns(inBool($input, 'pdp_consent'), null, (string)$username);

    // The company row is locked so two requests cannot both pass the NIK / NPWP check.
    dbTransaction($conn, function () use ($conn, $company_id, $identity, $row) {
        lockCompanyForQuota($conn, $company_id);
        if ($identity !== null) {
            [$column, $value, $label] = $identity;
            if ($holder = customerIdentityHolder($conn, $company_id, $column, $value)) {
                jsonError('ERR_COMMON_008', 409, "$label sudah terdaftar atas nama \"$holder\"");
            }
        }
        customerInsert($conn, $row);
    });
    jsonResponse(201, 'Nasabah berhasil dibuat', ['customer_id' => $row['customer_id']]);
}

// --- GET ALL ---
/** WHERE clause of the customer list and its export. */
function customerListFilter(string $company_id, string $search, string $customer_type, string $status, bool $hasPolicy = false): array {
    $where = ['company_id = ?'];
    $args  = [$company_id];
    if ($hasPolicy) { $where[] = 'EXISTS (SELECT 1 FROM {app}.policies p WHERE p.customer_id = customers.customer_id AND p.company_id = customers.company_id)'; }
    if ($search !== '') {
        $like    = '%' . addcslashes($search, '%_\\') . '%';
        $where[] = '(display_name LIKE ? OR company_legal_name LIKE ? OR nik LIKE ? OR npwp_company LIKE ?)';
        array_push($args, $like, $like, $like, $like);
    }
    if (in_array($customer_type, ['individual', 'company'], true)) { $where[] = 'customer_type = ?'; $args[] = $customer_type; }
    if (in_array($status, ['active', 'inactive', 'lapsed'], true)) { $where[] = 'status = ?'; $args[] = $status; }
    return [implode(' AND ', $where), $args];
}

function getAllCustomers($conn, $company_id, $params = '', $customer_type = '', $status = '', $page = 1, $limit = 10, bool $hasPolicy = false){
    $page   = max(1, (int)$page);
    $limit  = min(15, max(1, (int)$limit));
    $offset = ($page - 1) * $limit;
    [$where, $args] = customerListFilter($company_id, (string)$params, (string)$customer_type, (string)$status, $hasPolicy);

    $data  = dbStringRows(dbAll($conn, "SELECT customer_id, customer_type, display_name, status, source, company_legal_name, nik, npwp_company, created_at
        FROM {app}.customers WHERE $where ORDER BY created_at DESC, customer_id LIMIT $limit OFFSET $offset", $args));
    $total = (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.customers WHERE $where", $args);

    // An empty list is a 404 ERR_COMMON_020 (listResponse).
    listResponse('Nasabah ditemukan', $data, ['total' => $total, 'page' => $page, 'limit' => $limit, 'total_pages' => ceil($total / $limit)]);
}

/** The stored row, or 404. */
function requireCustomer($conn, string $customer_id, string $company_id): array {
    if ($customer_id === '') jsonError('ERR_CUST_023', 422, 'customer_id wajib diisi');
    $row = dbOne($conn, "SELECT * FROM {app}.customers WHERE customer_id = ? AND company_id = ? LIMIT 1", [$customer_id, $company_id]);
    if ($row === null) jsonError('ERR_CUST_024', 404, 'Customer tidak ditemukan');
    return dbStringRow($row);
}

// --- GET DETAIL (with linked policies summary) ---
function getDetailCustomer($conn, $customer_id, $company_id){
    $data = requireCustomer($conn, (string)$customer_id, $company_id);

    // [NEW v1.11.0] Customer group
    $data['group_name'] = null;
    if (!empty($data['group_id'])) {
        $data['group_name'] = dbValue($conn, "SELECT name FROM {app}.customer_groups WHERE group_id = ? LIMIT 1", [$data['group_id']]);
    }

    // Linked policies summary
    $args = [$customer_id, $company_id];
    $data['policies_summary'] = [
        'total'  => (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.policies WHERE customer_id = ? AND company_id = ?", $args),
        'recent' => dbStringRows(dbAll($conn, "SELECT policy_id, policy_number, renewal_status, created_at FROM {app}.policies
            WHERE customer_id = ? AND company_id = ? ORDER BY created_at DESC LIMIT 5", $args)),
    ];

    jsonResponse(200, 'Nasabah ditemukan', $data);
}

// --- GET POLICIES OWNED BY CUSTOMER (v1.1) ---
function getCustomerPolicies($conn, $customer_id, $company_id, $params){
    requireCustomer($conn, (string)$customer_id, $company_id);

    $page   = max(1, (int)($params['page']  ?? 1));
    $limit  = min(15, max(1, (int)($params['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;

    $where = 'p.customer_id = ? AND p.company_id = ?';
    $args  = [$customer_id, $company_id];
    if (in_array($params['renewal_status'] ?? null, ['pending', 'renewed', 'lapsed', 'cancelled'], true)) {
        $where .= ' AND p.renewal_status = ?';
        $args[] = $params['renewal_status'];
    }

    $data  = dbStringRows(dbAll($conn, "SELECT p.policy_id, p.policy_number, p.product_type, p.policy_year,
            p.renewal_status, p.payment_status, p.coverage_start, p.coverage_end,
            p.sum_insured, p.premium_amount, p.commission_amount,
            p.insurer_id, i.short_name AS insurer_short_name, p.issuing_agent_id, p.created_at
        FROM {app}.policies p
        LEFT JOIN {app}.insurers i ON i.insurer_id = p.insurer_id
        WHERE $where ORDER BY p.coverage_start DESC, p.policy_id LIMIT $limit OFFSET $offset", $args));
    $total = (int)dbValue($conn, "SELECT COUNT(*) FROM {app}.policies p WHERE $where", $args);

    listResponse('Polis nasabah dimuat', $data, ['total' => $total, 'page' => $page, 'limit' => $limit, 'total_pages' => (int)ceil($total / $limit)]);
}

// --- UPDATE PROFILE FIELDS ---
function updateCustomer($conn, $customer_id, $input, $company_id, string $username = ''){
    requireScalarFields($input, CUSTOMER_TEXT_FIELDS);
    // Snapshot for the audit trail (AM-31): the diff against the row after the update.
    $before = requireCustomer($conn, (string)$customer_id, $company_id);
    $type   = $before['customer_type'];
    $set    = [];

    if (isset($input['display_name'])) {
        $set['display_name'] = customerText($input, 'display_name');
        if ($set['display_name'] === '') jsonError('ERR_CUST_017', 422, 'display_name tidak boleh kosong');
    }
    if (isset($input['notes'])) $set['notes'] = customerText($input, 'notes') ?: null;
    if (in_array($input['source'] ?? null, ['direct', 'referral'], true)) $set['source'] = $input['source'];

    // [NEW v1.7.0] Validated against sub_agents; a direct customer has no referrer, a referrer makes it a referral.
    if (array_key_exists('referred_by_agent_id', $input)) {
        $set['referred_by_agent_id'] = requireActiveSubAgentId($conn, $company_id, $input['referred_by_agent_id']);
        if ($set['referred_by_agent_id'] !== null) $set['source'] = 'referral';
    } elseif (($input['source'] ?? null) === 'direct') {
        $set['referred_by_agent_id'] = null;
    }

    foreach ($type === 'individual' ? CUSTOMER_INDIVIDUAL_FIELDS : CUSTOMER_COMPANY_FIELDS as $f) {
        if (!isset($input[$f])) continue;
        $value = customerText($input, $f);
        if ($value === '' && isset(CUSTOMER_NOT_EMPTY[$f])) jsonError(CUSTOMER_NOT_EMPTY[$f][0], 422, CUSTOMER_NOT_EMPTY[$f][1]);
        // A stored value from before the rule stays acceptable, so an unchanged full-form save still works.
        if ($value !== (string)($before[$f] ?? '') && ($problem = customerFieldError($f, $value))) {
            jsonError($f === 'date_of_birth' ? 'ERR_CUST_019' : 'ERR_COMMON_001', 422, $problem, ['fields' => [$f => $problem]]);
        }
        $set[$f] = $value === '' ? null : $value;
    }
    if (array_key_exists('wa_opt_out', $input)) $set['wa_opt_out'] = inBool($input, 'wa_opt_out');
    $set += pdpConsentColumns(inBool($input, 'pdp_consent'), $before, (string)$username);

    if (!$set) jsonError('ERR_CUST_030', 422, 'Tidak ada field yang diubah');
    $set['updated_at'] = date('Y-m-d H:i:s');

    dbTransaction($conn, function () use ($conn, $company_id, $customer_id, $set, $before) {
        $npwp = $set['npwp_company'] ?? null;
        if ($npwp !== null && $npwp !== $before['npwp_company']) {
            lockCompanyForQuota($conn, $company_id);
            if ($holder = customerIdentityHolder($conn, $company_id, 'npwp_company', $npwp, $customer_id)) {
                jsonError('ERR_COMMON_008', 409, "NPWP sudah terdaftar atas nama \"$holder\"");
            }
        }
        dbUpdate($conn, 'customers', $set, ['customer_id' => $customer_id, 'company_id' => $company_id]);
    });

    // AM-31: every change to customer PII is recorded with the old and new values (identifiers masked).
    $diff = auditDiff($before, requireCustomer($conn, $customer_id, $company_id));
    if ($diff['after']) insertAuditLog($conn, (string)$company_id, 'customer', $customer_id, 'updated', $diff['before'], $diff['after'], $username);
    jsonResponse(200, 'Nasabah berhasil diperbarui');
}

// --- UPDATE STATUS ---
function updateCustomerStatus($conn, $customer_id, $company_id, $input, string $username = ''){
    $status = $input['status'] ?? null;
    if (!in_array($status, ['active', 'inactive', 'lapsed'], true)) {
        jsonError('ERR_CUST_031', 422, 'status wajib diisi dan harus active, inactive, atau lapsed');
    }
    $old = requireCustomer($conn, (string)$customer_id, $company_id)['status'];

    dbUpdate($conn, 'customers', ['status' => $status, 'updated_at' => date('Y-m-d H:i:s')], ['customer_id' => $customer_id, 'company_id' => $company_id]);
    // AM-31: compliance-relevant status changes (e.g. inactive/lapsed) are recorded with who and when.
    if ($old !== $status) {
        insertAuditLog($conn, (string)$company_id, 'customer', $customer_id, 'status_changed', ['status' => $old], ['status' => $status], $username);
    }
    jsonResponse(200, 'Status nasabah berhasil diperbarui');
}

// --- DELETE ---
/**
 * AM-32: a customer is never hard-deleted. Policies, claims, documents, quotes, prospects and tasks point at it,
 * and KYC records must be kept (APU-PPT: at least 5 years). The row is deactivated and the action is audited (AM-31).
 * Erasure under UU PDP is a separate, recorded anonymisation process.
 */
function deleteCustomer($conn, $customer_id, $company_id, string $username = ''){
    $old = requireCustomer($conn, (string)$customer_id, $company_id)['status'];
    if ($old === 'inactive') jsonResponse(200, 'Nasabah sudah nonaktif');

    dbUpdate($conn, 'customers', ['status' => 'inactive', 'updated_at' => date('Y-m-d H:i:s')], ['customer_id' => $customer_id, 'company_id' => $company_id]);
    insertAuditLog($conn, (string)$company_id, 'customer', $customer_id, 'deactivated', ['status' => $old], ['status' => 'inactive'], $username);
    jsonResponse(200, 'Nasabah dinonaktifkan. Polis, klaim, dan dokumen KYC tetap tertaut.');
}

// --- GET FOLLOW-UPS ---
function getFollowUps($conn, $customer_id, $company_id){
    requireCustomer($conn, (string)$customer_id, $company_id);

    $page   = max(1, (int)($_GET['page'] ?? 1));
    $limit  = min(15, max(1, (int)($_GET['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;
    $from   = "FROM {app}.follow_up_logs fl JOIN {app}.policies p ON p.policy_id = fl.policy_id WHERE p.customer_id = ? AND p.company_id = ?";
    $args   = [$customer_id, $company_id];

    $data  = dbStringRows(dbAll($conn, "SELECT fl.* $from ORDER BY fl.followup_date DESC LIMIT $limit OFFSET $offset", $args));
    $total = (int)dbValue($conn, "SELECT COUNT(*) $from", $args);

    listResponse('Tindak lanjut dimuat', $data, ['total' => $total, 'page' => $page, 'limit' => $limit, 'total_pages' => (int)ceil($total / $limit)]);
}

// --- IMPORT (CSV / XLSX) ---
const CUSTOMER_IMPORT_TEMPLATE = [
    'customer_type' => 'individual', 'display_name' => 'Budi Santoso', 'status' => 'active', 'source' => 'direct', 'notes' => '',
    'nik' => '3174012345678901', 'date_of_birth' => '1990-05-17', 'npwp_personal' => '', 'personal_phone' => '081234567890',
    'personal_whatsapp' => '081234567890', 'personal_email' => 'budi@example.com', 'personal_address' => 'Jl. Merdeka No. 1, Jakarta',
    'company_legal_name' => '', 'npwp_company' => '', 'nib' => '', 'business_type' => '', 'company_phone' => '', 'company_email' => '',
    'operational_address' => '', 'legal_address' => '', 'pic_name' => '', 'pic_role' => '', 'pic_phone' => '', 'pic_whatsapp' => '', 'pic_email' => '',
];

/**
 * Validates one import row. Returns ['errors' => string[], 'row' => ?array]; row is set only when errors is empty.
 * $seen tracks NIK / NPWP values already taken in this file, on top of the ones already in the database.
 */
/** Nama kolom dalam bahasa Indonesia untuk pesan error impor. */
const CUSTOMER_IMPORT_LABELS = [
    'display_name' => 'Nama tampilan', 'nik' => 'NIK', 'npwp_company' => 'NPWP perusahaan',
    'company_legal_name' => 'Nama legal perusahaan', 'pic_name' => 'Nama PIC', 'pic_phone' => 'Telepon PIC',
    'pic_whatsapp' => 'WhatsApp PIC', 'personal_email' => 'Email pribadi', 'company_email' => 'Email perusahaan',
    'pic_email' => 'Email PIC', 'date_of_birth' => 'Tanggal lahir',
];

function validateCustomerImportRow($conn, string $company_id, string $username, string $now, array $d, array &$seen): array {
    $errors = [];
    $type = strtolower(customerText($d, 'customer_type'));
    if (!in_array($type, ['individual', 'company'], true)) $errors[] = "Tipe konsumen harus 'individual' atau 'company'";
    if (customerText($d, 'display_name') === '') $errors[] = 'Nama tampilan kosong';

    $status = strtolower(customerText($d, 'status')) ?: 'active';
    if (!in_array($status, ['active', 'inactive', 'lapsed'], true)) $errors[] = 'Status harus active, inactive, atau lapsed';
    $source = strtolower(customerText($d, 'source')) ?: 'direct';
    if (!in_array($source, ['direct', 'referral'], true)) $errors[] = 'Source harus direct atau referral';

    // Spreadsheet dates arrive in several shapes; normalise before applying the shared rule.
    $dob = customerText($d, 'date_of_birth');
    if ($dob !== '') $d['date_of_birth'] = importNormalizeDate($dob) ?? $dob;
    foreach ([...CUSTOMER_EMAIL_FIELDS, 'date_of_birth'] as $f) {
        if (customerFieldError($f, customerText($d, $f))) {
            $errors[] = $f === 'date_of_birth'
                ? 'Tanggal lahir harus berformat YYYY-MM-DD'
                : CUSTOMER_IMPORT_LABELS[$f] . ' tidak valid';
        }
    }

    $identity = null;
    if ($type === 'individual') {
        $nik = customerText($d, 'nik');
        if ($nik === '' || customerFieldError('nik', $nik)) $errors[] = 'NIK kosong atau tidak valid (harus 16 digit)';
        else $identity = ['nik', $nik, 'NIK'];
    } elseif ($type === 'company') {
        foreach (['company_legal_name', 'pic_name', 'pic_phone', 'pic_whatsapp'] as $f) {
            if (customerText($d, $f) === '') $errors[] = CUSTOMER_IMPORT_LABELS[$f] . ' wajib diisi untuk perusahaan';
        }
        if (($npwp = customerText($d, 'npwp_company')) !== '') $identity = ['npwp_company', $npwp, 'NPWP'];
    }

    $idKey = null;
    if ($identity !== null) {
        [$column, $value, $label] = $identity;
        $idKey = "$column:$value";
        if (isset($seen[$idKey])) {
            $errors[] = "$label ganda dalam file (sama dengan baris {$seen[$idKey]})";
        } elseif ($holder = customerIdentityHolder($conn, $company_id, $column, $value)) {
            $errors[] = "$label sudah terdaftar atas nama \"$holder\"";
        }
    }
    if ($errors) return ['errors' => $errors, 'row' => null];
    return ['errors' => [], 'row' => customerRow($company_id, $type, $d, $status, $source, $username, $now), 'idKey' => $idKey];
}

// POST /customers/import              multipart: file (CSV or XLSX), dry_run=1 to validate without saving
// GET  /customers/import/template     ?format=csv|xlsx
function importCustomers($conn, $company_id, $username){
    $table = importReadUpload();
    foreach (['customer_type', 'display_name'] as $required) {
        if (!in_array($required, $table['headers'], true)) {
            jsonError('ERR_CUST_015', 400, "Kolom CSV yang wajib tidak ditemukan: $required");
        }
    }
    importRequireRows($table);
    $dryRun = in_array(strtolower((string)($_POST['dry_run'] ?? '')), ['1', 'true'], true);
    $now    = date('Y-m-d H:i:s');
    $failed = [];   // [row, reason]

    // One transaction: a failure mid-import can't leave the first N rows saved while the response reports an error,
    // so the client can safely retry without creating duplicates. The company lock covers the duplicate checks.
    try {
        [$valid, $preview] = dbTransaction($conn, function () use ($conn, $company_id, $username, $table, $dryRun, $now, &$failed) {
            if (!$dryRun) lockCompanyForQuota($conn, $company_id);
            $seen = $valid = $preview = [];
            foreach ($table['rows'] as $r) {
                $res = validateCustomerImportRow($conn, $company_id, (string)$username, $now, $r['data'], $seen);
                if ($res['errors']) {
                    $failed[] = ['row' => $r['row'], 'reason' => implode('; ', $res['errors'])];
                } else {
                    $valid[$r['row']] = $res['row'];
                    if (isset($res['idKey'])) $seen[$res['idKey']] = $r['row'];
                }
                if (count($preview) < IMPORT_PREVIEW_ROWS) {
                    $preview[] = [
                        'row'           => $r['row'],
                        'customer_type' => strtolower(customerText($r['data'], 'customer_type')),
                        'display_name'  => customerText($r['data'], 'display_name'),
                        'identifier'    => customerText($r['data'], 'nik') ?: customerText($r['data'], 'npwp_company'),
                        'errors'        => $res['errors'],
                    ];
                }
            }
            // All-or-nothing: nothing is written while any row is invalid.
            if (!$dryRun && !$failed) {
                foreach ($valid as $row) dbInsert($conn, 'customers', $row);
            }
            return [$valid, $preview];
        });
    } catch (mysqli_sql_exception $e) {
        // Real error stays in the server log; the client only sees a generic reason.
        RequestLogger::setException($e);
        error_log('importCustomers exception: ' . $e->getMessage());
        Response::error('ERR_COMMON_005', 'Import gagal — tidak ada baris yang berhasil disimpan', 500);
    }

    $rejected = importRejectedException($failed);
    if (!$dryRun && $rejected) throw $rejected;

    if ($dryRun) {
        jsonResponse(200, 'Pratinjau impor', [
            'dry_run'      => true,
            'total'        => count($table['rows']),
            'valid_count'  => count($valid),
            'failed_count' => count($failed),
            'failed'       => $failed,
            'preview'      => $preview,
        ]);
    }

    $inserted = count($valid);
    jsonResponse(200, "Impor selesai. $inserted nasabah diimpor.", [
        'dry_run'      => false,
        'total'        => count($table['rows']),
        'inserted'     => $inserted,
        'failed_count' => count($failed),
        'failed'       => $failed,
    ]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────
// $action and $parts are available from the parent router (index.php via require)

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = authUserId($authUser);

if (!$company_id) {
    jsonError('ERR_CUST_032', 422, 'company_id wajib diisi');
    exit;
}

// $parts[3] = customer_id or special keyword (e.g. 'import', 'export')
// $parts[4] = sub-action (e.g. 'status', 'follow-ups', 'policies')
$customer_id = (!empty($action) && !in_array($action, ['import', 'export'], true)) ? $action : null;
$sub_action  = $parts[4] ?? '';

try {
    $conn = getConn();

    // POST /api/v1/customers/import
    if ($action === 'import' && $sub_action === 'template') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        importSendTemplate('TEMPLATE IMPORT CUSTOMER', CUSTOMER_IMPORT_TEMPLATE, ($_GET['format'] ?? 'xlsx') === 'csv' ? 'csv' : 'xlsx');

    } elseif ($method === 'POST' && $action === 'import') {
        importCustomers($conn, $company_id, $username);

    // GET /api/v1/customers/export
    } elseif ($action === 'export') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        requirePlanFeature($conn, $company_id, 'export');
        exportCustomers($conn, $company_id, $_GET, $username);

    // GET /api/v1/customers/{customer_id}/overview, /cross-sell   PUT /api/v1/customers/{customer_id}/group
    } elseif ($customer_id && $sub_action === 'overview') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        getCustomerOverview($conn, $company_id, $customer_id, $_GET);

    } elseif ($customer_id && $sub_action === 'cross-sell') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        getCustomerCrossSell($conn, $company_id, $customer_id, $_GET);

    // [v2.1.0] APU-PPT compliance and beneficial owners.
    } elseif ($customer_id && $sub_action === 'compliance') {
        require_once __DIR__ . '/compliance.php';
        if ($method === 'GET') getCustomerCompliance($conn, $company_id, $customer_id);
        elseif ($method === 'PUT') updateCustomerCompliance($conn, $company_id, $customer_id, input(), $username);
        else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');

    } elseif ($customer_id && $sub_action === 'beneficial-owners') {
        require_once __DIR__ . '/compliance.php';
        $oid = $parts[5] ?? '';
        if ($oid === '' && $method === 'POST') saveBeneficialOwner($conn, $company_id, $customer_id, null, input(), $username);
        elseif ($oid !== '' && $method === 'PUT') saveBeneficialOwner($conn, $company_id, $customer_id, $oid, input(), $username);
        elseif ($oid !== '' && $method === 'DELETE') deleteBeneficialOwner($conn, $company_id, $customer_id, $oid, $username);
        else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');

    } elseif ($customer_id && $sub_action === 'group') {
        if ($method !== 'PUT') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        setCustomerGroup($conn, $company_id, $customer_id, input(), $username);

    // PUT /api/v1/customers/{customer_id}/status
    } elseif ($customer_id && $sub_action === 'status') {
        if ($method !== 'PUT') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        updateCustomerStatus($conn, $customer_id, $company_id, $input, $username);

    // GET /api/v1/customers/{customer_id}/follow-ups
    } elseif ($customer_id && $sub_action === 'follow-ups') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        getFollowUps($conn, $customer_id, $company_id);

    // GET /api/v1/customers/{customer_id}/policies
    } elseif ($customer_id && $sub_action === 'policies') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        getCustomerPolicies($conn, $customer_id, $company_id, $_GET);

    // /api/v1/customers/{customer_id}
    } elseif ($customer_id) {
        switch ($method) {
            case 'GET':
                getDetailCustomer($conn, $customer_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateCustomer($conn, $customer_id, $input, $company_id, $username);
                break;
            case 'DELETE':
                requireRole($conn, $authUser, ROLES_OWNER); // AM-12: hapus nasabah hanya owner/user
                deleteCustomer($conn, $customer_id, $company_id, $username);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }

    // /api/v1/customers
    } else {
        switch ($method) {
            case 'GET':
                $params        = $_GET['params'] ?? '';
                $customer_type = $_GET['customer_type'] ?? '';
                $status        = $_GET['status'] ?? '';
                $page          = max(1, (int)($_GET['page'] ?? 1));
                $limit         = min(15, max(1, (int)($_GET['limit'] ?? 15)));
                // has_policy=1: only nasabah with at least one policy (used by pickers that need a polis).
                $hasPolicy     = ($_GET['has_policy'] ?? '') === '1';
                getAllCustomers($conn, $company_id, $params, $customer_type, $status, $page, $limit, $hasPolicy);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createCustomer($conn, $input, $username, $company_id);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }
    }

} catch (ApiException $e) {
    throw $e;
} catch (\Throwable $e) {
    RequestLogger::setException($e);
    error_log($e->getMessage());
    Response::internalError();
}
