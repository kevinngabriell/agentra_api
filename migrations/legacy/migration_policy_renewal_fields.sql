-- =============================================================================
-- Migration: Policy Renewal Fields (v1.1.0)
-- =============================================================================
-- Supports the new POST /api/v1/policies/{policy_id}/renew endpoint:
--   insured_name            — optional "nama tertanggung" override printed on
--                              policy documents. Falls back to
--                              customers.display_name when NULL.
--   renewal_reminder_sent_at — timestamp the 30-day WhatsApp renewal reminder
--                              was last sent for this policy. Prevents the
--                              reminder cron from notifying the agent twice
--                              for the same policy.
--
-- Run against the Agentra app schema.
-- Safe to run on a live DB: both columns are nullable / default NULL, so
-- existing rows require no back-fill.
-- =============================================================================

ALTER TABLE `policies`
  ADD COLUMN `insured_name` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL
    COMMENT 'Optional override of insured party name (nama tertanggung) printed on policy documents. Falls back to customers.display_name when NULL.'
    AFTER `object_insured`,

  ADD COLUMN `renewal_reminder_sent_at` datetime DEFAULT NULL
    COMMENT 'Timestamp the 30-day WhatsApp renewal reminder was last sent to the issuing agent for this policy. NULL = not yet sent.'
    AFTER `renewal_status`;
