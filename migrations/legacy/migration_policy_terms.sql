-- =============================================================================
-- Migration: Deductibles, clauses and extensions (v1.9.0)
-- =============================================================================
-- policy_terms   one row per deductible (risiko sendiri), clause (klausula) or
--                extension (perluasan jaminan) on a policy.
--
--                coverage_id NULL     = applies to the whole policy
--                coverage_id set      = applies to that coverage item only
--                                       (deleting the item deletes its terms)
--
--                Deductibles carry deductible_type plus an amount and/or a percent:
--                  fixed                amount
--                  percent_claim        percent of the claim, with `amount` as the minimum
--                  percent_sum_insured  percent of the sum insured, with `amount` as the minimum
--
--                Clauses and extensions are a title (picked from the web catalog via
--                clause_code, or free text) plus the wording in `description`.
--
-- Run against the Agentra app schema, once. Safe on a live DB: only a new table.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `policy_terms` (
  `term_id`     varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`  varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `policy_id`   varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `coverage_id` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `term_type`   enum('deductible','clause','extension') COLLATE utf8mb4_unicode_ci NOT NULL,
  `clause_code` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Catalog code when picked from the list; NULL for free text',
  `title`       varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deductible_type`    enum('fixed','percent_claim','percent_sum_insured') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deductible_amount`  bigint DEFAULT NULL COMMENT 'IDR: the fixed amount, or the minimum for a percent deductible',
  `deductible_percent` decimal(6,3) DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`term_id`),
  KEY `idx_terms_policy` (`policy_id`, `term_type`),
  KEY `idx_terms_coverage` (`coverage_id`),
  CONSTRAINT `fk_terms_policy`   FOREIGN KEY (`policy_id`)   REFERENCES `policies` (`policy_id`)            ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_terms_coverage` FOREIGN KEY (`coverage_id`) REFERENCES `policy_coverages` (`coverage_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
