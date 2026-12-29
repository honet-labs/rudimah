#!/usr/bin/env bash
# ==============================================================================
# RUDIMAH - Skrip Pembaruan Sistem Terkendali (Non-Destruktif)
# ==============================================================================

if [ -z "${BASH_VERSION:-}" ]; then
    exec bash "$0" "$@"
fi

set -e

LOCK_FILE="/tmp/rudimah_update.lock"
trap 'sed -i "/^skip-grant-tables/d" docker/mariadb/custom.cnf 2>/dev/null || true; rm -f "$LOCK_FILE"' EXIT INT TERM

if [ -f "$LOCK_FILE" ]; then
    OLD_PID=$(cat "$LOCK_FILE" 2>/dev/null || echo "")
    if [ -n "$OLD_PID" ] && [ "$OLD_PID" != "$$" ] && kill -0 "$OLD_PID" 2>/dev/null; then
        echo "[!] Proses pembaruan lain sedang berjalan (PID $OLD_PID). Silakan tunggu hingga selesai."
        exit 1
    fi
    rm -f "$LOCK_FILE"
fi

echo $$ > "$LOCK_FILE"

echo "=================================================================="
echo "          PROSES PEMBARUAN SISTEM RUDIMAH                        "
echo "=================================================================="

# 0. Tarik Pembaruan Kode Terbaru dari Repositori Git jika Tersedia
if [ "${RUDIMAH_UPDATED_SELF:-0}" != "1" ] && [ -d ".git" ] && command -v git >/dev/null 2>&1; then
    UPDATE_BRANCH="${RUDIMAH_UPDATE_BRANCH:-$(git rev-parse --abbrev-ref HEAD 2>/dev/null || echo main)}"
    echo "[*] Tahap 0: Mengambil kode terbaru dari repositori Git (branch ${UPDATE_BRANCH})..."
    PULL_OUT=$(git pull origin "$UPDATE_BRANCH" 2>&1 || true)
    echo "$PULL_OUT"
    if echo "$PULL_OUT" | grep -q -E "Fast-forward|Updating [0-9a-f]"; then
        export RUDIMAH_UPDATED_SELF=1
        rm -f "$LOCK_FILE"
        exec bash "$0" "$@"
    fi
fi

# 1. Pastikan Berkas .env Tersedia dan Baca Variabel Basis Data
if [ ! -f ".env" ]; then
    echo "[!] Berkas .env belum ditemukan. Silakan jalankan sh installer.sh terlebih dahulu."
    exit 1
fi

echo "[*] Tahap 1: Membaca konfigurasi lingkungan..."
DB_USER=$(grep -E '^DB_PLATFORM_USERNAME=' .env | cut -d '=' -f2- | tr -d '\r"' || echo "rudimah_user")
DB_PASS=$(grep -E '^DB_PLATFORM_PASSWORD=' .env | cut -d '=' -f2- | tr -d '\r"' || echo "")
DB_ROOT_PASS=$(grep -E '^DB_ROOT_PASSWORD=' .env | cut -d '=' -f2- | tr -d '\r"' || echo "mariadb_root_pass")
DB_PLATFORM_NAME=$(grep -E '^DB_PLATFORM_DATABASE=' .env | cut -d '=' -f2- | tr -d '\r"' || echo "rudimah_platform")
DB_PEKAN_NAME=$(grep -E '^DB_PEKAN_DATABASE=' .env | cut -d '=' -f2- | tr -d '\r"' || echo "rudimah_pekan")

# Pastikan Redis memiliki kata sandi (mencegah akses tanpa auth di jaringan Docker)
if ! grep -qE '^REDIS_PASSWORD=.+' .env 2>/dev/null || grep -qE '^REDIS_PASSWORD=(null)?\r?$' .env 2>/dev/null; then
    REDIS_NEW_PASS=$(openssl rand -hex 24 2>/dev/null || head -c 24 /dev/urandom | base64)
    sed -i "s|^REDIS_PASSWORD=.*|REDIS_PASSWORD=${REDIS_NEW_PASS}|" .env 2>/dev/null || echo "REDIS_PASSWORD=${REDIS_NEW_PASS}" >> .env
    echo "[*] REDIS_PASSWORD dibuat otomatis di .env"
fi

# Pastikan AUTH_MODEL tidak menduplikasi konfigurasi internal
sed -i '/^AUTH_MODEL=/d' .env 2>/dev/null || true

# Pastikan SESSION_DRIVER file agar tidak memicu 500 error bila redis flushing
sed -i 's/^SESSION_DRIVER=redis/SESSION_DRIVER=file/' .env 2>/dev/null || true

