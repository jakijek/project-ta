# BananaSense — Tutorial Launch Lokal (Windows)

Panduan step-by-step menjalankan seluruh sistem di laptop/PC Windows untuk development dan testing. Untuk deploy ke server, lihat [DEPLOYMENT.md](../DEPLOYMENT.md).

---

## Daftar Isi

1. [Prasyarat](#1-prasyarat)
2. [Konfigurasi `.env`](#2-konfigurasi-env)
3. [Setup Laravel](#3-setup-laravel)
4. [Setup AI Service (FastAPI + YOLO)](#4-setup-ai-service-fastapi--yolo)
5. [Menjalankan Semua Service](#5-menjalankan-semua-service)
6. [Konfigurasi HiveMQ Cloud](#6-konfigurasi-hivemq-cloud)
7. [Konfigurasi Telegram Bot](#7-konfigurasi-telegram-bot)
8. [Menambahkan Perangkat](#8-menambahkan-perangkat)
9. [Alur Uji Coba (tanpa hardware)](#9-alur-uji-coba-tanpa-hardware)
10. [Perintah Manual per Terminal](#10-perintah-manual-per-terminal)
11. [Troubleshooting Lokal](#11-troubleshooting-lokal)

---

## 1. Prasyarat

Install dan pastikan tersedia di PATH:

| Software | Versi | Cek |
|---|---|---|
| PHP | 8.3+ (ekstensi: pdo_pgsql, mbstring, openssl, curl, fileinfo, gd) | `php -v` |
| Composer | 2.x | `composer -V` |
| Node.js | 18+ | `node -v` |
| Python | 3.12+ | `python --version` |
| PostgreSQL | 14+ | `pg_ctl --version` |

> PHP untuk Windows bisa dari [php.net](https://windows.php.net/download/) atau [Laragon](https://laragon.org/). Aktifkan ekstensi di `php.ini` (hapus `;` di depan `extension=pdo_pgsql` dll).

---

## 2. Konfigurasi `.env`

```powershell
Copy-Item .env.example .env
```

Edit `.env` — minimal bagian ini:

```dotenv
APP_URL=http://127.0.0.1:8000
APP_TIMEZONE=Asia/Jakarta

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=bananasense
DB_USERNAME=postgres
DB_PASSWORD=<password postgres kamu>

# dikosongkan dulu juga boleh — bisa diisi nanti lewat halaman Pengaturan
MQTT_HOST=
MQTT_USERNAME=
MQTT_PASSWORD=

TELEGRAM_BOT_TOKEN=
TELEGRAM_CHAT_ID=

AI_SERVICE_TOKEN=            # samakan dengan INTERNAL_API_TOKEN ai-service\.env
```

Buat database (sekali):

```powershell
psql -U postgres -c "CREATE DATABASE bananasense;"
```

---

## 3. Setup Laravel

```powershell
composer install
npm install
php artisan key:generate
php artisan migrate
php artisan db:seed        # user default: test@example.com / password (lihat DatabaseSeeder)
npm run build              # build asset frontend sekali
```

> Saat development, `npm run dev` (Vite) bisa dipakai sebagai ganti `npm run build` — jalankan di terminal terpisah dan biarkan aktif.

---

## 4. Setup AI Service (FastAPI + YOLO)

1. Taruh file model YOLO di `ai-service\models\weights.pt`.
2. Buat `ai-service\.env` (lihat `ai-service\.env.example`), minimal:

```dotenv
INTERNAL_API_TOKEN=<token-acak-yang-sama-dengan-AI_SERVICE_TOKEN>
```

3. Setup environment Python:

```powershell
cd ai-service
python -m venv .venv
.venv\Scripts\Activate.ps1
pip install -r requirements.txt
```

Jika error "running scripts is disabled", aktifkan dulu:

```powershell
Set-ExecutionPolicy -Scope CurrentUser RemoteSigned
```

---

## 5. Menjalankan Semua Service

### Cara 1 — satu klik (recommended)

```powershell
.\start-all.bat
```

Skrip membuka satu jendela terminal per service: web (`:8000`), Vite (dev), queue worker, MQTT listener, Reverb WebSocket (`:8080`), AI service (`:8100`).

### Cara 2 — manual per terminal

Lihat [bagian 10](#10-perintah-manual-per-terminal).

### Verifikasi

- Web: buka http://127.0.0.1:8000 → login dengan user seeder.
- AI: `curl http://127.0.0.1:8100/health` → `{"status":"ok",...}` (503 = model belum ada/belum siap).

Setelah login, isi kredensial MQTT & Telegram di halaman **⚙ Pengaturan** (tersimpan terenkripsi di DB, menimpa `.env`).

---

## 6. Konfigurasi HiveMQ Cloud

MQTT dipakai untuk telemetry ESP32 dan perintah capture. Broker berbayar-cloud gratis: **HiveMQ Cloud**.

1. Daftar di https://www.hivemq.cloud/ → buat cluster **Serverless (gratis)**.
2. Di tab **Access Management** buat user (username + password) — inilah kredensial MQTT.
3. Host broker terlihat di halaman cluster, format `<cluster>.s1.eu.hivemq.cloud`, port `8883` (TLS).
4. Isi kredensial di salah satu tempat:
   - Halaman **Pengaturan** (recommended), atau
   - `.env`: `MQTT_HOST`, `MQTT_PORT=8883`, `MQTT_USERNAME`, `MQTT_PASSWORD`, `MQTT_TLS=true`.
5. `MQTT_CLIENT_ID` harus unik per mesin yang menjalankan `mqtt:listen` — jangan samakan antara laptop dan VPS.
6. Restart `php artisan mqtt:listen` setelah mengubah kredensial.

---

## 7. Konfigurasi Telegram Bot

### Membuat bot & mendapatkan chat ID

1. Di Telegram, chat **@BotFather** → `/newbot` → ikuti langkahnya → salin **bot token**.
2. Dapatkan chat ID kamu: chat **@userinfobot** → itu chat ID kamu. (Untuk grup: tambahkan bot ke grup, buka `https://api.telegram.org/bot<TOKEN>/getUpdates`, lihat `chat.id` — grup bernilai negatif, mis. `-1001234567890`.)
3. Isi **Bot token** dan **Chat ID** di halaman **Pengaturan** → Simpan → klik **Kirim Pesan Uji Telegram** untuk memastikan.

### Mengaktifkan bot dua arah

Bot dua arah butuh service polling yang berjalan terus:

```powershell
php artisan telegram:poll
```

Perintah bot: `/help`, `/status`, `/capture`, `/latest`. Setiap hasil capture otomatis dikirim (gambar beranotasi + insight) ke chat yang terdaftar.

> ⚠️ Satu bot token hanya boleh dipakai **satu** proses polling. Kalau bot jalan di VPS, matikan `telegram:poll` di laptop (dan sebaliknya), kalau tidak keduanya saling mencuri update.

---

## 8. Menambahkan Perangkat

### ESP32 (CAM / Dev Module)

1. Provision device + token:

```powershell
php artisan device:provision device01
```

Simpan `device_id` dan `device_token` yang dicetak.

2. Flash firmware dari folder `firmware/` (panduan lengkap: [../firmware/README.md](../firmware/README.md)).
3. Setelah flash, konek ke WiFi portal perangkat (`BananaSense-Cam-Setup` / `BananaSense-Node-Setup`, password `bananasense`), isi WiFi, kredensial HiveMQ, device ID/token, dan Laravel URL.
4. Perangkat muncul di halaman **Perangkat** dengan status online.

### USB Webcam (tanpa ESP32-CAM)

Agent webcam di PC memakai protokol yang sama dengan ESP32-CAM — trigger tetap dari MQTT, jadi threshold otomatis berlaku. Panduan: [../webcam-agent/README.md](../webcam-agent/README.md).

```powershell
cd ..\webcam-agent
python -m venv .venv; .venv\Scripts\Activate.ps1
pip install -r requirements.txt
# edit config.json: device_id, device_token, mqtt, laravel_url
python webcam_agent.py
```

Provision device webcam **terpisah** dari ESP32-CAM (`php artisan device:provision webcam01`).

---

## 9. Alur Uji Coba (tanpa hardware)

```powershell
python simulator\esp32_simulator.py
```

Set `DEVICE_ID`/`DEVICE_TOKEN`/`SAMPLE_IMAGE` di `.env` simulator sesuai hasil `device:provision`. Simulator mengirim telemetry seperti ESP32 asli — cek dashboard realtime berubah tanpa delay.

Uji deteksi manual: halaman **Riwayat Deteksi → Upload** dan pilih file gambar pisang. Hasil klasifikasi muncul setelah job queue diproses (pastikan `queue:work` jalan).

Uji trigger threshold: halaman **Pengaturan** → set threshold suhu/kelembaban/gas (mode 2-sensor atau salah satu) → naikkan nilai simulator melewati threshold → sistem otomatis mengirim perintah capture ke kamera online.

---

## 10. Perintah Manual per Terminal

Jika tidak memakai `start-all.bat`, jalankan masing-masing di terminal terpisah (dari folder project, venv AI sudah di-activate untuk no. 6):

| # | Perintah | Fungsi |
|---|---|---|
| 1 | `php artisan serve --host=127.0.0.1 --port=8000` | Web Laravel |
| 2 | `npm run dev` | Vite dev assets (opsional; alternatif `npm run build`) |
| 3 | `php artisan queue:work` | Worker: klasifikasi YOLO, notifikasi Telegram |
| 4 | `php artisan mqtt:listen` | Listener telemetry & event ESP32 |
| 5 | `php artisan reverb:start --host=127.0.0.1 --port=8080` | WebSocket realtime dashboard |
| 6 | `cd ai-service; .venv\Scripts\Activate.ps1; uvicorn app.main:app --host 127.0.0.1 --port 8100` | AI service YOLO |
| 7 | `php artisan telegram:poll` | Bot Telegram dua arah (opsional) |

Urutan bebas, tapi web + queue + ai adalah inti; mqtt/reverb untuk realtime; telegram untuk bot.

### Test otomatis

```powershell
php artisan test              # Laravel (35 test)
cd ai-service; python -m pytest -q   # AI service (7 test)
```

---

## 11. Troubleshooting Lokal

| Gejala | Solusi |
|---|---|
| `Could not open input file: artisan` | Salah folder — `cd` dulu ke folder project (`bananaripes`), bukan folder induknya |
| `uvicorn is not recognized` | Venv belum aktif: `.\.venv\Scripts\Activate.ps1` dari dalam `ai-service` |
| Port sudah dipakai (`10048`) | Service lain masih jalan — cek `netstat -ano \| findstr :8100`, hentikan PID-nya (`Stop-Process -Id <pid>`) |
| Dashboard tidak realtime | Reverb belum jalan, atau `REVERB_*`/`VITE_REVERB_*` belum di-load — restart `npm run dev` setelah edit `.env` |
| Upload manual tidak terdeteksi | `queue:work` atau AI service mati; cek `curl http://127.0.0.1:8100/health` dan log Laravel |
| Telemetry tidak masuk | `mqtt:listen` jalan? kredensial HiveMQ benar? `MQTT_CLIENT_ID` unik? Cek log terminal mqtt |
| Telegram tidak terkirim / bot diam | Token & chat ID di Pengaturan; `telegram:poll` jalan? token dipakai proses lain? |
| `php artisan migrate` gagal koneksi | PostgreSQL service jalan? `DB_*` di `.env` benar? |
| Aktivasi venv error "scripts disabled" | `Set-ExecutionPolicy -Scope CurrentUser RemoteSigned` |

---

## Selanjutnya

- Deploy ke VPS Ubuntu: [../DEPLOYMENT.md](../DEPLOYMENT.md)
- Firmware ESP32: [../firmware/README.md](../firmware/README.md)
- Agent webcam: [../webcam-agent/README.md](../webcam-agent/README.md)
