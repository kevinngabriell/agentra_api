-- =============================================================================
-- Agentra v2.3.0: sesi login yang bisa dicabut (FI-02) dan bukti persetujuan S&K (FI-15)
-- =============================================================================
-- user_session: satu baris per login. Refresh token dirotasi; pemakaian ulang token lama mencabut sesi,
-- dan logout mencabut sesi itu saja (perangkat lain tetap masuk).
-- user_consent: append-only, versi Syarat & Kebijakan Privasi yang disetujui saat mendaftar (UU PDP).
--
-- Schema: agentra (bukan movira_core). Additive dan re-runnable.
-- Deploy order: jalankan SEBELUM deploy API. Tanpa tabel ini login dan register gagal.
-- =============================================================================

-- preflight: must be the agentra schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('policies','customers')) <> 2, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

CREATE TABLE IF NOT EXISTS `user_session` (
    `session_id`    VARCHAR(64)  NOT NULL,
    `user_id`       VARCHAR(50)  NOT NULL,
    `current_jti`   VARCHAR(32)  NOT NULL,
    `previous_jti`  VARCHAR(32)  DEFAULT NULL,
    `rotated_at`    DATETIME     DEFAULT NULL,
    `expires_at`    DATETIME     NOT NULL,
    `revoked_at`    DATETIME     DEFAULT NULL,
    `revoke_reason` VARCHAR(20)  DEFAULT NULL,
    `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`session_id`),
    KEY `idx_user_session_user` (`user_id`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_consent` (
    `consent_id`  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`     VARCHAR(50)  NOT NULL,
    `company_id`  VARCHAR(50)  NOT NULL,
    `doc_version` VARCHAR(20)  NOT NULL,
    `accepted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ip_address`  VARCHAR(45)  DEFAULT NULL,
    `user_agent`  VARCHAR(500) DEFAULT NULL,
    PRIMARY KEY (`consent_id`),
    KEY `idx_user_consent_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
