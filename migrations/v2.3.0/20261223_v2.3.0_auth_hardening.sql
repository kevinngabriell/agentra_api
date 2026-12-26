-- =============================================================================
-- Agentra v2.3.0: auth hardening (CODE_REVIEW_2026-12-22: AC-03, AC-05, AC-07)
-- =============================================================================
-- Run in TWO places. Re-runnable.
-- (The token_version / reset_token_lookup columns are in migration_auth_session_hardening
--  in this folder, a separate file.)
--
-- PART A: Agentra app schema (agentra_dev / agentra). Creates the rate-limit table.
-- PART B: movira_core schema (movira_core_dev / movira_core). Clears the reset counters
--         that the old global UPDATE inflated (AC-03).
--
-- Deploy order: run both parts, then deploy the API. If the API is deployed first the
-- rate limiter fails open (logs and lets the request through), so nothing breaks, but the
-- limits do nothing until PART A exists.
--
-- Back up first on production.
-- =============================================================================

-- ===== PART A: Agentra app schema =====
-- Fixed-window counters. `bucket` is an opaque key (e.g. "login:ip:<ip>", "login:email:<sha256>").
CREATE TABLE IF NOT EXISTS `rate_limit` (
  `bucket`       varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `window_start` datetime     NOT NULL,
  `hits`         int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== PART B: movira_core schema =====
-- The reset token is now stored as SHA-256 hex (64 chars). Widening is safe for other apps.
ALTER TABLE `app_user`
  MODIFY `reset_token` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL;

-- Old bcrypt-hashed tokens can never match the new lookup, so drop them now.
-- Users with a pending reset simply request a new code.
UPDATE `app_user`
   SET `reset_token` = NULL, `reset_token_expires_at` = NULL
 WHERE `reset_token` IS NOT NULL;

-- Clear the permanent lockout counters inflated by the old code (AC-03). Nothing reads
-- reset_attempts any more; rate limiting now lives in the rate_limit table. Guarded: the column
-- is absent on some databases (dev), where there is nothing to clear.
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'app_user' AND column_name = 'reset_attempts') = 0, 'DO 0', 'UPDATE `app_user` SET `reset_attempts` = 0 WHERE `reset_attempts` > 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- ===== Review (not run automatically) =====
-- AC-02: a sub-agent login deleted before the fix kept account_status = 'verified' and its
-- company_id, and has no sub_agents row, so the access gate treated it as an owner. The rows that
-- were deleted are gone, so this is a candidate list, not proof: owners are normally the earliest
-- account of their company. Review each row by hand (compare with the company's owner) and disable
-- the ex-sub-agent accounts. Run against the Agentra schema for the environment (agentra / agentra_dev)
-- and the movira_core schema for the environment (movira_core / movira_core_dev).
--
--   SELECT u.user_id, u.username, u.company_id, u.created_at,
--          (u.created_at = (SELECT MIN(o.created_at) FROM `app_user` o
--                            WHERE o.company_id = u.company_id AND o.app_id = u.app_id)) AS likely_owner
--     FROM `app_user` u
--    WHERE u.app_id = '7c2e6a2f-b254-4bbb-87f2-c6ece0f88db2'
--      AND u.account_status = 'verified'
--      AND u.user_id COLLATE utf8mb4_unicode_ci NOT IN (SELECT s.user_id FROM agentra.sub_agents s WHERE s.user_id IS NOT NULL)
--    ORDER BY likely_owner, u.company_id;
--
--   -- then, for each ex-sub-agent account (token_version bump revokes sessions still in circulation):
--   UPDATE `app_user` SET account_status = 'disabled', token_version = token_version + 1
--    WHERE user_id = '<user_id>' AND app_id = '7c2e6a2f-b254-4bbb-87f2-c6ece0f88db2';
