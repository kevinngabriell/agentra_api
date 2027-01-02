-- =============================================================================
-- Migration: Policy Risk Location (v1.2.0)
-- =============================================================================
-- Adds structured address + coordinate fields for the insured property (risk
-- location) on `policies`. Today the insured location lives only inside the
-- free-text `object_insured` field, which the export mapping already labels
-- "LOKASI PERTANGGUNGAN" — this gives that location a structured home without
-- changing `object_insured`, which continues to describe *what* is insured.
--
-- Per-POLICY, not per-customer or per-coverage-item: one customer can hold
-- multiple fire policies for different physical properties, and all coverage
-- items within one policy already share a single risk location.
--
-- Scope: schema only. No geocoding, no backfill, no map feature yet.
-- risk_latitude / risk_longitude are plain nullable fields — manual entry now,
-- source data for a future map feature (phase 3, not built in this release).
--
-- Run against the Agentra app schema.
-- Safe to run on a live DB: all eight columns are nullable with no default.
-- =============================================================================

ALTER TABLE `policies`
  ADD COLUMN `risk_address` text COLLATE utf8mb4_unicode_ci DEFAULT NULL
    COMMENT 'Street address of the insured property (risk location), e.g. "Jl. Industri No. 5, RT 003/RW 002".'
    AFTER `construction_class`,

  ADD COLUMN `risk_village` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL
    COMMENT 'Kelurahan/Desa of the insured property.'
    AFTER `risk_address`,

  ADD COLUMN `risk_district` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL
    COMMENT 'Kecamatan of the insured property.'
    AFTER `risk_village`,

  ADD COLUMN `risk_city` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL
    COMMENT 'Kota/Kabupaten of the insured property.'
    AFTER `risk_district`,

  ADD COLUMN `risk_province` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL
    COMMENT 'Provinsi of the insured property.'
    AFTER `risk_city`,

  ADD COLUMN `risk_postal_code` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL
    COMMENT 'Indonesian postal code (5 digits) of the insured property.'
    AFTER `risk_province`,

  ADD COLUMN `risk_latitude` decimal(10,7) DEFAULT NULL
    COMMENT 'Latitude of the insured property (-90 to 90). Manual entry for now; input for a future map feature.'
    AFTER `risk_postal_code`,

  ADD COLUMN `risk_longitude` decimal(10,7) DEFAULT NULL
    COMMENT 'Longitude of the insured property (-180 to 180). Manual entry for now; input for a future map feature.'
    AFTER `risk_latitude`;
