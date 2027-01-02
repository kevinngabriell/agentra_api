<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// [NEW v1.8.0] Bulk policy import (CSV / XLSX).
//   POST /policies/import                multipart: file, dry_run=1 to validate without saving
//   GET  /policies/import/template       ?format=csv|xlsx
//
// Each row becomes a policy with its commission record and a 'policy_created' log entry, exactly as
// POST /policies would create it (renewal pending, payment unpaid). Customers are matched by
// customer_identifier (NIK or NPWP) or, failing that, by an unambiguous exact customer_name; insurers by
// short name, agent code or full name. Coverage breakdowns, risk details and risk location are not imported.

require_once __DIR__ . '/../helpers/import.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/policy_rate.php';
require_once __DIR__ . '/../helpers/policy_import.php';

const POLICY_IMPORT_TEMPLATE = [
    'policy_number' => '010-2026-000123', 'customer_identifier' => '3174012345678901', 'customer_name' => '',
    'insurer' => 'ACA', 'product_type' => 'fire', 'coverage_start' => '2026-01-01', 'coverage_end' => '2027-01-01',
    'sum_insured' => '500000000', 'premium_amount' => '2500000', 'commission_rate' => '', 'commission_tax_rate' => '',
    'materai_amount' => '0', 'biaya_polis' => '0', 'diskon' => '0', 'object_insured' => 'Ruko 2 lantai', 'insured_name' => '', 'notes' => '',
];

/** Header check shared by the sync import and the job enqueue. Replies 400/422 and exits when a column is missing. */
function policyImportCheckHeaders(array $table): void {
    foreach (['policy_number', 'insurer', 'product_type', 'coverage_start', 'coverage_end', 'sum_insured', 'premium_amount'] as $required) {
        if (!in_array($required, $table['headers'], true)) jsonError('ERR_CUST_015', 400, "Kolom wajib tidak ditemukan: $required");
    }
    if (!in_array('customer_identifier', $table['headers'], true) && !in_array('customer_name', $table['headers'], true)) {
        jsonError('ERR_POLICY_037', 422, 'Kolom customer wajib tidak ditemukan: customer_identifier atau customer_name');
    }
}

function importPolicies($conn, string $company_id, string $username): void {
    $table = importReadUpload();
    policyImportCheckHeaders($table);
    importRequireRows($table);
    $dryRun = in_array(strtolower((string)($_POST['dry_run'] ?? '')), ['1', 'true'], true);

    $v = policyImportValidateRows($conn, $company_id, $table['rows'], policyImportLookups($conn, $company_id));
    $valid  = $v['valid'];
    $failed = $v['failed'];

    if ($dryRun) {
        jsonResponse(200, 'Pratinjau impor', [
            'dry_run' => true, 'total' => count($table['rows']), 'valid_count' => count($valid),
            'failed_count' => count($failed), 'failed' => $failed, 'preview' => $v['preview'],
        ]);
    }
    // All-or-nothing: a single invalid row rejects the file before anything is written.
    if ($rejected = importRejectedException($failed)) throw $rejected;

    $inserted = 0;
    mysqli_begin_transaction($conn);
    try {
        // AC-43: kuota dicek dan dikunci dalam transaksi yang sama dengan insert.
        lockCompanyForQuota($conn, $company_id);
        assertPolicyQuota($conn, $company_id, count($valid));
        $inserted = policyImportInsertBatch($conn, $company_id, $username, $valid, $failed);
        // A database error on any row also rolls the whole file back.
        if ($rejected = importRejectedException($failed)) throw $rejected;
        mysqli_commit($conn);
    } catch (ApiException $e) {
        mysqli_rollback($conn);
        throw $e; // mis. ERR_PLAN_006 (kuota) harus sampai ke klien dengan kodenya
    } catch (\Throwable $e) {
        mysqli_rollback($conn);
        RequestLogger::setException($e);
        error_log('importPolicies exception: ' . $e->getMessage());
        Response::error('ERR_COMMON_005', 'Import gagal — tidak ada baris yang berhasil disimpan', 500);
    }

    jsonResponse(200, "Impor selesai. $inserted polis diimpor.", [
        'dry_run' => false, 'total' => count($table['rows']), 'inserted' => $inserted,
        'failed_count' => count($failed), 'failed' => $failed,
    ]);
}

/** POST /policies/import/jobs: sama seperti impor sinkron, tetapi baris diproses worker di belakang layar. */
function importPolicyJobCreate($conn, string $company_id, string $username): void {
    $table = importReadUpload();
    policyImportCheckHeaders($table);
    importRequireRows($table);
    $job = policyImportJobEnqueue($conn, $company_id, $username, $table, (string)($_FILES['file']['name'] ?? ''));
    jsonResponse(202, 'Impor dijadwalkan. Pantau progresnya dengan job_id.', $job);
}

/** GET /policies/import/jobs/{job_id} */
function importPolicyJobShow($conn, string $company_id, string $job_id): void {
    $status = policyImportJobStatus($conn, $company_id, $job_id);
    if ($status === null) jsonError('ERR_COMMON_002', 404, 'Job impor tidak ditemukan');
    jsonResponse(200, 'Status impor', $status);
}
