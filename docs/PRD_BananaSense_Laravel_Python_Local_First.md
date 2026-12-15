# BananaSense - Product Requirements Document (PRD)

**Versi:** 1.0  
**Tanggal:** 9 Oktober 2026  
**Status:** Spesifikasi implementasi MVP  
**Lingkungan pengembangan:** Windows lokal (native)  
**Lingkungan produksi:** Ubuntu VPS + aaPanel  
**Fokus dokumen:** Laravel web/backend dan Python YOLO inference service

## 1. Ringkasan produk

BananaSense adalah aplikasi monitoring kondisi penyimpanan dan kematangan pisang. Satu ESP32-CAM membaca sensor suhu, kelembapan, dan gas/VOC; mengirim telemetry ke HiveMQ melalui MQTT; mengambil foto saat diperintah pengguna atau ketika ambang gas terlampaui; kemudian mengunggah JPEG melalui HTTP ke Laravel. Laravel menyimpan data dan mengirim foto ke layanan Python FastAPI lokal yang menjalankan checkpoint YOLO `weights.pt`. Hasil deteksi, gambar, dan snapshot sensor ditampilkan pada dashboard dan histori. Notifikasi Telegram menjadi fitur pendukung.

**Aset awal yang tersedia:**
- `bananasense_prototype(1).html`: prototype UI interaktif, belum backend produksi.
- `weights.pt`: checkpoint Ultralytics yang akan diuji kompatibilitas dan inference-nya pada Python lokal; tidak boleh diasumsikan sudah berjalan sebelum smoke test.

**Prinsip:** gunakan UI yang sudah ada sebagai referensi visual dan struktur halaman, tetapi jangan menyalin perilaku dummy sebagai fitur nyata. Data real dan mock harus dibedakan secara eksplisit.

## 2. Tujuan dan indikator keberhasilan

1. Laravel dan Python berjalan pada satu komputer Windows tanpa VPS dan tanpa Docker wajib.
2. Pengguna bisa login, mengunggah foto, menjalankan inference YOLO, dan melihat hasil dari PostgreSQL.
3. Dashboard menampilkan data sensor aktual dari MQTT atau dari simulator yang jelas diberi label SIMULATION.
4. Tombol Request Capture mengirim MQTT command dengan `request_id`, memantau status, dan menerima upload gambar dari perangkat atau simulator.
5. Trigger gas otomatis diproses oleh firmware pada tahap integrasi ESP32, dengan konfigurasi threshold, hysteresis, durasi, dan cooldown yang dapat disinkronkan.
6. Seluruh fitur inti bisa dipindahkan ke Ubuntu VPS melalui perubahan konfigurasi environment dan deployment, tanpa perubahan arsitektur besar.
7. Sistem menyediakan log, status kegagalan, test, dan dokumentasi yang dapat dipakai untuk laporan skripsi.

## 3. Pengguna dan ruang lingkup

**Pengguna:** satu admin/operator web (MVP), dan satu ESP32-CAM (`device01`). Struktur database boleh mendukung penambahan perangkat, tetapi tidak perlu multi-tenant, billing, atau organisasi.

**In scope Laravel:**
- Landing page, autentikasi, profil, dashboard, histori/detail deteksi, perangkat dan konfigurasi, pengaturan aplikasi, notifikasi, halaman tentang.
- PostgreSQL migrations, model, validation, policies, service layer, queue jobs, scheduler, API HTTP, MQTT subscriber/publisher, storage foto, Telegram notifier, health checks.
- Integrasi Python dan integrasi protokol dengan ESP32 (tanpa harus menulis firmware pada fase ini).
- Simulator telemetry MQTT, simulator command-to-image-upload, seed data yang diberi label demo, dan automated tests.

**In scope Python:**
- FastAPI `GET /health` dan `POST /predict`, memuat `weights.pt` sekali saat startup, inferensi CPU Windows terlebih dahulu, output JSON deteksi + gambar anotasi opsional.
- Validasi file, penanganan kesalahan, logging, konfigurasi `.env`, test unit dan integration smoke test.

**Out of scope MVP:**
- Training ulang dataset, anotasi dataset massal, klaim akurasi tanpa evaluasi, cloud inference/Roboflow Hosted API, live video streaming, kontrol inkubator, OTA firmware, multi-tenancy, mobile native, chat AI, pembayaran, manajemen pengguna kompleks, provisioning Wi-Fi jarak jauh, factory reset tanpa dukungan firmware.
- Firmware ESP32 penuh dan fabrikasi PCB; backend menyiapkan kontrak agar firmware dapat diintegrasikan kemudian.

