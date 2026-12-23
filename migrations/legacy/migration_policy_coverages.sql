-- migration_policy_coverages.sql
-- Creates the policy_coverages child table referenced by:
--   helpers/coverage.php, policies/coverages.php, policies/renew.php,
--   policies/export.php, policies/index.php
--
-- Previously this file was corrupted (a single 1-byte `\`), so any fresh DB
-- deployment failed with "Table 'agentra_dev.policy_coverages' doesn't exist".
-- DDL sourced from POLICY_COVERAGES_DOCUMENTATION.md §2.1.

CREATE TABLE IF NOT EXISTS `policy_coverages` (
  `coverage_id`     varchar(50)   NOT NULL,
  `policy_id`       varchar(50)   NOT NULL,
  `coverage_type`   varchar(50)   NOT NULL COMMENT 'bangunan | stok | invenisi | mesin | dll',
  `coverage_label`  varchar(100)  DEFAULT NULL COMMENT 'Free label e.g. Stok 1, Stok 2',
  `sum_insured`     bigint        NOT NULL DEFAULT 0 COMMENT 'Uang pertanggungan in IDR',
  `rate_permille`   decimal(8,4)  NOT NULL DEFAULT 0 COMMENT 'Per-mille rate e.g. 2.28 means 2.28 permille',
  `premium_amount`  bigint        NOT NULL DEFAULT 0 COMMENT 'sum_insured * rate_permille / 1000',
  `count_in_tsi`    tinyint(1)    NOT NULL DEFAULT 1 COMMENT '1 = UP counts toward policy TSI; 0 = premium only',
  `created_by`      varchar(50)   NOT NULL,
  `created_at`      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by`      varchar(50)   DEFAULT NULL,
  `updated_at`      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`coverage_id`),
  KEY `idx_cov_policy` (`policy_id`),
  CONSTRAINT `fk_cov_policy`
    FOREIGN KEY (`policy_id`) REFERENCES `policies` (`policy_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
