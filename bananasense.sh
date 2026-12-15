#!/usr/bin/env bash
# ============================================================
# BananaSense - Service Manager untuk VPS Ubuntu
# Menjalankan semua service di background dengan nohup + PID file.
#
# Pemakaian:
#   ./bananasense.sh start    # jalankan semua service
#   ./bananasense.sh stop     # hentikan semua service
#   ./bananasense.sh restart  # restart semua
#   ./bananasense.sh status   # cek status tiap service
#   ./bananasense.sh logs <nama>  # lihat log (web|queue|mqtt|reverb|ai)
#
# Service yang dijalankan:
#   web     : Laravel (php artisan serve)          -> :8000
#   queue   : queue worker (notifikasi Telegram)   -> background
#   mqtt    : MQTT listener (telemetry ESP32)      -> background
#   reverb  : WebSocket realtime (Reverb)          -> :8080
#   ai      : FastAPI YOLO (uvicorn)               -> :8100
#   telegram: bot Telegram dua arah (getUpdates)   -> background
#
# Prasyarat (install sekali di VPS):
#   sudo apt update
#   sudo apt install -y php php-cli php-pgsql php-mbstring php-xml php-curl php-zip python3 python3-venv python3-pip nodejs npm
#   composer install, npm install, npm run build, php artisan migrate
# ============================================================
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
RUN_DIR="$APP_DIR/storage/app/run"
LOG_DIR="$APP_DIR/storage/logs/services"
mkdir -p "$RUN_DIR" "$LOG_DIR"

# Bind ke 0.0.0.0 agar bisa diakses dari luar VPS.
# Ganti ke 127.0.0.1 kalau kamu pakai reverse proxy (nginx) di depannya.
BIND_HOST="${BIND_HOST:-0.0.0.0}"
WEB_PORT="${WEB_PORT:-8000}"
REVERB_PORT="${REVERB_PORT:-8080}"
AI_PORT="${AI_PORT:-8100}"

services=(web queue mqtt reverb ai telegram)

is_running() {
    local pidfile="$RUN_DIR/$1.pid"
    [[ -f "$pidfile" ]] || return 1
    local pid
    pid="$(cat "$pidfile")"
    [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null
}

start_service() {
    local name="$1"
    if is_running "$name"; then
        echo "[skip] $name sudah berjalan (pid $(cat "$RUN_DIR/$name.pid"))"
        return
    fi
    echo "[start] $name ..."
    case "$name" in
        web)
            cd "$APP_DIR"
            nohup php artisan serve --host="$BIND_HOST" --port="$WEB_PORT" \
                > "$LOG_DIR/web.log" 2>&1 &
            ;;
        queue)
            cd "$APP_DIR"
            nohup php artisan queue:work --sleep=1 --tries=3 \
                > "$LOG_DIR/queue.log" 2>&1 &
            ;;
        mqtt)
            cd "$APP_DIR"
            nohup php artisan mqtt:listen \
                > "$LOG_DIR/mqtt.log" 2>&1 &
            ;;
        reverb)
            cd "$APP_DIR"
            nohup php artisan reverb:start --host="$BIND_HOST" --port="$REVERB_PORT" \
                > "$LOG_DIR/reverb.log" 2>&1 &
            ;;
        ai)
            cd "$APP_DIR/ai-service"
            # Buat venv + install dependencies pada kali pertama
            if [[ ! -x ".venv/bin/python" ]]; then
                echo "[setup] menyiapkan Python venv untuk AI service ..."
                python3 -m venv .venv
                .venv/bin/pip install --upgrade pip
            fi
            if ! .venv/bin/python -c "import fastapi, uvicorn, ultralytics, torch, PIL, pydantic_settings, multipart" >/dev/null 2>&1; then
                echo "[setup] menginstall dependensi AI (sekali saja, butuh beberapa menit) ..."
                .venv/bin/pip install -r requirements.txt
            fi
            nohup .venv/bin/python -m uvicorn app.main:app --host "$BIND_HOST" --port "$AI_PORT" \
                > "$LOG_DIR/ai.log" 2>&1 &       ;;
        telegram)
            cd "$APP_DIR"
            nohup php artisan telegram:poll \
                > "$LOG_DIR/telegram.log" 2>&1 &      ;;
    esac
    echo $! > "$RUN_DIR/$name.pid"
    echo "[ok] $name berjalan (pid $(cat "$RUN_DIR/$name.pid"))"
}

stop_service() {
    local name="$1"
    if ! is_running "$name"; then
        echo "[skip] $name tidak berjalan"
        rm -f "$RUN_DIR/$name.pid"
        return
    fi
    local pid
    pid="$(cat "$RUN_DIR/$name.pid")"
    echo "[stop] $name (pid $pid)"
    kill "$pid" 2>/dev/null || true
    # Tunggu proses benar-benar mati (maks 10 detik)
    for _ in $(seq 1 20); do
        kill -0 "$pid" 2>/dev/null || break
        sleep 0.5
    done
    if kill -0 "$pid" 2>/dev/null; then
        echo "[warn] $name tidak mau mati, mengirim SIGKILL"
        kill -9 "$pid" 2>/dev/null || true
    fi
    rm -f "$RUN_DIR/$name.pid"
}

status_service() {
    if is_running "$1"; then
        echo "[running] $1 (pid $(cat "$RUN_DIR/$1.pid"))"
    else
        echo "[stopped] $1"
    fi
}

case "${1:-}" in
    start)
        for s in "${services[@]}"; do start_service "$s"; done
        echo ""
        echo "Semua service BananaSense:"
        echo "  Web      http://$(hostname -I 2>/dev/null | awk '{print $1}' || echo '$BIND_HOST'):$WEB_PORT"
        echo "  Reverb   ws://$BIND_HOST:$REVERB_PORT"
        echo "  AI       http://$BIND_HOST:$AI_PORT/health"
        echo ""
        echo "Log     : $LOG_DIR/<nama>.log"
        echo "Status  : ./bananasense.sh status"
        ;;
    stop)
        # Stop dengan urutan terbalik
        for ((i=${#services[@]}-1; i>=0; i--)); do stop_service "${services[$i]}"; done
        echo "Semua service berhenti."
        ;;
    restart)
        for ((i=${#services[@]}-1; i>=0; i--)); do stop_service "${services[$i]}"; done
        sleep 1
        for s in "${services[@]}"; do start_service "$s"; done
        ;;
    status)
        for s in "${services[@]}"; do status_service "$s"; done
        ;;
    logs)
        name="${2:-}"
        if [[ -z "$name" || ! -f "$LOG_DIR/$name.log" ]]; then
            echo "Pemakaian: ./bananasense.sh logs <web|queue|mqtt|reverb|ai|telegram>"
            exit 1
        fi
        tail -f "$LOG_DIR/$name.log"
        ;;
    *)
        echo "BananaSense service manager"
        echo ""
        echo "Pemakaian: ./bananasense.sh {start|stop|restart|status|logs <nama>}"
        echo ""
        echo "Service: ${services[*]}"
        echo "Log    : $LOG_DIR/"
        exit 1
        ;;
esac
