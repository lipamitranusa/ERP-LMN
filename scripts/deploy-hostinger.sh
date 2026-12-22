#!/usr/bin/env bash
#
# Deploy ERP Akreditasi Faskes ke shared hosting Hostinger (hPanel).
#
# Skrip ini dijalankan DI SERVER (lewat SSH), bukan di komputer lokal.
# Alurnya: git pull -> composer install -> build frontend -> salin aset ke
# document root -> migrasi -> cache -> izin file.
#
# Konfigurasi lewat environment variable (atau argumen pertama):
#   APP_DIR   folder clone git          (default: $HOME/domains/<domain>/app)
#   WEB_ROOT  document root hosting     (default: $HOME/domains/<domain>/public_html)
#   BRANCH    branch yang di-deploy     (default: main)
#   PHP_BIN   binary PHP CLI            (default: php)
#   COMPOSER_BIN binary composer        (default: composer)
#   SKIP_FRONTEND_BUILD=1  lewati build frontend (pakai dist yang sudah ada)
#   SKIP_MIGRATE=1         lewati migrasi sepenuhnya (harus disetujui terpisah)
#   ALLOWED_PENDING_MIGRATIONS  daftar nama migrasi (dipisah koma) yang BOLEH
#                             dieksekusi. Default kosong = tidak ada migrasi
#                             baru yang boleh jalan.
#   MAINTENANCE=1          nyalakan maintenance mode (write freeze) sebelum
#                             menukar kode; `php artisan up` dijalankan manual
#                             setelah smoke test / rollback.
#
# Contoh:
#   APP_DIR=$HOME/domains/lipamitranusa.com/app \
#   WEB_ROOT=$HOME/domains/lipamitranusa.com/public_html \
#   bash scripts/deploy-hostinger.sh
#
set -euo pipefail

APP_DIR="${APP_DIR:-${1:-$HOME/domains/lipamitranusa.com/app}}"
WEB_ROOT="${WEB_ROOT:-${2:-$HOME/domains/lipamitranusa.com/public_html}}"
BRANCH="${BRANCH:-main}"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
SKIP_FRONTEND_BUILD="${SKIP_FRONTEND_BUILD:-0}"

