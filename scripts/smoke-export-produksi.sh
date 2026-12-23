#!/usr/bin/env bash
#
# Smoke test read-only untuk ekspor laporan di server produksi.
#
# Tidak membuat token, tidak menulis ke database: hanya boot aplikasi,
# set konteks lemma, dan menghasilkan satu PDF + satu XLSX di /tmp.
# Hasilnya dipakai sebagai bukti bahwa dompdf & zip berfungsi di host
# (shared hosting bisa tidak punya ekstensi yang dibutuhkan).
set -euo pipefail

HOST="${HOST:-u849325814@145.79.9.65}"
PORT="${PORT:-65002}"
APP_DIR="${APP_DIR:-/home/u849325814/domains/lipamitranusa.com/app}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC="$ROOT/scripts/smoke-export-produksi.php"

IDENTITY="${IDENTITY:-$HOME/.ssh/ams-kan-hostinger}"

ssh_opts=(-p "$PORT" -o ConnectTimeout=20 -i "$IDENTITY" -o IdentitiesOnly=yes)
scp_opts=(-P "$PORT" -o ConnectTimeout=20 -i "$IDENTITY" -o IdentitiesOnly=yes)

scp "${scp_opts[@]}" "$SRC" "$HOST:/tmp/smoke_export.php"

ssh "${ssh_opts[@]}" "$HOST" "cd '$APP_DIR/backend' && php artisan tinker --execute='require \"/tmp/smoke_export.php\";' 2>&1 | tail -20"
