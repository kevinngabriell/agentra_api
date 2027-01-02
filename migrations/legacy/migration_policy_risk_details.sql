-- =============================================================================
-- Migration: Product-specific risk details (v1.8.0)
-- =============================================================================
-- Until now every product shared the free-text `object_insured` field. This adds
-- structured, searchable risk data per product:
--
-- policy_risk_details       one row per policy (1:1). Motor, cargo, fire and
--                           travel columns live side by side; which ones apply
--                           is decided by the policy's product (see
--                           helpers/risk_details.php). Plate, chassis, engine and
--                           B/L numbers are indexed for policy search.
-- policy_risk_members       travellers (travel), insured people and beneficiaries
--                           (personal accident / AEP), with per-person benefits.
-- policy_cargo_declarations per-shipment declarations under a cargo open cover.
--                           Informational: they do not change the master policy's
--                           premium or sum insured.
--
-- `object_insured` is unchanged and still describes what is insured in words.
--
-- Run against the Agentra app schema, once. Safe on a live DB: only new tables.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `policy_risk_details` (
  `policy_id`      varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`     varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,

  -- Motor (car / motorcycle)
  `plate_number`   varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Upper-case as entered, e.g. "B 1234 XYZ"',
  `chassis_number` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'No. rangka (VIN)',
  `engine_number`  varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'No. mesin',
  `vehicle_make`   varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vehicle_model`  varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vehicle_year`   smallint DEFAULT NULL,
  `vehicle_color`  varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vehicle_usage`  enum('private','commercial') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motor_coverage_type` enum('comprehensive','tlo') COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Comprehensive = all risks, TLO = total loss only',
  `vehicle_value`  bigint DEFAULT NULL COMMENT 'IDR',
  `tariff_region`  tinyint DEFAULT NULL COMMENT 'OJK motor tariff region, 1-3',

  -- Extensions shared by motor and fire (flood, earthquake, RSMDCC, terrorism)
  `ext_flood`      tinyint(1) NOT NULL DEFAULT 0,
  `ext_earthquake` tinyint(1) NOT NULL DEFAULT 0,
  `ext_rsmdcc`     tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Riot, strike, malicious damage, civil commotion',
  `ext_terrorism`  tinyint(1) NOT NULL DEFAULT 0,

  -- Motor-only extensions. NULL = not taken; amounts are IDR limits.
  `tpl_limit`          bigint DEFAULT NULL COMMENT 'Third-party liability limit',
  `pa_driver_limit`    bigint DEFAULT NULL COMMENT 'Personal accident, driver',
  `pa_passenger_limit` bigint DEFAULT NULL COMMENT 'Personal accident, per passenger',
  `pa_passenger_seats` tinyint DEFAULT NULL,

  -- Cargo
  `conveyance_name`   varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Vessel / vehicle / flight',
  `voyage_from`       varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `voyage_to`         varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `bl_awb_number`     varchar(60)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Bill of lading / air waybill',
  `departure_date`    date DEFAULT NULL,
  `icc_clause`        enum('A','B','C') COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Institute Cargo Clauses',
  `goods_description` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_open_cover`     tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = master policy with per-shipment declarations',

  -- Travel
  `destinations`            varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Comma-separated; the trip dates are the policy coverage dates',
  `schengen_certificate_no` varchar(60)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Set = Schengen certificate issued',

  -- Fire / property
  `occupation_code`        varchar(40)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `occupation_description` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `survey_status`          enum('not_required','pending','scheduled','done') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `survey_date`            date DEFAULT NULL,

  `created_by` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`policy_id`),
  KEY `idx_risk_company_plate`   (`company_id`, `plate_number`),
  KEY `idx_risk_company_chassis` (`company_id`, `chassis_number`),
  KEY `idx_risk_company_bl`      (`company_id`, `bl_awb_number`),
  CONSTRAINT `fk_risk_details_policy` FOREIGN KEY (`policy_id`) REFERENCES `policies` (`policy_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `policy_risk_members` (
  `member_id`  varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `policy_id`  varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `member_role` enum('traveller','insured','beneficiary') COLLATE utf8mb4_unicode_ci NOT NULL,
  `full_name`  varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `id_number`  varchar(40)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'KTP or passport number',
  `birth_date` date DEFAULT NULL,
  `relationship` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Relation to the policyholder, e.g. spouse, child',
  `benefit_death`      bigint DEFAULT NULL COMMENT 'IDR; insured / traveller only',
  `benefit_disability` bigint DEFAULT NULL COMMENT 'IDR; insured / traveller only',
  `benefit_medical`    bigint DEFAULT NULL COMMENT 'IDR; insured / traveller only',
  `share_percent`      decimal(5,2) DEFAULT NULL COMMENT 'Beneficiary share of the death benefit',
  `sort_order` smallint NOT NULL DEFAULT 0,
  `created_by` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`member_id`),
  KEY `idx_risk_member_policy` (`policy_id`, `member_role`, `sort_order`),
  CONSTRAINT `fk_risk_member_policy` FOREIGN KEY (`policy_id`) REFERENCES `policies` (`policy_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `policy_cargo_declarations` (
  `declaration_id` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`     varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `policy_id`      varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `declaration_date` date NOT NULL,
  `conveyance_name`  varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `voyage_from`      varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `voyage_to`        varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `bl_awb_number`    varchar(60)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `departure_date`   date DEFAULT NULL,
  `goods_description` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sum_insured`    bigint NOT NULL DEFAULT 0 COMMENT 'IDR, this shipment',
  `premium_amount` bigint NOT NULL DEFAULT 0 COMMENT 'IDR, this shipment',
  `notes`          varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`declaration_id`),
  KEY `idx_decl_policy_date` (`policy_id`, `declaration_date`),
  KEY `idx_decl_company_bl`  (`company_id`, `bl_awb_number`),
  CONSTRAINT `fk_decl_policy` FOREIGN KEY (`policy_id`) REFERENCES `policies` (`policy_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
