-- AM-42: impor polis besar berjalan sebagai job di belakang layar (helpers/policy_import_job.php), dijalankan
-- cron/import_worker.php. Tabel import_jobs lama (v2.0.0, tidak dipakai kode) tidak disentuh.
-- Idempotent: aman dijalankan lebih dari sekali.

CREATE TABLE IF NOT EXISTS `policy_import_jobs` (
  `job_id`        varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`    varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_by`    varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `file_name`     varchar(300) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status`        enum('queued','running','done','failed') NOT NULL DEFAULT 'queued',
  `total_rows`    int          NOT NULL DEFAULT 0,
  `inserted_count` int         NOT NULL DEFAULT 0,
  `failed_count`  int          NOT NULL DEFAULT 0,
  `failed_json`   mediumtext   CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci COMMENT 'Baris gagal (JSON), dibatasi jumlahnya',
  `last_row_no`   int          NOT NULL DEFAULT 0 COMMENT 'Checkpoint: baris terakhir (nomor baris file) yang sudah diproses dan di-commit',
  `error`         text         CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `claim_token`   varchar(40)  DEFAULT NULL,
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `started_at`    datetime     DEFAULT NULL,
  `finished_at`   datetime     DEFAULT NULL,
  `updated_at`    datetime     DEFAULT NULL,
  PRIMARY KEY (`job_id`),
  KEY `idx_pij_status` (`status`, `created_at`),
  KEY `idx_pij_company` (`company_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `policy_import_job_rows` (
  `job_id`  varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `row_no`  int         NOT NULL COMMENT 'Nomor baris di file (header = 1)',
  `data`    mediumtext  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Isi baris (JSON)',
  PRIMARY KEY (`job_id`, `row_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
