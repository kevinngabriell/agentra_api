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
-- reset_attempts any more; rate limiting now lives in the rate_limit table.
UPDATE `app_user` SET `reset_attempts` = 0 WHERE `reset_attempts` > 0;

-- ===== Review (not run automatically) =====
-- AC-02: accounts that were sub-agent logins before the sub-agent was deleted still have
-- account_status = 'verified' and no sub_agents row, so the access gate can't tell them
-- apart from owners. Review this list and disable the ex-sub-agent accounts by hand:
--
--   SELECT u.user_id, u.username, u.company_id
--     FROM `app_user` u
--    WHERE u.app_id = '7c2e6a2f-b254-4bbb-87f2-c6ece0f88db2'
--      AND u.account_status = 'verified'
--      AND u.company_id IN (SELECT company_id FROM agentra.sub_agents);
--
--   -- then, for each ex-sub-agent account:
--   UPDATE `app_user` SET account_status = 'disabled' WHERE user_id = '<user_id>';
