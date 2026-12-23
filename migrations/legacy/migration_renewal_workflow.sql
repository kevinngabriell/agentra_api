-- =============================================================================
-- Migration: Renewal quote workflow (v1.11.0)
-- =============================================================================
-- renewal_workflows        one row per expiring policy (policy_id is unique): where the renewal
--                          is in its stages, the terms the insurer offered, and why it was lost.
--                          A policy with no row is 'not_started'.
-- renewal_workflow_events  the timeline: one row per stage move.
--
-- Stages: not_started -> terms_requested -> terms_received -> offered -> accepted -> issued
--         declined can be reached from any open stage and needs lost_reason; reopening goes back
--         to terms_requested. 'issued' is set by POST /policies/{id}/renew, never by hand.
--
-- Run against the Agentra app schema, once. Safe on a live DB: only new tables.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `renewal_workflows` (
  `workflow_id`        varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`         varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `policy_id`          varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'The expiring policy',
  `stage`              enum('not_started','terms_requested','terms_received','offered','accepted','declined','issued') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'not_started',
  `stage_changed_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `insurer_reference`  varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Insurer quote / offer number',
  `new_sum_insured`    bigint       DEFAULT NULL COMMENT 'IDR, proposed for the new term',
  `new_premium`        bigint       DEFAULT NULL COMMENT 'IDR, proposed for the new term',
  `new_commission_rate` decimal(5,2) DEFAULT NULL COMMENT '%, proposed for the new term',
  `new_terms_notes`    text COLLATE utf8mb4_unicode_ci COMMENT 'Changes in terms, clauses or deductibles',
  `sum_insured_reviewed` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'The agent has reviewed the sum insured with the customer',
  `review_note`        varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lost_reason`        enum('price','competitor','service','no_longer_needed','asset_sold','no_response','other') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lost_note`          varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `renewed_policy_id`  varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'The policy issued for the new term',
  `created_by`         varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by`         varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at`         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`workflow_id`),
  UNIQUE KEY `uq_renewal_workflow_policy` (`policy_id`),
  KEY `idx_renewal_workflow_company_stage` (`company_id`, `stage`),
  CONSTRAINT `fk_renewal_workflow_policy` FOREIGN KEY (`policy_id`) REFERENCES `policies` (`policy_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `renewal_workflow_events` (
  `event_id`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `workflow_id` varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `from_stage`  varchar(30)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `to_stage`    varchar(30)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `note`        varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by`  varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`event_id`),
  KEY `idx_renewal_event_workflow` (`workflow_id`, `created_at`),
  CONSTRAINT `fk_renewal_event_workflow` FOREIGN KEY (`workflow_id`) REFERENCES `renewal_workflows` (`workflow_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
