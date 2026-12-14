# Prosedur Pembaruan Sistem RUDIMAH

Dokumen ini menjelaskan tata kelola pembaruan versi platform RUDIMAH yang menjamin keamanan data dan kompatibilitas skema.

## 1. Prinsip Pembaruan Non-Destruktif
1. Dilarang menjalankan perintah yang merusak data seperti `migrate:fresh` atau `docker compose down -v`.
2. Seluruh perubahan skema basis data wajib dirancang dengan pola *expand-contract* (kompatibel mundur).
3. Sebelum proses pembaruan dimulai, skrip `update.sh` secara otomatis mengeksekusi pencadangan data logis dan konfigurasi.
4. Kunci aplikasi `APP_KEY` dan kredensial basis data dipertahankan dan tidak boleh digenerate ulang selama proses pembaruan.

## 2. Memilih Branch Sumber Pembaruan
`update.sh` menarik kode dari branch yang sedang aktif di direktori aplikasi. Untuk memakai branch pengembangan (`dev`):

```bash
cd /path/ke/rudimah
git fetch origin
git checkout dev          # cukup sekali, saat pertama kali pindah branch
./update.sh               # otomatis menjalankan: git pull origin dev
```

Branch lain dapat dipaksa tanpa mengubah checkout:

```bash
RUDIMAH_UPDATE_BRANCH=dev ./update.sh
```

Bila server tidak memiliki direktori `.git` (hasil unduh arsip), lewati tahap Git lalu timpa berkas secara manual dari arsip branch `dev`, kemudian jalankan `./update.sh`.

## 3. Alur Eksekusi Pembaruan
```bash
./update.sh
```

Tahapan yang dijalankan oleh skrip:
0. Memeriksa file kunci proses (`/tmp/rudimah_update.lock`) lalu menarik kode terbaru dari branch aktif.
1. Menjalankan skrip `backup.sh` untuk mencadangkan database dan lampiran berkas.
2. Membangun ulang image aplikasi.
3. Menjalankan migrasi basis data aman (`php artisan migrate --force`).
4. Memuat ulang layanan kontainer dan membersihkan cache aplikasi (`php artisan optimize`).
5. Memverifikasi status kesehatan sistem pasca-pembaruan.