## 4. Teknologi dan lingkungan

| Lapisan | Teknologi | Catatan |
|---|---|---|
| Backend | Laravel 12 atau versi stabil kompatibel dengan PHP lokal | Gunakan Blade, Vite, Alpine.js/JS modular; autentikasi Breeze Blade jika kompatibel atau starter kit resmi setara |
| PHP | PHP 8.3+ dan Composer | Ekstensi pdo_pgsql, mbstring, openssl, fileinfo, gd, sockets sesuai paket |
| Frontend | Blade + CSS dari prototype, Tailwind bila perlu, Chart.js | Tidak perlu SPA React/Vue; pertahankan desain dan responsivitas |
| Database | PostgreSQL 16+ | Satu DB di Windows, lalu PostgreSQL VPS |
| Background | Laravel database queue dan scheduler | Redis opsional, bukan syarat MVP |
| MQTT | HiveMQ Cloud TLS + library PHP MQTT yang terawat | Worker Artisan jangka panjang, reconnect, client ID unik |
| AI | Python 3.11/3.12, FastAPI, Uvicorn, PyTorch, Ultralytics, Pillow | Pilih kombinasi versi yang kompatibel dengan checkpoint setelah uji |
| Notifications | Telegram Bot API | Opsional sampai core workflow lulus |
| Production | Nginx/Apache via aaPanel, PHP-FPM, systemd/Supervisor, cron | FastAPI bind ke 127.0.0.1, bukan port publik |

**Windows native:** gunakan PowerShell, Python `venv`, `php artisan serve`, `npm run dev`, `php artisan queue:work`, `php artisan schedule:work`, `php artisan mqtt:listen`, dan `uvicorn`. Tidak bergantung pada `pcntl`, fork Linux, Docker, atau perintah Bash untuk workflow lokal. Buat panduan PowerShell dan skrip startup opsional.

## 5. Arsitektur dan alur data

```text
Browser (Blade + Chart.js)
      | session + CSRF
      v
Laravel HTTP/Web App ------> PostgreSQL
      |                         ^
      | dispatch job            | migrations, records
      v                         |
Laravel Queue Worker ----------+
      |
      | POST multipart + internal token
      v
FastAPI 127.0.0.1:8100 ---> Ultralytics weights.pt

ESP32-CAM -- MQTT/TLS --> HiveMQ <-- MQTT/TLS --> Laravel mqtt:listen
ESP32-CAM -- HTTPS JPEG --> Laravel Device Upload API
Laravel -- MQTT command --> HiveMQ --> ESP32-CAM
Laravel -- HTTPS --> Telegram Bot API
```

**Alur A - Upload manual:** login -> upload JPG/PNG/WEBP maksimal 10 MB -> Laravel validasi dan simpan original secara private -> buat detection `queued` -> dispatch job -> FastAPI inference -> simpan objek/summary/annotated -> status `completed` -> UI polling status dan menampilkan hasil. Bila AI gagal, simpan `failed` beserta pesan aman dan tombol retry.

**Alur B - Request Capture:** klik Request Capture -> Laravel cek device online dan tidak ada capture aktif -> buat `capture_requests` UUID -> publish MQTT command -> perangkat menerima, mengirim event ACK, mengambil JPEG, lalu POST multipart ke Device Upload API dengan `request_id` -> Laravel cocokkan dan proses seperti alur A -> UI status `pending/published/acknowledged/uploaded/processing/completed` atau `timed_out/failed`. Jangan gunakan progress persen fiktif.

**Alur C - Trigger otomatis:** firmware mendeteksi gas >= trigger threshold selama N detik dan melewati cooldown -> kirim event dan capture JPEG -> HTTP upload dengan `source=threshold` serta `request_id`/`event_id` unik -> Laravel menyimpan, inferensi, dan mengirim notifikasi sesuai aturan. Backend menyimpan konfigurasi dan mengirim MQTT config versi tertentu; status baru `applied` setelah ACK firmware.

