# Firmware BananaSense

Dua firmware Arduino, sama-sama pakai **config portal** (WiFiManager) sehingga WiFi, MQTT, dan device ID/token diisi lewat browser — tanpa edit kode lagi.

| Folder | Board | Fungsi |
|---|---|---|
| `esp32-cam/BananaSenseCam` | AI-Thinker ESP32-CAM | Node kamera: capture perintah MQTT → upload JPEG ke Laravel, telemetry, status/LWT, config sync |
| `esp32-dev/BananaSenseNode` | ESP32 Dev Module (WROOM-32) | Node sensor: DHT22 (GPIO4) + gas analog (GPIO34/ADC1), telemetry & event threshold |

## Library yang harus di-install (Arduino IDE → Library Manager)

1. **WiFiManager** — tzapu
2. **PubSubClient** — Nick O'Leary (knolleary)
3. **ArduinoJson** — Benoit Blanchon
4. **DHT sensor library** — Adafruit (+ *Unified Sensor*), hanya untuk firmware Dev Module
5. Board **esp32 by Espressif Systems** (Boards Manager)

## Setup / Flashing

1. Buka file `.ino` di Arduino IDE, pilih board:
   - ESP32-CAM: **AI Thinker ESP32-CAM**
   - Dev Module: **ESP32 Dev Module**
2. Upload (ESP32-CAM perlu koneksi programmer/USB-TTL, GPIO0 ke GND saat upload).
3. Buka Serial Monitor 115200.

## Memakai Config Portal

1. Setelah flash, hubungkan HP/laptop ke WiFi:
   - ESP32-CAM: **BananaSense-Cam-Setup** (password: `bananasense`)
   - Dev Module: **BananaSense-Node-Setup** (password: `bananasense`)
   Portal terbuka otomatis (atau buka `192.168.4.1`).
2. Isi form:
   - **WiFi** – pilih/jaringan dan password rumah.
   - **MQTT Host/Port/Username/Password** – dari `.env` Laravel: `MQTT_HOST`, `MQTT_PORT` (8883), `MQTT_USERNAME`, `MQTT_PASSWORD` (HiveMQ Cloud).
   - **Device ID** – `mqtt_key` perangkat. Perangkat baru otomatis mendapat **UUID** (36 karakter, mis. `550e8400-e29b-41d4-a716-446655440000`) — lihat halaman **Dokumentasi** di web untuk daftar Device ID akun Anda. Perangkat lama tetap memakai ID teks (mis. `device01`). Harus terdaftar di tabel `devices`.
   - **Device Token** – khusus ESP32-CAM: dari halaman **Perangkat** di web (tombol *Buat Ulang Token*), atau `php artisan device:provision <device-id> --rotate`. Node sensor tidak memakai token.
   - **Laravel URL** – mis. `http://192.168.1.10:8000` (IP komputer tempat `php artisan serve`).
3. Klik **Save** → perangkat restart dan langsung konek.

Untuk **buka portal lagi** kapan pun: tahan tombol **BOOT** (GPIO0) sambil tekan reset.

## Catatan penting

- MQTT TLS default **insecure** (tanpa verifikasi sertifikat) agar praktis di jaringan lokal. Untuk produksi set `mqtt_insecure = 0` dan tambahkan `mqttSecureClient.setCACert(rootCA)` di kode.
- Opsi `mqtt_tls = 0` (port 1883, tanpa TLS) kini benar-benar memakai koneksi plain — firmware memilih client TLS/plain sesuai opsi portal.
- ESP32-CAM: hindari sensor analog di GPIO13 (ADC2 tidak berfungsi saat WiFi aktif) — sensor gas/suhu sebaiknya di Dev Module (GPIO34/35 = ADC1).
- Config device (threshold gas, interval telemetry, dll.) bisa diubah dari dashboard Laravel; perangkat ACK dengan event `config_applied`. Payload config dipublish **retained** oleh server, jadi perangkat yang offline saat push tetap menerima config terbaru begitu online kembali.
- Deteksi threshold gas dilakukan **di server** (Laravel mengevaluasi telemetry node) — firmware node tidak lagi mem-publish event `threshold_exceeded` lokal, sehingga tidak ada notifikasi dobel.
- ESP32-CAM menerapkan `capture_cooldown_sec` dari config: capture baru ditolak (event `capture_failed`) selama cooldown aktif sejak upload sukses terakhir.
- **Limitasi QoS**: PubSubClient hanya mendukung publish QoS 0 (tanpa PUBACK). Server subscribe dengan QoS 1 tetap menerima pesan ini, tetapi jika koneksi MQTT terputus tepat saat publish, pesan bisa hilang tanpa dicoba ulang. Telemetry berkala akan mengirim ulang data berikutnya; event penting (mis. `capture_failed`) tidak otomatis di-retry.

## Wiring Pinout Node Sensor (ESP32 Dev Module)

| Komponen | Pin ESP32 | Keterangan |
|---|---|---|
| Sensor DHT22 (Data) | **D4** (GPIO 4) | Sensor suhu & kelembapan |
| Sensor Gas MQ (AOUT) | **D34** (GPIO 34) | ADC1 analog input (aman saat WiFi aktif) |
| **Relay Kipas 1-Channel (IN)** | **D19** (GPIO 19) | Kontrol relay kipas sirkulasi, **Active LOW** |

### Petunjuk Pemasangan Relay Kipas D19:
- **VCC Relay** → Sambungkan ke pin **5V / VIN** ESP32 atau sumber daya 5V eksternal.
- **GND Relay** → Sambungkan ke **GND** ESP32 (hubungkan common ground jika memakai catu daya terpisah).
- **IN Relay** → Sambungkan ke pin **D19** (GPIO 19) ESP32.
- **Terminal Beban Kipas**:
  - Pasang kabel fasa/daya kipas secara seri melalui terminal **COM** (Common) dan **NO** (Normally Open) pada relay.
  - Saat relay aktif, kontak NO tertutup dan kipas berputar.
- **Logika Active LOW**:
  - Output ESP32 `LOW` (0V) → Relay Aktif → Kipas **ON**.
  - Output ESP32 `HIGH` (3.3V) → Relay Nonaktif → Kipas **OFF**.
  - Saat booting, pin D19 langsung diinisialisasi `HIGH` agar relay tidak terpicu sesaat.

### Kontrak MQTT Kontrol Kipas:
- **Topic Command**: `banana/<device_id>/command`
  - Payload: `{"action": "fan", "state": "on"|"off"|"toggle", "source": "manual"}`
- **Topic Telemetry**: `banana/<device_id>/telemetry`
  - Menyertakan field `"fan_state": "on" | "off"`
- **Topic Event**: `banana/<device_id>/event`
  - Saat relay berubah status, ESP32 mem-publish event `fan_state_changed`:
    `{"device_id": "...", "event_id": "...", "event_type": "fan_state_changed", "fan_state": "on"|"off", "source": "manual"}`

