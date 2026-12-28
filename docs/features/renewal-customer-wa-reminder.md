# Pengingat perpanjangan polis otomatis ke nasabah (WhatsApp)

Status: **disetujui untuk dikerjakan**. Keputusan produk sudah final (lihat bagian 2).

## 1. Latar belakang

Saat ini ada dua jalur pengingat perpanjangan polis:

- **Otomatis ke agen**: `services/renewal-reminder.php`. Cron harian memanggil endpoint ini, lalu agen menerima rekap polis yang akan berakhir. Ini tidak mengirim apa pun ke nasabah.
- **Manual ke nasabah**: `POST /api/v1/renewals/{policy_id}/send-whatsapp` di `renewals/index.php`. Dikirim per polis saat user klik tombol, memakai `DEFAULT_RENEWAL_WA_TEMPLATE` (`helpers/renewal_message.php`) atau template tersimpan.

Tujuan fitur ini: **menambahkan jalur otomatis ke nasabah**, dengan isi pesan yang menyebut nomor polis, nama nasabah, objek pertanggungan, dan nominal perpanjangan.

## 2. Keputusan produk (sudah disetujui)

| # | Pertanyaan | Keputusan |
|---|---|---|
| 1 | Nomor polis | Ditampilkan penuh |
| 2 | Nomor plat kendaraan | Ditampilkan penuh |
| 3 | Nominal belum ada penawaran perpanjangan | Ganti dengan kalimat "akan kami informasikan" |
| 4 | Opt-out kata "STOP" | Dibangun sekarang |

## 3. Template final

```
Yth. Bapak/Ibu {customer_name},

Dari {company_name}, kami mengingatkan bahwa polis Anda akan berakhir pada {coverage_end} ({days_until_expiry} hari lagi).

Detail polis:
• No. polis: {policy_number}
• Objek: {insured_object}
• Estimasi premi perpanjangan: {renewal_premium}

Agar perlindungan tidak terputus, mohon konfirmasi kepada kami jika Bapak/Ibu berkenan melanjutkan perpanjangan.

Pembayaran hanya kami terima melalui rekening resmi {company_name}. Kami tidak pernah meminta pembayaran ke nomor pribadi.

Jika Anda merasa pesan ini tidak ditujukan untuk Anda, silakan abaikan. Untuk berhenti menerima pengingat, balas "STOP".

Terima kasih.
```

### Aturan isi placeholder

| Placeholder | Sumber | Aturan |
|---|---|---|
| `{customer_name}` | `customers.display_name` | Sudah ada. URL dibersihkan. |
| `{company_name}` | `companies` (nama perusahaan) | **Baru.** Dibatasi 80 karakter, URL dibersihkan. |
| `{policy_number}` | `policies.policy_number` | Sudah ada. Ditampilkan penuh. |
| `{insured_object}` | `policy_risk_details` | **Baru.** Kendaraan: plat penuh + merek/tipe (`plate_number`, `vehicle_make`, model). Properti: alamat singkat. Jenis lain: `product_type`. |
| `{renewal_premium}` | renewal workflow | **Baru.** Jika stage `offered` atau `accepted`, tampilkan nominal penawaran (format `Rp 1.234.567`). Jika belum, isi kalimat **"akan kami informasikan"**. Jangan pernah memakai premi polis lama. |
| `{coverage_end}`, `{days_until_expiry}` | `policies` | Sudah ada. |

Dilarang masuk ke pesan: NIK, tanggal lahir, alamat lengkap nasabah, NPWP, nomor rangka, nomor mesin, nomor rekening, dan tautan apa pun.

## 4. Scope

### Termasuk
1. Helper render: tambah placeholder `{company_name}`, `{insured_object}`, `{renewal_premium}` di `helpers/renewal_message.php` (dan `helpers/messaging.php` jika dipakai bersama).
2. Template default baru di `DEFAULT_RENEWAL_WA_TEMPLATE`, sesuai bagian 3.
3. Jalur pengiriman otomatis ke nasabah di cron (bisa sebagai mode baru pada `services/renewal-reminder.php` atau endpoint terpisah, lihat langkah 4).
4. Opt-out "STOP": flag di data nasabah, dan penanganan pesan masuk.
5. Setting per perusahaan untuk mengaktifkan/mematikan jalur ke nasabah (default: **mati**).
6. Log pengiriman dan idempotensi (satu polis hanya diingatkan satu kali per periode).
7. Pengujian: unit untuk render, dan uji manual di nomor uji.

### Tidak termasuk
- Upload dokumen polis via object storage (lihat `docs/BACKLOG.md`).
- Pengiriman lewat channel selain WhatsApp.
- Perubahan UI besar. Cukup toggle di pengaturan notifikasi.

## 5. Langkah pengerjaan

