-- =============================================================================
-- Migration: Customer 360 and customer groups (v1.11.0)
-- =============================================================================
-- customer_groups   a group of related customers (a holding and its subsidiaries, a family).
-- customers.group_id the group a customer belongs to; NULL = not grouped.
--
-- Run against the Agentra app schema, once. The ALTER is not idempotent.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `customer_groups` (
  `group_id`   varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id` varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `name`       varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `notes`      varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`group_id`),
  UNIQUE KEY `uq_customer_group_name` (`company_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `customers`
  ADD COLUMN `group_id` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'customer_groups.group_id' AFTER `referred_by_agent_id`,
  ADD KEY `idx_customer_group` (`group_id`);