**Alur D - Telemetry:** ESP32 publish 5 detik sekali -> worker MQTT memvalidasi payload dan meng-upsert `device_latest_states` -> insert histori `sensor_readings` setiap 60 detik (downsample) -> dashboard polling Laravel setiap 3-5 detik -> grafik membaca histori asli. Online/offline ditentukan dari last_seen + MQTT LWT/heartbeat, tidak hanya retained message.

## 6. Halaman dan kebutuhan UI

1. **Landing:** gambaran sistem, alur kerja, parameter sensor, CTA login.
2. **Auth:** login, register (bisa dibatasi di production), lupa/reset password, verifikasi email, logout.
3. **Dashboard:** kartu suhu, RH, gas ADC, status online/offline; grafik 1j/6j/24j/7h; hasil deteksi terakhir; panel Request Capture; upload manual; aktivitas terbaru.
4. **Riwayat:** thumbnail, waktu, sumber, kelas, confidence, jumlah objek, suhu/RH/gas, status; pencarian/filter/pagination.
5. **Detail:** original vs annotated, daftar bounding boxes, kelas dominan, confidence, metadata, snapshot sensor, retry inference, download dan delete dengan konfirmasi.
6. **Perangkat:** status, last seen, RSSI, firmware, kesehatan komponen; satu perangkat awal.
7. **Konfigurasi perangkat:** threshold gas, reset/hysteresis, durasi, cooldown, interval telemetry, kamera (bila didukung firmware). Wi-Fi/MQTT credential dan restart/factory reset jangan pura-pura berfungsi; tampilkan read-only/unsupported sampai protokol tersedia.
8. **Pengaturan aplikasi:** confidence YOLO, retensi, timezone Asia/Jakarta, event notification, test AI, test Telegram. Token dan password tidak pernah dipaparkan.
9. **Profil:** nama, email, ubah password.
10. **Tentang:** arsitektur, versi aplikasi/model, penjelasan teknologi.
11. **Notifikasi:** event dan status pengiriman, empty/error/loading states.

**Aturan UI:** Bahasa Indonesia; mobile responsive; pertahankan estetika prototype yang tenang dan rapi; tidak ada data hard-coded yang terlihat sebagai data produksi. Saat belum ada data, tampilkan empty state. Gunakan grafik dengan sumbu/unit yang benar, bukan tiga satuan berbeda pada satu skala tanpa penjelasan.

## 7. Functional requirements (FR) dan acceptance criteria

| ID | Kebutuhan | Kriteria lulus |
|---|---|---|
| FR-01 | Auth web | Rute privat redirect login; password di-hash; CSRF aktif; reset email bekerja lewat log mailer lokal |
| FR-02 | Model loading | `/health` menyatakan ready hanya jika checkpoint berhasil dimuat; kelas dan task diperoleh dari model, bukan tebakan |
| FR-03 | Manual inference | Upload valid menghasilkan HTTP 202 dan detection ID; worker menyelesaikan deteksi atau mencatat error |
| FR-04 | Detection objects | Setiap bounding box menyimpan class, confidence, x1/y1/x2/y2 dalam koordinat piksel asli |
| FR-05 | Original/annotated | Original tersimpan; gambar anotasi ditampilkan dari hasil model (atau overlay berdasarkan bbox yang benar) |
| FR-06 | Riwayat | Data berasal dari DB, filter dan pagination berjalan, no-detection menjadi `unknown` |
| FR-07 | Telemetry MQTT | Pesan valid memperbarui latest state; pesan invalid di-log dan tidak merusak worker |
| FR-08 | Downsampling | Histori sensor maksimal satu record per interval 60 detik per device (aturan deterministik) |
| FR-09 | Capture request | Command memuat request_id; UI menunggu status riil; request duplikat tidak membuat banyak deteksi |
| FR-10 | Device upload | Hanya token perangkat sah yang bisa upload; `request_id` dicocokkan dengan device |
| FR-11 | Config sync | Perubahan konfigurasi disimpan, dipublish dengan version, dan pending sampai ACK |
| FR-12 | Online/offline | Device offline setelah timeout yang dapat dikonfigurasi, mis. 20 detik dari last_seen |
| FR-13 | Threshold event | Event gas dan capture threshold tercatat, cooldown/idempotensi mencegah duplikasi |
| FR-14 | Telegram | Event terpilih terkirim bila kredensial ada; gagal kirim tercatat dan dapat retry |
| FR-15 | Failure handling | AI offline, MQTT terputus, upload invalid, dan device timeout tampil sebagai state yang jelas |
| FR-16 | Local/production parity | Konfigurasi berbasis `.env`; tidak ada hardcoded drive letter Windows atau domain VPS |
| FR-17 | Security | Python hanya loopback; device token hash di DB; file private; rate limit dan authorization |
| FR-18 | Tests | PHPUnit/Pest dan pytest mencakup alur kritis; simulator mendukung demo tanpa hardware |

