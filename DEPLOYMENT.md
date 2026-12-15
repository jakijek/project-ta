# BananaSense — Dokumen Brief Deployment (VPS Ubuntu)

**Versi:** 1.0 · **Target:** VPS Ubuntu 22.04/24.04 LTS · **Stack:** Laravel 12 + PostgreSQL + FastAPI (YOLO) + Reverb WebSocket + MQTT (HiveMQ Cloud)

---

## 1. Ringkasan Arsitektur

```
ESP32 Dev Module ──MQTT──► HiveMQ Cloud ──► Laravel (mqtt:listen)
ESP32-CAM ────────MQTT────────────────────► Laravel (perintah capture)
                                │
                     Laravel (web :8000)
                     ├─ PostgreSQL (data)
                     ├─ Reverb WebSocket (:8080) ─► dashboard realtime
                     ├─ Queue worker ─► Telegram notifikasi (hasil deteksi + alert threshold)
                     ├─ telegram:poll ─► bot dua arah (/status /capture /latest)
                     └─ FastAPI AI (:8100) ─► YOLO klasifikasi gambar
```

| Service | Fungsi | Port |
|---|---|---|
| `web` | Laravel — web UI + REST API | 8000 |
| `reverb` | WebSocket — realtime dashboard/telemetry | 8080 |
| `ai` | FastAPI + YOLO — klasifikasi kematangan pisang | 8100 |
| `queue` | Worker — notifikasi Telegram, event async | — |
| `mqtt` | Listener — telemetry & capture ESP32 | — (outbound ke HiveMQ) |
| `telegram` | Bot Telegram dua arah (polling getUpdates) | — (outbound ke Telegram) |

Semua service dikelola dengan satu skrip: **`bananasense.sh`** (nohup + PID file, tanpa root).

---

## 2. Spesifikasi Minimum VPS

| Komponen | Minimum | Rekomendasi |
|---|---|---|
| CPU | 1 vCPU | 2 vCPU |
| RAM | 2 GB | 4 GB (YOLO CPU inference) |
| Disk | 10 GB | 20 GB SSD |
| OS | Ubuntu 22.04 LTS | Ubuntu 24.04 LTS |

> Inference YOLO berjalan di CPU (`INFERENCE_DEVICE=cpu`). RAM 2 GB cukup untuk model kecil; 4 GB lebih aman bila traffic deteksi sering.

---

## 3. Prasyarat — Instalasi Paket (sekali saja)

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y php php-cli php-pgsql php-mbstring php-xml php-curl php-zip \
    python3 python3-venv python3-pip nodejs npm postgresql git unzip curl
```

PHP extension yang wajib tersedia (cek: `php -m`): `pdo_pgsql`, `mbstring`, `openssl`, `pcntl`, `gd` (opsional).

Composer:
```bash
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

---

## 4. Persiapan Database (PostgreSQL)

```bash
sudo -u postgres psql
```
```sql
CREATE DATABASE bananripes;
CREATE USER bananasense WITH ENCRYPTED PASSWORD 'passwordkuat';
GRANT ALL PRIVILEGES ON DATABASE bananripes TO bananasense;
\q
```

---

## 5. Deploy Kode

Upload project ke VPS (contoh pakai git atau rsync):

```bash
# opsi A: git
git clone <repo-url> ~/bananaripes && cd ~/bananaripes

# opsi B: rsync dari mesin lokal
rsync -av --exclude node_modules --exclude .venv --exclude vendor \
    ./bananaripes/ user@VPS_IP:~/bananaripes/
```

Install dependensi:
```bash
cd ~/bananaripes
composer install --no-dev --optimize-autoloader
npm install && npm run build
```

---

## 6. Konfigurasi `.env`

Salin dan edit:
```bash
cp .env.example .env
php artisan key:generate
nano .env
```

Bagian yang **wajib disesuaikan**:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=http://VPS_IP_ANDA          # atau domain, mis. https://bananasense.example.com

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=bananripes
DB_USERNAME=bananasense
DB_PASSWORD=passwordkuat

# MQTT (HiveMQ Cloud) — sama seperti lokal
MQTT_HOST=xxxx.s1.eu.hivemq.cloud
MQTT_PORT=8883
MQTT_USERNAME=bananasense
MQTT_PASSWORD=********
MQTT_TLS=true
MQTT_CLIENT_ID=bananasense-vps-01        # HARUS unik, beda dari client lokal!

# WebSocket realtime — isi IP/domain publik VPS
REVERB_HOST="VPS_IP_ANDA"                # atau domain tanpa https://
REVERB_PORT=8080

