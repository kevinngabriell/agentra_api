-- =============================================================================
-- Agentra v2.4.0: hapus notification_settings.whatsapp_target_number
-- =============================================================================
-- Nomor penerima ringkasan dan pengingat perusahaan sekarang selalu nomor profil owner
-- (app_user.phone_number lewat helpers/owner_contact.php). Kolom ini tidak lagi dibaca atau ditulis kode.
--
-- DESTRUKTIF: data nomor yang tersimpan per perusahaan ikut hilang. Jalankan SETELAH deploy API
-- yang sudah tidak memakai kolom ini, dan setelah nomor owner sudah dicek untuk perusahaan yang berbeda.
-- Additive tidak berlaku di sini. Re-runnable: kalau kolom sudah tidak ada, tidak terjadi apa-apa.
-- =============================================================================

-- preflight: must be the Agentra app schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('policies','customers','notification_settings')) <> 3, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'notification_settings' AND column_name = 'whatsapp_target_number') = 1, 'ALTER TABLE `notification_settings` DROP COLUMN `whatsapp_target_number`', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
