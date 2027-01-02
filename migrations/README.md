# Migrasi database Agentra

Aturan ini dibuat untuk AC-28 (dua sumber kebenaran, tanpa tracking, nama schema hardcoded, collation campuran).

## Yang berlaku sekarang

- **Sumber kebenaran baru:** `migrations/vX.Y.Z/YYYYMMDD_vX.Y.Z_<nama>.sql`. Semua migrasi baru ditulis di sini.
- **`migrations/legacy/migration_*.sql`:** migrasi lama yang dulu ada di root, sebelum folder versi dipakai. Dipindah ke sini (AC-28). `API_DOCUMENTATION.md` sudah diperbarui ke path ini. Jangan tambah file baru di sini.
- **Schema:** jangan tulis nama schema di SQL (`agentra_dev.`, `movira_core.`). Jalankan file pada schema target lewat `USE` atau klien MySQL. Pengecualian: migrasi `movira_core` (lihat di bawah) punya preflight sendiri.
- **Collation:** `utf8mb4_unicode_ci` untuk tabel baru. Jangan pakai `utf8mb4_general_ci`.

## Cara menulis migrasi baru

1. **Additive dan idempotent.** Bungkus setiap perubahan dengan cek `information_schema` (lihat `v2.3.0/`), atau pakai `CREATE TABLE IF NOT EXISTS`.
2. **Preflight.** Cek di awal file bahwa database yang aktif benar, supaya salah lingkungan tidak lolos.
3. **Urutan deploy.** Tulis di header file apakah migrasi harus jalan sebelum atau sesudah deploy kode.
4. **Backup dulu** di produksi, dan tulis langkah rollback kalau ada `DROP`.

## Yang belum ada (keputusan pemilik)

- Tabel `schema_migrations` dan runner CLI belum dibuat (keputusan: tracking manual dulu).
- Tracking: sampai ada runner, pakai tabel catatan manual di bawah.

## Catatan penerapan (diisi manual)

| Migrasi | Schema | Dijalankan di dev | Dijalankan di prod |
|---|---|---|---|
| `v2.3.0/20261223_v2.3.0_auth_session_hardening.sql` | movira_core | ✅ 26 Des 2026 (movira_core_dev, remote) | |
| `v2.3.0/20261223_v2.3.0_auth_hardening.sql` | movira_core + agentra | ✅ 26 Des 2026: PART A saja (`rate_limit`, agentra_dev, remote). PART B belum | |
| `v2.3.0/20261226_v2.3.0_message_outbox.sql` | agentra | ✅ 26 Des 2026 (agentra_dev, remote) | |
| `v2.3.0/20261223_v2.3.0_notification_sync_throttle.sql` | agentra | ✅ 26 Des 2026 | |
| `v2.3.0/20261223_v2.3.0_policy_query_indexes.sql` | agentra | ✅ 26 Des 2026 | |
| `v2.3.0/20261223_v2.3.0_claim_payment_void.sql` | agentra | | |
| `v2.3.0/20261223_v2.3.0_broadcast_queue.sql` | agentra | ✅ 26 Des 2026 | |
| `v2.3.0/20261223_v2.3.0_plan_tier.sql` | movira_core | ✅ 26 Des 2026 | |
| `v2.3.0/20261223_v2.3.0_account_verification.sql` | agentra | ✅ 26 Des 2026 | |
| `v2.3.0/20261226_v2.3.0_message_outbox.sql` | agentra | ✅ (sudah ada sebelumnya) | |
| `v2.3.0/20261226_v2.3.0_app_user_pending_verification.sql` | movira_core | ✅ 26 Des 2026 | |
| `v2.3.0/20261226_v2.3.0_agency_profile.sql` | agentra | ✅ 26 Des 2026 (agentra_dev, remote) | |
| `v2.3.0/20261228_v2.3.0_agency_profile_backfill.sql` | agentra + movira_core | ✅ 28 Des 2026: 11 baris di-insert (agentra_dev, remote) | |
| `v2.3.0/20261226_v2.3.0_drop_low_cardinality_indexes.sql` | agentra | ✅ 26 Des 2026 (agentra_dev, remote) | |
| `legacy/migration_commission_statements.sql` | agentra | ✅ 26 Des 2026 (agentra_dev; sebelumnya tabelnya belum ada) | cek dulu |
| `v2.3.0/20261223_v2.3.0_audit_logs.sql` | agentra | ✅ 26 Des 2026 (agentra_dev) | |
| `v2.3.0/20261226_v2.3.0_broadcast_opt_out.sql` | agentra | ✅ 26 Des 2026 (agentra_dev) | |
| `v2.3.0/20261226_v2.3.0_unique_identities.sql` | agentra | ✅ 26 Des 2026 (agentra_dev); index NIK dilewati karena data dev masih duplikat | |
| `v2.3.0/20261227_v2.3.0_user_session_consent.sql` | agentra | ✅ 26 Des 2026 (agentra_dev, remote) | |
| `v2.4.0/20261228_v2.4.0_customer_renewal_whatsapp.sql` | agentra | ✅ 28 Des 2026 (agentra_dev, remote) | |
| `v2.4.0/20261228_v2.4.0_policy_import_jobs.sql` | agentra | ✅ 28 Des 2026 (agentra_dev, remote; tabel sudah ada, no-op) | |
| `v2.5.0/20261228_v2.5.0_product_per_insurer.sql` | agentra | ✅ 28 Des 2026 (agentra_dev, remote; dijalankan 2x, idempotent) | |
| `v2.6.0/20261230_v2.6.0_customer_pdp_consent.sql` | agentra | ✅ 30 Des 2026 (agentra_dev, remote; dijalankan 2x, idempotent) | |