# AI service internal
AI_SERVICE_URL=http://127.0.0.1:8100
AI_SERVICE_TOKEN=<token-rahasia-baru>    # generate ulang untuk produksi!
```

Untuk `ai-service/.env`, samakan token:
```env
INTERNAL_API_TOKEN=<token-rahasia-baru>  # sama dengan AI_SERVICE_TOKEN di atas
HOST=127.0.0.1
PORT=8100
INFERENCE_DEVICE=cpu
```

> **Penting:** `MQTT_CLIENT_ID` harus berbeda dengan yang dipakai mesin lokal — dua client dengan ID sama akan saling menendang dari broker.

Migrasi + seeder:
```bash
php artisan migrate --force
php artisan db:seed --force       # membuat user login & device record
```

---

## 7. Menjalankan Semua Service

```bash
cd ~/bananaripes
chmod +x bananasense.sh
./bananasense.sh start
./bananasense.sh status
```

Perintah tersedia:
| Perintah | Fungsi |
|---|---|
| `./bananasense.sh start` | Jalankan semua service di background |
| `./bananasense.sh stop` | Hentikan semua |
| `./bananasense.sh restart` | Restart semua |
| `./bananasense.sh status` | Cek status tiap service |
| `./bananasense.sh logs ai` | Tail log (`web`/`queue`/`mqtt`/`reverb`/`ai`/`telegram`) |

Log service: `storage/logs/services/<nama>.log`

**Verifikasi setelah start:**
```bash
curl http://127.0.0.1:8100/health     # AI service: {"status":"ok","model_loaded":true}
curl http://127.0.0.1:8000/up         # Laravel: 200 OK
curl http://127.0.0.1:8080/apps/945642/status   # Reverb (ganti APP_ID sesuai .env)
```

> **Opsi aaPanel:** kalau Anda memakai aaPanel, semua service di atas lebih baik dikelola lewat plugin **Supervisor Manager** (auto-start saat boot + auto-restart saat crash) dan web lewat nginx + PHP-FPM bawaan panel. Panduan lengkap + file config siap-pakai ada di [deploy/aapanel/README.md](deploy/aapanel/README.md).

---

## 8. Firewall & Akses Publik

```bash
sudo ufw allow OpenSSH
sudo ufw allow 8000/tcp      # web (kalau tanpa reverse proxy)
sudo ufw allow 8080/tcp      # websocket reverb
sudo ufw enable
```

**Opsi A — akses langsung (simpel, tanpa HTTPS):**
Jalankan `./bananasense.sh start` apa adanya (default bind `0.0.0.0`).

**Opsi B — reverse proxy nginx + HTTPS (rekomendasi produksi):**
```bash
sudo apt install -y nginx certbot python3-certbot-nginx
```
```nginx
server {
    listen 80;
    server_name bananasense.example.com;

    client_max_body_size 12m;   # upload gambar deteksi

    location / {
        proxy_pass http://127.0.0.1:8000;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    location /app/ {            # websocket Reverb (path default Reverb)
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 86400;
    }
}
```
Lalu jalankan service dengan bind lokal: `BIND_HOST=127.0.0.1 ./bananasense.sh start`, dan sertifikat: `sudo certbot --nginx -d bananasense.example.com`.
Dengan opsi ini port 8000/8080 tidak perlu dibuka di firewall.

---

## 9. Konfigurasi Perangkat (ESP32)

Setelah VPS jalan, di **config portal** firmware ESP32 (tahan tombol saat boot):

| Field | Nilai di VPS |
|---|---|
| WiFi | jaringan lokasi pisang |
| MQTT Host | `xxxx.s1.eu.hivemq.cloud` (tetap via HiveMQ, bukan IP VPS) |
| MQTT Port | `8883` (TLS) |
| Upload URL | `http://VPS_IP:8000/api/device/v1/images` (atau domain) |
| Device token | token dari device record |

> Telemetry tetap lewat **HiveMQ Cloud** — ESP32 tidak pernah konek langsung ke VPS untuk MQTT, jadi VPS tidak perlu buka port broker. Hanya endpoint upload gambar (port web) yang diakses langsung oleh ESP32-CAM.

Jangan lupa update kredensial MQTT/Telegram dari halaman **Pengaturan** di web UI setelah login (tersimpan di DB, menimpa `.env`).

---

## 10. Auto-Start saat Reboot (opsional, rekomendasi)

Tambahkan cron `@reboot`:
```bash
crontab -e
```
```cron
@reboot sleep 60 && cd /home/USER/bananaripes && ./bananasense.sh start
```
Ganti `USER` dengan username VPS. `sleep 60` menunggu network/PostgreSQL siap.

---

## 11. Checklist Sebelum Go-Live

- [ ] `APP_ENV=production`, `APP_DEBUG=false`
- [ ] `AI_SERVICE_TOKEN` diganti token baru (dan sama di `ai-service/.env`)
- [ ] `MQTT_CLIENT_ID` unik per instalasi
- [ ] `REVERB_HOST` = IP/domain publik VPS
- [ ] `php artisan config:cache` dijalankan setelah edit `.env` terakhir
- [ ] Password DB kuat & PostgreSQL tidak listen di publik (`listen_addresses` tetap lokal)
- [ ] Login default dari seeder **diganti passwordnya**
- [ ] Uji end-to-end: upload manual → deteksi YOLO; telemetry simulator/ESP32 → dashboard realtime; trigger threshold → capture otomatis; notifikasi Telegram terkirim
- [ ] Backup database terjadwal: `pg_dump bananripes > backup.sql` via cron
- [ ] `./bananasense.sh status` semuanya `[running]`

---

## 12. Troubleshooting Cepat

| Gejala | Cek |
|---|---|
| Dashboard tidak realtime | `logs reverb`, `REVERB_HOST` di `.env`, port 8080 terbuka |
| Telemetry tidak masuk | `logs mqtt`, `MQTT_CLIENT_ID` bentrok, kredensial HiveMQ di halaman Pengaturan |
| Deteksi gagal/gambar error | `logs ai`, `curl :8100/health`, `MODEL_PATH` ada |
| Notifikasi Telegram tidak terkirim | `logs queue`, bot token/chat ID di Pengaturan |
| Bot Telegram tidak merespons perintah | `logs telegram` (service `telegram:poll` harus `[running]`), bot token sama dengan yang dipakai bot lain (getUpdates bentrok) |
| Upload gambar gagal | `client_max_body_size` nginx (min 12 MB), `MAX_UPLOAD_MB` di `ai-service/.env` |
| Service mati setelah reboot | cron `@reboot` terpasang, cek `./bananasense.sh status` |
