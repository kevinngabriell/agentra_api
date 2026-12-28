-- =============================================================================
-- Agentra v2.4.0: pengingat perpanjangan polis otomatis ke nasabah lewat WhatsApp
-- =============================================================================
-- notification_settings.customer_renewal_wa_enabled   1 = perusahaan mengaktifkan jalur ke nasabah.
--                                                     Default 0 (mati) sampai pemilik mengaktifkannya.
-- policies.customer_renewal_reminder_sent_at          stempel setelah pengingat ke nasabah terkirim.
--                                                     Terpisah dari renewal_reminder_sent_at (jalur agen).
--
-- Opt-out nasabah memakai customers.wa_opt_out yang sudah ada (v2.3.0, AM-47). Tidak ada kolom baru.
--
-- Additive dan re-runnable. Schema: Agentra app. Deploy order: jalankan SEBELUM deploy API,
-- dan sebelum cron/renewal_reminder_customer.php dijadwalkan.
-- =============================================================================

-- preflight: must be the Agentra app schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('policies','customers','notification_settings')) <> 3, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'notification_settings' AND column_name = 'customer_renewal_wa_enabled') = 0, 'ALTER TABLE `notification_settings` ADD COLUMN `customer_renewal_wa_enabled` TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'policies' AND column_name = 'customer_renewal_reminder_sent_at') = 0, 'ALTER TABLE `policies` ADD COLUMN `customer_renewal_reminder_sent_at` DATETIME NULL DEFAULT NULL', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
