-- =============================================================================
-- Agentra v2.3.0: verifikasi akun pendaftaran (AC-31)
-- =============================================================================
-- Akun baru berstatus app_user.account_status = 'pending_verification' sampai OTP WhatsApp
-- berhasil DAN (untuk paket berbayar) pembayaran sudah aktif. Urutan keduanya bebas.
-- Tabel ini ada di schema Agentra (bukan movira_core yang dipakai bersama).
--
-- Additive only, re-runnable. Jalankan di schema Agentra app (agentra_dev / agentra).
-- Deploy order: jalankan migrasi ini SEBELUM deploy kode.
-- =============================================================================

-- preflight: must be the Agentra app schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('subscription_payment')) <> 1, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

CREATE TABLE IF NOT EXISTS account_verification (
  user_id           VARCHAR(64)  NOT NULL,
  company_id        VARCHAR(64)  NOT NULL,
  requires_payment  TINYINT(1)   NOT NULL DEFAULT 0,
  otp_hash          VARCHAR(255) NULL,
  otp_expires_at    DATETIME     NULL,
  otp_attempts      INT          NOT NULL DEFAULT 0,
  otp_verified_at   DATETIME     NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY idx_av_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='OTP verifikasi akun pendaftaran (AC-31). otp_hash = bcrypt, bukan plaintext.';
