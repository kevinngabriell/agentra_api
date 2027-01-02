-- =============================================================================
-- Migration: Commission reconciliation per insurer statement (v1.8.0)
-- =============================================================================
-- commission_statements       one payment / commission statement received from an
--                             insurer: date, total amount, reference.
-- commission_statement_items  matches a statement to individual commission rows.
--                             A commission belongs to at most one statement
--                             (UNIQUE commission_id); allocated_amount is what the
--                             insurer actually paid for it.
--
-- Unmatched remainder of a statement = amount - SUM(allocated_amount).
-- Run against the Agentra app schema, once.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `commission_statements` (
  `statement_id`     varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`       varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `insurer_id`       varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `statement_date`   date         NOT NULL,
  `amount`           bigint       NOT NULL COMMENT 'IDR paid by the insurer in this statement',
  `reference_number` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `notes`            text         COLLATE utf8mb4_unicode_ci,
  `created_by`       varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`statement_id`),
  KEY `idx_statement_company_date` (`company_id`, `statement_date`),
  KEY `idx_statement_insurer` (`insurer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `commission_statement_items` (
  `statement_id`     varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `commission_id`    varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `allocated_amount` bigint      NOT NULL COMMENT 'IDR the insurer paid for this commission',
  `created_at`       datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`statement_id`, `commission_id`),
  UNIQUE KEY `uq_statement_item_commission` (`commission_id`),
  CONSTRAINT `fk_csi_statement`  FOREIGN KEY (`statement_id`)  REFERENCES `commission_statements` (`statement_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_csi_commission` FOREIGN KEY (`commission_id`) REFERENCES `commissions` (`commission_id`)          ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
