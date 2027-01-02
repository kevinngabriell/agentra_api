-- =============================================================================
-- Migration: Customer communication (v1.11.0)
-- =============================================================================
-- message_templates   the template library. Default templates are created for a company the first
--                     time it opens the library. A birthday template, or a holiday template with a
--                     date, is sent by POST /services/greetings when auto_send = 1.
-- message_broadcasts  one row per broadcast to a customer segment.
-- message_log         every WhatsApp message the API sent or tried to send, per customer and policy.
--
-- Run against the Agentra app schema, once. Safe on a live DB: only new tables.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `message_templates` (
  `template_id`   varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `template_type` enum('invoice','payment_reminder','birthday','holiday','broadcast','custom') COLLATE utf8mb4_unicode_ci NOT NULL,
  `name`          varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body`          text         COLLATE utf8mb4_unicode_ci NOT NULL,
  `send_on_date`  date         DEFAULT NULL COMMENT 'holiday only: the day it goes out',
  `repeat_yearly` tinyint(1)   NOT NULL DEFAULT 0 COMMENT 'holiday only: match month and day every year',
  `auto_send`     tinyint(1)   NOT NULL DEFAULT 0 COMMENT 'birthday / holiday: sent by the greetings cron',
  `created_by`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`template_id`),
  KEY `idx_message_template_company` (`company_id`, `template_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_broadcasts` (
  `broadcast_id`   varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`     varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `name`           varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `filters`        text         COLLATE utf8mb4_unicode_ci COMMENT 'JSON: product_type, insurer_id, city, customer_type',
  `body`           text         COLLATE utf8mb4_unicode_ci NOT NULL,
  `recipient_count` int         NOT NULL DEFAULT 0,
  `sent_count`     int          NOT NULL DEFAULT 0,
  `failed_count`   int          NOT NULL DEFAULT 0,
  `created_by`     varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`broadcast_id`),
  KEY `idx_message_broadcast_company` (`company_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_log` (
  `log_id`        varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `customer_id`   varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `policy_id`     varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `template_id`   varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `broadcast_id`  varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `message_type`  enum('renewal','invoice','payment_reminder','birthday','holiday','broadcast','custom') COLLATE utf8mb4_unicode_ci NOT NULL,
  `trigger_source` enum('manual','broadcast','auto') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'manual',
  `recipient`     varchar(40)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'WhatsApp chat id',
  `body`          text         COLLATE utf8mb4_unicode_ci NOT NULL,
  `status`        enum('sent','failed') COLLATE utf8mb4_unicode_ci NOT NULL,
  `error`         varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sent_by`       varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'NULL for the cron',
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`log_id`),
  KEY `idx_message_log_customer` (`company_id`, `customer_id`, `created_at`),
  KEY `idx_message_log_policy` (`policy_id`, `created_at`),
  KEY `idx_message_log_template_customer` (`template_id`, `customer_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
