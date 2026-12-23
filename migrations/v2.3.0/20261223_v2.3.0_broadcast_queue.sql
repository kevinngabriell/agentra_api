-- AM-09: WhatsApp broadcasts are queued and sent by services/broadcast-worker.php in small batches,
-- instead of inside the HTTP request (which blocked the single PHP server for every tenant).
-- Idempotent: safe to run more than once.

CREATE TABLE IF NOT EXISTS `message_broadcast_queue` (
  `queue_id`     varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `broadcast_id` varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`   varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `customer_id`  varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `template_id`  varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `recipient`    varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `body`         text         CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Already rendered when queued',
  `sent_by`      varchar(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `status`       enum('queued','processing','sent','failed') NOT NULL DEFAULT 'queued',
  `claim_token`  varchar(40)  DEFAULT NULL,
  `error`        text         CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `created_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   datetime     DEFAULT NULL,
  PRIMARY KEY (`queue_id`),
  KEY `idx_mbq_status` (`status`, `created_at`),
  KEY `idx_mbq_broadcast` (`broadcast_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Broadcast progress: 'queued' until the worker has picked it up, 'sending' while rows remain, then 'done'.
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'message_broadcasts' AND column_name = 'status') = 0,
    'ALTER TABLE `message_broadcasts` ADD COLUMN `status` varchar(20) NOT NULL DEFAULT ''done'' AFTER `failed_count`',
    'DO 0');
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
