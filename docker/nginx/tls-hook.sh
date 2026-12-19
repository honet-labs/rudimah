#!/bin/sh
# Deploy hook certbot: salin sertifikat terbaru ke volume yang dibaca nginx.
set -e

cp "$RENEWED_LINEAGE/fullchain.pem" /tls/fullchain.pem
cp "$RENEWED_LINEAGE/privkey.pem" /tls/privkey.pem
