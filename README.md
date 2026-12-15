# BananaSense

Monitoring penyimpanan dan kematangan pisang. Laravel (web/backend) + FastAPI (inference YOLO) + MQTT + Reverb WebSocket + Telegram bot.

- Tutorial lengkap **launch lokal**: [docs/LOCAL_SETUP.md](docs/LOCAL_SETUP.md)
- Tutorial lengkap **deploy VPS Ubuntu**: [DEPLOYMENT.md](DEPLOYMENT.md)
- Spesifikasi produk: [docs/PRD_BananaSense_Laravel_Python_Local_First.md](docs/PRD_BananaSense_Laravel_Python_Local_First.md)

```mermaid
flowchart LR
    A["ESP32 Dev Module<br/>DHT22 + gas"] -->|MQTT| B[HiveMQ Cloud]
    C["ESP32-CAM / Webcam agent"] -->|MQTT| B
    B -->|mqtt:listen| L["Laravel :8000"]
    L --> D[(PostgreSQL)]
    L --> E["Reverb :8080<br/>dashboard realtime"]
    L --> F["FastAPI YOLO :8100"]
    L --> G["Telegram bot<br/>telegram:poll"]
```

## Quick start lokal (Windows)

Cara tercepat — satu skrip untuk semua service:

```powershell
Copy-Item .env.example .env
composer install
npm install
php artisan key:generate
php artisan migrate
# taruh model YOLO di ai-service\models\weights.pt
.\start-all.bat
```

Lalu buka http://127.0.0.1:8000 dan (opsional) jalankan `python simulator\esp32_simulator.py` untuk tes tanpa hardware.

Detail langkah per service, provisioning device, kredensial HiveMQ/Telegram, dan troubleshooting ada di [docs/LOCAL_SETUP.md](docs/LOCAL_SETUP.md).

## Quick start deploy VPS (Ubuntu)

```bash
git clone <repo> && cd bananaripes
composer install --no-dev --optimize-autoloader
npm install && npm run build
cp .env.example .env   # edit: DB, MQTT, Telegram, APP_URL
php artisan key:generate && php artisan migrate
cd ai-service && python3 -m venv .venv && .venv/bin/pip install -r requirements.txt
cd .. && chmod +x bananasense.sh
./bananasense.sh start   # web + queue + mqtt + reverb + ai + telegram
```

Panduan lengkap (prasyarat, PostgreSQL, firewall, nginx + HTTPS, auto-start reboot, checklist go-live): [DEPLOYMENT.md](DEPLOYMENT.md).

## Arsitektur / service

| Service | Perintah | Fungsi |
|---|---|---|
| web | `php artisan serve` | Web UI + REST API (`:8000`) |
| queue | `php artisan queue:work` | Notifikasi Telegram, klasifikasi async |
| mqtt | `php artisan mqtt:listen` | Telemetry & perintah capture ESP32 |
| reverb | `php artisan reverb:start` | WebSocket realtime (`:8080`) |
| ai | `uvicorn app.main:app` | FastAPI + YOLO (`:8100`) |
| telegram | `php artisan telegram:poll` | Bot dua arah: `/status`, `/capture`, `/latest` |

## Struktur repo

| Folder | Isi |
|---|---|
| `ai-service/` | FastAPI YOLO (`app/`, `requirements.txt`, `start-ai-service.bat`) |
| `firmware/` | Firmware Arduino: `esp32-cam/`, `esp32-dev/` (masing-masing dengan config portal WiFi/MQTT) |
| `webcam-agent/` | Agent USB webcam di PC/laptop — perilaku sama seperti ESP32-CAM (trigger via MQTT) |
| `simulator/` | Simulator ESP32 untuk tes tanpa hardware |
| `docs/` | PRD dan tutorial lokal |

## Konfigurasi penting

| Variabel | Fungsi |
|---|---|
| `AI_SERVICE_URL` | URL FastAPI, default `http://127.0.0.1:8100` |
| `AI_SERVICE_TOKEN` | Token internal Laravel → FastAPI (samakan dengan `INTERNAL_API_TOKEN` di `ai-service\.env`) |
| `AI_CONFIDENCE` | Threshold confidence deteksi |
| `MQTT_HOST`, `MQTT_USERNAME`, `MQTT_PASSWORD`, `MQTT_TLS` | Broker HiveMQ (wajib diisi user) |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` | Notifikasi + bot dua arah (opsional; bisa juga diisi via halaman Pengaturan) |
| `DEVICE_ID`, `DEVICE_TOKEN`, `SAMPLE_IMAGE` | Simulator ESP32 (`device:provision` mengeluarkan `DEVICE_TOKEN`) |
| `APP_TIMEZONE`, `REGISTRATION_ENABLED` | Zona waktu & izin pendaftaran user |

Catatan:

- Redis tidak dipakai di mode lokal (`CACHE_STORE`/`QUEUE_CONNECTION`/`SESSION_DRIVER` = `database`).
- Kredensial MQTT/Telegram bisa diubah runtime dari halaman **Pengaturan** di web UI (tersimpan terenkripsi di DB, menimpa `.env`). Perubahan berlaku untuk service yang baru start; `mqtt:listen` dan `telegram:poll` yang sedang jalan perlu restart agar memakai kredensial baru.
- Bot Telegram satu token hanya boleh dipakai satu proses polling (jangan jalankan `telegram:poll` di laptop dan VPS bersamaan).

Jangan commit `.env`, kredensial, atau `weights.pt`.

## Status verifikasi

- Laravel: `php artisan test` lulus, 35 test, 110 assertion.
- AI service: `pytest` lulus, 7 test.
- Belum diverifikasi: smoke test dengan checkpoint asli, koneksi HiveMQ nyata, perangkat ESP32 fisik.

## Lisensi

Framework Laravel bersifat open-source di bawah [MIT license](https://opensource.org/licenses/MIT).
