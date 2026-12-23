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
| `v2.3.0/20261223_v2.3.0_auth_session_hardening.sql` | movira_core | | |
| `v2.3.0/20261223_v2.3.0_auth_hardening.sql` | movira_core + agentra | | |
| `v2.3.0/20261223_v2.3.0_notification_sync_throttle.sql` | agentra | | |
| `v2.3.0/20261223_v2.3.0_policy_query_indexes.sql` | agentra | | |
| `v2.3.0/20261223_v2.3.0_claim_payment_void.sql` | agentra | | |
