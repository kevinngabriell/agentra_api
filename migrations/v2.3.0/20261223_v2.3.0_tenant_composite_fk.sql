-- =============================================================================
-- Agentra v2.3.0: tenant-consistent foreign keys (CODE_REVIEW_2026-12-22: AC-36)
-- =============================================================================
-- Turunan polis menyimpan company_id sendiri, tapi FK lama hanya ke policy_id. Migrasi ini menambah
-- FK komposit (policy_id, company_id) -> policies(policy_id, company_id), sehingga baris anak tidak
-- bisa menunjuk polis milik company lain.
--   1. Preflight: gagal (tanpa mengubah apa pun) jika ada baris anak yang tidak cocok dengan induknya.
--   2. UNIQUE (policy_id, company_id) di policies sebagai target FK.
--   3. FK komposit per tabel (lewati jika sudah ada). ON DELETE/ON UPDATE disamakan dengan FK lama tiap
--      tabel (CASCADE untuk tabel detail polis; claims/documents hanya ON UPDATE CASCADE, delete tetap
--      RESTRICT), supaya perilaku hapus polis tidak berubah.
--   Tidak dicakup: tasks, quotes, message_log. policy_id-nya nullable dan belum punya FK ke policies;
--   FK baru di sana akan memblokir hard delete polis (policies/index.php). Ditangani di aplikasi.
-- Jalankan di schema APP Agentra (agentra_dev / agentra). Re-runnable. Backup dulu di production.
-- Deploy ini sebelum API baru.
-- =============================================================================

-- ===== 1. Preflight: orphan / NULL company check per child table =====

SET @s = IF((SELECT COUNT(*) FROM `renewal_workflows` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_renewal_workflows');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_risk_details` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_risk_details');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_risk_members` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_risk_members');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_terms` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_terms');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_installments` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_installments');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_cargo_declarations` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_cargo_declarations');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_locations` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_locations');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_vehicles` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_vehicles');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_parties` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_parties');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_year_schedule` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_year_schedule');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_risk_recommendations` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_risk_recommendations');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_stock_declarations` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_stock_declarations');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `policy_endorsements` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_policy_endorsements');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `claims` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_claims');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM `documents` c LEFT JOIN `policies` p ON p.`policy_id` = c.`policy_id` AND p.`company_id` = c.`company_id`
    WHERE c.`policy_id` IS NOT NULL AND (p.`policy_id` IS NULL OR c.`company_id` IS NULL)) = 0, 'DO 0', 'SELECT 1 FROM PREFLIGHT_FAILED__tenant_mismatch_documents');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;


-- ===== 2. Target key on policies =====
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'policies' AND index_name = 'uq_policies_tenant') = 0,
  'ALTER TABLE `policies` ADD UNIQUE KEY `uq_policies_tenant` (`policy_id`, `company_id`)', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- ===== 3. Composite FKs =====

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'renewal_workflows' AND constraint_name = 'fk_renewal_workflows_tenant') = 0,
  'ALTER TABLE `renewal_workflows` ADD CONSTRAINT `fk_renewal_workflows_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_risk_details' AND constraint_name = 'fk_policy_risk_details_tenant') = 0,
  'ALTER TABLE `policy_risk_details` ADD CONSTRAINT `fk_policy_risk_details_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_risk_members' AND constraint_name = 'fk_policy_risk_members_tenant') = 0,
  'ALTER TABLE `policy_risk_members` ADD CONSTRAINT `fk_policy_risk_members_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_terms' AND constraint_name = 'fk_policy_terms_tenant') = 0,
  'ALTER TABLE `policy_terms` ADD CONSTRAINT `fk_policy_terms_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_installments' AND constraint_name = 'fk_policy_installments_tenant') = 0,
  'ALTER TABLE `policy_installments` ADD CONSTRAINT `fk_policy_installments_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_cargo_declarations' AND constraint_name = 'fk_policy_cargo_declarations_tenant') = 0,
  'ALTER TABLE `policy_cargo_declarations` ADD CONSTRAINT `fk_policy_cargo_declarations_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_locations' AND constraint_name = 'fk_policy_locations_tenant') = 0,
  'ALTER TABLE `policy_locations` ADD CONSTRAINT `fk_policy_locations_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_vehicles' AND constraint_name = 'fk_policy_vehicles_tenant') = 0,
  'ALTER TABLE `policy_vehicles` ADD CONSTRAINT `fk_policy_vehicles_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_parties' AND constraint_name = 'fk_policy_parties_tenant') = 0,
  'ALTER TABLE `policy_parties` ADD CONSTRAINT `fk_policy_parties_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_year_schedule' AND constraint_name = 'fk_policy_year_schedule_tenant') = 0,
  'ALTER TABLE `policy_year_schedule` ADD CONSTRAINT `fk_policy_year_schedule_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_risk_recommendations' AND constraint_name = 'fk_policy_risk_recommendations_tenant') = 0,
  'ALTER TABLE `policy_risk_recommendations` ADD CONSTRAINT `fk_policy_risk_recommendations_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_stock_declarations' AND constraint_name = 'fk_policy_stock_declarations_tenant') = 0,
  'ALTER TABLE `policy_stock_declarations` ADD CONSTRAINT `fk_policy_stock_declarations_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'policy_endorsements' AND constraint_name = 'fk_policy_endorsements_tenant') = 0,
  'ALTER TABLE `policy_endorsements` ADD CONSTRAINT `fk_policy_endorsements_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON DELETE CASCADE ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'claims' AND constraint_name = 'fk_claims_tenant') = 0,
  'ALTER TABLE `claims` ADD CONSTRAINT `fk_claims_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'documents' AND constraint_name = 'fk_documents_tenant') = 0,
  'ALTER TABLE `documents` ADD CONSTRAINT `fk_documents_tenant` FOREIGN KEY (`policy_id`, `company_id`) REFERENCES `policies` (`policy_id`, `company_id`) ON UPDATE CASCADE', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;
