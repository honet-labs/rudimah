#!/bin/sh
set -e

DOMAIN="${DOMAIN:-localhost}"
TLS_DIR=/etc/nginx/tls

mkdir -p "$TLS_DIR" /var/www/certbot/.well-known/acme-challenge

# Nginx menolak start bila berkas sertifikat belum ada. Sertifikat sementara ini
# diganti sertifikat Let's Encrypt oleh scripts/init-ssl.sh (lalu nginx di-reload).
if [ ! -s "$TLS_DIR/fullchain.pem" ] || [ ! -s "$TLS_DIR/privkey.pem" ]; then
    echo "[!] Sertifikat TLS belum ada; membuat sertifikat sementara (self-signed) untuk $DOMAIN."
    openssl req -x509 -nodes -newkey rsa:2048 -days 2 \
        -keyout "$TLS_DIR/privkey.pem" -out "$TLS_DIR/fullchain.pem" \
        -subj "/CN=$DOMAIN" 2>/dev/null
fi

exec /docker-entrypoint.sh "$@"
