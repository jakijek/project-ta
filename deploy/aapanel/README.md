# Deployment BananaSense di aaPanel (Ubuntu)

Panduan lengkap menjalankan BananaSense di server Ubuntu dengan **aaPanel** — semua background service (MQTT listener, queue worker, Reverb WebSocket, Telegram bot, AI service) dikelola lewat plugin **Supervisor Manager** aaPanel, dan web lewat **nginx + PHP-FPM** bawaan aaPanel.

> Untuk deployment manual tanpa aaPanel (apt + nohup), lihat [../../DEPLOYMENT.md](../../DEPLOYMENT.md).

---

## Daftar File

| File | Fungsi |
|---|---|
| [supervisor/bananasense-mqtt.conf](supervisor/bananasense-mqtt.conf) | Daemon MQTT listener (`mqtt:listen`) |
| [supervisor/bananasense-queue.conf](supervisor/bananasense-queue.conf) | Daemon queue worker (notifikasi Telegram) |
| [supervisor/bananasense-reverb.conf](supervisor/bananasense-reverb.conf) | Daemon WebSocket Reverb (port 8081) |
| [supervisor/bananasense-telegram.conf](supervisor/bananasense-telegram.conf) | Daemon bot Telegram (`telegram:poll`) |
| [supervisor/bananasense-ai.conf](supervisor/bananasense-ai.conf) | Daemon FastAPI YOLO (port 8100) |
| [nginx/bananasense.conf](nginx/bananasense.conf) | Vhost nginx: Laravel + proxy WebSocket `/app/` |
| [setup.sh](setup.sh) | Setup sekali-jalan (permission, migrate, venv, build) |
| [deploy.sh](deploy.sh) | Deploy/update Laravel + restart daemon Supervisor |

**Path konvensi aaPanel yang dipakai semua file:**
- Project: `/www/wwwroot/banaripes/bananaripes`
- PHP 8.3 CLI: `/www/server/php/84/bin/php`
- PHP-FPM socket: `/tmp/php-cgi-83.sock`
- Run user Supervisor: `www`

Jika path Anda berbeda (mis. PHP 8.2 → `/www/server/php/82/bin/php`), sesuaikan di file config sebelum install.

---

## 1. Install aaPanel + Stack

```bash
# Install aaPanel (pilih versi Ubuntu)
curl -sSO https://raw.githubusercontent.com/aapanel/installation-script/main/aapanel_install.sh
bash aapanel_install.sh
```

Setelah login panel, install lewat **App Store**:

1. **Nginx** (versi terbaru)
2. **PHP 8.3** — lalu buka Settings → Install Extensions, aktifkan:
   - `pdo_pgsql`, `pgsql` (database)
   - `pcntl` (**wajib** — `mqtt:listen` butuh ini untuk graceful stop; cek: `/www/server/php/84/bin/php -m | grep pcntl`)
   - `mbstring`, `openssl`, `curl`, `xml`, `zip`, `gd`, `bcmath`, `fileinfo`
   - Nonaktifkan/disable fungsi `proc_open`, `putenv`, `pcntl_signal`, `pcntl_signal_dispatch` dari **disable_functions** PHP CLI (Settings → Disable Functions). Laravel Reverb & Composer butuh ini.
3. **PostgreSQL Manager** (App Store) — install PostgreSQL 15/16
4. **Supervisor Manager** (App Store) — ini pengelola daemon kita
5. **Node.js Manager** (App Store) — untuk `npm run build` (Node 20+)
6. **Python 3.10+** — AI service butuh (fastapi 0.143 & torch 2.14). Ubuntu 20.04 default Python 3.8 (tidak cukup). Install via:
   ```bash
   apt install -y software-properties-common
   add-apt-repository ppa:deadsnakes/ppa -y
   apt update && apt install -y python3.11 python3.11-venv
   ```
   Atau via aaPanel **Python Project Manager** (App Store). Script setup/deploy auto-detect `python3.12` → `python3.11` → `python3.10` → `python3`.

> **Catatan pcntl:** extension `pcntl` hanya tersedia untuk PHP CLI. aaPanel biasanya sudah menyertakannya di CLI; kalau tidak ada, `mqtt:listen` tetap jalan tapi stop/restart Supervisor jadi kurang graceful (proses di-kill paksa setelah `stopwaitsecs`).

---

## 2. Buat Database PostgreSQL

Via **PostgreSQL Manager** di aaPanel:

1. Add Database — nama: `bananasense`, user: `bananasense`, password: (generate kuat)
2. Catat kredensial untuk `.env` nanti.

