-- =============================================================================
-- Migration: Document management (v1.4.0)
-- =============================================================================
-- One table for every uploaded file: policy documents, endorsements, SPPA,
-- KYC documents (KTP, NPWP, NIB, akta pendirian), survey photos, claim
-- documents and anything else.
--
-- Every document belongs to a customer. policy_id is optional (KYC documents
-- belong to the customer, not to a policy); claim_id is reserved for the claims
-- module and has no FK yet because the claims table does not exist.
--
-- Files live in Cloudeka S3 under "agentra[-dev]/{company_id}/documents/...";
-- file_key stores the object key, never a URL — download links are presigned
-- on demand by GET /documents/{id}/url.
--
-- Audit trail: documents are never hard-deleted. DELETE sets is_deleted = 1 and
-- keeps the object. Documents on expired policies cannot be deleted at all —
-- they are archived (status = 'archived') instead.
--
-- Supersedes `policy_documents`, which was never used (0 rows) and is left in
-- place untouched.
--
-- Run against the Agentra app schema. Additive only; safe on a live DB.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `documents` (
  `document_id`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`     varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK → movira_core.app_company.company_id (tenant scope)',
  `customer_id`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK → customers.customer_id. Always set; derived from the policy when policy_id is given.',
  `policy_id`      varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'FK → policies.policy_id. NULL = customer-level document (e.g. KYC).',
  `claim_id`       varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Reserved for the claims module (no FK yet).',
  `document_type`  enum('policy','endorsement','sppa','ktp','npwp','nib','akta_pendirian','survey_photo','claim','payment_proof','other')
                   COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'other',
  `title`          varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Optional label; UI falls back to file_name.',
  `notes`          text         COLLATE utf8mb4_unicode_ci,
  `document_year`  smallint     NOT NULL COMMENT 'Year used for filtering: policy coverage_start year, else upload year, unless overridden.',
  `file_key`       varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'S3 object key (not a URL).',
  `file_name`      varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Original file name as uploaded.',
  `mime_type`      varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'application/pdf | image/jpeg | image/png',
  `file_size`      int unsigned NOT NULL COMMENT 'Bytes',
  `status`         enum('active','archived') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `archived_at`    datetime     DEFAULT NULL,
  `archived_by`    varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `archive_reason` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_deleted`     tinyint(1)   NOT NULL DEFAULT '0' COMMENT 'Soft delete — rows and objects are never removed.',
  `deleted_at`     datetime     DEFAULT NULL,
  `deleted_by`     varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `uploaded_by`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK → movira_core.app_user.user_id',
  `uploaded_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by`     varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at`     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`document_id`),
  KEY `idx_doc_company_status` (`company_id`, `is_deleted`, `status`),
  KEY `idx_doc_customer` (`customer_id`),
  KEY `idx_doc_policy` (`policy_id`),
  KEY `idx_doc_claim` (`claim_id`),
  KEY `idx_doc_type` (`document_type`),
  KEY `idx_doc_year` (`document_year`),
  CONSTRAINT `fk_document_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`customer_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_document_policy`   FOREIGN KEY (`policy_id`)   REFERENCES `policies`  (`policy_id`)   ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Uploaded documents (policy, KYC, survey, claim). Stored on Cloudeka S3. Soft delete + archive only.';
