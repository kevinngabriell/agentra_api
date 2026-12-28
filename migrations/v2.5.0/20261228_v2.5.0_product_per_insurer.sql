-- v2.5.0: produk asuransi per perusahaan.
--
-- master_products.insurer_id: satu produk (kode + komisi + PPh) milik satu perusahaan asuransi,
--   supaya PAR di AIA bisa 5% dan PAR di Generali 2%.
-- insurer_id NULL = produk lama yang belum dikaitkan ke perusahaan. Tetap dipakai sebagai cadangan
--   (fallback) untuk perusahaan mana pun yang belum punya produk dengan kode yang sama.
-- Unique key berpindah dari (company_id, product_code) ke (company_id, insurer_id, product_code).
--   Catatan: MySQL tidak menganggap NULL sama, jadi duplikat kode untuk produk lama (insurer_id NULL)
--   tidak ditolak DB. Itu dijaga di aplikasi (API), dan produk baru selalu punya insurer_id.
-- insurer_commission_rates TIDAK dihapus di sini (masih berisi data di prod). Tabel itu tidak lagi
--   dibaca kode setelah deploy v2.5.0.
--
-- Urutan: jalankan SEBELUM deploy kode v2.5.0. Kode lama tetap jalan karena kolom baru NULL-able.
-- Idempotent: setiap perubahan dicek dulu di information_schema.
-- Schema tidak ditulis di SQL: jalankan lewat klien dengan schema target (lihat migrations/README.md).
-- Backup dulu di produksi.
--
-- Rollback (hanya kalau kode v2.5.0 sudah dicabut dan belum ada produk dengan insurer_id yang
-- kodenya duplikat antar perusahaan):
--   ALTER TABLE master_products DROP FOREIGN KEY fk_master_products_insurer;
--   ALTER TABLE master_products DROP INDEX uq_master_product_insurer_code, DROP INDEX idx_master_products_insurer;
--   ALTER TABLE master_products ADD UNIQUE KEY uq_master_product_code (company_id, product_code);
--   ALTER TABLE master_products DROP COLUMN insurer_id;

-- 1) Kolom baru (NULL-able, produk lama tidak terpengaruh).
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'master_products' AND column_name = 'insurer_id') = 0,
    'ALTER TABLE `master_products` ADD COLUMN `insurer_id` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `company_id`',
    'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- 2) Index untuk FK ke insurers (FK butuh index dengan insurer_id di depan).
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'master_products' AND index_name = 'idx_master_products_insurer') = 0,
    'ALTER TABLE `master_products` ADD KEY `idx_master_products_insurer` (`insurer_id`)',
    'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- 3) Unique key baru. Ditambahkan sebelum unique lama dibuang, jadi tidak ada celah tanpa unique.
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'master_products' AND index_name = 'uq_master_product_insurer_code') = 0,
    'ALTER TABLE `master_products` ADD UNIQUE KEY `uq_master_product_insurer_code` (`company_id`, `insurer_id`, `product_code`)',
    'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- 4) Buang unique lama (company_id, product_code).
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'master_products' AND index_name = 'uq_master_product_code') > 0,
    'ALTER TABLE `master_products` DROP INDEX `uq_master_product_code`',
    'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- 5) FK ke insurers. RESTRICT: perusahaan yang masih punya produk tidak bisa dihapus secara fisik.
--    (Hapus di aplikasi saat ini hanya soft delete, jadi ini pengaman saja.)
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints
             WHERE table_schema = DATABASE() AND table_name = 'master_products' AND constraint_name = 'fk_master_products_insurer') = 0,
    'ALTER TABLE `master_products` ADD CONSTRAINT `fk_master_products_insurer` FOREIGN KEY (`insurer_id`) REFERENCES `insurers` (`insurer_id`) ON DELETE RESTRICT ON UPDATE CASCADE',
    'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- 6) Cek hasil (tidak mengubah data).
SELECT 'products_without_insurer' AS check_name, COUNT(*) AS rows_found FROM master_products WHERE insurer_id IS NULL;
SELECT 'insurer_commission_rates_rows' AS check_name, COUNT(*) AS rows_found FROM insurer_commission_rates;