## 8. Skema PostgreSQL minimal

Gunakan migrations, foreign keys, indexes, timestamps UTC, dan nama tabel yang konsisten.

- `users`: default Laravel auth fields.
- `devices`: `id` UUID, `mqtt_key` unik (`device01`), `hardware_id` opsional (`banana-device-01`), `name`, `token_hash`, `firmware_version`, `last_seen_at`, `created_at`, `updated_at`.
- `device_latest_states`: `device_id` unik FK, `temperature_c`, `humidity_pct`, `gas_adc`, `rssi_dbm`, `uptime_s`, `boot_id`, `sequence`, `received_at`, `raw_payload` JSONB.
- `sensor_readings`: `id`, `device_id`, `temperature_c`, `humidity_pct`, `gas_adc`, `rssi_dbm`, `recorded_at`; index `(device_id, recorded_at)`.
- `device_settings`: `device_id` unik, `gas_trigger_threshold`, `gas_reset_threshold`, `trigger_duration_sec`, `capture_cooldown_sec`, `telemetry_interval_sec`, `camera_resolution`, `jpeg_quality`, `desired_version`, `applied_version`, `sync_status`.
- `capture_requests`: `id` UUID (`request_id`), `device_id`, `user_id` nullable, `source`, `status`, `requested_at`, `expires_at`, `acknowledged_at`, `uploaded_at`, `completed_at`, `error_message`.
- `detections`: `id` UUID, `device_id` nullable (manual upload tanpa device), `capture_request_id` nullable, `user_id` nullable, `source`, `status`, `original_path`, `annotated_path` nullable, `dominant_class` nullable, `dominant_confidence` nullable, `object_count`, `model_name`, `model_version`, `inference_ms`, `sensor_snapshot` JSONB nullable, `error_message`, timestamps.
- `detection_objects`: `id`, `detection_id`, `class_id`, `class_name`, `confidence`, `x1`, `y1`, `x2`, `y2` (koordinat piksel), timestamps.
- `device_events`: `id`, `device_id`, `event_id` nullable, `event_type`, `severity`, `payload` JSONB, `occurred_at`, `received_at`; unique `(device_id,event_id)` jika event_id ada.
- `notification_logs`: `id`, `event_type`, `reference_type`, `reference_id`, `channel`, `dedup_key` unik, `status`, `sent_at`, `error_message`.
- `app_settings`: konfigurasi non-rahasia (mis. confidence, retention, notification toggles), tanpa API keys.

**Aturan data:** `sensor_snapshot` dari payload upload atau latest telemetry yang jelas ditandai sumbernya; untuk upload manual tanpa device, gunakan `null`, jangan mengarang angka sensor. Simpan label mentah dari model, lalu terjemahkan di UI. Untuk dominan, gunakan kelas dengan jumlah terbanyak; tie-break rata-rata confidence tertinggi; jika tidak ada objek gunakan `unknown`.

## 9. Kontrak API Laravel

### Web/session (CSRF + auth)

- `GET /` landing.
- `GET /dashboard`, `/detections`, `/detections/{id}`, `/devices`, `/devices/{id}`, `/settings`, `/profile`, `/about`.
- `POST /detections/upload` multipart `image` (maks 10 MB) -> `202 { detection_id, status: "queued" }`.
- `GET /api/detections/{id}/status` -> `200 { id, status, summary, error }`.
- `POST /detections/{id}/retry` -> retry bila failed.
- `POST /devices/{id}/capture` -> `202 { request_id, status }` atau `409` jika offline/busy.
- `GET /api/capture-requests/{request_id}` -> status terbaru.
- `GET /api/devices/{id}/latest` -> telemetry terbaru + last_seen.
- `GET /api/devices/{id}/readings?range=1h|6h|24h|7d` -> time series.
- `PUT /devices/{id}/settings` -> validasi, simpan desired config, publish MQTT, tunggu ACK.
- `POST /settings/notifications/test` -> kirim test Telegram bila dikonfigurasi.

