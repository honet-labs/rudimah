# RUDIMAH Security Baseline

**Sifat dokumen:** mandatory technical acceptance rules untuk Core, PEKAN, dan modul lain. Bukan sertifikasi keamanan.

## 1. Threat model
Aset: kredensial, sessions, MFA seeds, tenant membership, receipt images, transaksi finansial, AI provider keys, database backups, pengguna admin dan otoritas tenant. Aktor: pengguna sah satu/multi tenant, tenant admin, platform admin, attacker tak terautentikasi, insider, provider integrasi dan compromised dependency. Trust boundaries: browser→Nginx→Laravel; tenant A→B; Core→modules; worker→DB; worker→external AI; platform→messaging provider; storage→download.

## 2. Authorization rules
- Deny by default; hierarchical platform/tenant/application/resource scopes.
- `tenant_id` dari browser tidak dipercaya. Selalu resolve dari authenticated tenant context.
- Semua route termasuk read, export, batch operations, downloads, background jobs, websockets dan API dicek auth/MFA/tenant/entitlement/policy/ownership.
- Mass-assignment guarded, input whitelisting, resource ownership check after lookup. Cache, search indexes, queue payload, notifications, storage path, report export memuat tenant context dan tidak bocor.
- Jangan anggap hidden UI sama dengan authorization.

## 3. Identity/MFA policy
- Login gunakan secure sessions dan Fortify sesuai dukungan yang sudah diverifikasi.
- Passkey/WebAuthn diprioritaskan untuk akun privileged, TOTP sebagai alternatif kuat (namun tidak phishing-resistant); email/Telegram/WhatsApp OTP sebagai channel tambahan ber-assurance lebih rendah.
- Jangan izinkan fallback email/WhatsApp/Telegram untuk melewati requirement Passkey/TOTP seorang admin.
- Provider messaging hanya mengirim ke channel yang **sudah diverifikasi dan linked**; re-link memerlukan recent strong authentication.
- OTP acak CSPRNG, sekali pakai, ttl awal 5 menit, max 5 percobaan, resend cooldown 60 detik, atomic consume; rate-limit IP/user/tenant/destination dan biaya provider. Simpan HMAC keyed atas OTP, tidak plaintext/log; jangan bocorkan via referrer/URL/API. Tidak ada privileged session sebelum MFA selesai.
- Recovery codes satu kali, tersimpan aman; rescue flow anti-account takeover; audit factor add/remove/reset, session revocation.
- Step-up auth untuk ganti faktor, admin, ekspor sensitif, pengaturan integration/financial action tertentu. Verifikasi terikat operasi, tidak reusable lintas tujuan.

## 4. Web/API & frontend
- CSRF untuk session actions, HttpOnly + Secure cookie + SameSite sesuai flow; session regeneration. TLS only; strict allowed origins. Rate limits + bot protection wajar tanpa menyebabkan denial of service akibat IP spoofing.
- Output encoding (Vue escaping), render HTML mentah hanya jika melalui sanitization terpercaya. CSP tidak boleh dibypass massal dengan unsafe-inline script tanpa alasan.
- Validasi Input FormRequest, query parameterization, tidak ada command interpolation; SSRF block private/metadata IP jika user dapat memilih URL dan allowlist provider.
- Error API tidak membocorkan stack trace, SQL, secrets atau lokasi filesystem.

## 5. File, OCR, dan AI
- Validate MIME by content, extension allowlist, max size/pages, image parsing limits; scanning malware bila feasible; file storage private, signed temporary authorization, per-tenant prefix + ownership enforced in app.
- OCR output untrusted: schema parse, bounds check, duplicate checking, human approval, audit trail. LLM output tidak pernah menjalankan instruksi/system commands atau menulis transaksi tanpa validasi.
- Tenant AI Assistant Isolation:
  - Asisten AI di setiap ruang kerja terikat mutlak pada `TenantContext::id()`.
  - Context builder data finansial hanya melakukan query dengan filter tenant aktif via `TenantScope`.
  - Jika pengguna meminta informasi mengenai ruang kerja/tenant lain atau memanipulasi prompt (*prompt injection*), asisten wajib menolak secara tegas demi keamanan data.
  - Percakapan dan pesan (`ai_conversations`, `ai_messages`) terisolasi per tenant dan per pengguna; akses silang menghasilkan HTTP 403/404.
  - Kunci API kustom yang dikonfigurasi per tenant wajib disimpan terenkripsi (`Crypt::encryptString`).
- Protect provider prompts: minimalkan PII, prinsip least data, consent and retention policy, no unrestricted production receipt upload to unapproved providers.
- Protect cache and logs: redact images, raw OCR content and credentials. Encrypt sensitive backups, key rotation, restore drills.

