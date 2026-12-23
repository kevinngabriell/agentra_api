-- =============================================================================
-- Agentra v2.3.0: explicit plan tier (CODE_REVIEW_2026-12-22: AC-42)
-- =============================================================================
-- Tier paket dulu diturunkan dari regex nama plan ("tim"/"team"). Sekarang disimpan di kolom tier.
-- HOW TO RUN: connect to the MOVIRA_CORE schema (movira_core_dev / movira_core), NOT the Agentra app
-- schema. Re-runnable. Run BEFORE deploying the API (helpers/subscription.php membaca kolom ini).
-- Back up first on production.
-- =============================================================================

-- preflight: must be the movira_core schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('app_services','app_company')) <> 2, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- app_services.tier: starter | pro | team
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'app_services' AND column_name = 'tier') = 0,
  'ALTER TABLE `app_services` ADD COLUMN `tier` VARCHAR(20) NULL DEFAULT NULL COMMENT ''starter | pro | team (Agentra entitlement)''', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- Backfill once from the same rule the code used before: free = starter, name contains tim/team = team, otherwise pro.
-- Only rows that have no tier yet, so re-running does not overwrite a value set by hand.
UPDATE `app_services` SET `tier` = 'starter' WHERE `tier` IS NULL AND `service_price` <= 0;
UPDATE `app_services` SET `tier` = 'team'    WHERE `tier` IS NULL AND `service_price` > 0 AND `service_name` REGEXP '\\b(tim|team)\\b';
UPDATE `app_services` SET `tier` = 'pro'     WHERE `tier` IS NULL AND `service_price` > 0;
