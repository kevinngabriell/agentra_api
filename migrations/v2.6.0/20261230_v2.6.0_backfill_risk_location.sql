-- v2.6.0: backfill lokasi risiko untuk polis kebakaran / gempa yang sudah ada.
--
-- Polis produk kebakaran (fire) dan gempa (earthquake) menyimpan alamat risiko di policies.risk_address,
-- tapi panel "Lokasi Risiko" membaca policy_locations. Polis yang dibuat sebelum v2.6.0 tidak punya baris
-- policy_locations, jadi panelnya kosong walaupun alamat sudah ada. Script ini membuat satu lokasi (seq 1)
-- dari alamat polis, lalu menautkan item pertanggungan yang belum punya lokasi (kendaraan dikecualikan).
--
-- Polis baru ditangani kode (policies/handlers/create.php, policyCreateRiskLocation), jadi script ini hanya
-- menyentuh polis yang belum punya lokasi sama sekali. Jalankan SEKALI. Bagian INSERT aman diulang (polis yang
-- sudah punya lokasi dilewati), tapi bagian UPDATE akan menautkan ulang item yang sengaja dilepas dari lokasi.
-- Urutan: jalankan SETELAH deploy kode v2.6.0 dan backup database dulu.
--
-- Cek sebelum dan sesudah:
--   SELECT COUNT(*) FROM policies p WHERE EXISTS (SELECT 1 FROM master_products mp WHERE mp.company_id = p.company_id
--     AND mp.product_code = p.product_type AND mp.product_type IN ('fire','earthquake')) AND TRIM(COALESCE(p.risk_address,'')) <> ''
--     AND NOT EXISTS (SELECT 1 FROM policy_locations l WHERE l.policy_id = p.policy_id);   -- harus 0 setelah script
--
-- Rollback (hapus lokasi hasil backfill; item pertanggungan ikut lepas karena location_id di-NULL-kan):
--   UPDATE policy_coverages pc JOIN policy_locations l ON l.location_id = pc.location_id
--     SET pc.location_id = NULL WHERE l.created_by = 'migration_v2.6.0';
--   DELETE FROM policy_locations WHERE created_by = 'migration_v2.6.0';

INSERT INTO `policy_locations`
    (`location_id`, `company_id`, `policy_id`, `seq`, `address`, `village`, `district`, `city`, `province`,
     `postal_code`, `latitude`, `longitude`, `construction_class`, `created_by`, `created_at`)
SELECT CONCAT('loc_', REPLACE(UUID(), '-', '')), p.`company_id`, p.`policy_id`, 1, p.`risk_address`, p.`risk_village`,
       p.`risk_district`, p.`risk_city`, p.`risk_province`, p.`risk_postal_code`, p.`risk_latitude`, p.`risk_longitude`,
       p.`construction_class`, 'migration_v2.6.0', NOW()
FROM `policies` p
WHERE TRIM(COALESCE(p.`risk_address`, '')) <> ''
  AND EXISTS (SELECT 1 FROM `master_products` mp
              WHERE mp.`company_id` = p.`company_id` AND mp.`product_code` = p.`product_type`
                AND mp.`product_type` IN ('fire', 'earthquake'))
  AND NOT EXISTS (SELECT 1 FROM `policy_locations` l WHERE l.`policy_id` = p.`policy_id`);

UPDATE `policy_coverages` pc
JOIN `policy_locations` l ON l.`policy_id` = pc.`policy_id` AND l.`seq` = 1 AND l.`created_by` = 'migration_v2.6.0'
SET pc.`location_id` = l.`location_id`
WHERE pc.`location_id` IS NULL
  AND pc.`coverage_type` <> 'kendaraan';
