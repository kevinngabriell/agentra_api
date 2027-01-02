<?php
// AM-42: impor polis sebagai job. Request HTTP hanya memvalidasi file dan menyimpan baris ke policy_import_job_rows;
// cron/import_worker.php (CLI) yang memproses job itu, potongan demi potongan, dan menyimpan checkpoint (last_row_no)
// di transaksi yang sama dengan insert potongannya. Job yang terhenti (timeout, deadlock, worker mati) lanjut dari
// checkpoint, tanpa insert ganda.

require_once __DIR__ . '/policy_import.php';
require_once __DIR__ . '/ApiException.php';

const POLICY_IMPORT_JOB_CHUNK        = 100;   // baris per transaksi
const POLICY_IMPORT_JOB_STORED_FAILS = 1000;  // baris gagal yang disimpan di job (failed_count tetap menghitung semuanya)
const POLICY_IMPORT_JOB_STALE_MIN    = 10;    // job 'running' tanpa kemajuan selama ini dianggap ditinggal worker

/**
 * Simpan job dan barisnya. $table dari importReadUpload(). Kuota tidak dicek di sini: worker mengecek kuota
 * untuk baris yang valid, sama seperti impor sinkron.
 */
function policyImportJobEnqueue($conn, string $company_id, string $username, array $table, string $file_name): array {
    $job_id = dbNewId('pij');
    $total  = count($table['rows']);
    dbTransaction($conn, function () use ($conn, $job_id, $company_id, $username, $table, $file_name, $total) {
        dbInsert($conn, 'policy_import_jobs', [
            'job_id' => $job_id, 'company_id' => $company_id, 'created_by' => $username,
            'file_name' => mb_substr($file_name, 0, 300), 'status' => 'queued', 'total_rows' => $total,
            'inserted_count' => 0, 'failed_count' => 0, 'failed_json' => '[]', 'last_row_no' => 0,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        foreach (array_chunk($table['rows'], 200) as $chunk) {
            $params = [];
            foreach ($chunk as $r) {
                array_push($params, $job_id, (int)$r['row'], json_encode($r['data'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
            }
            dbExec($conn, 'INSERT INTO {app}.policy_import_job_rows (job_id, row_no, data) VALUES '
                . implode(', ', array_fill(0, count($chunk), '(?, ?, ?)')), $params);
        }
    });
    return ['job_id' => $job_id, 'status' => 'queued', 'total_rows' => $total];
}

/** Jalankan satu job yang sudah diklaim (claim_token = $token). Mengembalikan 'done' | 'paused' | 'failed' | 'lost'. */
function policyImportJobRun($conn, array $job, string $token, int $deadline): string {
    $job_id     = $job['job_id'];
    $company_id = $job['company_id'];
    $username   = $job['created_by'];
    $failed     = json_decode((string)$job['failed_json'], true) ?: [];
    $failedCount = (int)$job['failed_count'];
    $last       = (int)$job['last_row_no'];

    try {
        $rows = array_map(
            fn($r) => ['row' => (int)$r['row_no'], 'data' => json_decode((string)$r['data'], true) ?: []],
            dbAll($conn, 'SELECT row_no, data FROM {app}.policy_import_job_rows WHERE job_id = ? AND row_no > ? ORDER BY row_no',
                [$job_id, $last]));

        $v = policyImportValidateRows($conn, $company_id, $rows, policyImportLookups($conn, $company_id));
        // All-or-nothing: the whole file is checked before the first chunk, so an invalid file inserts nothing.
        if ($v['failed']) {
            $rejected = importRejectedException($v['failed']);
            dbExec($conn, 'UPDATE {app}.policy_import_jobs SET failed_count = ?, failed_json = ? WHERE job_id = ? AND claim_token = ?',
                [count($v['failed']), json_encode(array_slice($v['failed'], 0, POLICY_IMPORT_JOB_STORED_FAILS), JSON_UNESCAPED_UNICODE), $job_id, $token]);
            return policyImportJobFail($conn, $job_id, $token, $rejected->getMessage());
        }
        $validByRow  = $v['valid'];
        $failedByRow = [];
        foreach ($v['failed'] as $f) $failedByRow[$f['row']] = $f;

        foreach (array_chunk($rows, POLICY_IMPORT_JOB_CHUNK) as $chunk) {
            if (time() >= $deadline) {
                policyImportJobRelease($conn, $job_id, $token);
                return 'paused';
            }

            $chunkValid = [];
            $chunkFailed = [];
            foreach ($chunk as $r) {
                $n = $r['row'];
                if (isset($validByRow[$n])) $chunkValid[$n] = $validByRow[$n];
                elseif (isset($failedByRow[$n])) $chunkFailed[] = $failedByRow[$n];
            }
            $lastInChunk = $chunk[count($chunk) - 1]['row'];

            $inserted = 0;
            $dbFailed = [];
            dbTransaction($conn, function () use ($conn, $company_id, $username, $chunkValid, &$inserted, &$dbFailed,
                    $failed, $chunkFailed, $job_id, $token, $lastInChunk, &$failedCount) {
                if ($chunkValid) {
                    lockCompanyForQuota($conn, $company_id);
                    assertPolicyQuota($conn, $company_id, count($chunkValid));
                    $inserted = policyImportInsertBatch($conn, $company_id, $username, $chunkValid, $dbFailed);
                }
                $all = array_merge($failed, $chunkFailed, $dbFailed);
                $failedCount = count($all);
                $touched = dbExec($conn, 'UPDATE {app}.policy_import_jobs
                        SET status = \'running\', inserted_count = inserted_count + ?, failed_count = ?, failed_json = ?,
                            last_row_no = ?, updated_at = NOW()
                        WHERE job_id = ? AND claim_token = ?',
                    [$inserted, $failedCount, json_encode(array_slice($all, 0, POLICY_IMPORT_JOB_STORED_FAILS), JSON_UNESCAPED_UNICODE),
                     $lastInChunk, $job_id, $token]);
                // Klaim sudah diambil worker lain (job dianggap ditinggal): jangan menimpa kemajuannya.
                if ($touched === 0) throw new RuntimeException('claim lost');
            });

            $failed = array_merge($failed, $chunkFailed, $dbFailed);
            $last = $lastInChunk;
        }

        dbExec($conn, "UPDATE {app}.policy_import_jobs SET status = 'done', claim_token = NULL, finished_at = NOW(), updated_at = NOW()
            WHERE job_id = ? AND claim_token = ?", [$job_id, $token]);
        dbExec($conn, 'DELETE FROM {app}.policy_import_job_rows WHERE job_id = ?', [$job_id]);
        return 'done';
    } catch (ApiException $e) {
        // Mis. ERR_PLAN_006: kuota paket habis. Potongan sebelumnya tetap tersimpan, sesuai checkpoint.
        return policyImportJobFail($conn, $job_id, $token, $e->getMessage());
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'claim lost') return 'lost';
        return policyImportJobFail($conn, $job_id, $token, $e->getMessage());
    } catch (mysqli_sql_exception $e) {
        // Deadlock / lock wait: transaksi potongan sudah batal. Coba lagi nanti dari checkpoint.
        if (in_array($e->getCode(), [1205, 1213], true)) {
            policyImportJobRelease($conn, $job_id, $token);
            return 'paused';
        }
        error_log("policyImportJobRun $job_id: " . $e->getMessage());
        return policyImportJobFail($conn, $job_id, $token, 'Kesalahan database. Coba impor ulang.');
    } catch (\Throwable $e) {
        error_log("policyImportJobRun $job_id: " . $e->getMessage());
        return policyImportJobFail($conn, $job_id, $token, 'Impor gagal karena kesalahan server.');
    }
}

function policyImportJobRelease($conn, string $job_id, string $token): void {
    dbExec($conn, "UPDATE {app}.policy_import_jobs SET status = 'queued', claim_token = NULL, updated_at = NOW()
        WHERE job_id = ? AND claim_token = ?", [$job_id, $token]);
}

function policyImportJobFail($conn, string $job_id, string $token, string $message): string {
    dbExec($conn, "UPDATE {app}.policy_import_jobs SET status = 'failed', error = ?, claim_token = NULL, finished_at = NOW(), updated_at = NOW()
        WHERE job_id = ? AND claim_token = ?", [mb_substr($message, 0, 1000), $job_id, $token]);
    return 'failed';
}

/**
 * Worker: klaim job antrean satu per satu sampai waktu habis. Dipanggil dari cron/import_worker.php.
 * Job yang 'running' tanpa kemajuan lama (worker mati) dikembalikan ke antrean dulu.
 */
function policyImportWorkerRun($conn, int $budgetSeconds = 50): array {
    $deadline = time() + $budgetSeconds;
    dbExec($conn, "UPDATE {app}.policy_import_jobs SET status = 'queued', claim_token = NULL
        WHERE status = 'running' AND updated_at < NOW() - INTERVAL " . POLICY_IMPORT_JOB_STALE_MIN . " MINUTE");

    $summary = [];
    while (time() < $deadline) {
        $token = bin2hex(random_bytes(16));
        $claimed = dbExec($conn, "UPDATE {app}.policy_import_jobs
            SET status = 'running', claim_token = ?, started_at = COALESCE(started_at, NOW()), updated_at = NOW()
            WHERE status = 'queued' ORDER BY created_at LIMIT 1", [$token]);
        if ($claimed === 0) break;

        $job = dbOne($conn, 'SELECT * FROM {app}.policy_import_jobs WHERE claim_token = ?', [$token]);
        if (!$job) break;
        $result = policyImportJobRun($conn, $job, $token, $deadline);
        $summary[] = ['job_id' => $job['job_id'], 'result' => $result];
        if ($result === 'paused') break;
    }
    return $summary;
}

/** Progres job untuk polling dari frontend. $company_id membatasi akses ke perusahaan pemilik job. */
function policyImportJobStatus($conn, string $company_id, string $job_id): ?array {
    $job = dbOne($conn, 'SELECT * FROM {app}.policy_import_jobs WHERE job_id = ? AND company_id = ?', [$job_id, $company_id]);
    if (!$job) return null;
    $remaining = (int)dbValue($conn, 'SELECT COUNT(*) FROM {app}.policy_import_job_rows WHERE job_id = ? AND row_no > ?',
        [$job_id, (int)$job['last_row_no']]);
    return [
        'job_id'         => $job['job_id'],
        'file_name'      => $job['file_name'],
        'status'         => $job['status'],
        'total_rows'     => (int)$job['total_rows'],
        'processed_rows' => (int)$job['total_rows'] - $remaining,
        'inserted_count' => (int)$job['inserted_count'],
        'failed_count'   => (int)$job['failed_count'],
        'failed'         => json_decode((string)$job['failed_json'], true) ?: [],
        'error'          => $job['error'],
        'created_at'     => $job['created_at'],
        'started_at'     => $job['started_at'],
        'finished_at'    => $job['finished_at'],
    ];
}