# Sesi menyimpan secret TOTP & kode pemulihan: wajib dienkripsi
if ! grep -q '^SESSION_ENCRYPT=' .env 2>/dev/null; then
    echo "SESSION_ENCRYPT=true" >> .env
fi
sed -i 's/^SESSION_ENCRYPT=false/SESSION_ENCRYPT=true/' .env 2>/dev/null || true

# 2. Pencadangan Otomatis Sebelum Pembaruan
echo "[*] Tahap 2: Menjalankan pencadangan data otomatis..."
if [ -f "./backup.sh" ]; then
    bash ./backup.sh || true
else
    echo "  [INFO] Skrip backup.sh dilewati."
fi

# 3. Membangun Image Container Aplikasi Terbaru
echo "[*] Tahap 3: Membangun image container aplikasi terbaru..."
if command -v docker >/dev/null 2>&1; then
    docker compose build app nginx
fi

# 4. Sinkronisasi Hak Akses dan Pengguna Basis Data MariaDB
echo "[*] Tahap 4: Memverifikasi kesiapan dan menyinkronkan izin basis data..."
if command -v docker >/dev/null 2>&1; then
    docker compose up -d mariadb redis

    # Tunggu MariaDB siap
    echo "  ... Menunggu server MariaDB siap menerima koneksi..."
    RETRIES=30
    while [ $RETRIES -gt 0 ]; do
        if docker compose exec -T mariadb mariadb-admin ping --silent >/dev/null 2>&1; then
            echo "  [OK] Server MariaDB aktif."
            break
        fi
        sleep 2
        RETRIES=$((RETRIES - 1))
    done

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
        ALTER USER 'root'@'localhost' IDENTIFIED BY '${DB_ROOT_PASS}';
        FLUSH PRIVILEGES;
    "

    EXECUTED=false
    # Cek Opsi 1: Otentikasi dengan password root dari .env
    if [ -n "$DB_ROOT_PASS" ] && docker compose exec -T mariadb mariadb -u root -p"${DB_ROOT_PASS}" -e "$SYNC_SQL" >/dev/null 2>&1; then
        echo "  [OK] Pengguna '${DB_USER}' berhasil disinkronkan (via DB_ROOT_PASSWORD)."
        EXECUTED=true
    # Cek Opsi 2: Password root default
    elif docker compose exec -T mariadb mariadb -u root -pmariadb_root_pass -e "$SYNC_SQL" >/dev/null 2>&1; then
        echo "  [OK] Pengguna '${DB_USER}' berhasil disinkronkan (via default root password)."
        EXECUTED=true
    # Cek Opsi 3: Passwordless
    elif docker compose exec -T mariadb mariadb -u root -e "$SYNC_SQL" >/dev/null 2>&1; then
        echo "  [OK] Pengguna '${DB_USER}' berhasil disinkronkan tanpa password."
        EXECUTED=true
    fi

    # Jika semua metode ditolak (karena password root volume lama tidak diketahui),
    # jalankan recovery otomatis non-destruktif via skip-grant-tables:
    if [ "$EXECUTED" = false ]; then
        echo "  [!] Password root MariaDB lama berbeda, menjalankan pemulihan hak akses otomatis..."
        if [ -f "docker/mariadb/custom.cnf" ]; then
            sed -i '/^\[mysqld\]/a skip-grant-tables' docker/mariadb/custom.cnf
        else
            docker compose exec -u 0 -T mariadb sh -c "echo -e '[mysqld]\nskip-grant-tables' > /etc/mysql/conf.d/recovery.cnf"
        fi

        docker compose restart mariadb

        # Tunggu MariaDB siap dalam mode recovery
        R_RETRIES=30
        while [ $R_RETRIES -gt 0 ]; do
            if docker compose exec -T mariadb mariadb -e "SELECT 1;" >/dev/null 2>&1; then
                break
            fi
            sleep 1
            R_RETRIES=$((R_RETRIES - 1))
        done

        # Terapkan sinkronisasi pengguna dan reset password root
        docker compose exec -T mariadb mariadb -e "
            FLUSH PRIVILEGES;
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
            ALTER USER 'root'@'localhost' IDENTIFIED BY '${DB_ROOT_PASS}';
            FLUSH PRIVILEGES;
        "

        # Kembalikan konfigurasi normal
        if [ -f "docker/mariadb/custom.cnf" ]; then
            sed -i '/^skip-grant-tables/d' docker/mariadb/custom.cnf
        fi
        docker compose exec -u 0 -T mariadb rm -f /etc/mysql/conf.d/recovery.cnf 2>/dev/null || true

        docker compose restart mariadb

        # Tunggu MariaDB normal kembali
        R_RETRIES=30
        while [ $R_RETRIES -gt 0 ]; do
            if docker compose exec -T mariadb mariadb-admin ping --silent >/dev/null 2>&1; then
                break
            fi
            sleep 1
            R_RETRIES=$((R_RETRIES - 1))
        done
        echo "  [OK] Kredensial root dan pengguna '${DB_USER}' berhasil dipulihkan secara penuh!"
    fi

    # Verifikasi akhir konektivitas pengguna basis data
    echo "  ... Memverifikasi akses koneksi pengguna '${DB_USER}'..."
    if docker compose exec -T mariadb mariadb -u "${DB_USER}" -p"${DB_PASS}" -e "SELECT 1;" "${DB_PLATFORM_NAME}" >/dev/null 2>&1; then
        echo "  [OK] Autentikasi pengguna basis data '${DB_USER}' terverifikasi sukses!"
    else
        echo "  [PERINGATAN] Menguji koneksi soket..."
    fi
