-- =============================================================================
-- Agentra v2.3.0: satu polis satu quote, satu NIK / NPWP per company (CODE_REVIEW_2026-12-22: AM-28, AM-30)
-- =============================================================================
-- Index unik menutup balapan yang tidak bisa ditutup cek di aplikasi.
-- Index yang datanya masih duplikat DILEWATI (tidak ada data yang diubah atau dihapus). Query di bawah
-- menampilkan duplikatnya; bereskan lalu jalankan file ini lagi.
--
-- Re-runnable. Schema: Agentra app. Urutan terhadap deploy API bebas.
-- =============================================================================

-- preflight: must be the Agentra app schema
SET @s = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('policies','customers','quotes','message_broadcasts')) <> 4, 'SELECT 1 FROM PREFLIGHT_FAILED__wrong_database', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'quotes' AND index_name = 'uq_quotes_policy') = 0 AND (SELECT COUNT(*) FROM (SELECT 1 FROM `quotes` WHERE `policy_id` IS NOT NULL GROUP BY `policy_id` HAVING COUNT(*) > 1) d) = 0, 'CREATE UNIQUE INDEX `uq_quotes_policy` ON `quotes` (`policy_id`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'customers' AND index_name = 'uq_customers_company_nik') = 0 AND (SELECT COUNT(*) FROM (SELECT 1 FROM `customers` WHERE `nik` IS NOT NULL GROUP BY `company_id`, `nik` HAVING COUNT(*) > 1) d) = 0, 'CREATE UNIQUE INDEX `uq_customers_company_nik` ON `customers` (`company_id`, `nik`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'customers' AND index_name = 'uq_customers_company_npwp') = 0 AND (SELECT COUNT(*) FROM (SELECT 1 FROM `customers` WHERE `npwp_company` IS NOT NULL GROUP BY `company_id`, `npwp_company` HAVING COUNT(*) > 1) d) = 0, 'CREATE UNIQUE INDEX `uq_customers_company_npwp` ON `customers` (`company_id`, `npwp_company`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- Sisa duplikat (kosong = semua index terpasang)
SELECT 'nik' AS kolom, company_id, COUNT(*) AS jumlah FROM customers WHERE nik IS NOT NULL GROUP BY company_id, nik HAVING COUNT(*) > 1
UNION ALL
SELECT 'npwp_company', company_id, COUNT(*) FROM customers WHERE npwp_company IS NOT NULL GROUP BY company_id, npwp_company HAVING COUNT(*) > 1;
