-- =============================================================================
-- Agentra v2.3.0: notification sync throttle + claim_events index (AC-24)
-- =============================================================================
-- Additive only, re-runnable (every step guarded).
--   notification_sync_state : one row per company, stamped after each feed sync. syncNotifications()
--                             skips the 13 INSERT...SELECT sources if the company was synced in the last
--                             5 minutes. Without this table the code still works (fails open), it just
--                             runs the sync on every poll again.
--   claim_events index      : the claim_status source filters (company_id, event_type, created_at).
--
-- HOW TO RUN: connect to the AGENTRA app schema (agentra_dev / agentra), NOT movira_core.
-- Preflight refuses to run elsewhere. Back up first on production.
-- =============================================================================

-- preflight: must be the Agentra app schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('notifications','claim_events')) <> 2, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- notification_sync_state
CREATE TABLE IF NOT EXISTS `notification_sync_state` (
  `company_id` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `synced_at`  datetime NOT NULL,
  PRIMARY KEY (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Last notification feed sync per company (throttle, AC-24)';

-- claim_events (company_id, event_type, created_at)
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'claim_events' AND index_name = 'idx_cev_company_type_created') = 0, 'CREATE INDEX `idx_cev_company_type_created` ON `claim_events` (`company_id`, `event_type`, `created_at`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
