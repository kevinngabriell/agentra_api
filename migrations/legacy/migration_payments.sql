-- =============================================================================
-- Migration: Premium payment tracking (v1.6.0)
-- =============================================================================
-- policies                gains payment_due_date (premium payment warranty),
--                         payment_date and payment_reference (transfer reference).
--                         Rows without payment_due_date fall back to
--                         coverage_start + 30 days (PAYMENT_WARRANTY_DAYS in
--                         helpers/payments.php), so no back-fill is needed.
-- policy_installments    optional instalment schedule: several due dates and
--                         amounts per policy, each paid on its own.
--
-- Run against the Agentra app schema, once. The ALTER is not idempotent.
-- =============================================================================

ALTER TABLE `policies`
  ADD COLUMN `payment_due_date`  date         DEFAULT NULL COMMENT 'Premium due date (premium payment warranty). NULL = coverage_start + 30 days.',
  ADD COLUMN `payment_date`      date         DEFAULT NULL COMMENT 'Date the premium was received',
  ADD COLUMN `payment_reference` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Transfer reference number';

CREATE TABLE IF NOT EXISTS `policy_installments` (
  `installment_id` varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`     varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `policy_id`      varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `seq`            smallint     NOT NULL COMMENT '1-based order within the policy',
  `due_date`       date         NOT NULL,
  `amount`         bigint       NOT NULL COMMENT 'IDR',
  `paid_date`      date         DEFAULT NULL,
  `payment_reference` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by`     varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`installment_id`),
  UNIQUE KEY `uq_installment_seq` (`policy_id`, `seq`),
  KEY `idx_installment_company_due` (`company_id`, `paid_date`, `due_date`),
  CONSTRAINT `fk_installment_policy` FOREIGN KEY (`policy_id`) REFERENCES `policies` (`policy_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
