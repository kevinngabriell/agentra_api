-- Product types: master_products.product_type classifies each company-defined product into a fixed
-- general-insurance line (see PRODUCT_TYPES in helpers/product_types.php). The type drives the policy
-- risk form and its enum options; product_code / name / commission stay company-editable.
--
-- Run ONCE. Order: 1) add column  2) backfill  3) check  4) (later) NOT NULL.

-- 1) Nullable first, so existing rows and a rolling deploy keep working.
ALTER TABLE `master_products`
  ADD COLUMN `product_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL
    COMMENT 'Fixed insurance line: fire, earthquake, motor, cargo, travel, personal_accident, liability, engineering, marine_hull, health, bonds, others'
    AFTER `product_name`,
  ADD KEY `idx_master_products_type` (`company_id`, `product_type`);

-- 2) Backfill. Review the mapping before running; only rows still NULL are touched (re-runnable).
--    Matches on code first, then on name, so it works for codes like '01' / '63' / 'par 63'.
UPDATE `master_products` SET `product_type` = CASE
    WHEN LOWER(product_code) IN ('fire','kebakaran','01','08','61','62','88','881','par 63')
      OR LOWER(product_name) LIKE '%kebakaran%' OR LOWER(product_name) LIKE 'par %'
      OR LOWER(product_name) LIKE '%rumah tinggal%'                      THEN 'fire'
    WHEN LOWER(product_name) LIKE '%gempa%'                              THEN 'earthquake'
    WHEN LOWER(product_code) IN ('car','motorcycle','motor','mobil','02')
      OR LOWER(product_name) LIKE '%mobil%' OR LOWER(product_name) LIKE '%kendaraan%' THEN 'motor'
    WHEN LOWER(product_code) IN ('cargo','kargo') OR LOWER(product_name) LIKE '%cargo%' THEN 'cargo'
    WHEN LOWER(product_code) IN ('travel','perjalanan') OR LOWER(product_name) LIKE '%travel%' THEN 'travel'
    WHEN LOWER(product_code) IN ('kecelakaan','personal accident')
      OR LOWER(product_name) LIKE '%personal accident%' OR LOWER(product_name) LIKE '%kecelakaan%' THEN 'personal_accident'
    WHEN LOWER(product_code) = 'aep' OR LOWER(product_name) LIKE '%tanggung gugat%' THEN 'liability'
    ELSE NULL END
WHERE `product_type` IS NULL;

-- 3) Anything left NULL needs a manual decision (map it, or set 'others'):
--    SELECT product_id, company_id, product_code, product_name FROM master_products WHERE product_type IS NULL;

-- 4) Optional data cleanup spotted in prod: PAR 62 has the prefix ',62' (stray comma), PAR 63 has no prefix.
--    UPDATE master_products SET policy_prefixes = '62' WHERE policy_prefixes = ',62';
--    UPDATE master_products SET policy_prefixes = '63' WHERE LOWER(product_code) = 'par 63' AND policy_prefixes IS NULL;
--    (Check first: 'Gempa bumi' already uses prefix 63 — the same prefix on two products is ambiguous.)

-- 5) Once every row is classified and the frontend sends product_type on create, enforce it:
--    ALTER TABLE `master_products` MODIFY `product_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL;
