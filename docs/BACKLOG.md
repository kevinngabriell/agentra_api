# Backlog

Daftar pekerjaan yang belum dikerjakan. Urutan belum tentu prioritas.

## Fitur

### B-001 Upload dokumen polis melalui object storage
- **Konteks:** Dokumen polis (PDF/gambar hasil scan) perlu diunggah dan diambil kembali dari object storage.
- **Yang sudah ada:** `helpers/object_storage.php` (S3-compatible: `s3PutObject`, `s3DeleteObject`, `s3PresignGetUrl`). Sudah dipakai di `documents/index.php`.
- **Kemungkinan pekerjaan:**
  - Pakai pola yang sama dengan `documents/index.php`, dengan tambahan keterkaitan ke `policies` (`policy_id`).
  - Validasi tipe file dan ukuran sebelum upload.
  - Tautan unduh memakai presigned URL dengan masa berlaku singkat (sudah didukung `s3PresignGetUrl`).
  - Akses dibatasi sesuai company dan role.
  - Nama file di object storage tidak memakai nama asli dari user (hindari path traversal dan kebocoran data).
- **Catatan:** Dokumen polis berisi data pribadi. Terapkan aturan akses yang sama dengan data polis.
- **Status:** belum dimulai.

### B-002 Opt-out pengingat WhatsApp ke nasabah lewat balasan "STOP"
- **Konteks:** Bagian dari `docs/features/renewal-customer-wa-reminder.md`, langkah 5.
- **Status:** masuk scope pengerjaan pengingat nasabah, tetapi perlu verifikasi dukungan pesan masuk di WAHA lebih dulu.

### B-003 Fitur pengingat nasabah otomatis
- **Konteks:** Spesifikasi lengkap di `docs/features/renewal-customer-wa-reminder.md`.
- **Status:** disetujui, belum dimulai.

## Teknis / utang

- **Komentar menyesatkan** di `services/renewal-reminder.php` baris 153 ("Agentra -> customer"). Pesan sebenarnya dikirim ke agen. Perbaiki bersamaan dengan langkah 4 di spesifikasi.
