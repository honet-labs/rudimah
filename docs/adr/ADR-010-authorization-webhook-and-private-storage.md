# ADR 010: Penegakan Otorisasi Terpusat, Webhook Bertanda Tangan, dan Lampiran Privat

## Status
Diterima

## Konteks
Audit keamanan menemukan empat celah pada baseline: peran (`viewer`) tersimpan tetapi tidak pernah ditegakkan, entitlement aplikasi hanya disembunyikan di UI, webhook WAHA/Telegram menerima request tanpa autentikasi, dan lampiran transaksi/struk disimpan di `public/uploads` sehingga dapat diunduh tanpa sesi. Tidak ada rate limit pada login, reset password, maupun webhook.

## Keputusan
1. `ResolveTenantMiddleware` menjadi titik tunggal penegakan peran: request non-safe dari `viewer` ditolak 403, dan slug aplikasi divalidasi terhadap `AppRegistry` (404 bila modul tidak aktif/tidak dikenal).
2. Webhook wajib memverifikasi secret dari `config('rudimah.webhooks.*')` memakai `hash_equals`. Secret kosong menghasilkan 503 (fail-closed), signature salah 403. Secret dibuat installer (`WAHA_WEBHOOK_SECRET`, `TELEGRAM_WEBHOOK_SECRET`) dan didokumentasikan di `.env.example`.
3. Lampiran disimpan di `storage/app/private/tenants/{tenant_id}/uploads/{folder}` dengan permission 0640 dan disajikan lewat route ber-sesi `/t/{tenantSlug}/files/{folder}/{filename}`. Nama berkas divalidasi UUID + ekstensi yang diizinkan.
4. `RateLimiter` didefinisikan di `AppServiceProvider`: `login` 10/menit, `password-reset` 5/menit, `webhooks` 120/menit per IP.
5. Operasi finansial multi-langkah (`ReminderController::pay`) dibungkus transaksi database pada koneksi `pekan`; DDL runtime dihapus dan skema dikelola migrasi.

## Konsekuensi
Positif:
* Otorisasi tidak lagi bergantung pada penyembunyian UI.
* Permintaan webhook palsu dan brute force kredensial dibatasi.
* Lampiran tidak dapat diakses tanpa sesi tenant yang sah.

Negatif:
* Deployment lama tanpa secret webhook akan menerima 503 sampai `WAHA_WEBHOOK_SECRET`/`TELEGRAM_WEBHOOK_SECRET` diisi dan header dikirim oleh provider.
* Lampiran lama di `public/uploads` perlu dipindahkan manual; URL legacy tetap dapat dibersihkan oleh `AttachmentUploadService::deleteFile()`.
