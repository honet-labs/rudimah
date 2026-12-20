# ADR 011: MFA Wajib, Verifikasi Email, dan Entitlement Aplikasi per Ruang Kerja

## Status
Diterima

## Konteks
Audit lanjutan menemukan: endpoint MFA hanya untuk tantangan (tanpa pendaftaran TOTP) sehingga `MfaManager::requiresMfa()` tidak pernah ditegakkan, entitlement aplikasi hanya status global di `config/rudimah.php`, registrasi tidak memverifikasi email dan menerima kata sandi 8 karakter, `trustProxies('*')` membuat rate limit berbasis IP dapat dipalsukan, dan layanan asisten AI menumpuk 2.532 baris dengan DDL runtime.

## Keputusan
1. **MFA**: tambah `/mfa/setup` (TOTP, secret Base32, URI `otpauth://`), konfirmasi kode, dan penghapusan metode. Middleware `EnsureMfaVerified` diterapkan pada seluruh grup route `auth`; `owner`/`admin`/super-admin tanpa faktor kuat diarahkan mendaftar, pengguna bermetode aktif wajib menyelesaikan tantangan per sesi.
2. **Verifikasi email**: kolom `users.email_verified_at` + tautan bertanda tangan 60 menit (`verification.verify`). Akun lama di-backfill terverifikasi agar tidak terkunci. Bila kanal email belum dikonfigurasi, registrasi menandai akun terverifikasi dan mencatat peringatan agar pengguna tidak terjebak tanpa jalan keluar.
3. **Entitlement per tenant**: tabel `platform.tenant_apps` (unik `tenant_id` + `app_slug`), dicek `AppRegistry::isEnabledForTenant()`. Tanpa baris eksplisit, modul mengikuti status global; ruang kerja baru otomatis mendapat entitlement modul yang aktif. Backfill mengaktifkan PEKAN untuk seluruh tenant lama.
4. **Proxy tepercaya**: `trustProxies` dibatasi ke daftar `TRUSTED_PROXIES` (loopback + RFC1918 secara bawaan), bukan `*`.
5. **Kata sandi**: minimal 10 karakter, wajib huruf dan angka; generator installer menyesuaikan.
6. **Asisten AI**: metode bantu dipecah menjadi trait `Assistant\\{HandlesTransactions,ParsesNominal,BuildsCharts,HandlesReminders,HandlesSavings}`; DDL runtime (`ensureReminderSchema`, `ensureSavingsSchema`) dihapus.
7. **Infrastruktur**: `composer.lock` dan `package-lock.json` di-track, CI memakai `npm ci`, migrasi destruktif dihapus dari `up()`, entrypoint memakai permission 775 dan seeder opsional, healthcheck memeriksa DB dan cache.

## Konsekuensi
Positif:
* Kebijakan MFA dan verifikasi email di `docs/SECURITY.md` benar-benar ditegakkan di server.
* Modul dapat dinonaktifkan per ruang kerja tanpa mengubah konfigurasi global.
* Build dan audit dependensi deterministik.

Negatif:
* Administrator lama tanpa TOTP akan dipaksa mendaftar pada login berikutnya; siapkan authenticator atau jalankan `admin:reset-password --reset-mfa`.
* Tambahan (2026-12-20): enrollment digerbangi email terverifikasi, penggantian/penghapusan metode wajib step-up kode TOTP atau kode pemulihan, dan setiap enrollment menerbitkan 10 kode pemulihan sekali-pakai (`platform.mfa_recovery_codes`).
* Registrasi tanpa SMTP berjalan dalam mode auto-verifikasi; aktifkan `MAIL_*` bila verifikasi wajib ditegakkan.
