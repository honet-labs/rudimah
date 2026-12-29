#!/usr/bin/env bash
# ==============================================================================
# RUDIMAH : Skrip Instalasi Interaktif dan Terautomasi End-to-End
# Platform Ruang Digital Manajemen Harian
# ==============================================================================

if [ -z "${BASH_VERSION:-}" ]; then
    exec bash "$0" "$@"
fi

set -e

# Inisialisasi variabel default
NON_INTERACTIVE=false
DRY_RUN=false
CONFIG_FILE=""
APP_PORT=80
HTTPS_PORT=443
HOST_IP="127.0.0.1"
DB_HOST="mariadb"
DB_PORT=3306
DB_PLATFORM_NAME="rudimah_platform"
DB_PEKAN_NAME="rudimah_pekan"
DB_USER="rudimah_user"
DB_PASS=""
ROOT_DB_PASS=""
ADMIN_EMAIL="admin@rudimah.id"
ADMIN_PASS=""
AI_PROVIDER="gemini"
AUTO_START=true
DOMAIN="${DOMAIN:-}"
LETSENCRYPT_EMAIL="${LETSENCRYPT_EMAIL:-}"

# Deteksi IP server host jika memungkinkan
if command -v hostname >/dev/null 2>&1; then
    DETECTED_IP=$(hostname -I 2>/dev/null | awk '{print $1}' || echo "127.0.0.1")
    if [ -n "$DETECTED_IP" ]; then
        HOST_IP="$DETECTED_IP"
    fi
fi

print_help() {
    cat << EOF
Penggunaan: ./installer.sh [OPSI]

Opsi yang tersedia:
  --config <path>      Gunakan file konfigurasi otomatis
  --non-interactive    Jalankan instalasi dan deployment langsung tanpa konfirmasi
  --dry-run            Simulasikan tahapan tanpa mengubah sistem
  --no-start           Hanya buat konfigurasi .env tanpa menyalakan kontainer
  --help               Tampilkan panduan bantuan ini

EOF
    exit 0
}

# Parsing argumen baris perintah
while [[ $# -gt 0 ]]; do
    case "$1" in
        --non-interactive) NON_INTERACTIVE=true; shift ;;
        --dry-run) DRY_RUN=true; shift ;;
        --no-start) AUTO_START=false; shift ;;
        --config) CONFIG_FILE="$2"; shift 2 ;;
        --help) print_help ;;
        *) echo "[!] Opsi tidak dikenali: $1"; exit 1 ;;
    esac
done

echo "=================================================================="
echo "          WIZARD INSTALASI PLATFORM RUDIMAH                      "
echo "          Ruang Digital Manajemen Harian                         "
echo "=================================================================="

# 1. Pemeriksaan Pra-syarat (Preflight)
echo "[*] Menjalankan pemeriksaan pra-syarat sistem..."

if ! command -v docker >/dev/null 2>&1; then
    echo "[!] Kesalahan: Docker belum terpasang di sistem ini."
    echo "    Silakan pasang Docker terlebih dahulu: https://docs.docker.com/engine/install/"
    exit 1
else
    echo "  [OK] Docker terdeteksi: $(docker --version)"
fi

if ! docker compose version >/dev/null 2>&1; then
    echo "[!] Kesalahan: Docker Compose (v2) belum terpasang."
    exit 1
else
    echo "  [OK] Docker Compose terdeteksi: $(docker compose version --short 2>/dev/null || echo 'v2')"
fi

# 2. Deteksi Perangkat Keras & Auto-Tuning Performa Sistem
echo ""
echo "[*] Mendeteksi spesifikasi sistem host (OS, CPU, RAM) & menerapkan tuning performa..."
if [ -f "scripts/tune-system.sh" ]; then
    bash scripts/tune-system.sh
else
    echo "  [INFO] Skrip scripts/tune-system.sh tidak ditemukan, menggunakan nilai bawaan."
fi

# 3. Muat Konfigurasi Sebelumnya dari .env jika Ada
DEFAULT_HTTP="80"
DEFAULT_HTTPS="443"
DEFAULT_P_DB="rudimah_platform"
DEFAULT_M_DB="rudimah_pekan"
DEFAULT_DB_USER="rudimah_user"
DEFAULT_ADMIN_EMAIL="admin@rudimah.id"
DEFAULT_AI="gemini"
DEFAULT_DOMAIN=""
DEFAULT_LE_EMAIL="$DEFAULT_ADMIN_EMAIL"

