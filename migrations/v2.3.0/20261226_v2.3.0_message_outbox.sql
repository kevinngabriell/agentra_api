-- =============================================================================
-- Agentra v2.3.0: WhatsApp outbox for forgot-password (CODE_REVIEW_2026-12-22: AC-12)
-- =============================================================================
-- forgot-password no longer calls WAHA inside the HTTP request. It writes the message here, in the
-- same transaction as the reset token, and services/broadcast-worker.php (existing cron, scope
-- "broadcast-worker") sends it. Without the worker running, reset codes are never delivered.
--
-- The body holds the reset code until the row is sent or fails; the worker then clears it.
--
-- Run with the APP schema selected (USE agentra_dev, or agentra for production). Not schema-qualified.
-- Deploy order: run this, deploy the API, and make sure the broadcast-worker cron is running.
-- Idempotent: CREATE TABLE IF NOT EXISTS.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `message_outbox` (
  `outbox_id`   varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `purpose`     varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`  varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ref_id`      varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'user_id for forgot_password',
  `chat_id`     varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `body`        text         CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci COMMENT 'NULL once sent or failed',
  `status`      enum('queued','processing','sent','failed') NOT NULL DEFAULT 'queued',
  `claim_token` varchar(40)  DEFAULT NULL,
  `error`       varchar(300) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  datetime     DEFAULT NULL,
  PRIMARY KEY (`outbox_id`),
  KEY `idx_mo_status` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
