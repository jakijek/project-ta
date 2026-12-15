#!/usr/bin/env bash
# ============================================================
# BananaSense — Deploy Laravel di aaPanel (sekali-jalan / update)
# Path server : /www/wwwroot/banaripes/bananaripes
# Jalankan    : bash deploy/aapanel/deploy.sh
#
# Mode:
#   bash deploy/aapanel/deploy.sh          # deploy/update normal
#   bash deploy/aapanel/deploy.sh --fresh  # + migrate:fresh (HAPUS data!)
#
# Yang dilakukan:
#   1. Permission storage/ & bootstrap/cache untuk user www
#   2. composer install --no-dev
#   3. php artisan migrate (+ storage:link)
#   4. Venv Python AI service
#   5. npm install + npm run build
#   6. Optimasi Laravel (config/route/view cache)
#   7. Restart semua daemon Supervisor
# ============================================================
set -euo pipefail

APP_DIR="/www/wwwroot/banaripes/bananaripes"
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
    echo "    atau set: PHP_BIN=/path/ke/php bash deploy/aapanel/deploy.sh"
    exit 1
fi
PHP_VER="$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
if [[ ! "$PHP_VER" =~ ^8\.[1-4]$ ]]; then
    echo "!!! PHP $PHP_VER tidak didukung (butuh 8.1-8.4). Install PHP 8.3 via aaPanel."
    exit 1
fi
COMPOSER_BIN="${COMPOSER_BIN:-composer}"

echo "==> Deploy BananaSense di $APP_DIR"
echo "==> PHP: $PHP_BIN (v$PHP_VER)"

# --- 1. Permission untuk user www (nginx + Supervisor) ---
echo "==> [1/7] Set permission storage/ & bootstrap/cache ..."
mkdir -p storage/logs/services storage/app/run \
         storage/framework/{cache/data,sessions,testing,views} bootstrap/cache
chown -R www:www storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache

# --- 2. Composer dependencies ---
echo "==> [2/7] composer install (no-dev) ..."
if [ ! -f .env ]; then
    echo "!!! .env TIDAK ADA — salin dari .env.example dulu:"
    echo "    cp .env.example .env && nano .env"
    exit 1
fi
"$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction

# --- 3. Migrate ---
echo "==> [3/7] php artisan migrate ..."
if [[ "${1:-}" == "--fresh" ]]; then
    echo "    !!! migrate:fresh — SEMUA DATA AKAN DIHAPUS"
    "$PHP_BIN" artisan migrate:fresh --force
else
    "$PHP_BIN" artisan migrate --force
fi
"$PHP_BIN" artisan storage:link || true

# --- 4. AI service venv ---
echo "==> [4/7] Setup Python venv AI service ..."
# Cari Python >= 3.10 (fastapi/torch modern butuh 3.10+)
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
ai-service/.venv/bin/pip install --upgrade pip -q
ai-service/.venv/bin/pip install torch==2.14.1 torchvision==0.29.1 \
    --index-url https://download.pytorch.org/whl/cpu
ai-service/.venv/bin/pip install -r ai-service/requirements.txt
chown -R www:www ai-service/.venv

# --- 5. Frontend build ---
echo "==> [5/7] Build frontend (npm) ..."
if command -v npm >/dev/null 2>&1; then
    if [ ! -d node_modules ]; then
        npm install --no-audit --no-fund
    fi
    npm run build
    chown -R www:www public/build public/storage 2>/dev/null || true
else
    echo "    npm tidak ditemukan — build via Node.js Manager aaPanel"
    echo "    (App Store -> Node.js Manager -> npm install && npm run build)"
fi

# --- 6. Optimasi Laravel ---
echo "==> [6/7] Cache config/route/view ..."
# APP_KEY wajib ada SEBELUM config:cache — cache tanpa key akan membuat
# key:generate berikutnya menempel value baru di depan value lama (bug double-run)
if ! grep -qE '^APP_KEY=base64:[A-Za-z0-9+/=]{44}$' .env; then
    echo "    APP_KEY belum ada — generate ..."
    "$PHP_BIN" artisan key:generate
fi
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache

# --- 7. Restart daemon Supervisor ---
echo "==> [7/7] Restart daemon Supervisor ..."
if command -v supervisorctl >/dev/null 2>&1; then
    supervisorctl restart bananasense-mqtt bananasense-queue \
        bananasense-reverb bananasense-telegram bananasense-ai 2>/dev/null \
        || echo "    (daemon belum terdaftar — install dulu via Supervisor Manager)"
else
    echo "    supervisorctl tidak ada — restart manual via UI Supervisor Manager"
fi

echo ""
echo "==> Deploy selesai!"
echo "    Verifikasi:"
echo "    curl http://127.0.0.1/up"
echo "    supervisorctl status"