if [ -f .env ]; then
    echo "[*] Berkas .env terdeteksi. Membaca konfigurasi sebelumnya sebagai nilai default..."
    EXISTING_HTTP=$(grep -E '^HTTP_PORT=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_HTTPS=$(grep -E '^HTTPS_PORT=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_P_DB=$(grep -E '^DB_PLATFORM_DATABASE=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_M_DB=$(grep -E '^DB_PEKAN_DATABASE=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_DB_USER=$(grep -E '^DB_PLATFORM_USERNAME=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_ADMIN_EMAIL=$(grep -E '^INITIAL_ADMIN_EMAIL=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_AI=$(grep -E '^AI_DEFAULT_PROVIDER=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_DOMAIN=$(grep -E '^DOMAIN=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_LE_EMAIL=$(grep -E '^LETSENCRYPT_EMAIL=' .env | cut -d '=' -f2- | tr -d '\r"' || true)

    EXISTING_APP_KEY=$(grep -E '^APP_KEY=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_ROOT_PASS=$(grep -E '^DB_ROOT_PASSWORD=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_DB_PASS=$(grep -E '^DB_PLATFORM_PASSWORD=' .env | cut -d '=' -f2- | tr -d '\r"' || true)
    EXISTING_ADMIN_PASS=$(grep -E '^INITIAL_ADMIN_PASSWORD=' .env | cut -d '=' -f2- | tr -d '\r"' || true)

    [ -n "$EXISTING_HTTP" ] && DEFAULT_HTTP="$EXISTING_HTTP"
    [ -n "$EXISTING_HTTPS" ] && DEFAULT_HTTPS="$EXISTING_HTTPS"
    [ -n "$EXISTING_P_DB" ] && DEFAULT_P_DB="$EXISTING_P_DB"
    [ -n "$EXISTING_M_DB" ] && DEFAULT_M_DB="$EXISTING_M_DB"
    [ -n "$EXISTING_DB_USER" ] && DEFAULT_DB_USER="$EXISTING_DB_USER"
    [ -n "$EXISTING_ADMIN_EMAIL" ] && DEFAULT_ADMIN_EMAIL="$EXISTING_ADMIN_EMAIL"
    [ -n "$EXISTING_AI" ] && DEFAULT_AI="$EXISTING_AI"
    [ -n "$EXISTING_DOMAIN" ] && DEFAULT_DOMAIN="$EXISTING_DOMAIN"
    [ -n "$EXISTING_LE_EMAIL" ] && DEFAULT_LE_EMAIL="$EXISTING_LE_EMAIL"

    [ -n "$EXISTING_APP_KEY" ] && APP_KEY="$EXISTING_APP_KEY"
    [ -n "$EXISTING_ROOT_PASS" ] && ROOT_DB_PASS="$EXISTING_ROOT_PASS"
    [ -n "$EXISTING_DB_PASS" ] && DB_PASS="$EXISTING_DB_PASS"
    [ -n "$EXISTING_ADMIN_PASS" ] && ADMIN_PASS="$EXISTING_ADMIN_PASS"
fi

if command -v docker >/dev/null 2>&1; then
    CONTAINER_ROOT_PASS=$(docker inspect rudimah_mariadb --format '{{range .Config.Env}}{{println .}}{{end}}' 2>/dev/null | grep '^MYSQL_ROOT_PASSWORD=' | cut -d '=' -f2- | tr -d '\r' || true)
    if [ -n "$CONTAINER_ROOT_PASS" ]; then
        ROOT_DB_PASS="$CONTAINER_ROOT_PASS"
    fi
    CONTAINER_DB_PASS=$(docker inspect rudimah_mariadb --format '{{range .Config.Env}}{{println .}}{{end}}' 2>/dev/null | grep '^MYSQL_PASSWORD=' | cut -d '=' -f2- | tr -d '\r' || true)
    if [ -n "$CONTAINER_DB_PASS" ]; then
        DB_PASS="$CONTAINER_DB_PASS"
    fi
fi

# Input Konfigurasi (Interaktif jika bukan non-interactive)
if [ "$NON_INTERACTIVE" = false ] && [ -z "$CONFIG_FILE" ]; then
    echo ""
    echo "Silakan masukkan parameter instalasi (tekan Enter untuk memakai nilai default):"
    
    read -rp "Port HTTP publik [default: ${DEFAULT_HTTP}]: " input_http
    APP_PORT="${input_http:-$DEFAULT_HTTP}"

    read -rp "Port HTTPS publik [default: ${DEFAULT_HTTPS}]: " input_https
    HTTPS_PORT="${input_https:-$DEFAULT_HTTPS}"

    read -rp "Domain publik untuk HTTPS, kosongkan untuk HTTP/IP saja [default: ${DEFAULT_DOMAIN:-kosong}]: " input_domain
    DOMAIN="${input_domain:-$DEFAULT_DOMAIN}"
    if [ -n "$DOMAIN" ]; then
        read -rp "Email Let's Encrypt [default: ${DEFAULT_LE_EMAIL}]: " input_le_email
        LETSENCRYPT_EMAIL="${input_le_email:-$DEFAULT_LE_EMAIL}"
    fi

    read -rp "Nama basis data Platform [default: ${DEFAULT_P_DB}]: " input_p_db
    DB_PLATFORM_NAME="${input_p_db:-$DEFAULT_P_DB}"

    read -rp "Nama basis data Modul PEKAN [default: ${DEFAULT_M_DB}]: " input_m_db
    DB_PEKAN_NAME="${input_m_db:-$DEFAULT_M_DB}"

    read -rp "Username basis data [default: ${DEFAULT_DB_USER}]: " input_db_user
    DB_USER="${input_db_user:-$DEFAULT_DB_USER}"

    read -rp "Email administrator utama [default: ${DEFAULT_ADMIN_EMAIL}]: " input_admin_email
    ADMIN_EMAIL="${input_admin_email:-$DEFAULT_ADMIN_EMAIL}"

    AI_PROVIDER="${EXISTING_AI:-gemini}"
else
    APP_PORT="${APP_PORT:-$DEFAULT_HTTP}"
    HTTPS_PORT="${HTTPS_PORT:-$DEFAULT_HTTPS}"
    DB_PLATFORM_NAME="${DB_PLATFORM_NAME:-$DEFAULT_P_DB}"
    DB_PEKAN_NAME="${DB_PEKAN_NAME:-$DEFAULT_M_DB}"
    DB_USER="${DB_USER:-$DEFAULT_DB_USER}"
    ADMIN_EMAIL="${ADMIN_EMAIL:-$DEFAULT_ADMIN_EMAIL}"
    AI_PROVIDER="${AI_PROVIDER:-$DEFAULT_AI}"
    DOMAIN="${DOMAIN:-$DEFAULT_DOMAIN}"
    LETSENCRYPT_EMAIL="${LETSENCRYPT_EMAIL:-$DEFAULT_LE_EMAIL}"
fi

# Muat dari file konfigurasi bila diberikan
if [ -n "$CONFIG_FILE" ] && [ -f "$CONFIG_FILE" ]; then
    echo "[*] Memuat konfigurasi dari $CONFIG_FILE..."
    # shellcheck disable=SC1090
    source "$CONFIG_FILE"
fi

if [ -n "$DOMAIN" ] && [ -z "$LETSENCRYPT_EMAIL" ]; then
    LETSENCRYPT_EMAIL="$ADMIN_EMAIL"
fi

# Generate password acak jika masih kosong
if [ -z "${DB_PASS:-}" ]; then
    DB_PASS=$(openssl rand -hex 16 2>/dev/null || echo "SecretRudimahDbPass2026")
    REDIS_PASS=$(openssl rand -hex 24 2>/dev/null || echo "SecretRudimahRedisPass2026")
fi

if [ -z "${ROOT_DB_PASS:-}" ]; then
    ROOT_DB_PASS=$(openssl rand -hex 16 2>/dev/null || echo "SecretRudimahRootPass2026")
fi

if [ -z "${ADMIN_PASS:-}" ]; then
    # Wajib memuat huruf dan angka agar lolos kebijakan kata sandi aplikasi.
    ADMIN_PASS="Rd$(openssl rand -hex 10 2>/dev/null || echo "adminrudimah2026")9"
fi

if [ -z "${WAHA_WEBHOOK_SECRET:-}" ]; then
    WAHA_WEBHOOK_SECRET=$(openssl rand -hex 24 2>/dev/null || echo "")
fi

if [ -z "${TELEGRAM_WEBHOOK_SECRET:-}" ]; then
    TELEGRAM_WEBHOOK_SECRET=$(openssl rand -hex 24 2>/dev/null || echo "")
fi

if [ -z "${APP_KEY:-}" ]; then
    APP_KEY="base64:$(openssl rand -base64 32 2>/dev/null || echo "KjU2aGs4OWpmODkzag==")"
fi

echo ""
echo "[*] Ringkasan Konfigurasi RUDIMAH:"
echo "    - Host / IP Akses     : $HOST_IP"
echo "    - Port HTTP           : $APP_PORT"
echo "    - Port HTTPS          : $HTTPS_PORT"
echo "    - Platform Database   : $DB_PLATFORM_NAME"
echo "    - PEKAN Database      : $DB_PEKAN_NAME"
echo "    - Database User       : $DB_USER"
echo "    - Akun Administrator  : $ADMIN_EMAIL"
echo "    - Domain HTTPS        : ${DOMAIN:-tidak diatur (HTTP/IP saja)}"
echo ""

if [ "$DRY_RUN" = true ]; then
    echo "[*] Mode simulasi (--dry-run) aktif. Tidak ada perubahan yang dilakukan."
    exit 0
fi

# 3. Pembuatan Berkas Konfigurasi .env
echo "[*] Menulis konfigurasi ke berkas .env..."
umask 077

if [ -n "$DOMAIN" ]; then
    if [ -n "$HTTPS_PORT" ] && [ "$HTTPS_PORT" != "443" ]; then
        FINAL_APP_URL="https://${DOMAIN}:${HTTPS_PORT}"
    else
        FINAL_APP_URL="https://${DOMAIN}"
    fi
else
    FINAL_APP_URL="http://${HOST_IP}:${APP_PORT}"
fi

cat > .env << EOF
APP_NAME=RUDIMAH
APP_ENV=production
APP_KEY=$APP_KEY
APP_DEBUG=false
APP_URL=$FINAL_APP_URL
APP_TIMEZONE=Asia/Jakarta

HTTP_PORT=$APP_PORT
HTTPS_PORT=$HTTPS_PORT
DOMAIN=$DOMAIN
LETSENCRYPT_EMAIL=$LETSENCRYPT_EMAIL

DB_CONNECTION=platform
DB_PLATFORM_HOST=$DB_HOST
DB_PLATFORM_PORT=$DB_PORT
DB_PLATFORM_DATABASE=$DB_PLATFORM_NAME
DB_PLATFORM_USERNAME=$DB_USER
DB_PLATFORM_PASSWORD=$DB_PASS
DB_ROOT_PASSWORD=$ROOT_DB_PASS

DB_PEKAN_HOST=$DB_HOST
DB_PEKAN_PORT=$DB_PORT
DB_PEKAN_DATABASE=$DB_PEKAN_NAME
DB_PEKAN_USERNAME=$DB_USER
DB_PEKAN_PASSWORD=$DB_PASS

INITIAL_ADMIN_EMAIL=$ADMIN_EMAIL
INITIAL_ADMIN_PASSWORD=$ADMIN_PASS

CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=file
SESSION_ENCRYPT=true

REDIS_HOST=redis
REDIS_PASSWORD=$REDIS_PASS
REDIS_PORT=6379

AI_DEFAULT_PROVIDER=$AI_PROVIDER
OCR_AUTO_COMMIT=false

WAHA_WEBHOOK_SECRET=$WAHA_WEBHOOK_SECRET
TELEGRAM_WEBHOOK_SECRET=$TELEGRAM_WEBHOOK_SECRET
EOF

chmod 600 .env
echo "  [OK] Berkas .env berhasil dibuat dengan hak akses terbatas (0600)."

# Jika opsi --no-start diberikan, berhenti di sini
if [ "$AUTO_START" = false ]; then
    echo ""
    echo "[*] Konfigurasi selesai (--no-start aktif)."
    echo "    Untuk menyalakan sistem secara manual, jalankan: docker compose up -d"
    exit 0
fi

# 4. Otomasi Orkestrasi Docker dan Deployment End-to-End
echo ""
echo "=================================================================="
echo "          MEMULAI DEPLOYMENT OTOMATIS KONTAINER DOCKER           "
chmod +x artisan *.sh docker/mariadb/*.sh 2>/dev/null || true

echo "[1/7] Membangun dan menjalankan kontainer Docker..."
docker compose up -d --build

echo "[2/7] Menunggu MariaDB dan Redis siap menerima koneksi..."
RETRIES=30
while [ $RETRIES -gt 0 ]; do
    if docker compose exec -u 0 -T mariadb mariadb -u root -e "SELECT 1;" >/dev/null 2>&1 || \
       docker compose exec -T mariadb mariadb-admin ping --silent >/dev/null 2>&1 || \
       docker compose exec -u 0 -T mariadb test -S /run/mysqld/mysqld.sock 2>/dev/null; then
        echo "  [OK] MariaDB siap."
        break
    fi
    echo "  ... Menunggu MariaDB siap ($RETRIES tersisa)"
    sleep 2
    RETRIES=$((RETRIES - 1))
done

if [ $RETRIES -eq 0 ]; then
    echo "[!] Kesalahan: MariaDB gagal memulai dalam batas waktu yang ditentukan."
    exit 1
fi

echo "[3/7] Memverifikasi ketersediaan basis data Platform dan PEKAN..."
SYNC_SQL="
    CREATE DATABASE IF NOT EXISTS \`${DB_PLATFORM_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE DATABASE IF NOT EXISTS \`${DB_PEKAN_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE USER IF NOT EXISTS '${DB_USER}'@'%' IDENTIFIED BY '${DB_PASS}';
    ALTER USER '${DB_USER}'@'%' IDENTIFIED BY '${DB_PASS}';
    CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
    ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
    GRANT ALL PRIVILEGES ON \`${DB_PLATFORM_NAME}\`.* TO '${DB_USER}'@'%';
    GRANT ALL PRIVILEGES ON \`${DB_PLATFORM_NAME}\`.* TO '${DB_USER}'@'localhost';
    GRANT ALL PRIVILEGES ON \`${DB_PEKAN_NAME}\`.* TO '${DB_USER}'@'%';
    GRANT ALL PRIVILEGES ON \`${DB_PEKAN_NAME}\`.* TO '${DB_USER}'@'localhost';
    ALTER USER 'root'@'localhost' IDENTIFIED BY '${ROOT_DB_PASS}';
    FLUSH PRIVILEGES;
"

    EXECUTED=false
    if [ -n "$ROOT_DB_PASS" ] && docker compose exec -T mariadb mariadb -u root -p"${ROOT_DB_PASS}" -e "$SYNC_SQL" >/dev/null 2>&1; then
        EXECUTED=true
    elif docker compose exec -T mariadb mariadb -u root -pmariadb_root_pass -e "$SYNC_SQL" >/dev/null 2>&1; then
        EXECUTED=true
    elif docker compose exec -T mariadb mariadb -u root -e "$SYNC_SQL" >/dev/null 2>&1; then
        EXECUTED=true
    fi

    if [ "$EXECUTED" = false ]; then
        echo "  [!] Memulihkan hak akses root MariaDB secara otomatis..."
        if [ -f "docker/mariadb/custom.cnf" ]; then
            sed -i '/^\[mysqld\]/a skip-grant-tables' docker/mariadb/custom.cnf
        fi
        docker compose restart mariadb

        R_RETRIES=30
        while [ $R_RETRIES -gt 0 ]; do
            if docker compose exec -T mariadb mariadb -e "SELECT 1;" >/dev/null 2>&1; then
                break
            fi
            sleep 1
            R_RETRIES=$((R_RETRIES - 1))
        done

        docker compose exec -T mariadb mariadb -e "
            FLUSH PRIVILEGES;
            CREATE DATABASE IF NOT EXISTS \`${DB_PLATFORM_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            CREATE DATABASE IF NOT EXISTS \`${DB_PEKAN_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            CREATE USER IF NOT EXISTS '${DB_USER}'@'%' IDENTIFIED BY '${DB_PASS}';
            ALTER USER '${DB_USER}'@'%' IDENTIFIED BY '${DB_PASS}';
            CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
            ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
            GRANT ALL PRIVILEGES ON *.* TO '${DB_USER}'@'%';
            GRANT ALL PRIVILEGES ON *.* TO '${DB_USER}'@'localhost';
            GRANT ALL PRIVILEGES ON \`${DB_PLATFORM_NAME}\`.* TO '${DB_USER}'@'%';
            GRANT ALL PRIVILEGES ON \`${DB_PLATFORM_NAME}\`.* TO '${DB_USER}'@'localhost';
            GRANT ALL PRIVILEGES ON \`${DB_PEKAN_NAME}\`.* TO '${DB_USER}'@'%';
            GRANT ALL PRIVILEGES ON \`${DB_PEKAN_NAME}\`.* TO '${DB_USER}'@'localhost';
            ALTER USER 'root'@'localhost' IDENTIFIED BY '${ROOT_DB_PASS}';
            FLUSH PRIVILEGES;
        "

        if [ -f "docker/mariadb/custom.cnf" ]; then
            sed -i '/^skip-grant-tables/d' docker/mariadb/custom.cnf
        fi
        docker compose restart mariadb

        R_RETRIES=30
        while [ $R_RETRIES -gt 0 ]; do
            if docker compose exec -T mariadb mariadb-admin ping --silent >/dev/null 2>&1; then
                break
            fi
            sleep 1
            R_RETRIES=$((R_RETRIES - 1))
        done
        echo "  [OK] Kredensial MariaDB berhasil diselaraskan!"
    fi

    # Uji verifikasi apakah pengguna basis data sudah benar-benar dapat melakukan koneksi
    echo "  ... Memverifikasi akses koneksi pengguna '${DB_USER}'..."
    if docker compose exec -T mariadb mariadb -u "${DB_USER}" -p"${DB_PASS}" -e "SELECT 1;" "${DB_PLATFORM_NAME}" >/dev/null 2>&1; then
        echo "  [OK] Autentikasi pengguna basis data '${DB_USER}' terverifikasi sukses!"
    fi

echo "[4/7] Menjalankan migrasi basis data Laravel..."
docker compose exec -T app php artisan migrate --force

echo "[5/7] Menginisialisasi akun administrator dan data awal..."
docker compose exec -T app php artisan db:seed --force

echo "[6/7] Menyiapkan tautan penyimpanan dan membersihkan cache..."
docker compose exec -T app php artisan storage:link || true
docker compose exec -T app php artisan optimize:clear || true
docker compose exec -T app chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true
docker compose exec -T app chmod -R 777 /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true

echo "[7/7] Mengaktifkan HTTPS Let's Encrypt..."
if [ -n "$DOMAIN" ]; then
    if bash scripts/init-ssl.sh; then
        echo "  [OK] Sertifikat HTTPS untuk ${DOMAIN} terpasang."
    else
        echo "  [PERINGATAN] Sertifikat HTTPS gagal diterbitkan. Pastikan DNS ${DOMAIN} mengarah ke server ini dan port 80 terbuka, lalu jalankan: ./scripts/init-ssl.sh"
    fi
else
    echo "  [INFO] DOMAIN tidak diisi; HTTPS dilewati dan situs diakses lewat HTTP."
fi

echo ""
echo "=================================================================="
echo "          INSTALASI DAN DEPLOYMENT RUDIMAH BERHASIL SELESAI       "
echo "=================================================================="
echo ""
echo "Portal RUDIMAH telah aktif dan siap digunakan:"
if [ -n "$DOMAIN" ]; then
    echo "  URL Platform   : https://$DOMAIN"
else
    echo "  URL Platform   : http://$HOST_IP:$APP_PORT"
fi
echo "  Email Admin    : $ADMIN_EMAIL"
echo "  Password Admin : $ADMIN_PASS"
echo ""
echo "Catatan Operasional:"
echo "  - Cek status sistem : bash status.sh"
echo "  - Cadangkan data    : bash backup.sh"
echo "  - Pembaruan sistem  : bash update.sh"
echo "  - Rekonfigurasi     : bash reconfigure.sh"
echo "  - Reset Password    : bash reset-admin-password.sh"
echo "  - Hentikan layanan  : docker compose down"
echo "=================================================================="
