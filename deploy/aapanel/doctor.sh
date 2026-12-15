#!/usr/bin/env bash
# ============================================================
# BananaSense Doctor — diagnosa & perbaiki daemon Supervisor ERROR
# Jalankan di server:
#   cd /www/wwwroot/banaripes/bananaripes
#   bash deploy/aapanel/doctor.sh
#
# Mendiagnosis & memperbaiki daemon Supervisor ERROR/FATAL/BACKOFF:
#   1. Status semua daemon bananasense
#   2. Tampilkan conf supervisor yang AKTIF dipakai (bukan yang di repo)
#   3. Ambil penyebab error dari log supervisord (baris "spawnerr")
#   4. Cek binary command ada & executable
#   5. Deteksi konflik port (EADDRINUSE) & supervisord ganda
#   6. Kill proses bananasense yatim yang memegang port reverb/ai
#   7. Perbaiki permission log
#   8. Cek venv AI service
#   9. Restart daemon yang gagal saja + verifikasi port & endpoint reverb
# ============================================================
set -uo pipefail

APP_DIR="/www/wwwroot/banaripes/bananaripes"
cd "$APP_DIR" || exit 1

line() { echo ""; echo "==> $1"; }

line "[1/9] Status daemon BananaSense"
STATUS_OUT="$(supervisorctl status 2>/dev/null | grep bananasense || true)"
if [ -n "$STATUS_OUT" ]; then
    echo "$STATUS_OUT" | sed 's|^|    |'
else
    echo "    !!! Tidak ada daemon bananasense terdaftar"
fi

line "[2/9] Conf supervisor yang AKTIF dipakai"
# aaPanel menyimpan conf di profile/; instalasi manual di /etc/supervisor/conf.d
for d in /www/server/panel/plugin/supervisor/profile /etc/supervisor/conf.d /etc/supervisord.d; do
    [ -d "$d" ] || continue
    for f in "$d"/bananasense-*.conf; do
        [ -f "$f" ] || continue
        echo "    --- $f"
        grep -E '^command=|^directory=|^user=|^stdout_logfile=' "$f" | sed 's|^|        |'
    done
done

line "[3/9] Penyebab error (log supervisord)"
FOUND_SPAWNERR=0
for f in /www/server/panel/plugin/supervisor/log/supervisord.log \
         /var/log/supervisor/supervisord.log; do
    [ -f "$f" ] || continue
    if grep -q 'spawnerr' "$f" 2>/dev/null; then
        FOUND_SPAWNERR=1
        grep 'spawnerr' "$f" | tail -15 | sed 's|^|    |'
    fi
done
[ "$FOUND_SPAWNERR" = "1" ] || echo "    (tidak ada baris spawnerr — cek [4/9] binary dan [5/9] konflik port)"

line "[4/9] Cek binary command"
for b in /www/server/php/84/bin/php /www/server/php/83/bin/php \
         ai-service/.venv/bin/uvicorn ai-service/.venv/bin/python; do
    if [ -e "$b" ]; then
        if [ -x "$b" ]; then
            echo "    OK      : $b"
        else
            echo "    NO-EXEC : $b (ada tapi bukan executable!)"
        fi
    else
        echo "    MISSING : $b"
    fi
done

line "[5/9] Deteksi konflik port & instance supervisord"
echo "    Instance supervisord yang jalan:"
SUPV_COUNT="$(pgrep -f supervisord 2>/dev/null | wc -l)"
pgrep -af supervisord 2>/dev/null | sed 's|^|        |' || echo "        (tidak ditemukan)"
if [ "$SUPV_COUNT" -gt 1 ]; then
    echo "        !!! ADA $SUPV_COUNT INSTANCE SUPERVISORD — kemungkinan besar ini akar masalah:"
    echo "            aaPanel (profile/) dan system (/etc/supervisor/conf.d/) sama-sama"
    echo "            menjalankan daemon bananasense → rebutan port 8081/8100."
    echo "            Fix: hapus SALAH SATU set config, mis. pindahkan profile ke backup:"
    echo "            mkdir -p /root/backup-supervisor"
    echo "            mv /www/server/panel/plugin/supervisor/profile/bananasense-*.conf /root/backup-supervisor/"
    echo "            lalu restart supervisord aaPanel dari UI-nya."
fi
echo ""
echo "    Pemegang port 8080 / 8081 / 8100:"
ss -tlnp 2>/dev/null | grep -E ':(8080|8081|8100) ' | sed 's|^|        |' \
    || echo "        (semua port bebas)"
echo ""
echo "    Semua proses 'artisan' + folder projectnya (cek duplikat):"
ART_PIDS="$(pgrep -f 'artisan ' 2>/dev/null || true)"
if [ -n "$ART_PIDS" ]; then
    for pid in $ART_PIDS; do
        CWD="$(readlink "/proc/${pid}/cwd" 2>/dev/null || echo '?')"
        ARGS="$(ps -p "$pid" -o args= 2>/dev/null || true)"
        echo "        PID $pid | $CWD | $ARGS"
    done
else
    echo "        (tidak ada proses artisan jalan)"
fi