### Device-to-Laravel (Bearer device token)

- `POST /api/device/v1/images` multipart: `image`, `device_id`, `request_id` opsional, `source=manual|threshold|test`, sensor snapshot opsional -> `202 { detection_id, status }`.
- `POST /api/device/v1/events` JSON (opsional jika semua event via MQTT) -> `202`.
- Upload idempotent berdasarkan `(device_id, request_id)` bila request_id tersedia. Verifikasi request_id milik device dan belum kedaluwarsa untuk manual capture.

**Error JSON:** `{ "error": { "code": "...", "message": "..." } }`; gunakan 401, 403, 409, 413, 422, 429, 503 secara tepat. Semua gambar private, disajikan melalui route terotorisasi, bukan path bebas.

## 10. Kontrak MQTT

Base topic: `banana/device01`.

| Topic | Arah | Isi |
|---|---|---|
| `banana/device01/telemetry` | Device -> Laravel | Suhu, RH, gas ADC, RSSI, uptime, seq |
| `banana/device01/status` | Device -> Laravel | online/offline, firmware, boot_id; retained + LWT |
| `banana/device01/command` | Laravel -> Device | capture, request_id, timestamp |
| `banana/device01/config` | Laravel -> Device | desired settings + config version |
| `banana/device01/event` | Device -> Laravel | capture ACK, upload failed, threshold event, config ACK |

Telemetry contoh:

```json
{
  "device_id": "device01",
  "boot_id": "boot-20261009-01",
  "seq": 120,
  "temperature_c": 27.8,
  "humidity_pct": 72.4,
  "gas_adc": 384,
  "rssi_dbm": -61,
  "uptime_s": 8100
}
```

Capture command contoh:

```json
{
  "action": "capture",
  "request_id": "9d63518e-75fd-4b6e-a5a5-55a0f6000001",
  "source": "manual",
  "requested_at": "2026-10-09T09:00:00Z"
}
```

Config contoh:

```json
{
  "version": 3,
  "gas_trigger_threshold": 550,
  "gas_reset_threshold": 500,
  "trigger_duration_sec": 10,
  "capture_cooldown_sec": 600,
  "telemetry_interval_sec": 5
}
```

**MQTT reliability:** TLS validasi sertifikat, ACL topic per device, client IDs unik, reconnect dengan backoff, QoS 1 untuk command/event bila sesuai, dedup `event_id` dan `request_id`, timeout capture, config ACK, worker bisa dijalankan ulang tanpa merusak data. Tidak pernah menyimpan broker password dalam JS frontend.

## 11. Kontrak FastAPI YOLO

**Binding:** `127.0.0.1:8100`, tanpa public port. Token internal dari `.env` untuk akses Laravel -> Python. Checkpoint disimpan di `ai-service/models/weights.pt`, diabaikan Git.

- `GET /health`: JSON `status`, `model_loaded`, `model_name`, `model_task`, `class_names`; jika model tidak siap, HTTP 503.
- `POST /predict`: multipart `image` (JPEG/PNG/WEBP) dan `confidence` (default dari config, mis. 0.45); header `X-Internal-Token`; respons JSON.

Contoh bentuk respons (angka dan kelas hanya ilustrasi skema, bukan hasil model nyata):

```json
{
  "request_id": "req-001",
  "model": {"name": "weights.pt", "task": "detect", "version": "checkpoint-sha256-short"},
  "image": {"width": 640, "height": 480},
  "summary": {
    "dominant_class": "ripe",
    "dominant_confidence": 0.93,
    "total_objects": 2,
    "counts": {"ripe": 2}
  },
  "objects": [
    {"class_id": 3, "class_name": "ripe", "confidence": 0.94,
     "bbox": {"x1": 30.0, "y1": 40.0, "x2": 250.0, "y2": 300.0}}
  ],
  "annotated_image": {"mime_type": "image/jpeg", "base64": "OPTIONAL"},
  "inference_ms": 142.0
}
```

