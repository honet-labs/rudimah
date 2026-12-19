#!/usr/bin/env bash
# ==============================================================================
# RUDIMAH - Penerbitan Sertifikat SSL Let's Encrypt (pertama kali)
# ==============================================================================
# Prasyarat:
#   - Kontainer nginx sudah berjalan (self-signed sementara) dan port 80 dapat
#     diakses dari internet, DNS domain sudah mengarah ke server ini.
#   - .env berisi DOMAIN dan LETSENCRYPT_EMAIL.

set -euo pipefail

cd "$(dirname "$0")/.."

DOMAIN="${DOMAIN:-$(grep -E '^DOMAIN=' .env 2>/dev/null | cut -d '=' -f2- | tr -d '\r' || true)}"
EMAIL="${LETSENCRYPT_EMAIL:-$(grep -E '^LETSENCRYPT_EMAIL=' .env 2>/dev/null | cut -d '=' -f2- | tr -d '\r' || true)}"

if [ -z "$DOMAIN" ] || [ -z "$EMAIL" ]; then
    echo "[!] Isi DOMAIN dan LETSENCRYPT_EMAIL di .env terlebih dahulu."
    exit 1
fi

if ! docker ps --format '{{.Names}}' | grep -q '^rudimah_nginx$'; then
    echo "[!] Kontainer rudimah_nginx belum berjalan. Jalankan ./update.sh atau docker compose up -d nginx."
    exit 1
fi

echo "[*] Menerbitkan sertifikat Let's Encrypt untuk $DOMAIN..."
docker compose run --rm --no-deps certbot certonly \
    --webroot -w /var/www/certbot \
    -d "$DOMAIN" \
    --email "$EMAIL" \
    --agree-tos --non-interactive \
    --deploy-hook /usr/local/bin/rudimah-tls-hook.sh

docker compose exec -T nginx nginx -s reload

# Arahkan aplikasi ke URL HTTPS kanonis agar tautan, cookie, dan redirect konsisten.
if grep -qE '^APP_URL=' .env; then
    sed -i "s|^APP_URL=.*|APP_URL=https://${DOMAIN}|" .env
else
    echo "APP_URL=https://${DOMAIN}" >> .env
fi

docker compose up -d app horizon scheduler >/dev/null

echo "[OK] Sertifikat terpasang. https://${DOMAIN} aktif; pembaruan otomatis lewat scripts/renew-ssl.sh."
