-- =============================================================================
-- Migration: policy_logs.event_type enum -> VARCHAR(50)
-- =============================================================================
-- policy_logs.event_type was an ENUM, so every new module that logs an event
-- (claim_registered, claim_status_changed, claim_deleted, document_uploaded,
-- payment_status_changed, ...) failed in strict mode with
-- "Data truncated for column 'event_type'" and returned 500 to the caller
-- (seen on POST /claims). A free-form VARCHAR matches how insertPolicyLog()
-- already treats the value and avoids a migration per new event.
--
-- Existing values are preserved. Run against the app schema (APP_SCHEMA).
-- =============================================================================

ALTER TABLE policy_logs
  MODIFY COLUMN event_type VARCHAR(50) NOT NULL;
