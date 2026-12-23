-- =============================================================================
-- Agentra v2.3.0: audit trail for PII, compliance decisions and KYC document access (CODE_REVIEW_2026-12-22: AM-31)
-- =============================================================================
-- Tabel generik audit_logs, ditulis lewat insertAuditLog() (helpers/audit.php). Mencatat siapa, kapan,
-- aksi apa, dan nilai sebelum/sesudah (NIK/NPWP sudah dimasking). Dasar pembuktian untuk APU-PPT dan UU PDP.
-- Re-runnable (IF NOT EXISTS). Jalankan di schema APP Agentra, lalu deploy API.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `audit_id`    VARCHAR(64)  NOT NULL,
  `company_id`  VARCHAR(64)  NOT NULL,
  `entity`      VARCHAR(40)  NOT NULL,          -- customer | customer_compliance | document | policy_coassurance | ...
  `entity_id`   VARCHAR(64)  NOT NULL,
  `action`      VARCHAR(60)  NOT NULL,          -- updated | deactivated | risk_rating_changed | url_issued | ...
  `before_json` JSON         NULL,
  `after_json`  JSON         NULL,
  `actor`       VARCHAR(100) NOT NULL,
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`audit_id`),
  KEY `idx_audit_entity` (`company_id`, `entity`, `entity_id`, `created_at`),
  KEY `idx_audit_actor`  (`company_id`, `actor`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