line "[6/9] Kill proses bananasense yatim pemegang port (reverb 8081 / ai 8100)"
for port in 8081 8100; do
    PIDS="$(ss -tlnp 2>/dev/null | grep -E ":${port} " | grep -oP 'pid=\K[0-9]+' | sort -u || true)"
    if [ -z "$PIDS" ]; then
        echo "    Port $port : bebas"
        continue
    fi
    for pid in $PIDS; do
        ARGS="$(ps -p "$pid" -o args= 2>/dev/null || true)"
        CWD="$(readlink "/proc/${pid}/cwd" 2>/dev/null || echo '')"
        if [ -z "$ARGS" ] && [ -z "$CWD" ]; then
            echo "    Port $port : PID $pid sudah mati"
        elif echo "$ARGS $CWD" | grep -q '/www/wwwroot/banaripes/'; then
            echo "    Port $port : PID $pid = proses bananasense yatim → kill"
            kill "$pid" 2>/dev/null || true
        else
            echo "    Port $port : PID $pid BUKAN proses bananasense — TIDAK di-kill:"
            echo "        $ARGS ($CWD)"
        fi
    done
done
sleep 3
# Masih nempel setelah SIGTERM? SIGKILL (hanya proses bananasense)
for port in 8081 8100; do
    PIDS="$(ss -tlnp 2>/dev/null | grep -E ":${port} " | grep -oP 'pid=\K[0-9]+' | sort -u || true)"
    for pid in $PIDS; do
        ARGS="$(ps -p "$pid" -o args= 2>/dev/null || true)"
        CWD="$(readlink "/proc/${pid}/cwd" 2>/dev/null || echo '')"
        if echo "$ARGS $CWD" | grep -q '/www/wwwroot/banaripes/'; then
            kill -9 "$pid" 2>/dev/null || true
            echo "    Port $port : PID $pid → SIGKILL"
        fi
    done
done

line "[7/9] Permission log services (fix otomatis)"
ls -la storage/logs/services/ 2>/dev/null | sed 's|^|    |'
chown -R www:www storage/logs/services 2>/dev/null || true
echo "    → sudah chown www:www storage/logs/services"

line "[8/9] Venv AI service"
if [ -x ai-service/.venv/bin/uvicorn ]; then
    echo "    OK : ai-service/.venv ada"
else
    echo "    !!! ai-service/.venv TIDAK ADA — daemon ai akan selalu spawn error."
    echo "        Jalankan setup lengkap (venv + torch CPU ~200MB):"
    echo "        bash deploy/aapanel/setup.sh"
fi

line "[9/9] Restart daemon yang gagal saja (yang RUNNING tidak disentuh)"
for svc in bananasense-mqtt bananasense-queue bananasense-reverb \
           bananasense-telegram bananasense-ai; do
    STATE="$(supervisorctl status "$svc" 2>/dev/null | awk '{print $2}')"
    if [ "$STATE" = "RUNNING" ]; then
        echo "    $svc : sudah RUNNING — skip"
        continue
    fi
    supervisorctl stop "$svc" >/dev/null 2>&1 || true
    supervisorctl clear "$svc" >/dev/null 2>&1 || true
    supervisorctl start "$svc" 2>&1 | sed 's|^|    |' || true
done
echo "    (tunggu 10 detik — daemon ai butuh waktu load torch)"
sleep 10
echo ""
supervisorctl status 2>/dev/null | grep bananasense | sed 's|^|    |'
echo ""
echo "    Port setelah restart (8081 reverb / 8100 ai harus LISTEN):"
ss -tln 2>/dev/null | grep -E ':(8081|8100) ' | sed 's|^|        |' \
    || echo "        !!! 8081/8100 belum LISTEN"

# Log terakhir untuk daemon yang masih gagal
for svc in reverb ai mqtt queue telegram; do
    STATE="$(supervisorctl status "bananasense-$svc" 2>/dev/null | awk '{print $2}')"
    if [ -n "$STATE" ] && [ "$STATE" != "RUNNING" ]; then
        echo ""
        echo "!!! bananasense-$svc = $STATE — 20 baris log terakhir:"
        tail -20 "storage/logs/services/$svc.log" 2>/dev/null | sed 's|^|    |' \
            || echo "    (log kosong / belum dibuat)"
    fi
done

# Verifikasi endpoint reverb (lokal + via nginx)
if command -v curl >/dev/null 2>&1; then
    KEY_NOW="$(grep -E '^REVERB_APP_KEY=' .env | head -1 | cut -d= -f2- | tr -d '"' || true)"
    if [ -n "$KEY_NOW" ]; then
        CODE="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8081/app/${KEY_NOW}" || echo 000)"
        echo ""
        echo "==> Reverb lokal (8081) : HTTP $CODE — 426/400/401 = hidup & key cocok"
        CODE_EXT="$(curl -s -o /dev/null -w '%{http_code}' "https://database.nhmedia.pro/app/${KEY_NOW}" || echo 000)"
        echo "==> Reverb via nginx    : HTTP $CODE_EXT — 426/400/401 = WebSocket siap"
    fi
fi

echo ""
echo "==> Selesai. Kalau masih ERROR, kirim output lengkap script ini."