**Ketentuan AI:**
- Pastikan checkpoint benar-benar dapat dibuka dengan kombinasi Ultralytics/PyTorch yang kompatibel. Jangan otomatis memakai checkpoint tidak terpercaya; PyTorch checkpoint dapat mengeksekusi kode saat load.
- Verifikasi task `detect` dan `model.names`; jangan hardcode urutan class_id.
- Kandidat label dari konteks dataset: `freshripe`, `freshunripe`, `overripe`, `ripe`, `rotten`, `unripe`; gunakan mapping dari checkpoint sebagai sumber final. Bila berbeda, dokumentasikan.
- Validasi ukuran, MIME dari isi file, format gambar, orientasi EXIF; batas 10 MB dan pixel count; tolak file rusak.
- Gunakan model singleton per process, CPU terlebih dahulu, CUDA opsional; jangan load ulang per request.
- Annotated JPEG base64 opsional untuk MVP skala satu device; Laravel membatasi ukuran decode. Jika tidak dikirim, UI harus merender bounding boxes dari koordinat model secara akurat.
- Tidak ada object -> `unknown`, total_objects 0; bukan mengarang kelas.
- Gas/VOC analog bukan pengukuran etilena selektif; tampilkan `gas_adc`/indeks relatif, bukan klaim ppm etilena.

## 12. Konfigurasi environment

**Laravel `.env.example`** (tanpa kredensial asli):

```dotenv
APP_NAME=BananaSense
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000
APP_TIMEZONE=Asia/Jakarta
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=bananasense
DB_USERNAME=postgres
DB_PASSWORD=
QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database
AI_SERVICE_URL=http://127.0.0.1:8100
AI_SERVICE_TOKEN=
MQTT_HOST=
MQTT_PORT=8883
MQTT_USERNAME=
MQTT_PASSWORD=
MQTT_TLS=true
MQTT_CLIENT_ID=bananasense-laravel-local
MQTT_BASE_TOPIC=banana
TELEGRAM_BOT_TOKEN=
TELEGRAM_CHAT_ID=
MAIL_MAILER=log
```

**Python `.env.example`:**

```dotenv
MODEL_PATH=./models/weights.pt
INFERENCE_DEVICE=cpu
INFERENCE_CONFIDENCE=0.45
MAX_UPLOAD_MB=10
INTERNAL_API_TOKEN=
HOST=127.0.0.1
PORT=8100
```

**Catatan:** variabel env dibaca melalui config, bukan `env()` langsung di kode aplikasi runtime setelah `config:cache`. Jangan commit `.env`, model `.pt`, foto, token, atau DB dumps.

## 13. Windows local-first: acceptance workflow

1. Install PHP + Composer (Laragon boleh), Node.js LTS, Python 3.11, PostgreSQL, Git.
2. Buat Laravel project di `backend/`, jalankan migrations dan seed admin/device. Autentikasi dan halaman harus berjalan tanpa MQTT dan tanpa hardware.
3. Buat `ai-service/.venv` dengan PowerShell `py -3.11 -m venv .venv`; install requirements kompatibel; jalankan Uvicorn di `127.0.0.1:8100`.
4. Jalankan smoke test `weights.pt` dengan satu gambar pisang. Jika gagal, tampilkan error dependency/checkpoint yang benar dan dokumentasikan; jangan tampilkan hasil palsu.
5. Jalankan queue worker, scheduler, dan MQTT worker pada terminal terpisah. Bila MQTT belum dikonfigurasi, web tetap bisa upload manual.
6. Uji alur upload manual -> job -> FastAPI -> PostgreSQL -> detail.
7. Uji MQTT telemetry dengan simulator. Uji capture command dengan simulator yang menerima MQTT lalu mengirim JPEG ke Laravel.
8. Saat ESP32 fisik tersedia, akses Laravel melalui IP LAN Windows (`php artisan serve --host=0.0.0.0 --port=8000` untuk development dan firewall yang tepat). ESP32 **tidak** boleh memakai `127.0.0.1` untuk alamat PC; `127.0.0.1` pada ESP32 berarti ESP32 sendiri. Python tetap loopback di PC.
9. `MAIL_MAILER=log` memungkinkan pengujian reset password lokal tanpa SMTP. Notifikasi Telegram diaktifkan setelah kredensial ada.

## 14. Migrasi ke Ubuntu VPS + aaPanel

