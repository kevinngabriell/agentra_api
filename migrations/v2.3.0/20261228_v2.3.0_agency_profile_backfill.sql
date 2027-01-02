-- =============================================================================
-- Agentra v2.3.0: backfill agency_profiles untuk akun yang terdaftar sebelum registrasi mengisinya (FF-10)
-- =============================================================================
-- Untuk setiap perusahaan Agentra yang belum punya baris agency_profiles:
--   agency_name = nama bisnis (app_company.company_name)
--   phone       = nomor HP akun pemilik (app_user.phone_number)
--   email       = email akun pemilik (app_user.username)
-- Pemilik = akun pertama (created_at paling awal) yang bukan sub-agen.
--
-- Mengacu ke dua database: movira_core_dev (app_company, app_user) dan agentra_dev (agency_profiles, sub_agents).
-- Contoh di bawah memakai nama DEV. Untuk produksi, ganti movira_core_dev -> movira_core dan agentra_dev -> agentra.
-- Butuh MySQL 8.0+ (ROW_NUMBER).
-- Idempotent: perusahaan yang sudah punya baris di agency_profiles dilewati.
-- Deploy order: tidak terkait deploy API. Boleh dijalankan kapan saja setelah 20261226_v2.3.0_agency_profile.sql.
-- Di produksi: backup dulu.
-- =============================================================================

INSERT INTO agentra_dev.agency_profiles (company_id, agency_name, phone, email, updated_by)
SELECT c.company_id, c.company_name, o.phone_number, o.username, o.user_id
  FROM movira_core_dev.app_company c
  JOIN (
        SELECT u.company_id, u.user_id, u.username, u.phone_number,
               ROW_NUMBER() OVER (PARTITION BY u.company_id ORDER BY u.created_at, u.user_id) AS rn
          FROM movira_core_dev.app_user u
         WHERE u.app_id = '7c2e6a2f-b254-4bbb-87f2-c6ece0f88db2'
           AND u.user_id COLLATE utf8mb4_unicode_ci NOT IN (
                 SELECT s.user_id FROM agentra_dev.sub_agents s WHERE s.user_id IS NOT NULL)
       ) o ON o.company_id = c.company_id AND o.rn = 1
 WHERE c.app_id = '7c2e6a2f-b254-4bbb-87f2-c6ece0f88db2'
   AND NOT EXISTS (
         SELECT 1 FROM agentra_dev.agency_profiles ap
          WHERE ap.company_id COLLATE utf8mb4_unicode_ci = c.company_id COLLATE utf8mb4_unicode_ci);

-- ===== Verifikasi (jalankan setelah INSERT) =====
-- Perusahaan yang masih belum punya profil (harus 0, kecuali perusahaan tanpa akun pemilik):
--   SELECT c.company_id, c.company_name
--     FROM movira_core_dev.app_company c
--    WHERE c.app_id = '7c2e6a2f-b254-4bbb-87f2-c6ece0f88db2'
--      AND NOT EXISTS (SELECT 1 FROM agentra_dev.agency_profiles ap
--                       WHERE ap.company_id COLLATE utf8mb4_unicode_ci = c.company_id COLLATE utf8mb4_unicode_ci);
--
-- Hasil backfill (cek nama dan nomor):
--   SELECT company_id, agency_name, phone, email, updated_by FROM agentra_dev.agency_profiles ORDER BY updated_at DESC LIMIT 50;
