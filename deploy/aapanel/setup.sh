#!/usr/bin/env bash
# ============================================================
# BananaSense — Setup sekali-jalan untuk aaPanel Ubuntu
# Jalankan sebagai root dari folder project:
#   cd /www/wwwroot/banaripes/bananaripes
#   bash deploy/aapanel/setup.sh
#
# Yang dilakukan:
#   1. Permission storage/ & bootstrap/cache untuk user www
#   2. composer install --no-dev (jika vendor/ belum ada)
#   3. php artisan migrate + storage:link
#   4. Venv Python untuk AI service + install requirements
#   5. npm install + npm run build (jika Node tersedia)
#   6. Folder log services
#
# TIDAK menjalankan service — gunakan Supervisor Manager aaPanel
# untuk start/stop (lihat deploy/aapanel/README.md).
# ============================================================
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$APP_DIR"

# --- Auto-detect PHP aaPanel (83 -> 84 -> 82 -> 81) atau pakai PHP_BIN env ---
if [ -z "${PHP_BIN:-}" ]; then
    for v in 83 84 82 81 80; do
        if [ -x "/www/server/php/$v/bin/php" ]; then
            PHP_BIN="/www/server/php/$v/bin/php"
            break
        fi
    done
fi
# Fallback: PHP di PATH (mis. php-cli sistem)
if [ -z "${PHP_BIN:-}" ] || [ ! -x "$PHP_BIN" ]; then
    PHP_BIN="$(command -v php || true)"
fi
if [ -z "${PHP_BIN}" ]; then
    echo "!!! PHP tidak ditemukan. Install PHP 8.3 via aaPanel (App Store -> PHP 8.3)"
    echo "    atau set: PHP_BIN=/path/ke/php bash deploy/aapanel/setup.sh"
    exit 1
fi
PHP_VER="$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
if [[ ! "$PHP_VER" =~ ^8\.[1-4]$ ]]; then
    echo "!!! PHP $PHP_VER tidak didukung (butuh 8.1-8.4). Install PHP 8.3 via aaPanel."
    exit 1
fi

COMPOSER_BIN="${COMPOSER_BIN:-composer}"

echo "==> BananaSense setup di $APP_DIR"
echo "==> PHP: $PHP_BIN (v$PHP_VER)"

# --- 1. Permission untuk user www (Supervisor aaPanel run as www) ---
echo "==> [1/6] Set permission storage/ & bootstrap/cache ..."
mkdir -p storage/logs/services storage/app/run storage/framework/{cache/data,sessions,testing,views} bootstrap/cache
chown -R www:www storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache

# --- 2. Composer dependencies ---
if [ ! -d vendor ]; then
    echo "==> [2/6] composer install (no-dev) ..."
    "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction
else
    echo "==> [2/6] vendor/ sudah ada, skip composer install"
fi

# --- 3. Migrate + storage:link ---
echo "==> [3/6] php artisan migrate ..."
"$PHP_BIN" artisan migrate --force
"$PHP_BIN" artisan storage:link || true

# --- 4. AI service venv ---
echo "==> [4/6] Setup Python venv AI service ..."
# Cari Python >= 3.10 (fastapi 0.143 & torch 2.14 butuh 3.10+)
PY3=""
for cand in python3.12 python3.11 python3.10 python3; do
    if command -v "$cand" >/dev/null 2>&1; then
        if "$cand" -c 'import sys; sys.exit(0 if sys.version_info >= (3,10) else 1)'; then
            PY3="$cand"; break
        fi
    fi
done
if [ -z "$PY3" ]; then
    echo "!!! Python >= 3.10 tidak ditemukan (fastapi 0.143 & torch 2.14 butuh 3.10+)."
    echo "    Install salah satu:"
    echo "      a) aaPanel App Store -> Python Project Manager -> install 3.10+"
    echo "      b) apt install -y software-properties-common"
    echo "         add-apt-repository ppa:deadsnakes/ppa -y"
    echo "         apt update && apt install -y python3.10 python3.10-venv"
    exit 1
fi
echo "    Python: $("$PY3" --version 2>&1)"
if [ ! -d ai-service/.venv ]; then
    "$PY3" -m venv ai-service/.venv
fi
# torch CPU-only dulu — hindari download CUDA ~2GB di server tanpa GPU
ai-service/.venv/bin/pip install --upgrade pip
ai-service/.venv/bin/pip install torch==2.14.1 torchvision==0.29.1 \
    --index-url https://download.pytorch.org/whl/cpu
ai-service/.venv/bin/pip install -r ai-service/requirements.txt
chown -R www:www ai-service/.venv

# --- 5. Frontend build ---
echo "==> [5/6] Build frontend (npm) ..."
if command -v npm >/dev/null 2>&1; then
    if [ ! -d node_modules ]; then
        npm install --no-audit --no-fund
    fi
    npm run build
    # hasil build dibuat root saat setup — pastikan www bisa membaca
    chown -R www:www public/build public/storage 2>/dev/null || true
else
    echo "    npm tidak ditemukan — build frontend via Node.js Manager aaPanel"
    echo "    (App Store -> Node.js Manager -> npm install && npm run build)"
fi

# --- 6. Log folder ---
echo "==> [6/6] Pastikan folder log services writable ..."
mkdir -p storage/logs/services
chown www:www storage/logs/services

echo ""
echo "==> Setup selesai!"
echo "    Langkah berikutnya (via UI aaPanel):"
echo "    1. Supervisor Manager -> Add Daemon (5 service, lihat deploy/aapanel/supervisor/)"
echo "    2. Website -> paste config deploy/aapanel/nginx/bananasense.conf"
echo "    3. Verifikasi: curl http://127.0.0.1/up  (harus 'up')"
