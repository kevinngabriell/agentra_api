-- =============================================================================
-- Agentra v2.3.0: auth session hardening (AC-08, AC-10, AC-12)
-- =============================================================================
-- Additive only, re-runnable (every step guarded).
--   app_user.token_version      : bumped on password reset / change / disable; a token whose
--                                 `tv` claim differs is rejected (revokes all sessions of the user).
--   app_user.reset_token_lookup : sha256 of the raw reset token, indexed, so reset-password
--                                 finds its row by key instead of scanning rows across all apps.
--
-- HOW TO RUN: connect to the MOVIRA_CORE schema (movira_core_dev / movira_core), NOT the Agentra
-- app schema. Preflight refuses to run elsewhere. Back up first on production.
-- Deploy order: run this migration BEFORE deploying the API code.
-- =============================================================================

-- preflight: must be the movira_core schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('app_company','app_user')) <> 2, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- app_user.token_version
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'app_user' AND column_name = 'token_version') = 0, 'ALTER TABLE `app_user` ADD COLUMN `token_version` INT NOT NULL DEFAULT 0 COMMENT ''Bumped to revoke all issued tokens of the user''', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- app_user.reset_token_lookup
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'app_user' AND column_name = 'reset_token_lookup') = 0, 'ALTER TABLE `app_user` ADD COLUMN `reset_token_lookup` CHAR(64) DEFAULT NULL COMMENT ''sha256 of the raw reset token''', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- index on reset_token_lookup
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'app_user' AND index_name = 'idx_app_user_reset_token_lookup') = 0, 'CREATE INDEX `idx_app_user_reset_token_lookup` ON `app_user` (`reset_token_lookup`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
