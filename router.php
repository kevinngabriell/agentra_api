<?php
/**
 * Router untuk PHP built-in server (`php -S 127.0.0.1:8086 -t <dir> router.php`).
 *
 * Built-in server otomatis menyajikan file statis yang ada di document root sebagai
 * plain text dan TIDAK membaca .htaccess. Tanpa router ini, `/.env`, `/config.php`,
 * `/*.md`, `/*.sql`, `/storage/logs/*.jsonl` bisa diunduh siapa pun.
 *
 * Script ini menerima SEMUA request dan tidak pernah mengembalikan `false`, sehingga
 * built-in server tidak pernah jatuh ke penyajian file statis. Semua routing tetap
 * dilakukan oleh index.php (hanya `/api/v1/...` yang dilayani).
 */
require __DIR__ . '/index.php';
return true;
