<?php
// [NEW v1.8.0] Shared plumbing for bulk imports (customers, policies): read an uploaded CSV / XLSX into
// rows, normalise dates, and serve the downloadable templates.

require_once __DIR__ . '/xlsx_writer.php';

const IMPORT_MAX_BYTES = 5_000_000;
const IMPORT_MAX_ROWS  = 5000;
/** Batas total hasil dekompresi XLSX (zip bomb, AC-25). Upload 5 MB bisa mengembang jauh lebih besar. */
const IMPORT_XLSX_MAX_UNCOMPRESSED = 20_000_000;
const IMPORT_MAX_COLUMNS = 200;
/** Rows echoed back in a dry-run preview; counts and errors always cover the whole file. */
const IMPORT_PREVIEW_ROWS = 200;

/**
 * Reads $_FILES['file'] (CSV or XLSX, first sheet) into ['headers' => string[], 'rows' => [['row' => int, 'data' => array]]].
 * `row` is the spreadsheet row number (header = 1). Blank rows are skipped. Replies 4xx and exits on a bad upload.
 */
function importReadUpload(): array {
    if (empty($_FILES['file'])) { jsonError('ERR_COMMON_012', 422, 'File wajib diunggah (nama field: file)'); }
    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) { jsonError('ERR_COMMON_007', 400, 'Gagal mengunggah file (kode error: ' . $file['error'] . ')'); }
    if ($file['size'] > IMPORT_MAX_BYTES)  { jsonError('ERR_COMMON_013', 413, 'File terlalu besar. Maksimal 5MB.'); }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'xlsx'], true)) { jsonError('ERR_COMMON_014', 422, 'Hanya file CSV atau XLSX yang didukung'); }

    $table = $ext === 'csv' ? importReadCsv($file['tmp_name']) : importReadXlsx($file['tmp_name']);
    if ($table === null || !$table['headers']) { jsonError('ERR_COMMON_015', 422, 'File kosong atau tidak valid'); }
    if (count($table['rows']) > IMPORT_MAX_ROWS) { jsonError('ERR_COMMON_007', 422, 'Terlalu banyak baris. Maksimal ' . IMPORT_MAX_ROWS . ' baris per impor.'); }
    return $table;
}

function importNormalizeHeader($h): string {
    return strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$h)));
}

function importReadCsv(string $path): ?array {
    $mime = function_exists('finfo_file') ? finfo_file(finfo_open(FILEINFO_MIME_TYPE), $path) : '';
    if (!in_array($mime, ['text/plain', 'text/csv', 'text/x-csv', 'application/csv', 'application/octet-stream'], true)) {
        jsonError('ERR_COMMON_007', 400, 'File tidak terbaca sebagai CSV (terdeteksi: ' . $mime . ')');
    }
    $h = fopen($path, 'r');
    if (!$h) return null;

    // Spreadsheet apps in some locales export with ';' — sniff it from the header line.
    $first = fgets($h);
    rewind($h);
    $delim = $first !== false && substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';

    $headers = fgetcsv($h, 0, $delim, '"', '');
    if (!$headers) { fclose($h); return null; }
    $headers = array_map('importNormalizeHeader', $headers);

    $rows = [];
    $n = 1;
    while (($r = fgetcsv($h, 0, $delim, '"', '')) !== false) {
        $n++;
        if ($r === [null] || !array_filter($r, fn($v) => trim((string)$v) !== '')) continue;
        $rows[] = ['row' => $n, 'data' => importCombine($headers, $r)];
    }
    fclose($h);
    return ['headers' => $headers, 'rows' => $rows];
}

/** Pads / truncates a row to the header width so a ragged row never throws. */
function importCombine(array $headers, array $cells): array {
    $cells = array_slice(array_pad($cells, count($headers), ''), 0, count($headers));
    return array_combine($headers, array_map(fn($v) => is_string($v) ? trim($v) : $v, $cells));
}

