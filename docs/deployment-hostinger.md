# Deployment ke Shared Hosting Hostinger (hPanel)

Runbook ini untuk ERP Akreditasi Faskes (Laravel 13 API + React SPA) di **shared
hosting Hostinger**, dengan database **Supabase (PostgreSQL)** sebagai opsi
utama dan **MySQL native Hostinger** sebagai fallback.

> Strategi deploy: `git push` ke GitHub → `git pull` di server → skrip deploy
> menarik dependensi, build frontend, dan menyalin aset ke document root.

> **Butuh cepat?** Langsung ke [§5.1 Alur lengkap](#51-alur-lengkap-commit--push--build--deploy)
> — itu langkah Update dari Lokal ke Live via GitHub.

---

## 1. Arsitektur di server

Frontend dan API harus berada di **host yang sama** — frontend memakai
`API_BASE = '/api'` (relatif) dan Sanctum bergantung pada cookie session.

```
/home/<user>/domains/<domain>/
├── app/                      ← clone git repository
│   ├── backend/              ← Laravel 13
│   └── frontend/             ← React + Vite
└── public_html/              ← document root (dikelola Hostinger)
    ├── index.php             ← bridge ke front controller Laravel
    ├── .htaccess             ← rewrite ke index.php
    ├── index.html            ← hasil build React SPA
    └── assets/               ← hasil build React (hash filename)
```

`public_html` tidak bisa dipindah ke `app/backend/public` karena hPanel shared
tidak menyediakan pengaturan document root. Karena itu `public_html/index.php`
hanya bridge 1 baris:

```php
require __DIR__.'/../app/backend/public/index.php';
```

File Laravel yang asli tetap di `app/backend/public/`, sehingga `__DIR__` di
dalamnya tetap resolve `../vendor/autoload.php` dengan benar.

---

## 2. Persiapan di hPanel (sekali saja)

| Langkah | Tujuan |
|---|---|
| **Websites → Domains → Tambah domain** | Daftarkan domain produksi. |
| **SSL → aktifkan Let's Encrypt** | Wajib — session cookie memakai `secure`, dan browser memblokir mixed content. |
| **Advanced → PHP → pilih 8.3+** | Laravel 13 butuh PHP `^8.3`. |
| **Advanced → PHP → Extensions** | Cek `pdo_mysql`, `mbstring`, `openssl`, `curl`, `zip`, `fileinfo`, `gd`. Untuk PostgreSQL: `pdo_pgsql`. |
| **Databases → MySQL** | Opsional — hanya untuk jalur fallback MySQL. |
| **Advanced → Git** | Alternatif untuk clone repository tanpa SSH. |
| **Advanced → Cron Jobs** | Dijadwalkan setelah deploy pertama berhasil. |

### 2.1 Soal ekstensi `pdo_pgsql`

Shared hosting Hostinger **tidak menyediakan** PostgreSQL secara native, dan
`pdo_pgsql` tidak bisa di-install sendiri. Ada dua jalur:

- **Jalur A (disarankan bila tersedia)** — buka tiket support: *"Mohon aktifkan ekstensi PHP pdo_pgsql pada paket shared hosting saya agar aplikasi Laravel terhubung ke PostgreSQL/Supabase."* Kalau diaktifkan, pakai **Supabase** sesuai bab 4.
- **Jalur B (paling umum)** — shared hosting tanpa `pdo_pgsql` → pakai **MySQL native Hostinger**. Kode aplikasi sudah dibuat agnostic: pencarian yang dulu memakai operator Postgres `ILIKE` sekarang memakai `whereLike()` yang dikompilasi menjadi `ILIKE` di PostgreSQL dan `LIKE` di MySQL, dan seluruh migrasi sudah bercabang per driver.

> **Penting:** database **dev** tetap PostgreSQL/Supabase. Jangan pernah menjalankan
> `migrate:fresh` terhadap database dev — isinya berisi data master operasional.

### 2.2 Batasan PHP 8.3 (penting untuk Supabase)

Di Hostinger shared hosting, `pdo_pgsql` **hanya tersedia pada PHP 8.3**.
PHP 8.4 dan 8.5 di server yang sama terpasang tanpa `pdo_pgsql`, jadi memilih
versi web 8.4+ akan membuat aplikasi kehilangan koneksi ke Supabase.

Konsekuensinya, `backend/composer.lock` **harus tetap bisa di-resolve di PHP 8.3**.
`composer.json` sudah mengunci ini:

```json
"config": {
    "platform": { "php": "8.3.36" }
}
```

Tanpa pin tersebut, Composer meng-resolve ke versi terbaru (mis. Symfony 8.1)
yang mensyaratkan PHP ≥ 8.4.1, dan `composer install` di server akan gagal.

Kalau lock di-resolve ulang, selalu regenerate dengan platform pin aktif:

```sh
cd backend
composer update --no-dev --with-all-dependencies
```

Setelahnya, pastikan `composer.lock` masih ter-commit dan tidak pernah
di-resolve tanpa pin.

---

## 3. Deploy pertama (lewat SSH)

SSH tersedia mulai paket **Premium Web** ke atas.

```sh
ssh u123456789@lipamitranusa.com
```

### 3.1 Clone repository

```sh
cd ~/domains/lipamitranusa.com
git clone https://github.com/lipamitranusa/ERP-LMN.git app
cd app
```

**Kalau repository ini private**, server butuh kredensial GitHub:

```sh
# Opsi A — deploy key SSH (recommended)
ssh-keygen -t ed25519 -C "hostinger-deploy" -N ""
cat ~/.ssh/id_ed25519.pub
# paste di GitHub > Settings > Deploy keys (centang "Allow write access"
# hanya bila deploy perlu push dari server)
ssh -T git@github.com

# Opsi B — Personal Access Token
git clone https://<token>@github.com/lipamitranusa/ERP-LMN.git app
```

Alternatif tanpa SSH sama sekali: clone dari komputer lokal lalu unggah lewat
hPanel File Manager, atau pakai fitur **Advanced → Git** di hPanel (kredensial
GitHub diisi di panel).

### 3.2 Pasang Composer (bila belum ada)

```sh
cd ~
curl -sS https://getcomposer.org/installer | php
mkdir -p bin && mv composer.phar bin/composer
export PATH="$HOME/bin:$PATH"
```

### 3.3 Buat `.env`

```sh
cd ~/domains/lipamitranusa.com/app/backend
cp .env.production.example .env
nano .env      # isi APP_URL, DB_*, R2, WhatsApp, dll
```

`APP_KEY` boleh kosong — skrip deploy akan meng-generate-nya otomatis, dan
hanya bila memang kosong (jadi key produksi tidak berubah tiap deploy).
Pastikan `APP_DEBUG=false` dan `APP_ENV=production`.

### 3.4 Jalankan skrip deploy

Dari komputer lokal (butuh SSH):

```sh
bash scripts/run-deploy.sh
```

Runner itu: clone repo (kalau belum ada) → upload `frontend/dist` → jalankan
`scripts/deploy-hostinger.sh` di server → verifikasi endpoint. Host dan path
bisa dioverride lewat env var:

```sh
HOST=u123456789@lipamitranusa.com \
PORT=65002 \
APP_DIR=/home/u123456789/domains/lipamitranusa.com/app \
WEB_ROOT=/home/u123456789/domains/lipamitranusa.com/public_html \
bash scripts/run-deploy.sh
```

Manual di server:

```sh
cd ~/domains/lipamitranusa.com/app
APP_DIR=$HOME/domains/lipamitranusa.com/app \
WEB_ROOT=$HOME/domains/lipamitranusa.com/public_html \
bash scripts/deploy-hostinger.sh
```

Skrip ini melakukan: `git pull` → `composer install --no-dev` → build frontend
→ menyalin `index.html` + `assets/` ke `public_html` → menulis bridge
`index.php` → `artisan migrate --force` → `config/route/view cache` → atur
izin folder.

> **PHP CLI vs PHP hPanel.** Hostinger bisa memakai versi PHP berbeda antara
> web (hPanel) dan terminal. Kalau `composer install` gagal dengan
> *"requires PHP 8.3"*, jalankan skrip dengan `PHP_BIN=/usr/bin/php8.3`.

> **Document root.** Kalau path `WEB_ROOT` yang diberikan tidak ada, skrip
> otomatis mencari `~/domains/<domain>/public_html` lalu `~/public_html`.

> **Situs yang sedang live.** `public_html/index.html` yang sedang dilayani
> (mis. halaman "Segera hadir") di-backup dulu ke
> `index.html.bak.<timestamp>` sebelum diganti SPA.

> **Tanpa SSH.** Pakai **Advanced → Git** di hPanel: repo
> `https://github.com/lipamitranusa/ERP-LMN.git`, branch `main`, folder `app`,
> lalu jalankan skrip deploy lewat Terminal hPanel.

### 3.5 Verifikasi

```sh
curl -sS -o /dev/null -w '%{http_code}\n' https://lipamitranusa.com/up      # harus 200
curl -sS https://lipamitranusa.com/api/auth/login                           # harus JSON 405/422, bukan HTML
```

Buka `https://lipamitranusa.com` di browser — harus muncul halaman login.
Refresh di deep link (mis. `/kontrak/abc`) harus tetap membuka SPA, bukan 404.

---

## 4. Menghubungkan database

### 4.1 Jalur A — Supabase (PostgreSQL)

> Catatan kondisi aktual (2026-11-04): shared hosting yang dipakai **tidak punya**
> `pdo_pgsql` pada PHP 8.4/8.5, tapi **memilikinya pada PHP 8.3**. Supabase bisa
> dipakai selama versi web & CLI di-set ke PHP 8.3 (lihat 2.2).

1. Buat project baru di Supabase (produksi) dan jalankan migrasi dengan cara
   yang aman: `php artisan migrate --force` dari server, atau dump SQL dari
   project dev lalu restore lewat `psql`.
2. Di **Project Settings → Database**, ambil *Connection string*.
3. Koneksi **direct** (`db.<ref>.supabase.co:5432`) hanya Parce IPv6 — jalankan
   server shared hosting dengan IPv6 global (Hostinger menyediakannya), lalu
   **IP direct** adalah pilihan paling stabil: tidak ada batas koneksi seperti
   pooler dan tidak perlu reserving slot IPv4. Pooler (port `6543`) adalah
   alternatif untuk server yang tidak punya IPv6:

```env
DB_CONNECTION=pgsql
DB_URL="postgresql://postgres:<password>@db.<ref>.supabase.co:5432/postgres?sslmode=require"
```

4. Pastikan password URL-encoded (huruf besar/kecil & karakter khusus).

Uji koneksi dari server:

```sh
php artisan db:show
```

### 4.2 Jalur B — MySQL Hostinger

```env
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=u123456789_erp
DB_USERNAME=u123456789_erp
DB_PASSWORD=<password>
```

Lalu jalankan `php artisan migrate --force` untuk membuat skema di MySQL.

---

## 5. Deploy berikutnya (rutinitas)

> Ringkasan satu layar: **commit → push → build → deploy**. Detail per langkah
> ada di [§5.1](#51-alur-lengkap-commit--push--build--deploy).

### 5.1 Alur lengkap: commit → push → build → deploy

Semua perintah dijalankan dari **komputer lokal**, di repo root.

**Langkah 1 — Commit perubahan.**

```sh
git status
git add <file-yang-diubah>        # jangan pakai `git add -A`
git commit -m "pesan singkat"
```

> Jangan pernah `git add -A` — folder `.omc/` berisi file state tooling yang
> tidak boleh masuk repo. Sebutkan path-nya satu per satu.

**Langkah 2 — Push ke GitHub.**

```sh
git push origin main
```

Server hanya melihat perubahan setelah ada di GitHub — inilah bagian "via
GitHub" dari alur ini.

**Langkah 3 — Build SPA dari `origin/main`.**

```sh
bash scripts/build-frontend-dist.sh
```

Skrip ini menarik sumber frontend dari `origin/main` (bukan working tree),
menjalankan `npm ci` + `npm run build`, lalu menghasilkan
`.omc/deploy/frontend-dist.tar.gz`.

> Kenapa harus dari `origin/main`? Backend di server diambil dengan
> `git pull`, frontend dikirim sebagai tarball. Kalau frontend dibangun dari
> working tree yang belum di-push, server bisa menjalankan frontend versi
> lama dengan backend versi baru — atau sebaliknya.

> **Jalur cepat:** kalau sumber frontend di working tree sudah identik dengan
> `origin/main` (dicek via `git diff origin/main -- frontend/`) dan
> `node_modules` sudah ada, skrip langsung build di working tree tanpa
> `npm ci`. Hasilnya identik, dan langkah ini juga menghindari `npm ci` yang
> kadang macet lama di folder baru.

**Langkah 4 — Deploy ke server.**

```sh
bash scripts/run-deploy.sh
```

Runner akan: memastikan repo ada di server → mengunggah tarball frontend →
menjalankan `scripts/deploy-hostinger.sh` di server → memverifikasi endpoint.

Tanpa skrip pembantu, tarball bisa dibuat manual:

```sh
cd frontend && npm run build && cd ..
tar -czf /tmp/frontend-dist.tar.gz --transform 's|^dist|frontend/dist|' dist
DIST_TGZ=/tmp/frontend-dist.tar.gz bash scripts/run-deploy.sh
```

> Struktur tarball harus berisi `frontend/dist/...`. `run-deploy.sh` mengekstrak
> dengan `--strip-components=1` ke `$APP_DIR/frontend/dist`, jadi awalan
> `frontend/dist/` menghasilkan `$APP_DIR/frontend/dist/index.html` yang benar.
> Tarball berawalan `dist/` saja akan mendarat di lokasi yang salah.

**Langkah 5 — Verifikasi.**

```sh
# Bundle aktif (hash berubah kalau frontend berubah)
curl -s https://lipamitranusa.com/ | grep -o 'assets/index-[A-Za-z0-9_-]*\.js'

curl -s -o /dev/null -w '%{http_code}\n' https://lipamitranusa.com/up          # 200
curl -s -o /dev/null -w '%{http_code}\n' -X POST \
     https://lipamitranusa.com/api/auth/login -H 'Content-Type: application/json' -d '{}'
# 422 = endpoint hidup & menolak payload kosong (benar)
```

Lalu buka `https://lipamitranusa.com` di browser dan cek halaman yang
diubah. Untuk memastikan bundle yang benar-benar ter-deploy, bandingkan hash
file di server dengan file lokal:

```sh
curl -s https://lipamitranusa.com/assets/SiklusList-<hash>.js | md5sum
md5sum frontend/dist/assets/SiklusList-<hash>.js
```

Kalau hash sama, isi yang berjalan di browser persis sama dengan yang sudah
diuji lokal.

### 5.2 Kalau hanya backend yang berubah

Tak perlu build frontend — cukup:

```sh
git push origin main
DIST_TGZ=/dev/null bash scripts/run-deploy.sh
```

`DIST_TGZ=/dev/null` membuat runner melewati langkah upload frontend (server
memakai `frontend/dist` yang sudah ada). Bundle live tidak berubah.

### 5.3 Deploy dari Windows tanpa OpenSSH (PuTTY)

Kalau mesin lokal tidak punya `ssh`/`scp` CLI, pakai plink/pscp dengan
password hPanel:

```sh
HOST=u849325814@145.79.9.65 \
PORT=65002 \
PW='password-hpanel' \
bash scripts/run-deploy-putty.sh
```

Host key di-pin ke sidik jari ED25519 yang sudah diverifikasi, jadi koneksi
gagal keras kalau server-nya berubah.

### 5.4 Lewat PowerShell (build + commit + push + deploy via SSH)

```powershell
.\scripts\deploy-hostinger.ps1 -Server u123456789@lipamitranusa.com `
    -AppDir /home/u123456789/domains/lipamitranusa.com/app `
    -WebRoot /home/u123456789/domains/lipamitranusa.com/public_html `
    -UploadDist
```

Opsi `-UploadDist` mengunggah `frontend/dist` lewat scp lalu menjalankan
deploy dengan `SKIP_FRONTEND_BUILD=1` — dipakai kalau server tidak punya npm.
Skrip ini mengunggah isi `dist` langsung ke `$AppDir/frontend/dist`, jadi
tidak perlu tarball.

### 5.5 Manual, tanpa script

```sh
# lokal
cd frontend && npm run build && cd ..
git add <file-yang-diubah> && git commit -m "deploy" && git push origin main

# server
cd ~/domains/lipamitranusa.com/app
APP_DIR=$HOME/domains/lipamitranusa.com/app \
WEB_ROOT=$HOME/domains/lipamitranusa.com/public_html \
bash scripts/deploy-hostinger.sh
```

> Kalau `npm` tidak tersedia di server, jalankan `SKIP_FRONTEND_BUILD=1` dan
> salin `frontend/dist` ke server secara manual (hPanel File Manager / scp).
>
> Kalau deploy manual, bersihkan `frontend/dist` server sebelum menyalin —
> aset versi lama akan ikut tertinggal kalau tidak.

---

## 6. Cron job

Aplikasi menjalankan `notifikasi:tagihan:harian` setiap pukul 08:00 WIB.

**Advanced → Cron Jobs → New Cron Job**, command:

```sh
cd /home/u123456789/domains/lipamitranusa.com/app/backend && /usr/bin/php8.3 artisan schedule:run >> /dev/null 2>&1
```

Jalankan tiap menit — Laravel scheduler yang menentukan job mana yang Due.
Butuh `CACHE_STORE=database` (tabel `cache` sudah dibuat migrasi) agar
`withoutOverlapping()` dan `onOneServer()` bekerja.

Tidak ada `queue:work` yang diperlukan: seluruh email dan notifikasi dikirim
sinkron di dalam request.

### 6.1 URL webhook eksternal

Daftarkan URL produksi di dashboard masing-masing penyedia:

| Penyedia | URL produksi |
|---|---|
| Midtrans | `https://<domain>/api/invoice/webhook/midtrans` |
| WhatsApp Cloud API | `https://<domain>/api/whatsapp-settings/webhook` |

Keduanya adalah route publik (verifikasi signature/token), jadi tidak perlu
token login — tapi harus tetap berada di domain HTTPS yang sama dengan aplikasi.

---

## 7. Troubleshooting

| Gejala | Penyebab & solusi |
|---|---|
| `could not find driver` | `pdo_pgsql` tidak aktif → buka tiket support, atau pindah ke MySQL. |
| `composer install` gagal "requires PHP 8.4" | Lock ter-resolve tanpa `config.platform.php`. Restore pin `php: 8.3.36` lalu `composer update --no-dev --with-all-dependencies` di commit berikutnya. |
| `composer install` gagal "requires PHP 8.3" | Terminal PHP beda versi → `PHP_BIN=/usr/bin/php8.3 bash scripts/deploy-hostinger.sh`. |
| Halaman 500, `whoops` | `APP_DEBUG=false` disembunyikan → cek `storage/logs/laravel.log`. |
| Deep link 404 | `public_html/index.html` tidak ada → ulangi langkah "salin hasil build". |
| `npm: command not found` | Bangun frontend di lokal, salin `dist` manual. |
| Login-loop / session hilang | `SESSION_DOMAIN` harus `null` (host sama), `SESSION_SECURE_COOKIE=true`, dan SSL aktif. |
| Mixed content / CORS | API dan SPA harus host sama; jangan set `API_BASE` absolut. |
| `APP_KEY` berubah diam-diam | `php artisan key:generate` hanya sekali — jangan diulang tiap deploy. |
| Notifikasi WhatsApp tidak terkirim | `config:cache` aktif → `env()` bernilai null. Semua kredensial integrasi sudah dibaca lewat `config()`, pastikan `.env` terisi lalu ulangi `php artisan optimize`. |
| Deploy "berhasil" tapi tampilan lama | Bandingkan hash bundle: `curl -s https://lipamitranusa.com/ \| grep -o 'assets/index-[A-Za-z0-9_-]*\.js'`. Kalau hash tidak berubah padahal sudah push, cek `index.html` di `public_html` — mungkin `npm run build` di server tidak dijalankan (`SKIP_FRONTEND_BUILD=1` tanpa tarball baru). |
| `frontend/dist/index.html tidak ditemukan` di server | Tarball frontend salah format. Harus berisi `frontend/dist/...` (lihat [§5.1](#51-alur-lengkap-commit--push--build--deploy)). Pakai `scripts/build-frontend-dist.sh` supaya formatnya pasti benar. |
| Aset versi lama masih tersaji | `frontend/dist` server tidak dibersihkan sebelum ekstrak. `run-deploy.sh` sudah-membersihkannya otomatis; kalau deploy manual, hapus `frontend/dist` di server lebih dulu. |
| `Permission denied (publickey,password)` saat SSH | Host tidak pakai `~/.ssh/config`, jadi OpenSSH tidak tahu key-nya. Pakai `-i ~/.ssh/id_ed25519_hostinger -o IdentitiesOnly=yes`, atau muat key ke agent: `eval "$(ssh-agent -s)" && ssh-add ~/.ssh/id_ed25519_hostinger`. |
| `npm ci` macet >30 menit tanpa output | Jaringan ke registry npm bermasalah. Kalau `node_modules` sudah ada di working tree dan `git diff origin/main -- frontend/` kosong, build di working tree saja — hasilnya identik. |

---

## 8. Backup & rollback

- **Backup database**: Supabase → `Database → Backups` (harian, 7 hari).
  MySQL Hostinger → `Databases → phpMyAdmin → Export`.
- **Backup file**: repo ada di GitHub; `.env` **tidak** ada di GitHub — simpan
  salinannya di password manager.
- **Rollback kode**:

```sh
cd ~/domains/lipamitranusa.com/app
git log --oneline -5
git checkout <commit-sebelumnya> && git pull --ff-only
# lalu jalankan ulang skrip deploy (tanpa git pull di dalamnya —
# jalankan perintahnya manual satu per satu)
```

`git pull` di dalam skrip selalu mengambil `main` terbaru — untuk rollback,
checkout commit tujuan lebih dulu, lalu jalankan langkah build + copy +
migrate secara manual.

### 8.1 Gerbang migrasi & maintenance (Batch PR)

`scripts/deploy-hostinger.sh` sejak revisi Batch PR punya tiga gerbang
tambahan. Semuanya opsional lewat environment variable, dan **default-nya
fail-closed**:

| Env | Default | Arti |
|---|---|---|
| `ALLOWED_PENDING_MIGRATIONS` | kosong | Nama migrasi (dipisah koma) yang boleh dieksekusi. Tanpa ini, **tidak ada** migrasi tertunda yang boleh jalan — deploy berhenti dengan pesan jelas. Ini mencegah skema produksi berubah tanpa persetujuan |
| `SKIP_MIGRATE` | `0` | Lewati migrasi sepenuhnya |
| `MAINTENANCE` | `0` | Nyalakan maintenance mode (write freeze) sebelum menukar kode. Tidak dinyalakan otomatis: kalau deploy gagal, situs dibiarkan dalam maintenance supaya aplikasi setengah ter-deploy tidak melayani trafik. `php artisan up` dijalankan manual **setelah** smoke test lulus atau rollback selesai |

Contoh (window deploy):

```sh
cd ~/domains/lipamitranusa.com/app
MAINTENANCE=1 ALLOWED_PENDING_MIGRATIONS='' bash scripts/deploy-hostinger.sh
# ... smoke test ...
cd ~/domains/lipamitranusa.com/app/backend && php artisan up
```

Sebelum menjalankan skrip, cek dulu status migrasi (read-only):

```sh
cd ~/domains/lipamitranusa.com/app/backend && php artisan migrate:status
```

Kalau ada baris "Pending", daftarkan **hanya** yang sudah disetujui produksi
lalu jalankan ulang skrip dengan `ALLOWED_PENDING_MIGRATIONS` berisi nama
migrasi tersebut (tanpa koma di awal/akhir).

---

## 9. Checklist sebelum trafik nyata

- [ ] SSL aktif, `https://lipamitranusa.com` terbuka tanpa peringatan
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` terisi
- [ ] `php artisan db:show` berhasil dari server
- [ ] `php artisan migrate:status` → semua migration "Ran"
- [ ] Login berhasil di browser, dan deep link tidak 404
- [ ] Upload bukti pembayaran berhasil (membuktikan akses R2 + kredensial benar)
- [ ] Cron job dibuat dan `artisan schedule:list` menampilkan job harian
- [ ] URL webhook Midtrans & WhatsApp didaftarkan di dashboard penyedia
- [ ] Backup database otomatis aktif