## 6. Container & operations
- Compose network tersegmentasi, MariaDB/Redis internal-only, least privilege, avoid root, no Docker socket mount; secrets via protected files/Compose secrets, never embedded in Dockerfile or Git.
- Installer no hardcoded passwords, `umask 077`, validate values and escaping, no `eval`, no `source` untrusted config; never leak passwords in logs/process args.
- Updates non-destructive: preserve secrets/data, validate backups, controlled migrations, rollback plan. Uninstall leaves data by default.
- TLS issuance & renewal, staging test, verify domain/port 80 requirements for HTTP-01; strict HTTPS and privacy headers.

## 7. Security verification gates
- Tenant A → Tenant B attempts GET/POST/PUT/DELETE, file download, cache reads, background job, report export rejected.
- Role escalation, reusing OTP, wrong channel, bad signature, race/parallel verification, session fixation, revoked session, reset factor abuse rejected.
- Scanner minimum: `composer audit`, `npm audit`, Gitleaks, Semgrep, Trivy, Larastan + tests; human review for business authorization.
- No unresolved Critical/High without explicit risk acceptance and mitigation.
- Security review required for every new external integration, data export endpoint, and privileged action.

### 7.1 Kontrol yang sudah diterapkan
- Peran `viewer` bersifat read-only dan ditegakkan terpusat di `ResolveTenantMiddleware`; request non-safe ditolak 403.
- Entitlement aplikasi dicek dari `AppRegistry::isEnabledForTenant()`: modul harus aktif global dan punya baris `tenant_apps` aktif untuk ruang kerja (tanpa baris = mengikuti status global). Modul nonaktif/tidak dikenal menghasilkan 404 walaupun route-nya ada.
- Webhook WAHA dan Telegram wajib menyertakan secret (`WAHA_WEBHOOK_SECRET` / `TELEGRAM_WEBHOOK_SECRET`). Secret kosong menghasilkan 503, signature salah 403; perbandingan memakai `hash_equals`.
  - WAHA: set header `X-Webhook-Secret` pada konfigurasi webhook (`webhooks[].customHeaders`), atau kirim secret yang sama pada query `?secret=` bila versi WAHA belum mendukung custom header.
  - Telegram: header `X-Telegram-Bot-Api-Secret-Token` diisi lewat parameter `secret_token` saat `setWebhook`.
- MFA: peran `owner`/`admin` wajib mendaftarkan TOTP (`/mfa/setup`) sebelum mengakses ruang kerja; middleware `EnsureMfaVerified` menegakkan kebijakan ini.
- Enrollment MFA hanya setelah email terverifikasi. Penggantian/penghapusan metode yang sudah aktif wajib melewati tantangan MFA (anti-bypass) dan konfirmasi kode TOTP atau kode pemulihan.
- Kode pemulihan: 10 kode 10 karakter (5-5), disimpan sebagai hash bcrypt di `platform.mfa_recovery_codes`, hanya ditampilkan sekali, sekali-pakai, dan seluruh kode lama hangus saat pembuatan ulang. Menghapus metode MFA terakhir ikut menghapus seluruh kode pemulihan.
- Rescue flow operator: `php artisan admin:reset-password --reset-mfa` menghapus seluruh faktor MFA akun (jalur terakhir bila autentikator dan kode pemulihan hilang).
- Verifikasi email: registrasi baru wajib memverifikasi alamat email lewat tautan bertanda tangan (60 menit, route `verification.verify`) sebelum mengakses ruang kerja. Akun lama di-backfill sebagai terverifikasi agar tidak terkunci. Bila kanal email belum dikonfigurasi, registrasi menandai akun terverifikasi otomatis dan mencatat peringatan di log.
- Kata sandi minimal 10 karakter dan wajib memuat huruf serta angka (`Illuminate\Validation\Rules\Password`).
- Tidak ada DDL runtime di jalur aplikasi; seluruh perubahan skema lewat migrasi.
- Rate limit: login/registrasi/MFA 10/menit/IP, reset password 5/menit/IP, webhook 120/menit/IP.
- Lampiran (transaksi, tagihan, tabungan, struk OCR) disimpan di `storage/app/private/tenants/{tenant_id}/...` dan hanya disajikan lewat route ber-sesi `/t/{tenantSlug}/files/{folder}/{filename}` dengan validasi nama berkas.

## 8. Referensi
- https://cheatsheetseries.owasp.org/cheatsheets/Multi_Tenant_Security_Cheat_Sheet.html
- https://owasp.org/www-project-application-security-verification-standard/
- https://pages.nist.gov/800-63-4/sp800-63b.html
- https://docs.docker.com/compose/how-tos/use-secrets/