Atau via terminal:
```bash
sudo -u postgres psql
CREATE DATABASE bananasense;
CREATE USER bananasense WITH PASSWORD 'passwordkuat';
GRANT ALL PRIVILEGES ON DATABASE bananasense TO bananasense;
\q
```

---

## 3. Upload Project

Upload semua isi project ke `/www/wwwroot/banaripes/bananaripes` (via File Manager aaPanel, git clone, atau rsync dari lokal):

```bash
# Opsi git (jika sudah di-push)
cd /www/wwwroot
git clone <repo-url> bananasense

# Opsi rsync dari komputer lokal (Windows: pakai WSL/scp)
rsync -avz --exclude node_modules --exclude vendor --exclude ai-service/.venv \
    ./bananaripes/ user@server:/www/wwwroot/banaripes/bananaripes/
```

**Jangan lupa upload juga:**
- `ai-service/models/weights.pt` (5 MB, biasanya di-gitignore)
- Buat `.env` dan `ai-service/.env` di server (lihat langkah 4)

---

## 4. Konfigurasi `.env` Produksi

Buat `/www/wwwroot/banaripes/bananaripes/.env` (salin dari `.env.example` lalu sesuaikan):

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://domain-anda.com

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=bananasense
DB_USERNAME=bananasense
DB_PASSWORD=<password-db>

# MQTT HiveMQ Cloud (broker eksternal, tidak di-host di server ini)
MQTT_HOST=9b7d755e8d024ad08d0c39177e53c908.s1.eu.hivemq.cloud
MQTT_PORT=8883
MQTT_USERNAME=bananasense
MQTT_PASSWORD=babanana321
MQTT_CLIENT_ID=bananasense-server-aapanel   # WAJIB unik per server!

# Reverb — client connect via nginx (wss://domain:443/app/{key})
REVERB_APP_ID=945642
REVERB_APP_KEY=vuvtsnbxicublvppn7xc
REVERB_APP_SECRET=mpcif6afbwbaevwwcv2k
REVERB_HOST=domain-anda.com
REVERB_PORT=443
REVERB_SCHEME=https

# AI service lokal
AI_SERVICE_URL=http://127.0.0.1:8100
AI_SERVICE_TOKEN=<token-kuat>

# Telegram
TELEGRAM_BOT_TOKEN=<token-bot>

