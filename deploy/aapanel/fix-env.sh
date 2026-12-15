#!/usr/bin/env bash
# ============================================================
# BananaSense — Perbaiki .env produksi + rebuild + restart
# Jalankan di server (aaPanel):
#   cd /www/wwwroot/banaripes/bananaripes
#   bash deploy/aapanel/fix-env.sh
#
# Yang diperbaiki (idempotent — aman dijalankan berulang):
#   1. APP_URL            → https://database.nhmedia.pro
#   2. MQTT_CLIENT_ID     → unik untuk server (hindari bentrok lokal)
#   3. REVERB_HOST/SCHEME/PORT → wss://database.nhmedia.pro:443
#   4. REVERB_APP_KEY/SECRET   → generate acak jika masih default lokal
#   5. npm run build      (VITE_ vars di-bake saat build, bukan runtime!)
#   6. config:clear + config:cache
#   7. Restart semua daemon Supervisor
# ============================================================
set -euo pipefail

APP_DIR="/www/wwwroot/banaripes/bananaripes"
APP_URL_VAL="https://database.nhmedia.pro"
MQTT_CLIENT_ID_VAL="bananasense-laravel-prod"
REVERB_HOST_VAL="database.nhmedia.pro"

cd "$APP_DIR"

if [ ! -f .env ]; then
    echo "!!! .env tidak ditemukan di $APP_DIR"
    exit 1
fi

# --- Auto-detect PHP aaPanel (84 -> 83 -> 82 -> 81) atau pakai PHP_BIN env ---
if [ -z "${PHP_BIN:-}" ]; then
    for v in 84 83 82 81 80; do
        if [ -x "/www/server/php/$v/bin/php" ]; then
            PHP_BIN="/www/server/php/$v/bin/php"
            break
        fi
    done
fi
if [ -z "${PHP_BIN:-}" ] || [ ! -x "$PHP_BIN" ]; then
    PHP_BIN="$(command -v php || true)"
fi
if [ -z "$PHP_BIN" ]; then
    echo "!!! PHP tidak ditemukan. Install PHP 8.3 via aaPanel atau set PHP_BIN=/path/ke/php"
    exit 1
fi

# --- Helper: baca nilai key dari .env (tanpa quote) ---
get_env() {
    grep -E "^${1}=" .env | head -1 | cut -d= -f2- | tr -d '"' || true
}

# --- Helper: set/update key di .env ---
set_env() {
    local key="$1" val="$2"
    if grep -qE "^${key}=" .env; then
        sed -i "s|^${key}=.*|${key}=${val}|" .env
    else
        echo "${key}=${val}" >> .env
    fi
}

echo "==> [1/6] Backup .env ..."
BAK=".env.bak.$(date +%Y%m%d-%H%M%S)"
cp .env "$BAK"
echo "    Backup: $BAK (hapus manual kalau sudah aman)"

echo "==> [2/6] Perbaiki nilai .env ..."
set_env APP_URL "$APP_URL_VAL"
set_env MQTT_CLIENT_ID "$MQTT_CLIENT_ID_VAL"
set_env REVERB_HOST "$REVERB_HOST_VAL"
set_env REVERB_SCHEME "https"
set_env REVERB_PORT "443"

# Reverb key: regenerate jika kosong, masih default 'local-key',
# ATAU tidak URL-safe (mengandung / + = dsb. — key muncul di path /app/{key})
CUR_KEY="$(get_env REVERB_APP_KEY)"
if [ -z "$CUR_KEY" ] || [ "$CUR_KEY" = "local-key" ] \
   || ! echo "$CUR_KEY" | grep -qE '^[A-Za-z0-9_-]+$'; then
    set_env REVERB_APP_KEY "prod-$("$PHP_BIN" -r 'echo bin2hex(random_bytes(12));')"
    echo "    REVERB_APP_KEY  → di-generate baru (sebelumnya: '${CUR_KEY:-<kosong>}' — tidak URL-safe)"
fi

# Reverb secret: regenerate jika kosong atau masih default
CUR_SECRET="$(get_env REVERB_APP_SECRET)"
if [ -z "$CUR_SECRET" ] || [ "$CUR_SECRET" = "local-secret" ]; then
    set_env REVERB_APP_SECRET "$("$PHP_BIN" -r 'echo bin2hex(random_bytes(24));')"
    echo "    REVERB_APP_SECRET → di-generate baru (sebelumnya default lokal)"
fi

CUR_ID="$(get_env REVERB_APP_ID)"
if [ -z "$CUR_ID" ] || [ "$CUR_ID" = "local" ]; then
    set_env REVERB_APP_ID "bananasense-prod"
fi

# sed -i bisa mengubah owner file ke root — kembalikan ke www
chown www:www .env 2>/dev/null || true

