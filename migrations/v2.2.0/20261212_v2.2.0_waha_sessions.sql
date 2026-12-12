-- =============================================================================
-- Agentra v2.2.0: per-company WAHA sessions (table lives in movira_core)
-- =============================================================================
-- Additive only: one new table + seed rows. Re-runnable (IF NOT EXISTS / INSERT IGNORE).
--
-- Model:
--   app_id IS NULL      -> message from the Movira system (e.g. forgot-password, PIC digests).
--                          Uses the company's default Movira session, 'movira_prod'.
--   app_id = <app id>   -> message from an app (Agentra, Raki, ...) to its customers/clients.
--                          Uses the company's default session for that app.
--   Many sessions per company+app are allowed; only one may be is_default = 1 + is_active = 1.
--
-- HOW TO RUN: connect to the MOVIRA_CORE schema (movira_core_dev / movira_core), NOT the
-- Agentra app schema. Preflight below refuses to run elsewhere. Back up first on production.
-- Run AFTER the Movira core app_company and app tables exist.
-- =============================================================================

-- preflight: must be the movira_core schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('app_company','app')) <> 2, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- ===== STEP 1: table =====
CREATE TABLE IF NOT EXISTS `waha_session` (
  `waha_session_id` varchar(64)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`      varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK -> app_company.company_id',
  `app_id`          varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'FK -> app.app_id; NULL = Movira system',
  `session_name`    varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'WAHA session name, e.g. movira_prod',
  `label`           varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_default`      tinyint(1)   NOT NULL DEFAULT 0,
  `is_active`       tinyint(1)   NOT NULL DEFAULT 1,
  `default_key`     varchar(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
                    GENERATED ALWAYS AS (IF(is_default = 1 AND is_active = 1,
                                            CONCAT(company_id, '|', IFNULL(app_id, 'movira')), NULL)) STORED
                    COMMENT 'Unique only while default+active: one default per company+app',
  `created_at`      datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      datetime     DEFAULT NULL,
  PRIMARY KEY (`waha_session_id`),
  UNIQUE KEY `uq_waha_session_company_name` (`company_id`, `session_name`),
  UNIQUE KEY `uq_waha_session_default` (`default_key`),
  KEY `idx_waha_session_company_app` (`company_id`, `app_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== STEP 2: seed Movira system session for every existing company =====
-- Every company's PIC receives Movira messages through the shared 'movira_prod' session.
INSERT IGNORE INTO `waha_session`
  (`waha_session_id`, `company_id`, `app_id`, `session_name`, `label`, `is_default`, `is_active`)
SELECT CONCAT('wsess_mv_', c.`company_id`), c.`company_id`, NULL, 'movira_prod', 'Movira (shared)', 1, 1
FROM `app_company` c;

-- Agentra customer sessions are NOT seeded here: until a company gets its own row,
-- resolveWahaSession() falls back to the WAHA_SESSION env value (the current behaviour).
