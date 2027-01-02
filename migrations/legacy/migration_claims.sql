-- =============================================================================
-- Migration: Claims management (v1.5.0)
-- =============================================================================
-- A claim is registered against one policy. The customer is always taken from
-- the policy. Status flow:
--
--   reported → survey → documents_complete → approved → paid
--            ↘ (survey is optional)      ↘ rejected (can be reopened to documents_complete)
--
-- claims          one row per claim, with deductible (risiko sendiri), approved
--                 and settlement amounts and the payment date.
-- claim_events    append-only timeline: registration, every status change, agent
--                 follow-ups (WhatsApp / phone / ...) and notes, document uploads.
-- documents       gains claim_requirement (which checklist item a file satisfies)
--                 and a real FK on the claim_id column reserved by
--                 migration_documents.sql.
--
-- Claims are soft-deleted (is_deleted) and only while still "reported" with no
-- documents. Money is whole IDR in bigint, like policies.
--
-- Run against the Agentra app schema, once. The two ALTERs are not idempotent.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `claims` (
  `claim_id`             varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`           varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK → movira_core.app_company.company_id (tenant scope)',
  `claim_number`         varchar(30)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Internal number, CLM-{year}-{seq}. Unique per company.',
  `insurer_claim_number` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Reference number issued by the insurer',
  `policy_id`            varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK → policies.policy_id',
  `customer_id`          varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK → customers.customer_id. Derived from the policy.',
  `date_of_loss`         date         NOT NULL COMMENT 'Must fall inside the policy coverage period',
  `reported_date`        date         NOT NULL COMMENT 'Date the claim was reported to the insurer',
  `cause`                varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Cause of loss, e.g. Tabrakan, Kebakaran, Pencurian',
  `loss_location`        varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description`          text         COLLATE utf8mb4_unicode_ci,
  `estimated_loss`       bigint       NOT NULL DEFAULT '0' COMMENT 'IDR, the customer''s / agent''s estimate',
  `deductible`           bigint       NOT NULL DEFAULT '0' COMMENT 'IDR, risiko sendiri borne by the customer',
  `approved_amount`      bigint       DEFAULT NULL COMMENT 'IDR, set when approved',
  `settlement_amount`    bigint       DEFAULT NULL COMMENT 'IDR actually paid by the insurer, set when paid',
  `payment_date`         date         DEFAULT NULL,
  `status`               enum('reported','survey','documents_complete','approved','rejected','paid')
                         COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'reported',
  `status_changed_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `surveyor_name`        varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Surveyor / loss adjuster',
  `survey_date`          date         DEFAULT NULL,
  `rejection_reason`     varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_deleted`           tinyint(1)   NOT NULL DEFAULT '0',
  `deleted_at`           datetime     DEFAULT NULL,
  `deleted_by`           varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by`           varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK → movira_core.app_user.user_id',
  `created_at`           datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by`           varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at`           datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`claim_id`),
  UNIQUE KEY `uq_claim_number_company` (`company_id`, `claim_number`),
  KEY `idx_claim_company_status` (`company_id`, `is_deleted`, `status`),
  KEY `idx_claim_policy` (`policy_id`),
  KEY `idx_claim_customer` (`customer_id`),
  KEY `idx_claim_date_of_loss` (`date_of_loss`),
  CONSTRAINT `fk_claim_policy`   FOREIGN KEY (`policy_id`)   REFERENCES `policies`  (`policy_id`)   ON UPDATE CASCADE,
  CONSTRAINT `fk_claim_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`customer_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Insurance claims registered against policies.';

CREATE TABLE IF NOT EXISTS `claim_events` (
  `event_id`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `claim_id`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`  varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `event_type`  enum('registered','status_changed','followup','note','updated','document_uploaded','document_deleted')
                COLLATE utf8mb4_unicode_ci NOT NULL,
  `from_status` varchar(30)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `to_status`   varchar(30)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `channel`     varchar(30)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'followup only: whatsapp | phone | email | in_person | insurer',
  `description` text         COLLATE utf8mb4_unicode_ci,
  `event_date`  date         NOT NULL COMMENT 'Date the event happened (follow-ups can be back-dated)',
  `created_by`  varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`event_id`),
  KEY `idx_cev_claim` (`claim_id`, `event_date`, `created_at`),
  CONSTRAINT `fk_cev_claim` FOREIGN KEY (`claim_id`) REFERENCES `claims` (`claim_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Claim timeline and follow-up log. Append-only.';

-- Documents: which checklist item the file satisfies (NULL = extra document) and a real FK for claim_id.
ALTER TABLE `documents`
  ADD COLUMN `claim_requirement` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL
      COMMENT 'Checklist key from helpers/claims.php (e.g. stnk). NULL = additional claim document.' AFTER `claim_id`,
  ADD CONSTRAINT `fk_document_claim` FOREIGN KEY (`claim_id`) REFERENCES `claims` (`claim_id`) ON UPDATE CASCADE;
