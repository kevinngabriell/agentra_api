-- Allows whatsapp_digest_logs.digest_type = 'weekly_production' / 'monthly_production' (production report crons).
-- Widening to VARCHAR keeps all existing enum values ('daily', 'monthly', 'renewal_reminder', ...) intact.
-- Replace agentra_dev with the target schema (agentra in production).
ALTER TABLE agentra_dev.whatsapp_digest_logs
  MODIFY COLUMN digest_type VARCHAR(40) NOT NULL;
