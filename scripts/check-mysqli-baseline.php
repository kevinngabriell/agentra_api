<?php
// AC-30: mencegah tambahan panggilan mysqli_query( yang disusun dari string SQL.
// Kode baru wajib pakai dbAll/dbOne/dbValue/dbExec (helpers/db.php, parameter terikat).
// Baseline per file ada di scripts/mysqli-query-baseline.json. Jumlah boleh turun, tidak boleh naik,
// dan file baru tidak boleh punya satu pun.
//
//   php scripts/check-mysqli-baseline.php            # cek (exit 1 bila ada kenaikan)
//   php scripts/check-mysqli-baseline.php --update   # tulis ulang baseline setelah migrasi sengaja

$root     = dirname(__DIR__);
$baseFile = __DIR__ . '/mysqli-query-baseline.json';
$update   = in_array('--update', $argv, true);

$counts = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $path = $file->getPathname();
    $rel  = substr($path, strlen($root) + 1);
    if (!str_ends_with($rel, '.php')) continue;
    if (preg_match('#^(storage|vendor|\.claude|\.opencode|\.git)/#', $rel)) continue;
    $n = substr_count((string)file_get_contents($path), 'mysqli_query(');
    if ($n > 0) $counts[$rel] = $n;
}
ksort($counts);

if ($update) {
    file_put_contents($baseFile, json_encode($counts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    echo 'baseline ditulis: ' . array_sum($counts) . " panggilan di " . count($counts) . " file\n";
    exit(0);
}

$base = is_file($baseFile) ? json_decode((string)file_get_contents($baseFile), true) : [];
$errors = [];
foreach ($counts as $rel => $n) {
    $allowed = $base[$rel] ?? 0;
    if ($n > $allowed) $errors[] = "$rel: $n (baseline $allowed)";
}

if ($errors) {
    fwrite(STDERR, "mysqli_query( bertambah. Pakai dbAll/dbOne/dbExec (helpers/db.php):\n  " . implode("\n  ", $errors) . "\n");
    exit(1);
}
echo 'ok: ' . array_sum($counts) . ' panggilan (baseline ' . array_sum($base) . ")\n";
exit(0);