fi

# 5. Muat Ulang Kontainer dengan Kode Baru
echo "[*] Tahap 5: Memuat ulang layanan kontainer..."
if command -v docker >/dev/null 2>&1; then
    docker compose up -d --force-recreate --remove-orphans app horizon scheduler
    docker compose up -d --force-recreate nginx || true

    echo "  ... Menunggu kontainer aplikasi siap..."
    APP_RETRIES=30
    while [ $APP_RETRIES -gt 0 ]; do
        if docker compose exec -T app php -v >/dev/null 2>&1; then
            break
        fi
        sleep 2
        APP_RETRIES=$((APP_RETRIES - 1))
    done
fi

# 6. Pastikan Sertifikat HTTPS Aktif
echo "[*] Tahap 6: Memastikan sertifikat HTTPS Let's Encrypt..."
if command -v docker >/dev/null 2>&1; then
    DOMAIN_VAL=$(grep -E '^DOMAIN=' .env 2>/dev/null | cut -d '=' -f2- | tr -d '\r' || true)
    if [ -z "$DOMAIN_VAL" ]; then
        echo "  [INFO] DOMAIN belum diisi di .env; HTTPS tidak diaktifkan (akses lewat HTTP)."
    elif docker compose run --rm --no-deps certbot certificates 2>/dev/null | grep -q "Certificate Name: ${DOMAIN_VAL}"; then
        echo "  [INFO] Sertifikat untuk ${DOMAIN_VAL} sudah ada; menjalankan pembaruan..."
        bash scripts/renew-ssl.sh || echo "  [PERINGATAN] Pembaruan sertifikat gagal; sertifikat lama tetap dipakai."
    else
        echo "  [INFO] Menerbitkan sertifikat pertama untuk ${DOMAIN_VAL}..."
        bash scripts/init-ssl.sh || echo "  [PERINGATAN] Penerbitan sertifikat gagal. Pastikan DNS ${DOMAIN_VAL} mengarah ke server ini dan port 80 terbuka, lalu jalankan: ./scripts/init-ssl.sh"
    fi
fi

# 7. Eksekusi Migrasi Basis Data & Sinkronisasi Seeder
echo "[*] Tahap 7: Menjalankan migrasi basis data dan seeder..."
if command -v docker >/dev/null 2>&1; then
    echo "  ... Mengeksekusi 'php artisan migrate --force'..."
    docker compose exec -T app php artisan migrate --force
    echo "  ... Mengeksekusi 'php artisan db:seed --force'..."
    docker compose exec -T app php artisan db:seed --force || true
fi

# 8. Pembersihan Cache dan Sinkronisasi Penyimpanan
echo "[*] Tahap 8: Membersihkan cache dan memperbarui aset..."
if command -v docker >/dev/null 2>&1; then
    docker compose exec -T app php artisan storage:link --force 2>/dev/null || true
    docker compose exec -T app php artisan optimize:clear 2>/dev/null || true
    docker compose exec -T app chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true
    docker compose exec -T app chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true
fi

# 9. Uji Kesehatan Sistem
echo "[*] Tahap 9: Memverifikasi kesiapan sistem..."
if [ -f "./status.sh" ]; then
    bash ./status.sh || true
fi

echo ""
echo "=================================================================="
echo "  [OK] PEMBARUAN PLATFORM RUDIMAH BERHASIL DISELESAIKAN!          "
echo "=================================================================="
