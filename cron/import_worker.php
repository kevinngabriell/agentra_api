<?php
// AM-42: worker impor polis async. Dijalankan HANYA dari CLI, tiap menit dari crontab:
//   * * * * * php /path/ke/agentra_api/cron/import_worker.php
// Memproses job di policy_import_jobs (dibuat POST /policies/import/jobs) dalam batas waktu ~50 detik,
// lanjut dari checkpoint bila ada job yang terhenti.

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../helpers/policy_import_job.php';

$summary = policyImportWorkerRun($conn, 50);

fwrite(STDOUT, json_encode(['status' => 'ok', 'data' => $summary], JSON_UNESCAPED_UNICODE) . PHP_EOL);
exit(0);
