-- =============================================================================
-- Agentra v2.3.0: status akun pending_verification di movira_core (AC-31)
-- =============================================================================
-- auth/register.php menulis app_user.account_status = 'pending_verification' untuk akun baru sampai OTP
-- WhatsApp benar (dan pembayaran aktif untuk paket berbayar). Nilai ini belum ada di enum, jadi tanpa
-- migrasi ini INSERT register gagal. Migrasi 20261223_v2.3.0_account_verification.sql hanya membuat tabel
-- di schema Agentra dan tidak menyentuh enum ini, jadi file ini yang menambahkannya.
--
-- Schema: movira_core (dipakai bersama movira_api). Preflight: harus dijalankan di movira_core.
-- Additive: nilai baru ditambahkan di akhir enum, nilai lama tidak berubah. Re-runnable.
-- Deploy order: jalankan SEBELUM deploy API. Backup dulu di produksi.
-- =============================================================================

-- preflight: must be the movira_core schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('app_user','app_role')) <> 2, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'app_user' AND column_name = 'account_status' AND COLUMN_TYPE LIKE '%pending_verification%') = 0,
    'ALTER TABLE `app_user` MODIFY `account_status` ENUM(''pending'',''waiting_payment'',''verified'',''suspended'',''disabled'',''rejected'',''pending_verification'') NOT NULL DEFAULT ''pending''',
    'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
