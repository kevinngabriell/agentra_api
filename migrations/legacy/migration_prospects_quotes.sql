-- =============================================================================
-- Migration: Prospects and quotes (v1.10.0)
-- =============================================================================
-- prospects      leads and competitor-held policies tracked as future leads.
--                prospect_type 'lead'              someone who may buy
--                prospect_type 'competitor_policy' a policy held with another broker /
--                                                  insurer; competitor_expiry is when it can be won
--                Linked to a customer (customer_id) once converted.
-- quotes         one quote per prospect request: product, sum insured, validity.
-- quote_options  one row per insurer offer inside a quote, shown side by side.
--                The option the customer picks is quotes.accepted_option_id; once the
--                policy is issued it is linked through quotes.policy_id.
--
-- Run against the Agentra app schema, once. Safe on a live DB: only new tables.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `prospects` (
  `prospect_id`    varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`     varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `prospect_type`  enum('lead','competitor_policy') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'lead',
  `name`           varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contact_name`   varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Contact person, for companies',
  `phone`          varchar(30)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `whatsapp`       varchar(30)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email`          varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `source`         enum('direct','referral','website','event','other') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'direct',
  `referred_by_agent_id` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'sub_agents.sub_agent_id',
  `product_interest` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Product code, same values as policies.product_type',
  `expected_premium` bigint NOT NULL DEFAULT 0 COMMENT 'IDR',
  `stage`          enum('new','contacted','quoted','negotiating','won','lost') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'new',
  `lost_reason`    enum('price','competitor','no_longer_needed','no_response','other') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lost_note`      varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stage_changed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `follow_up_date` date DEFAULT NULL,
  `competitor_insurer`       varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `competitor_policy_number` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `competitor_expiry`        date DEFAULT NULL,
  `competitor_premium`       bigint DEFAULT NULL COMMENT 'IDR, their current premium',
  `customer_id`    varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Set when converted to (or matched with) a customer',
  `notes`          text COLLATE utf8mb4_unicode_ci,
  `is_deleted`     tinyint(1) NOT NULL DEFAULT 0,
  `deleted_at`     datetime DEFAULT NULL,
  `deleted_by`     varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by`     varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`     datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by`     varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at`     datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`prospect_id`),
  KEY `idx_prospect_company_stage` (`company_id`, `is_deleted`, `stage`),
  KEY `idx_prospect_expiry` (`company_id`, `competitor_expiry`),
  KEY `idx_prospect_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quotes` (
  `quote_id`     varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`   varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `quote_number` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'QT-{year}-{seq}. Unique per company.',
  `prospect_id`  varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `product_type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `object_description` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'What is insured, in words',
  `sum_insured`  bigint NOT NULL DEFAULT 0,
  `coverage_start` date DEFAULT NULL,
  `coverage_end`   date DEFAULT NULL,
  `valid_until`  date DEFAULT NULL,
  `status`       enum('draft','sent','accepted','declined') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `sent_at`      datetime DEFAULT NULL,
  `accepted_option_id` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `policy_id`    varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Set when the accepted quote was issued as a policy',
  `notes`        text COLLATE utf8mb4_unicode_ci,
  `is_deleted`   tinyint(1) NOT NULL DEFAULT 0,
  `created_by`   varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`   datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by`   varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at`   datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`quote_id`),
  UNIQUE KEY `uq_quote_number_company` (`company_id`, `quote_number`),
  KEY `idx_quote_prospect` (`prospect_id`),
  KEY `idx_quote_company_status` (`company_id`, `is_deleted`, `status`),
  CONSTRAINT `fk_quote_prospect` FOREIGN KEY (`prospect_id`) REFERENCES `prospects` (`prospect_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quote_options` (
  `option_id`      varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `quote_id`       varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`     varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `insurer_id`     varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rate_permille`  decimal(8,4) DEFAULT NULL COMMENT 'Per-mille rate; NULL when the premium was typed in directly',
  `premium_amount` bigint NOT NULL DEFAULT 0 COMMENT 'sum_insured * rate_permille / 1000 unless entered directly',
  `biaya_polis`    bigint NOT NULL DEFAULT 0,
  `materai_amount` bigint NOT NULL DEFAULT 0,
  `deductible_note` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Risiko sendiri in words',
  `terms_note`     text COLLATE utf8mb4_unicode_ci COMMENT 'Clauses, extensions and conditions in words',
  `sort_order`     tinyint NOT NULL DEFAULT 0,
  PRIMARY KEY (`option_id`),
  KEY `idx_qopt_quote` (`quote_id`),
  CONSTRAINT `fk_qopt_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`quote_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
