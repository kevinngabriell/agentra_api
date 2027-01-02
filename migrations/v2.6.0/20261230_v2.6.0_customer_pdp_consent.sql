-- v2.6.0: catatan persetujuan PDP untuk pengumpulan dokumen KYC nasabah (UU PDP No. 27/2022).
--
-- customers.pdp_consent_at       kapan nasabah menyetujui pengumpulan & pemrosesan KTP/NPWP/NIB/akta (NULL = belum)
-- customers.pdp_consent_by       username agen yang mencatat persetujuan (bukti siapa yang mencatat)
-- customers.pdp_consent_version  versi teks pemberitahuan yang ditampilkan saat persetujuan (lihat PDP_NOTICE_VERSION)
--
-- Kolom baru NULL-able, jadi kode lama tetap jalan. Urutan: jalankan SEBELUM deploy kode v2.6.0.
-- Idempotent: setiap perubahan dicek dulu di information_schema. Schema tidak ditulis di SQL
-- (lihat migrations/README.md). Backup dulu di produksi.
--
-- Rollback (hanya kalau kode v2.6.0 sudah dicabut):
--   ALTER TABLE customers DROP COLUMN pdp_consent_version, DROP COLUMN pdp_consent_by, DROP COLUMN pdp_consent_at;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'customers' AND column_name = 'pdp_consent_at') = 0,
    'ALTER TABLE `customers` ADD COLUMN `pdp_consent_at` datetime DEFAULT NULL AFTER `wa_opt_out`',
    'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'customers' AND column_name = 'pdp_consent_by') = 0,
    'ALTER TABLE `customers` ADD COLUMN `pdp_consent_by` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `pdp_consent_at`',
    'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'customers' AND column_name = 'pdp_consent_version') = 0,
    'ALTER TABLE `customers` ADD COLUMN `pdp_consent_version` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `pdp_consent_by`',
    'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;
