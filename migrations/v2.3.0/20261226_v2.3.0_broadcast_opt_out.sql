-- =============================================================================
-- Agentra v2.3.0: opt-out WhatsApp nasabah dan kunci idempotensi broadcast (CODE_REVIEW_2026-12-22: AM-47)
-- =============================================================================
-- customers.wa_opt_out            1 = tidak menerima pesan massal / ucapan lewat WhatsApp.
-- message_broadcasts.idempotency_key  satu klik kirim = satu broadcast, walau request diulang.
--
-- Additive dan re-runnable. Schema: Agentra app. Deploy order: jalankan SEBELUM deploy API.
-- =============================================================================

-- preflight: must be the Agentra app schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('policies','customers','quotes','message_broadcasts')) <> 4, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'customers' AND column_name = 'wa_opt_out') = 0, 'ALTER TABLE `customers` ADD COLUMN `wa_opt_out` TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'message_broadcasts' AND column_name = 'idempotency_key') = 0, 'ALTER TABLE `message_broadcasts` ADD COLUMN `idempotency_key` VARCHAR(100) NULL', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'message_broadcasts' AND index_name = 'uq_broadcast_idempotency') = 0, 'CREATE UNIQUE INDEX `uq_broadcast_idempotency` ON `message_broadcasts` (`company_id`, `idempotency_key`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
