<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).

// Routes of the policies module. Handlers are in policies/handlers/ and the sibling files, domain logic in
// helpers/policy_*.php (AM-52).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/access.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/policy_log.php';
require_once __DIR__ . '/../helpers/renewal_workflow.php'; // AM-27: renewal status also moves the workflow
require_once __DIR__ . '/../helpers/commission.php';
require_once __DIR__ . '/../helpers/coverage.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/policy_change.php';
require_once __DIR__ . '/../helpers/endorsements.php';
require_once __DIR__ . '/../helpers/policy_input.php';
require_once __DIR__ . '/../helpers/policy_import_job.php'; // AM-42
require_once __DIR__ . '/export.php';
require_once __DIR__ . '/import.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/risk_details.php';
require_once __DIR__ . '/terms.php';
// [v2.1.0] Large-account modules.
require_once __DIR__ . '/endorsements.php';
require_once __DIR__ . '/locations.php';
require_once __DIR__ . '/vehicles.php';
require_once __DIR__ . '/parties.php';
require_once __DIR__ . '/handlers/list.php';
require_once __DIR__ . '/handlers/create.php';
require_once __DIR__ . '/handlers/detail.php';
require_once __DIR__ . '/handlers/update.php';
require_once __DIR__ . '/handlers/status.php';
require_once __DIR__ . '/handlers/delete.php';
require_once __DIR__ . '/handlers/reads.php';

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = authUserId($authUser);

if (!$company_id) {
    jsonError('ERR_POLICY_074', 422, 'company_id wajib diisi');
    exit;
}

// $action     = $parts[3] — policy_id, 'payment-summary', 'export', or ''
// $sub_action = $parts[4] — 'renewal-status', 'follow-ups', 'payment-status', 'coverages', etc.
$policy_id  = (!empty($action) && !in_array($action, ['payment-summary', 'export', 'import', 'overdue-premiums', 'endorsements'], true)) ? $action : null;
$sub_action = $parts[4] ?? '';