log()  { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m[warn] %s\033[0m\n' "$*"; }
die()  { printf '\n\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }

# --- Validasi environment ---------------------------------------------------
[ -d "$APP_DIR" ]  || die "APP_DIR tidak ditemukan: $APP_DIR"
[ "$WEB_ROOT" != "/" ] || die "WEB_ROOT tidak boleh /"

# Hostinger shared hosting punya dua layout umum:
#   ~/domains/<domain>/public_html  (domain yang ditambahkan lewat hPanel)
#   ~/public_html                   (domain bawaan / primary)
# Kalau path yang diberikan tidak ada, cari sendiri supaya tidak salah tulis.
if [ ! -d "$WEB_ROOT" ]; then
    for candidate in \
        "$HOME/domains/lipamitranusa.com/public_html" \
        "$HOME/public_html" \
        "$HOME/domains/erp.lipa.co.id/public_html"
    do
        if [ -d "$candidate" ]; then
            warn "WEB_ROOT '$WEB_ROOT' tidak ada — memakai '$candidate'."
            WEB_ROOT="$candidate"
            break
        fi
    done
fi

[ -d "$WEB_ROOT" ] || die "WEB_ROOT tidak ditemukan: $WEB_ROOT (coba: ~/public_html atau ~/domains/<domain>/public_html)"

command -v "$PHP_BIN" >/dev/null 2>&1 || die "PHP CLI tidak ditemukan ($PHP_BIN). Set PHP_BIN ke path absolut, mis. /usr/bin/php8.3"

"$PHP_BIN" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' \
    || die "PHP di terminal < 8.3 (Laravel 13 butuh PHP ^8.3). Set PHP_BIN ke versi yang sama dengan hPanel."

log "APP_DIR  = $APP_DIR"
log "WEB_ROOT = $WEB_ROOT"
log "BRANCH  = $BRANCH"
log "PHP     = $("$PHP_BIN" -r 'echo PHP_VERSION;')"

# --- 0. Maintenance mode (opsional) ------------------------------------------
# MAINTENANCE=1 menahan trafik selama deploy. Mode ini sengaja TIDAK dinyalakan
# otomatis: kalau deploy gagal, situs dibiarkan dalam maintenance supaya
# aplikasi setengah ter-deploy tidak melayani trafik (fail-closed). Operator
# menjalankan `php artisan up` sendiri setelah smoke test atau rollback.
if [ "${MAINTENANCE:-0}" = "1" ]; then
    cd "$APP_DIR/backend"
    log "Maintenance mode aktif (write freeze)"
    "$PHP_BIN" artisan down --retry=120 || die "Gagal menyalakan maintenance mode — deploy dibatalkan."
fi

# --- 1. Ambil kode terbaru -------------------------------------------------
cd "$APP_DIR"
log "Mengambil kode terbaru dari origin/$BRANCH"
git fetch origin "$BRANCH"
git checkout "$BRANCH"

# --ff-only gagal kalau branch lokal punya commit di depan origin. Jangan
# reset paksa (bisa menghapus pekerjaan di server) — berhenti dan suruh
# operator menyelesaikan sendiri.
if ! git pull --ff-only origin "$BRANCH"; then
    die "git pull --ff-only gagal: branch lokal '$BRANCH' menyimpang dari origin/$BRANCH.
    Periksa dulu di server:  git log --oneline -3
    Kalau commit lokal memang tidak perlu:  git reset --hard origin/$BRANCH
    (perintah itu menghapus commit lokal — jalankan hanya kalau yakin.)"
fi

# --- 2. Dependency backend --------------------------------------------------
cd "$APP_DIR/backend"
[ -f .env ] || die "backend/.env belum ada di server. Salin .env.production.example ke .env, isi kredensialnya, lalu ulangi."

command -v "$COMPOSER_BIN" >/dev/null 2>&1 || {
    # Composer sering ada di ~/bin/composer tapi belum ada di PATH terminal.
    if [ -x "$HOME/bin/composer" ] || [ -f "$HOME/bin/composer.phar" ]; then
        COMPOSER_BIN="$HOME/bin/composer"
        [ -x "$COMPOSER_BIN" ] || COMPOSER_BIN="$HOME/bin/composer.phar"
    else
        die "composer tidak ditemukan. Pasang via: curl -sS https://getcomposer.org/installer | php"
    fi
}

log "composer install --no-dev"
"$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction --no-progress

# APP_KEY wajib ada sebelum session/cookie dipakai. Generate hanya bila kosong
# supaya key produksi tidak berubah diam-diam tiap deploy.
# Harus setelah composer install — artisan butuh vendor/autoload.php.
if ! grep -qE '^APP_KEY=base64:.+' .env; then
    log "APP_KEY kosong — membuat APP_KEY baru"
    "$PHP_BIN" artisan key:generate --force
fi

# --- 3. Build frontend ------------------------------------------------------
DIST="$APP_DIR/frontend/dist"
if [ "$SKIP_FRONTEND_BUILD" = "1" ]; then
    log "Build frontend dilewati (SKIP_FRONTEND_BUILD=1)"
elif command -v npm >/dev/null 2>&1; then
    cd "$APP_DIR/frontend"
    log "Build frontend (npm)"
    if [ -f package-lock.json ]; then
        npm ci --no-audit --no-fund
    else
        npm install --no-audit --no-fund
    fi
    npm run build
else
    warn "npm tidak tersedia di server — memakai frontend/dist yang sudah ada."
    warn "Kalau dist belum ada, build di lokal lalu salin manual ke server."
fi

[ -f "$DIST/index.html" ] || die "frontend/dist/index.html tidak ditemukan — frontend belum di-build."

# --- 4. Salin hasil build ke document root ---------------------------------
log "Menyalin hasil build frontend ke document root"

# Backup landing page lama (mis. halaman "Segera hadir") sebelum ditimpa,
# supaya bisa dikembalikan kalau deploy ini dibatalkan.
if [ -f "$WEB_ROOT/index.html" ] && ! grep -q 'id="root"' "$WEB_ROOT/index.html" 2>/dev/null; then
    BACKUP="$WEB_ROOT/index.html.bak.$(date +%Y%m%d%H%M%S)"
    cp "$WEB_ROOT/index.html" "$BACKUP"
    log "Landing page lama di-backup: $BACKUP"
fi
rm -rf "$WEB_ROOT/assets"
mkdir -p "$WEB_ROOT/assets"
cp -R "$DIST/assets/." "$WEB_ROOT/assets/"
cp "$DIST/index.html" "$WEB_ROOT/index.html"

# Salinan untuk Laravel: route fallback SPA membaca public_path('index.html').
cp "$DIST/index.html" "$APP_DIR/backend/public/index.html"

if [ -f "$DIST/favicon.ico" ]; then
    cp "$DIST/favicon.ico" "$WEB_ROOT/favicon.ico"
fi

# --- 5. Entry point Laravel di document root --------------------------------
# public_html adalah document root, sedangkan aplikasi berada di APP_DIR.
# index.php di sini hanya bridge ke front controller Laravel yang asli.
log "Menyiapkan entry point Laravel"
REL_ENTRY="$(realpath --relative-to="$WEB_ROOT" "$APP_DIR/backend/public/index.php")"

cat > "$WEB_ROOT/index.php" <<PHP
<?php

// Entry point bridge untuk shared hosting: document root adalah public_html,
// sedangkan front controller Laravel berada di $REL_ENTRY.
// __DIR__ di file yang di-require menunjuk ke folder aslinya, sehingga
// __DIR__.'/../vendor/autoload.php' tetap resolve dengan benar.
require __DIR__.'/$REL_ENTRY';
PHP

cp "$APP_DIR/backend/public/.htaccess" "$WEB_ROOT/.htaccess"
cp "$APP_DIR/backend/public/robots.txt" "$WEB_ROOT/robots.txt"

# Symlink disk 'public' (storage/app/public) ke document root.
# -T supaya symlink mengganti target-nya, bukan membuat link di dalam folder.
REL_STORAGE="$(realpath --relative-to="$WEB_ROOT" "$APP_DIR/backend/storage/app/public")"
ln -sfnT "$REL_STORAGE" "$WEB_ROOT/storage" 2>/dev/null || warn "Gagal membuat symlink storage (diabaikan)."

# --- 6. Migrasi & cache -----------------------------------------------------
cd "$APP_DIR/backend"

# Hanya migrasi yang tercantum di ALLOWED_PENDING_MIGRATIONS yang boleh jalan.
# Kosong (default) = tidak ada migrasi baru yang boleh dieksekusi. Ini menjaga
# aturan rilis: skema produksi hanya berubah atas persetujuan eksplisit.
if [ "${SKIP_MIGRATE:-0}" = "1" ]; then
    log "Migrasi dilewati (SKIP_MIGRATE=1)"
else
    log "Memeriksa status migrasi"
    PENDING="$("$PHP_BIN" artisan migrate:status 2>/dev/null | grep -i 'pending' | awk '{print $1}' || true)"
    if [ -n "$PENDING" ]; then
        ALLOWED="${ALLOWED_PENDING_MIGRATIONS:-}"
        TERIMA=""
        for m in $PENDING; do
            case ",${ALLOWED}," in
                *",${m},"*) TERIMA="$TERIMA $m" ;;
                *) TOLAK="$TOLAK $m" ;;
            esac
        done
        if [ -n "${TOLAK:-}" ]; then
            die "Migrasi berikut belum disetujui dan TIDAK dijalankan:${TOLAK}
Kalau migrasi itu memang disetujui, jalankan ulang dengan:
  ALLOWED_PENDING_MIGRATIONS='<nama1,nama2>' bash scripts/deploy-hostinger.sh"
        fi
        log "Migrasi yang disetujui dan akan dijalankan:${TERIMA}"
    else
        log "Tidak ada migrasi tertunda"
    fi

    log "Menjalankan migrasi database"
    "$PHP_BIN" artisan migrate --force
fi

log "Membersihkan cache lama & membangun cache baru"
"$PHP_BIN" artisan optimize:clear
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache

"$PHP_BIN" artisan storage:link >/dev/null 2>&1 || true

# --- 7. Izin file -----------------------------------------------------------
log "Mengatur izin folder"
chmod -R ug+rwX "$APP_DIR/backend/storage" "$APP_DIR/backend/bootstrap/cache" 2>/dev/null || true

# --- 8. Ringkasan -----------------------------------------------------------
cat <<EOF

$(printf '\033[1;32m==> Deploy selesai\033[0m')

Cek cepat:
  curl -sS -o /dev/null -w '%{http_code}\n' https://<domain>/up
  curl -sS -o /dev/null -w '%{http_code}\n' https://<domain>/api/auth/login

Kalau MAINTENANCE=1 dipakai, lift maintenance (HANYA setelah smoke test lulus
atau rollback selesai):
  cd $APP_DIR/backend && $PHP_BIN artisan up

Cron (hPanel -> Advanced -> Cron Jobs), jalankan tiap menit:
  cd $APP_DIR/backend && $PHP_BIN artisan schedule:run >> /dev/null 2>&1

EOF
