-- =============================================================================
-- Migration: Renewal Reminder Settings (v1.1.0)
-- =============================================================================
-- Covers two changes:
--   1. notification_settings — configurable renewal reminder window (days
--      before coverage_end) and the agent-editable default WhatsApp message
--      template used by the "Send WhatsApp" action on the renewal list.
--   2. whatsapp_digest_logs — adds 'renewal_reminder' as a third digest_type
--      so the 30-day agent digest can be audited alongside the existing
--      daily/monthly digests.
--
-- Run against the Agentra app schema.
-- Safe to run on a live DB: renewal_reminder_days defaults to 30 and
-- renewal_wa_message_template defaults to NULL (falls back to a hardcoded
-- default template in the API until the agent sets their own).
-- =============================================================================

ALTER TABLE `notification_settings`
  ADD COLUMN `renewal_reminder_days` smallint NOT NULL DEFAULT 30
    COMMENT 'Days before coverage_end to send the automatic renewal WhatsApp reminder to the issuing agent'
    AFTER `whatsapp_target_number`,

  ADD COLUMN `renewal_wa_message_template` text COLLATE utf8mb4_unicode_ci DEFAULT NULL
    COMMENT 'Agent-editable default message for the manual "Send WhatsApp" renewal action. Supports placeholders: {customer_name} {policy_number} {product_type} {insurer_name} {coverage_end} {days_until_expiry}. NULL = use built-in default template.'
    AFTER `renewal_reminder_days`;

ALTER TABLE `whatsapp_digest_logs`
  MODIFY COLUMN `digest_type` enum('daily','monthly','renewal_reminder') COLLATE utf8mb4_unicode_ci NOT NULL;
