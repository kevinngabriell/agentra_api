-- =============================================================================
-- Agentra v2.3.0: index sesuai pola query utama (AC-29)
-- =============================================================================
-- Additive first, re-runnable (every step guarded).
--   idx_pol_company_renewal_end : renewal reminder + 4 sumber notifikasi filter company_id + renewal_status
--                                 + coverage_end. The single-column renewal_status index can't serve that.
--   idx_pol_company_payment     : company_id + payment_status (premium_overdue, pembayaran).
--   idx_policy_company (DROPPED): redundant. uq_policy_number_company (company_id, policy_number) already
--                                 starts with company_id.
--
-- NOT dropped here on purpose: idx_policy_renewal_status and idx_policy_payment_status (low cardinality).
-- Drop them only after EXPLAIN on production data shows the composites above are used, see the
-- commented block at the bottom.
--
-- HOW TO RUN: connect to the AGENTRA app schema (agentra_dev / agentra). Back up first on production.
-- =============================================================================

-- preflight: must be the Agentra app schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('policies','claim_events')) <> 2, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- add composites
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'policies' AND index_name = 'idx_pol_company_renewal_end') = 0, 'CREATE INDEX `idx_pol_company_renewal_end` ON `policies` (`company_id`, `renewal_status`, `coverage_end`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'policies' AND index_name = 'idx_pol_company_payment') = 0, 'CREATE INDEX `idx_pol_company_payment` ON `policies` (`company_id`, `payment_status`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- drop the provably redundant prefix index
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'policies' AND index_name = 'idx_policy_company') > 0, 'DROP INDEX `idx_policy_company` ON `policies`', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- (AC-24 / AC-29) claim_events: see 20261223_v2.3.0_notification_sync_throttle.sql

-- -----------------------------------------------------------------------------
-- OPTIONAL, after EXPLAIN check on production (see review AC-29):
--   ALTER TABLE `policies` DROP INDEX `idx_policy_renewal_status`, DROP INDEX `idx_policy_payment_status`;
-- -----------------------------------------------------------------------------