QUEUE_CONNECTION=database
```

Buat `/www/wwwroot/banaripes/bananaripes/ai-service/.env`:

```env
MODEL_PATH=./models/weights.pt
INFERENCE_DEVICE=cpu
INFERENCE_CONFIDENCE=0.45
MAX_UPLOAD_MB=10
INTERNAL_API_TOKEN=<token-kuat>   # samakan dengan AI_SERVICE_TOKEN di .env Laravel
HOST=127.0.0.1
PORT=8100
```

> **Penting:** `REVERB_HOST/PORT/SCHEME` di atas adalah nilai yang **dibaca frontend saat build** (`VITE_REVERB_*`). Setelah mengubah, jalankan ulang `npm run build`.

---

## 5. Jalankan setup.sh

```bash
cd /www/wwwroot/banaripes/bananaripes
bash deploy/aapanel/setup.sh
```

Script ini otomatis: set permission `www`, `composer install`, `migrate`, `storage:link`, buat venv AI, `npm run build`. Jika `npm` tidak ada, build via **Node.js Manager** aaPanel.

---

## 6. Buat Website (nginx vhost)

1. aaPanel → **Website → Add Site**
   - Domain: `domain-anda.com` (atau IP server)
   - PHP Version: **PHP-8.3**
   - Database: None (sudah dibuat manual)
2. Hapus isi default site, lalu upload project ke `/www/wwwroot/banaripes/bananaripes` (atau rename site root).
3. **Website → Settings → Config File** → paste isi [nginx/bananasense.conf](nginx/bananasense.conf) (ganti `bananasense.local` → domain Anda).
4. Cek nama socket PHP-FPM: **Software → PHP 8.3 → Config** — sesuaikan `fastcgi_pass unix:/tmp/php-cgi-83.sock;` jika berbeda.
5. **SSL**: Website → Settings → SSL → Let's Encrypt (isi email, validasi domain) → aktifkan Force HTTPS. Uncomment baris `listen 443` di config setelah cert terpasang.

---

## 7. Install 5 Daemon Supervisor

Buka **App Store → Supervisor Manager → Settings** (atau tombol daftar daemon):

Untuk setiap service, klik **Add Daemon** dan isi:

| Name | Run User | Num Procs | Command | Dir |
|---|---|---|---|---|
| `bananasense-mqtt` | www | 1 | `/www/server/php/84/bin/php artisan mqtt:listen` | `/www/wwwroot/banaripes/bananaripes` |
| `bananasense-queue` | www | 1 | `/www/server/php/84/bin/php artisan queue:work --sleep=1 --tries=3 --max-time=3600` | `/www/wwwroot/banaripes/bananaripes` |
| `bananasense-reverb` | www | 1 | `/www/server/php/84/bin/php artisan reverb:start --host=127.0.0.1 --port=8081` | `/www/wwwroot/banaripes/bananaripes` |
| `bananasense-telegram` | www | 1 | `/www/server/php/84/bin/php artisan telegram:poll` | `/www/wwwroot/banaripes/bananaripes` |
| `bananasense-ai` | www | 1 | `/www/wwwroot/banaripes/bananaripes/ai-service/.venv/bin/uvicorn app.main:app --host 127.0.0.1 --port 8100` | `/www/wwwroot/banaripes/bananaripes/ai-service` |

**Alternatif lebih cepat (terminal):** copy semua file `.conf` ke profile Supervisor lalu reload:

```bash
cp /www/wwwroot/banaripes/bananaripes/deploy/aapanel/supervisor/*.conf \
   /etc/supervisor/conf.d/
# Reload via UI Supervisor Manager, atau:
supervisorctl reread
supervisorctl update
supervisorctl status
```

> **Catatan:** jika `reread` mengatakan "No config updates", supervisord Anda tidak
> membaca folder itu. Cek dengan `ps -ef | grep [s]upervisord` (lihat argumen `-c`)
> lalu `grep -A2 '^\[include\]' <file-conf-supervisord>` untuk menemukan folder
> include yang benar, dan copy file `.conf` ke sana.

Semua daemon: `autostart=true` (jalan otomatis saat boot), `autorestart=true` (auto-restart saat crash), log di `storage/logs/services/*.log` dengan rotasi 20MB×3.

---

## 8. Verifikasi

```bash
# 1. Web Laravel hidup
curl -s http://127.0.0.1/up        # -> "up"

# 2. Semua daemon jalan
supervisorctl status               # 5 baris RUNNING

# 3. AI service
curl -s http://127.0.0.1:8100/health

# 4. Reverb WebSocket (harus 101/upgrade, bukan 404)
curl -s -i -N -H "Connection: Upgrade" -H "Upgrade: websocket" \
     -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" \
     http://127.0.0.1:8081/app/vuvtsnbxicublvppn7xc | head -3

# 5. MQTT listener terhubung ke HiveMQ (cek log)
tail -f /www/wwwroot/banaripes/bananaripes/storage/logs/services/mqtt.log

# 6. Dari browser: buka https://domain-anda.com — dashboard realtime harus update
```

---

## 9. Update Aplikasi

```bash
cd /www/wwwroot/banaripes/bananaripes
git pull                            # atau upload ulang file
bash deploy/aapanel/deploy.sh      # permission + migrate + rebuild + restart daemon
```

---

## 10. Troubleshooting

| Gejala | Penyebab umum | Solusi |
|---|---|---|
| Daemon `FATAL` di Supervisor | `pcntl` tidak aktif di PHP CLI, atau path PHP salah | Cek `/www/server/php/84/bin/php -m \| grep pcntl`; cek disable_functions |
| `mqtt:listen` langsung exit | `MQTT_CLIENT_ID` bentrok dengan device/lokal | Ganti jadi unik, mis. `bananasense-server-aapanel` |
| Dashboard tidak realtime | `VITE_REVERB_*` tidak sesuai domain, atau belum `npm run build` | Set `REVERB_HOST/PORT/SCHEME` lalu rebuild |
| WebSocket gagal connect | nginx `/app/` proxy salah | Cek config: `proxy_set_header Upgrade/Connection` |
| Upload foto ESP32 gagal 413 | `client_max_body_size` kecil | Pastikan `12m` di vhost |
| AI daemon FATAL | venv belum dibuat | Jalankan `bash deploy/aapanel/setup.sh` |
| `pip` error `No matching distribution found for fastapi` | Python < 3.10 | Install Python 3.11 (lihat bagian 1), lalu re-run setup/deploy |
| `pip` download torch ratusan MB / dep `nvidia-*` | wheel CUDA terpasang di server CPU-only | Script sudah pakai `--index-url https://download.pytorch.org/whl/cpu`; hapus venv lama: `rm -rf ai-service/.venv` lalu re-run |
| `permission denied` storage | owner bukan `www` | `chown -R www:www storage bootstrap/cache` |
| Telegram bot diam | token salah / daemon mati | `supervisorctl status`, cek `storage/logs/services/telegram.log` |
