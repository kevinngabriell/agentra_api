-- =============================================================================
-- Agentra v2.3.0: webhook review status (CODE_REVIEW_2026-12-22: AC-33)
-- =============================================================================
-- payment_webhook_event.status: 'received' (default) | 'needs_review' (amount/currency mismatch,
-- ditinjau manual). Run in the AGENTRA app schema (agentra_dev / agentra). Re-runnable.
-- Run BEFORE deploying the API (subscription/webhook.php menulis kolom ini).
-- =============================================================================

-- preflight: must be the agentra app schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_webhook_event') <> 1, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payment_webhook_event' AND column_name = 'status') = 0,
  'ALTER TABLE `payment_webhook_event` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT ''received'' COMMENT ''received | needs_review''', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;