1. **Verifikasi data.** Cek apakah `companies` punya kolom nama perusahaan, dan pastikan join ke `policy_risk_details` dan `renewal_workflows` berjalan untuk polis berjenis motor, properti, dan lainnya.
2. **Migrasi.** Tambah di folder `migrations/` (versi baru):
   - `customers.renewal_wa_optout TINYINT(1) NOT NULL DEFAULT 0`, plus `renewal_wa_optout_at DATETIME NULL`.
   - `notification_settings.customer_renewal_wa_enabled TINYINT(1) NOT NULL DEFAULT 0`.
   - Pastikan migrasi idempoten (pakai pola `IF` seperti migrasi v2.0.0).
3. **Helper render.** Perluas `renewal_message.php`: fungsi masking tidak perlu (sudah diputuskan tampil penuh), tapi tambahkan fallback "akan kami informasikan" untuk `{renewal_premium}`. Tambahkan juga `{insured_object}` dan `{company_name}`.
4. **Pengiriman ke nasabah.** Tambahkan fungsi baru, misalnya `sendCustomerRenewalReminders()`, yang:
   - Hanya memproses perusahaan dengan fitur `whatsapp` dan `customer_renewal_wa_enabled = 1`.
   - Memilih polis dengan `renewal_status = 'pending'`, `coverage_end` dalam jendela `renewal_reminder_days`, dan nasabah dengan `renewal_wa_optout = 0`.
   - Memakai nomor sesuai `customer_type` (`pic_whatsapp` untuk perusahaan, `personal_whatsapp` untuk perorangan), lewat `toWaChatId()`.
   - Memakai sesi WAHA perusahaan (`resolveWahaSession`).
   - Mencatat ke `whatsapp_digest_logs` dengan `digest_type = 'renewal_customer'` dan ke `policy_logs`.
   - Memakai flag terpisah dari `renewal_reminder_sent_at` (misalnya `customer_renewal_reminder_sent_at`), agar pengingat ke agen dan ke nasabah tidak saling mengganggu. Tambahkan kolom ini di migrasi langkah 2.
5. **Opt-out "STOP".** Verifikasi dulu apakah WAHA bisa mengirim pesan masuk (webhook) di setup saat ini. Jika bisa, tambahkan handler: pesan berisi kata "STOP" (tanpa huruf besar/kecil, dengan spasi dipangkas) dari nomor nasabah, lalu set `renewal_wa_optout = 1`. Balas konfirmasi singkat. Jika WAHA tidak bisa, tandai sebagai blocker dan laporkan.
6. **Endpoint cron.** Pilih salah satu:
   - (a) mode baru di `services/renewal-reminder.php`, misalnya parameter `?target=customer`, atau
   - (b) endpoint terpisah `services/renewal-reminder-customer.php`.
   Disarankan (b) agar jalur agen tidak berubah.
7. **Pengaturan.** Tambahkan field `customer_renewal_wa_enabled` di `users/index.php` (GET dan PUT settings), dengan validasi boolean.
8. **Pengujian.**
   - Unit: render template (dengan dan tanpa penawaran), masking tidak dipakai, URL dibersihkan, nomor tidak valid ditolak.
   - Integrasi di database uji: polis dipilih dengan benar, nasabah opt-out dilewati, idempotensi (run kedua tidak kirim ulang), kegagalan kirim tidak mengisi flag.
   - Uji manual di nomor uji sebelum dibuka untuk nasabah sungguhan.
9. **Rollout.** Aktifkan dulu untuk satu perusahaan percobaan. Pantau log dan laporan nomor salah sasaran selama minimal satu siklus.

## 6. Keamanan dan risiko

| Risiko | Mitigasi |
|---|---|
| WA nyasar ke nomor orang lain | Nama perusahaan dan nama nasabah ditampilkan. Ada kalimat "abaikan jika bukan Anda". Opt-out "STOP". Laporan nomor salah dari nasabah ditangani manual. |
| Kebocoran data pribadi | Field sensitif tidak dikirim (lihat bagian 3). Log pesan dibatasi akses. |
| Penipuan (phishing) | Tidak ada tautan. Pembayaran hanya rekening resmi. Tidak ada permintaan nomor pribadi. |
| Kirim berulang | Flag per polis dan per periode. Gagal kirim tidak menandai polis. |
| Nominal salah | Premi perpanjangan hanya dari penawaran aktif. Tanpa penawaran, pakai "akan kami informasikan". |
| Volume kirim besar | Default mati. Aktifkan per perusahaan. Batas jumlah per run dipertimbangkan. |

Catatan: nomor plat dan nomor polis lengkap termasuk data pribadi. Keputusan tampil penuh sudah diambil oleh pemilik produk. Pastikan dasar pemrosesan data (UU PDP No. 27/2022) sudah disetujui perusahaan.

## 7. Kriteria selesai

- Pesan terkirim sesuai template final, dengan semua placeholder terisi atau fallback.
- Nasabah opt-out tidak menerima pesan lagi.
- Perusahaan dengan setting mati tidak menerima apa pun.
- Polis yang sudah diingatkan tidak diingatkan ulang.
- Jalur pengingat ke agen tetap berjalan tanpa perubahan perilaku.
- Test unit dan integrasi lulus, dan hasil uji manual dicatat.