function importReadXlsx(string $path): ?array {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) { jsonError('ERR_COMMON_016', 422, 'File XLSX tidak dapat dibuka'); }

    // Zip bomb guard (AC-25): cek ukuran yang akan dimuat ke memori, bukan hanya ukuran upload.
    $uncompressed = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $uncompressed += (int)($zip->statIndex($i)['size'] ?? 0);
    }
    if ($uncompressed > IMPORT_XLSX_MAX_UNCOMPRESSED) {
        $zip->close();
        jsonError('ERR_COMMON_017', 413, 'File XLSX terlalu besar setelah dibuka. Kurangi isi atau pisahkan file.');
    }

    $shared = [];
    $ss = $zip->getFromName('xl/sharedStrings.xml');
    if ($ss !== false) {
        $x = @simplexml_load_string($ss);
        if ($x) foreach ($x->si as $si) {
            $t = '';
            if (isset($si->t)) $t = (string)$si->t;
            else foreach ($si->r as $run) $t .= (string)$run->t;
            $shared[] = $t;
        }
    }

    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if ($sheetXml === false) { jsonError('ERR_COMMON_018', 422, 'File XLSX tidak memiliki worksheet'); }
    $sheet = @simplexml_load_string($sheetXml);
    if (!$sheet) { jsonError('ERR_COMMON_019', 422, 'Worksheet XLSX tidak dapat dibaca'); }

    $grid = [];
    $seqRow = 0;
    foreach ($sheet->sheetData->row ?? [] as $row) {
        $seqRow++;
        // Atribut r boleh tidak ada (spesifikasi membolehkan). Tanpa itu, pakai urutan baris, jangan
        // semua baris menimpa $grid[0] (AC-25).
        $rn = (isset($row['r']) && (string)$row['r'] !== '') ? (int)$row['r'] : $seqRow;
        if ($rn < 1 || $rn > IMPORT_MAX_ROWS + 1) { jsonError('ERR_COMMON_007', 422, 'Terlalu banyak baris. Maksimal ' . IMPORT_MAX_ROWS . ' baris per impor.'); }

        $cells = [];
        $seqCell = 0;
        foreach ($row->c as $c) {
            $seqCell++;
            if (isset($c['r']) && preg_match('/^([A-Z]+)/', (string)$c['r'], $m)) {
                $col = 0;
                foreach (str_split($m[1]) as $ch) $col = $col * 26 + (ord($ch) - 64);
            } else {
                $col = $seqCell;
            }
            // Referensi kolom seperti XFD... menghasilkan indeks ratusan juta. Tolak (DoS memori/CPU).
            if ($col < 1 || $col > IMPORT_MAX_COLUMNS) { jsonError('ERR_COMMON_007', 422, 'Terlalu banyak kolom. Maksimal ' . IMPORT_MAX_COLUMNS . '.'); }
            $type = (string)$c['t'];
            if ($type === 's')              $val = $shared[(int)$c->v] ?? '';
            elseif ($type === 'inlineStr')  $val = (string)$c->is->t;
            else {
                $val = (string)$c->v;
                // Large whole numbers (NIK, NPWP) arrive as 3.2E+15 style floats; render them back as integers.
                if ($type === '' && $val !== '' && is_numeric($val) && (float)$val == floor((float)$val) && abs((float)$val) < 1e15 * 100) {
                    $val = number_format((float)$val, 0, '', '');
                }
            }
            $cells[$col - 1] = $val;
        }
        $grid[$rn] = $cells;
    }
    if (!$grid) return null;

    ksort($grid);
    $headerRow = reset($grid);
    $maxCol = $headerRow ? max(array_keys($headerRow)) : -1;
    $headers = [];
    for ($i = 0; $i <= $maxCol; $i++) $headers[] = importNormalizeHeader($headerRow[$i] ?? '');
    $firstRn = array_key_first($grid);

    $rows = [];
    foreach ($grid as $rn => $cells) {
        if ($rn === $firstRn) continue;
        $line = [];
        for ($i = 0; $i <= $maxCol; $i++) $line[] = $cells[$i] ?? '';
        if (!array_filter($line, fn($v) => trim((string)$v) !== '')) continue;
        $rows[] = ['row' => $rn, 'data' => importCombine($headers, $line)];
    }
    return ['headers' => $headers, 'rows' => $rows];
}

/**
 * Shared rule for every import (okupasi, nasabah, polis): a file without data rows is an error, not an empty success.
 */
function importRequireRows(array $table): void {
    if (!$table['rows']) jsonError('ERR_COMMON_015', 422, 'File tidak berisi data. Isi baris data di bawah header.');
}

/**
 * Shared rule for every import: all-or-nothing. One invalid row rejects the whole file, so nothing is saved.
 * Returns the exception for the caller to throw (or null when every row is valid).
 */
function importRejectedException(array $failed): ?ApiException {
    if (!$failed) return null;
    $first = $failed[0];
    $more  = count($failed) - 1;
    $msg   = "Baris {$first['row']}: {$first['reason']}" . ($more > 0 ? " (dan $more baris lain bermasalah)" : '');
    return new ApiException('ERR_IMPORT_001', 422, 'Impor dibatalkan. ' . $msg, ['failed' => array_slice($failed, 0, 200)]);
}

/** Returns YYYY-MM-DD for ISO, d/m/Y, d-m-Y and Excel serial dates; null when unparseable. */
function importNormalizeDate($v): ?string {
    $v = trim((string)$v);
    if ($v === '') return null;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) { $d = $v; }
    elseif (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $v, $m)) { $d = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]); }
    elseif (preg_match('/^\d{5}$/', $v) && (int)$v > 20000 && (int)$v < 80000) { $d = gmdate('Y-m-d', ((int)$v - 25569) * 86400); }
    else return null;
    [$y, $mo, $da] = array_map('intval', explode('-', $d));
    return checkdate($mo, $da, $y) ? $d : null;
}

/** Sends the template as CSV or XLSX. $columns: [name => example value]; $notes: shown on a second line in XLSX only. */
function importSendTemplate(string $basename, array $columns, string $format): void {
    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $basename . '.csv"');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_keys($columns), ',', '"', '');
        fputcsv($out, array_values($columns), ',', '"', '');
        fclose($out);
        exit;
    }
    $xlsx = new XlsxWriter();
    $xlsx->setColWidths(array_map(fn($k) => max(14, strlen($k) + 4), range(0, count($columns) - 1)));
    $xlsx->addRow(array_keys($columns), XlsxWriter::S_BOLD);
    $xlsx->addRow(array_map('strval', array_values($columns)));
    $xlsx->output($basename . '.xlsx');
}
