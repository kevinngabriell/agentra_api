-- =============================================================================
-- Migration: Master Wilayah (Indonesian Administrative Regions)
-- =============================================================================
-- Mirrors province / regency / district / village reference data from the
-- wilayah.id public API into local lookup tables, so a future geocoded/
-- structured version of policies.risk_province / risk_city / risk_district /
-- risk_village can resolve to a stable code instead of only a free-text name.
--
-- Source:
--   https://wilayah.id/api/provinces.json
--   https://wilayah.id/api/regencies/{PROVINCE_CODE}.json
--   https://wilayah.id/api/districts/{REGENCY_CODE}.json
--   https://wilayah.id/api/villages/{DISTRICT_CODE}.json
--
-- `master_city` corresponds to wilayah.id's "regencies" level (administrative
-- area level 2) and covers both Kabupaten and Kota — named `city` to match
-- the existing `risk_city` field on `policies`.
--
-- Source codes are hierarchical and already globally unique at every level
-- (e.g. village code "32.01.01.1001" fully qualifies its province/city/
-- district), so each *_code column carries its own UNIQUE key rather than a
-- compound one. Parent *_id columns are still stored for fast joins.
--
-- is_active: flipped to 0 by the sync job/manual trigger when a code no
-- longer appears in the upstream response (region merged/renamed/dissolved
-- via a new DOB regulation) — never hard-deleted, since existing policies
-- may still reference it.
--
-- No FK constraints, consistent with the rest of this schema (see
-- migration_master_products.sql) — integrity enforced at the app layer.
--
-- Run against the Agentra app schema. New tables only — safe on a live DB.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `master_province` (
  `province_id`   varchar(50)  NOT NULL COMMENT 'UUID',
  `province_code` varchar(10)  NOT NULL COMMENT 'wilayah.id province code, e.g. "32"',
  `province_name` varchar(150) NOT NULL COMMENT 'e.g. "Jawa Barat"',
  `is_active`     tinyint(1)   NOT NULL DEFAULT 1 COMMENT 'Set to 0 by sync/manual trigger when the code no longer exists upstream',
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`province_id`),
  UNIQUE KEY `uq_master_province_code` (`province_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `master_city` (
  `city_id`     varchar(50)  NOT NULL COMMENT 'UUID',
  `province_id` varchar(50)  NOT NULL COMMENT 'FK -> master_province.province_id',
  `city_code`   varchar(15)  NOT NULL COMMENT 'wilayah.id regency code, e.g. "32.01"',
  `city_name`   varchar(150) NOT NULL COMMENT 'e.g. "Kabupaten Bogor" / "Kota Bandung"',
  `is_active`   tinyint(1)   NOT NULL DEFAULT 1 COMMENT 'Set to 0 by sync/manual trigger when the code no longer exists upstream',
  `created_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`city_id`),
  UNIQUE KEY `uq_master_city_code` (`city_code`),
  KEY `idx_master_city_province` (`province_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `master_district` (
  `district_id`   varchar(50)  NOT NULL COMMENT 'UUID',
  `city_id`       varchar(50)  NOT NULL COMMENT 'FK -> master_city.city_id',
  `district_code` varchar(20)  NOT NULL COMMENT 'wilayah.id district code, e.g. "32.01.01"',
  `district_name` varchar(150) NOT NULL COMMENT 'e.g. "Cibinong"',
  `is_active`     tinyint(1)   NOT NULL DEFAULT 1 COMMENT 'Set to 0 by sync/manual trigger when the code no longer exists upstream',
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`district_id`),
  UNIQUE KEY `uq_master_district_code` (`district_code`),
  KEY `idx_master_district_city` (`city_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `master_village` (
  `village_id`   varchar(50)  NOT NULL COMMENT 'UUID',
  `district_id`  varchar(50)  NOT NULL COMMENT 'FK -> master_district.district_id',
  `village_code` varchar(25)  NOT NULL COMMENT 'wilayah.id village code, e.g. "32.01.01.1001"',
  `village_name` varchar(150) NOT NULL COMMENT 'e.g. "Cibinong" (Kelurahan/Desa)',
  `is_active`    tinyint(1)   NOT NULL DEFAULT 1 COMMENT 'Set to 0 by sync/manual trigger when the code no longer exists upstream',
  `created_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`village_id`),
  UNIQUE KEY `uq_master_village_code` (`village_code`),
  KEY `idx_master_village_district` (`district_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
