-- =============================================================================
-- Agentra v2.3.0: pembayaran klaim di-void, tidak dihapus permanen (CODE_REVIEW_2026-12-22: AM-16)
-- =============================================================================
-- DELETE /claims/{id}/payments/{payment_id} sekarang mengisi voided_at / voided_by.
-- Baris pembayaran tetap ada sebagai jejak keuangan dan dikeluarkan dari semua penjumlahan.
-- HOW TO RUN: connect to the AGENTRA app schema (bukan movira_core). Re-runnable.
-- Run BEFORE deploying the API: kode baru membaca kolom voided_at di setiap query claim_payments.
-- Back up first on production.
-- ROLLBACK: ALTER TABLE `claim_payments` DROP COLUMN `voided_by`, DROP COLUMN `voided_at`;
--           (kode lama tidak tahu kolom ini; jalankan rollback hanya bersama rollback kode.)
-- =============================================================================

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'claim_payments' AND column_name = 'voided_at') = 0,
  'ALTER TABLE `claim_payments` ADD COLUMN `voided_at` DATETIME NULL DEFAULT NULL COMMENT ''NULL = aktif; diisi saat pembayaran di-void''', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'claim_payments' AND column_name = 'voided_by') = 0,
  'ALTER TABLE `claim_payments` ADD COLUMN `voided_by` VARCHAR(50) NULL DEFAULT NULL', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;