echo "==> [3/6] Build frontend (VITE_ vars di-bake saat build) ..."
if ! command -v npm >/dev/null 2>&1; then
    echo "!!! npm tidak ditemukan — build manual via Node.js Manager aaPanel,"
    echo "    lalu jalankan langkah 4-6 secara manual:"
    echo "    $PHP_BIN artisan config:clear && $PHP_BIN artisan config:cache"
    echo "    supervisorctl restart bananasense-mqtt bananasense-queue bananasense-reverb"
    exit 1
fi
if [ ! -d node_modules ]; then
    npm install --no-audit --no-fund
fi
npm run build
chown -R www:www public/build 2>/dev/null || true

echo "==> [4/6] Cache config Laravel ..."
"$PHP_BIN" artisan config:clear
"$PHP_BIN" artisan config:cache

echo "==> [5/6] Restart daemon Supervisor (satu-per-satu, tidak menyentuh project lain) ..."
if command -v supervisorctl >/dev/null 2>&1; then
    for svc in bananasense-mqtt bananasense-queue bananasense-reverb \
               bananasense-telegram bananasense-ai; do
        supervisorctl stop "$svc" >/dev/null 2>&1 || true
        supervisorctl clear "$svc" >/dev/null 2>&1 || true
        supervisorctl start "$svc" 2>&1 | sed 's|^|    |' || true
    done
    supervisorctl status 2>/dev/null | grep bananasense | sed 's|^|    |' || true
else
    echo "    supervisorctl tidak ada — restart manual via UI Supervisor Manager"
fi

echo "==> [6/6] Ringkasan nilai akhir ..."
grep -E '^(APP_URL|MQTT_CLIENT_ID|REVERB_HOST|REVERB_PORT|REVERB_SCHEME|REVERB_APP_KEY)=' .env \
    | sed 's|^|    |'

echo ""
echo "==> Verifikasi WebSocket ..."
# Cek daemon reverb jalan
if command -v supervisorctl >/dev/null 2>&1; then
    REV_STATE="$(supervisorctl status bananasense-reverb 2>/dev/null | awk '{print $2}')"
    echo "    Daemon reverb : ${REV_STATE:-TIDAK TERDAFTAR}"
    if [ "$REV_STATE" != "RUNNING" ]; then
        echo "    !!! bananasense-reverb tidak RUNNING — cek log:"
        echo "        tail -50 storage/logs/services/reverb.log"
    fi
fi
# Cek port reverb lokal (sesuai conf supervisor: 8081)
if command -v curl >/dev/null 2>&1; then
    KEY_NOW="$(get_env REVERB_APP_KEY)"
    HTTP_CODE="$(curl -s -o /dev/null -w '%{http_code}' \
        "http://127.0.0.1:8081/app/${KEY_NOW}" || echo "000")"
    echo "    Reverb /app/   : HTTP $HTTP_CODE (harus 426/400/401 — bukan 404/000)"
    if [ "$HTTP_CODE" = "404" ]; then
        echo "    !!! Key tidak cocok dengan yang dipakai Reverb — restart daemon reverb"
    fi
    if [ "$HTTP_CODE" = "000" ]; then
        echo "    !!! Reverb tidak jalan di port 8081 — cek supervisor & conf"
    fi
    # Cek nginx proxy /app/ dari luar
    EXT_CODE="$(curl -s -o /dev/null -w '%{http_code}' \
        "https://${REVERB_HOST_VAL}/app/${KEY_NOW}" || echo "000")"
    echo "    Via nginx HTTPS: HTTP $EXT_CODE (harus 426/400/401 — bukan 404/502)"
    if [ "$EXT_CODE" = "404" ]; then
        echo "    !!! Nginx belum proxy /app/ → tambahkan location block:"
        echo "        location /app/ {"
        echo "            proxy_pass http://127.0.0.1:8081;"
        echo "            proxy_http_version 1.1;"
        echo "            proxy_set_header Upgrade \$http_upgrade;"
        echo "            proxy_set_header Connection \"upgrade\";"
        echo "            proxy_read_timeout 86400;"
        echo "        }"
        echo "        di vhost aaPanel: /www/server/panel/vhost/nginx/${REVERB_HOST_VAL}.conf"
    fi
    if [ "$EXT_CODE" = "502" ]; then
        echo "    !!! Nginx proxy ada tapi Reverb mati / port salah"
    fi
fi

echo ""
echo "==> Selesai! Verifikasi manual:"
echo "    1. Hard refresh dashboard: https://database.nhmedia.pro/dashboard (Ctrl+Shift+R)"
echo "       → console browser tidak lagi error WebSocket"
echo "    2. supervisorctl status → semua daemon RUNNING"
echo "    3. Device online setelah UUID 36 karakter diisi via portal device (/param)"
