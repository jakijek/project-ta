# Webcam Agent BananaSense

USB webcam (laptop/PC) sebagai sumber gambar pengganti ESP32-CAM. Perilaku
disamakan persis dengan firmware `firmware/esp32-cam`: konek MQTT, tunggu
perintah `capture` (manual dari dashboard, atau otomatis dari trigger
threshold DHT22/gas), lalu upload JPEG ke Laravel.

Karena agent ini hanya klien MQTT + HTTP, dia bisa jalan di komputer mana pun
(laptop dev, PC/mini-PC dekat rak pisang) dan mengirim ke server mana pun
(local saat dev, VPS saat produksi) — cukup ganti `laravel_url` dan kredensial
MQTT di `config.json`.

## Struktur

```
webcam-agent/
├── webcam_agent.py    # agent utama
├── config.json        # konfigurasi (device, MQTT, Laravel URL, kamera)
└── requirements.txt   # dependensi Python
```

## Setup

1. Buat device record di server (sama seperti ESP32-CAM):

   ```
   php artisan device:provision
   ```

   Catat `device_id` (mqtt_key, mis. `webcam01`) dan `device_token`.

2. Install dependensi (disarankan venv):

   ```
   cd webcam-agent
   python -m venv .venv
   .venv\Scripts\activate        # Windows
   pip install -r requirements.txt
   ```

3. Edit `config.json`:

   - `device_id` / `device_token` — dari langkah 1
   - `mqtt_host` / `mqtt_user` / `mqtt_pass` — sama dengan yang dipakai
     firmware ESP32 (mis. HiveMQ Cloud). **Gunakan token/device yang berbeda
     dari ESP32-CAM** — satu device_id = satu perangkat.
   - `laravel_url` — `http://127.0.0.1:8000` saat dev, `https://domain-vps`
     saat produksi
   - `camera_index` — biasanya `0`; kalau ada beberapa webcam, coba `1`, `2`, dst.

4. Jalankan:

   ```
   python webcam_agent.py
   ```

## Cara kerja

- Subscribe `banana/<device_id>/command` — saat dashboard/trigger kirim
  `{"action":"capture","request_id":"...","source":"manual|threshold|test"}`,
  agent mengambil frame webcam dan upload ke `POST /api/device/v1/images`.
- Subscribe `banana/<device_id>/config` — menerima sinkronisasi setting dari
  server (di-log saja; keputusan trigger tetap di sisi server).
- Publish `banana/<device_id>/status` (retained, dengan Last Will offline)
  dan `banana/<device_id>/event` (`capture_started`, `capture_failed`,
  `upload_failed`) — sama seperti ESP32-CAM.
- Heartbeat status tiap 30 detik supaya dashboard menandai perangkat online.

## Threshold trigger

Tidak ada yang perlu diatur di agent: trigger threshold (DHT22 / gas / salah
satu / keduanya) dievaluasi di server Laravel, yang lalu menerbitkan command
`capture` dengan `source: "threshold"` ke topic perangkat — baik ke ESP32-CAM
maupun webcam agent ini. Webcam agent cukup online di MQTT.

## Produksi (VPS)

Agent ini TIDAK jalan di VPS — dia jalan di komputer tempat webcam menancap:

- Windows: `python webcam_agent.py` (atau buat shortcut / Task Scheduler)
- Linux: `python3 webcam_agent.py` (atau systemd unit sederhana):

  ```ini
  # /etc/systemd/system/bananasense-webcam.service
  [Unit]
  Description=BananaSense Webcam Agent
  After=network-online.target

  [Service]
  WorkingDirectory=/opt/bananaripes/webcam-agent
  ExecStart=/usr/bin/python3 /opt/bananaripes/webcam-agent/webcam_agent.py
  Restart=always
  RestartSec=10
  User=bananasense

  [Install]
  WantedBy=multi-user.target
  ```

Ubah `laravel_url` ke alamat VPS dan pastikan MQTT cloud bisa dijangkau dari
jaringan komputer tersebut.