try {
    $conn = getConn();

    // GET /api/v1/policies/payment-summary
    if ($action === 'payment-summary') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        getPaymentSummary($conn, $company_id, $_GET);

    // [v2.1.0] GET /api/v1/policies/endorsements — company-wide endorsement / credit note ledger
    } elseif ($action === 'endorsements') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        listCompanyEndorsements($conn, $company_id, $_GET);

    // GET /api/v1/policies/overdue-premiums
    } elseif ($action === 'overdue-premiums') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        listOverduePremiums($conn, $company_id, $_GET);

    // POST /api/v1/policies/import   GET /api/v1/policies/import/template
    } elseif ($action === 'import') {
        if ($sub_action === 'template') {
            if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
            importSendTemplate('TEMPLATE IMPORT POLIS', POLICY_IMPORT_TEMPLATE, ($_GET['format'] ?? 'xlsx') === 'csv' ? 'csv' : 'xlsx');
        }
        // POST /api/v1/policies/import/jobs (async)   GET /api/v1/policies/import/jobs/{job_id}
        if ($sub_action === 'jobs') {
            $job_id = $parts[5] ?? '';
            if ($job_id === '' && $method === 'POST') importPolicyJobCreate($conn, $company_id, $username);
            elseif ($job_id !== '' && $method === 'GET') importPolicyJobShow($conn, $company_id, $job_id);
            else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }
        if ($method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        importPolicies($conn, $company_id, $username);

    // GET /api/v1/policies/export
    } elseif ($action === 'export') {
        if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
        requirePlanFeature($conn, $company_id, 'export');
        exportPolicies($conn, $company_id, $_GET, $username);

    // /api/v1/policies/{policy_id}/{sub-action}
    } elseif ($policy_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'])
            ? (policyBodyInput())
            : [];

        switch ($sub_action) {
            case 'renewal-status':
                if ($method !== 'PATCH') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                updateRenewalStatus($conn, $policy_id, $company_id, $input, $username);
                break;
            case 'follow-ups':
                if ($method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                addFollowUp($conn, $policy_id, $company_id, $input, $username);
                break;
            case 'payment-status':
                if ($method !== 'PATCH') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                requireRole($conn, $authUser, ROLES_OWNER); // AM-12: hanya owner/user (bukan staff)
                updatePaymentStatus($conn, $policy_id, $company_id, $input, $username);
                break;
            case 'coverages':
                require __DIR__ . '/coverages.php';
                break;
            case 'payments':
                $installment_id = $parts[5] ?? '';
                if ($installment_id !== '') {
                    if (($parts[6] ?? '') !== 'pay' || $method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                    payInstallment($conn, $policy_id, $company_id, $installment_id, $input, $username);
                } elseif ($method === 'GET') {
                    getPolicyPayments($conn, $policy_id, $company_id);
                } elseif ($method === 'PUT') {
                    savePolicyPayments($conn, $policy_id, $company_id, $input, $username);
                } else {
                    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                }
                break;
            // [NEW v1.8.0] Product-specific risk details (motor, cargo, travel, personal accident, fire).
            case 'risk-details':
                if ($method === 'GET') {
                    getRiskDetails($conn, $policy_id, $company_id);
                } elseif ($method === 'PUT') {
                    saveRiskDetails($conn, $policy_id, $company_id, $input, $username);
                } else {
                    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                }
                break;
            // [NEW v1.8.0] Cargo open cover: per-shipment declarations.
            case 'declarations':
                $declaration_id = $parts[5] ?? '';
                if ($declaration_id === '' && $method === 'GET') {
                    getDeclarations($conn, $policy_id, $company_id);
                } elseif ($declaration_id === '' && $method === 'POST') {
                    addDeclaration($conn, $policy_id, $company_id, $input, $username);
                } elseif ($declaration_id !== '' && $method === 'PUT') {
                    updateDeclaration($conn, $policy_id, $company_id, $declaration_id, $input, $username);
                } elseif ($declaration_id !== '' && $method === 'DELETE') {
                    deleteDeclaration($conn, $policy_id, $company_id, $declaration_id, $username);
                } else {
                    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                }
                break;
            // [NEW v1.9.0] Deductibles, clauses and extensions.
            case 'terms':
                $term_id = $parts[5] ?? '';
                if ($term_id === '' && $method === 'GET') {
                    getPolicyTerms($conn, $policy_id, $company_id);
                } elseif ($term_id === '' && $method === 'POST') {
                    addPolicyTerm($conn, $policy_id, $company_id, $input, $username);
                } elseif ($term_id !== '' && $method === 'PUT') {
                    updatePolicyTerm($conn, $policy_id, $company_id, $term_id, $input, $username);
                } elseif ($term_id !== '' && $method === 'DELETE') {
                    deletePolicyTerm($conn, $policy_id, $company_id, $term_id, $username, is_array($input) ? $input : []);
                } else {
                    jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                }
                break;
            case 'commission':
                if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                getCommission($conn, $policy_id, $company_id);
                break;
            // ── [v2.1.0] Large-account modules ────────────────────────────────────
            case 'endorsements':
                $eid = $parts[5] ?? '';
                if ($eid === '' && $method === 'GET') listPolicyEndorsements($conn, $company_id, $policy_id);
                elseif ($eid === '' && $method === 'POST') addEndorsement($conn, $company_id, $policy_id, $input, $username);
                elseif ($eid === 'preview' && $method === 'POST') previewEndorsement($conn, $company_id, $policy_id, $input);
                elseif ($eid !== '' && $method === 'PUT') updateEndorsement($conn, $company_id, $policy_id, $eid, $input, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'cancel':
                if ($method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                if (($parts[5] ?? '') === 'preview') previewCancellation($conn, $company_id, $policy_id, $input);
                else cancelPolicy($conn, $company_id, $policy_id, $input, $username);
                break;
            case 'locations':
                $lid = $parts[5] ?? '';
                if ($lid === '' && $method === 'GET') listLocations($conn, $company_id, $policy_id);
                elseif ($lid === '' && $method === 'POST') saveLocation($conn, $company_id, $policy_id, null, $input, $username);
                elseif ($lid !== '' && ($parts[6] ?? '') === 'nearby' && $method === 'GET') nearbyLocations($conn, $company_id, $policy_id, $lid, $_GET);
                elseif ($lid !== '' && $method === 'PUT') saveLocation($conn, $company_id, $policy_id, $lid, $input, $username);
                elseif ($lid !== '' && $method === 'DELETE') deleteLocation($conn, $company_id, $policy_id, $lid, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'recommendations':
                $rid = $parts[5] ?? '';
                if ($rid === '' && $method === 'GET') listRecommendations($conn, $company_id, $policy_id);
                elseif ($rid === '' && $method === 'POST') saveRecommendation($conn, $company_id, $policy_id, null, $input, $username);
                elseif ($rid !== '' && $method === 'PUT') saveRecommendation($conn, $company_id, $policy_id, $rid, $input, $username);
                elseif ($rid !== '' && $method === 'DELETE') deleteRecommendation($conn, $company_id, $policy_id, $rid, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'stock-declarations':
                $did = $parts[5] ?? '';
                if ($did === '' && $method === 'GET') listStockDeclarations($conn, $company_id, $policy_id);
                elseif ($did === '' && $method === 'POST') saveStockDeclaration($conn, $company_id, $policy_id, null, $input, $username);
                elseif ($did === 'adjust' && $method === 'POST') adjustStockDeclarations($conn, $company_id, $policy_id, $input, $username);
                elseif ($did !== '' && $method === 'PUT') saveStockDeclaration($conn, $company_id, $policy_id, $did, $input, $username);
                elseif ($did !== '' && $method === 'DELETE') deleteStockDeclaration($conn, $company_id, $policy_id, $did, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'vehicles':
                $vid = $parts[5] ?? '';
                if ($vid === '' && $method === 'GET') listVehicles($conn, $company_id, $policy_id);
                elseif ($vid === '' && $method === 'POST') addVehicle($conn, $company_id, $policy_id, $input, $username);
                elseif ($vid === 'import' && $method === 'POST') importVehicles($conn, $company_id, $policy_id, $input, $username);
                elseif ($vid !== '' && $method === 'PUT') updateVehicle($conn, $company_id, $policy_id, $vid, $input, $username);
                elseif ($vid !== '' && $method === 'DELETE') deleteVehicle($conn, $company_id, $policy_id, $vid, $input, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'parties':
                $pid2 = $parts[5] ?? '';
                if ($pid2 === '' && $method === 'GET') listParties($conn, $company_id, $policy_id);
                elseif ($pid2 === '' && $method === 'POST') saveParty($conn, $company_id, $policy_id, null, $input, $username);
                elseif ($pid2 !== '' && $method === 'PUT') saveParty($conn, $company_id, $policy_id, $pid2, $input, $username);
                elseif ($pid2 !== '' && $method === 'DELETE') deleteParty($conn, $company_id, $policy_id, $pid2, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'years':
                $yid = $parts[5] ?? '';
                if ($yid === '' && $method === 'GET') listYears($conn, $company_id, $policy_id);
                elseif ($yid === '' && $method === 'DELETE') clearYears($conn, $company_id, $policy_id, $username);
                elseif ($yid === 'generate' && $method === 'POST') generateYears($conn, $company_id, $policy_id, $input, $username);
                elseif ($yid !== '' && $method === 'PUT') updateYear($conn, $company_id, $policy_id, $yid, $input, $username);
                else jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
                break;
            case 'admin':
                if ($method !== 'PUT') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                updatePolicyAdmin($conn, $policy_id, $company_id, $input, $username);
                break;
            case 'debit-note':
                if ($method !== 'POST') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                jsonResponse(200, 'Nomor nota debit', ['debit_note_number' => ensurePolicyDebitNote($conn, $company_id, $policy_id)]);
                break;
            // [NEW v1.1] Co-assurance participants for this policy.
            case 'coassurance':
                require __DIR__ . '/coassurance.php';
                break;
            // [NEW v1.1] Renew — creates the next policy_year record from this one.
            case 'renew':
                require __DIR__ . '/renew.php';
                break;
            case 'logs':
                if ($method !== 'GET') { jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini'); }
                getPolicyLogs($conn, $policy_id, $company_id, $_GET);
                break;
            default:
                jsonError('ERR_COMMON_002', 404, 'Rute tidak ditemukan');
        }

    // /api/v1/policies/{policy_id}
    } elseif ($policy_id) {
        switch ($method) {
            case 'GET':
                getDetailPolicy($conn, $policy_id, $company_id);
                break;
            case 'PUT':
                $input = policyBodyInput();
                updatePolicy($conn, $policy_id, $input, $username, $company_id);
                break;
            case 'PATCH':
                $input = policyBodyInput();
                directUpdatePolicy($conn, $policy_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                requireRole($conn, $authUser, ROLES_OWNER); // AM-12: hapus polis hanya owner/user
                deletePolicy($conn, $policy_id, $company_id);
                break;
            default:
                jsonError('ERR_COMMON_006', 405, 'Metode HTTP tidak diizinkan untuk endpoint ini');
        }

    // /api/v1/policies
    } else {
        switch ($method) {
            case 'GET':
                getAllPolicies($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = policyBodyInput();
                createPolicy($conn, $input, $username, $company_id); // kuota dicek di dalam transaksinya (AC-43)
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