- Gunakan source Git yang sama; `.env` berbeda untuk production; `APP_DEBUG=false`, HTTPS domain, `php artisan config:cache`, `route:cache`, `view:cache` setelah verifikasi.
- Buat PostgreSQL dan user DB dengan izin minimal; jalankan `php artisan migrate --force` dan seeder yang aman/idempotent.
- Jalankan Laravel lewat PHP-FPM dan Nginx vhost aaPanel, document root ke `backend/public`; larang akses `.env`, `storage`, repo, dan `ai-service`.
- Jalankan FastAPI via Python venv terpisah dan systemd pada `127.0.0.1:8100`, tanpa inbound firewall port 8100.
- Jalankan `queue:work` dan `mqtt:listen` sebagai service systemd/Supervisor dengan auto-restart, user non-root, working directory benar. Jalankan Laravel scheduler dari cron per menit.
- Gunakan HTTPS untuk device HTTP upload; MQTT TLS 8883; batasi ukuran upload pada Nginx dan PHP.
- Pastikan model path, writable storage, permission file, disk usage, rotation logs, DB backup, dan retention gambar.
- Verifikasi alur end-to-end ulang setelah deployment; jangan menyalin kredensial Windows ke repo.

## 15. Testing dan observability

**Automated Laravel tests:** auth access, upload valid/invalid, device token 401, request_id idempotency, duplicate capture 409, queued -> completed, AI unavailable -> failed + retry, downsampling telemetry, config pending -> ACK, notification dedup, authorization gambar private.

**Automated Python tests:** `/health` ready/unready, auth internal token, invalid image, empty detections, bbox bounds, class mapping, correct schema, inference error. Gunakan mock model untuk unit tests; lakukan smoke test nyata jika weights tersedia.

**Manual E2E:** upload foto asli; simulator telemetry; simulator capture request; device offline; MQTT reconnect; FastAPI dimatikan lalu hidup kembali; Telegram test; responsive mobile; Windows-to-Ubuntu migration.

**Logs:** Laravel structured logs untuk request_id, detection_id, device_id; Python inference_ms dan error type; hindari mencatat bearer token, password, gambar base64, atau payload sensitif. Health dashboard harus membedakan `connected`, `disconnected`, dan `not configured`.

## 16. Prioritas pengerjaan

- **P0 / Fase 0:** audit repo, UI, checkpoint, environment Windows; tetapkan versi dependency; scaffold docs.
- **P0 / Fase 1:** FastAPI model loader, `/health`, `/predict`, pytest, smoke test foto.
- **P0 / Fase 2:** Laravel auth, migrations, upload, queue job, detail dan histori nyata.
- **P0 / Fase 3:** dashboard data real, sensor readings API, chart, device status.
- **P0 / Fase 4:** MQTT worker, publish capture, HTTP device upload, simulators, idempotency.
- **P1 / Fase 5:** config sync/ACK, event, threshold/cooldown, Telegram.
- **P1 / Fase 6:** regression tests, docs Windows, deployment Ubuntu aaPanel, observability.

## 17. Definition of Done (DoD)

MVP dinyatakan selesai jika:
- Setup Windows dapat diikuti dari README tanpa langkah yang disembunyikan.
- Laravel dan Python berjalan di localhost dan health check sesuai kondisi aktual.
- Upload gambar manual menghasilkan hasil model sungguhan dan histori PostgreSQL; kegagalan terlihat dan bisa di-retry.
- MQTT simulator mengirim telemetry nyata ke Laravel, dan dashboard memperlihatkannya tanpa hardcoded metrics.
- Request Capture dapat diuji end-to-end dengan simulator atau ESP32, dengan UUID dan status yang konsisten.
- Authentication, validation, private storage, device token, dan Python loopback terlindungi.
- Automated tests utama lulus atau blocker dicatat dengan bukti output; tidak mengklaim test lulus jika belum dijalankan.
- Ada README Windows, API/MQTT contract, environment examples, dan deployment runbook aaPanel.

## 18. Keputusan terbuka yang harus dicatat, bukan ditebak

1. Versi Ultralytics/PyTorch yang benar-benar kompatibel dengan `weights.pt` setelah smoke test.
2. Nama class final dan class_id dari checkpoint (bukan urutan asumsi dataset).
3. Sensor gas dan skala ADC final, serta dukungan konfigurasi kamera/threshold pada firmware.
4. Kredensial HiveMQ dan Telegram, yang harus diisi user melalui `.env`.
5. URL lokal IP LAN Windows yang dipakai ESP32 dan domain HTTPS produksi.
6. Kebijakan akun: registrasi publik hanya bila diperlukan; untuk produksi MVP lebih aman admin-only/invite.

