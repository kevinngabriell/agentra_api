-- =============================================================================
-- Agentra v2.3.0: sisa AC-29
-- =============================================================================
--   idx_policy_renewal_status / idx_policy_payment_status (DROPPED): single-column, low cardinality.
--     Checked on dev (26 Dec 2026) with a copy of `policies` holding 300k synthetic rows: the optimizer
--     picks idx_pol_company_renewal_end / idx_pol_company_payment for every hot query, with and
--     without these two.
--   idx_pparty_company_notify: notifications (party_proof_due) filters policy_parties by company_id first.
--
-- RUN AFTER 20261223_v2.3.0_policy_query_indexes.sql, on the AGENTRA app schema. Re-runnable.
-- Rollback: CREATE INDEX idx_policy_renewal_status ON policies (renewal_status);
--           CREATE INDEX idx_policy_payment_status ON policies (payment_status);
-- =============================================================================

-- preflight: Agentra app schema with the composites already in place
SET @s = IF((SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'policies' AND index_name IN ('idx_pol_company_renewal_end','idx_pol_company_payment')) <> 2, 'SELECT 1 FROM PREFLIGHT_FAILED__run_policy_query_indexes_first', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'policies' AND index_name = 'idx_policy_renewal_status') > 0, 'DROP INDEX `idx_policy_renewal_status` ON `policies`', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'policies' AND index_name = 'idx_policy_payment_status') > 0, 'DROP INDEX `idx_policy_payment_status` ON `policies`', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'policy_parties' AND index_name = 'idx_pparty_company_notify') = 0, 'CREATE INDEX `idx_pparty_company_notify` ON `policy_parties` (`company_id`, `notify_renewal`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
