#!/usr/bin/env python3
"""
BananaSense Webcam Agent
========================
USB webcam sebagai pengganti/saudara ESP32-CAM. Perilaku disamakan dengan
firmware BananaSenseCam:

  - Konek MQTT (TLS/plain), publish status retained + Last Will (offline)
  - Subscribe topic `banana/<device_id>/command` dan `banana/<device_id>/config`
  - Saat dapat command {"action":"capture"} -> ambil frame webcam -> upload JPEG
    ke Laravel `POST /api/device/v1/images` (multipart, Bearer token)
  - Publish event capture_started / capture_failed / upload_failed ke topic `event`

Cara pakai:
  1. Isi config.json (device_id, device_token, MQTT, laravel_url)
  2. pip install -r requirements.txt
  3. python webcam_agent.py

Device record harus dibuat dulu di server (php artisan device:provision),
sama seperti ESP32-CAM.
"""

import json
import ssl
import sys
import time
import uuid
from pathlib import Path

import cv2
import requests
import paho.mqtt.client as mqtt

CONFIG_PATH = Path(__file__).with_name("config.json")


def load_config():
    with open(CONFIG_PATH, "r", encoding="utf-8") as f:
        return json.load(f)


cfg = load_config()
DEVICE_ID = cfg["device_id"]
TOPIC = lambda ch: f"banana/{DEVICE_ID}/{ch}"  # noqa: E731

camera = None
camera_failed = False
publish_client = None  # dipakai untuk publish dari callback


def log(msg):
    print(f"[{time.strftime('%H:%M:%S')}] {msg}", flush=True)


# ======================= CAMERA =======================

def init_camera():
    global camera
    index = int(cfg.get("camera_index", 0))
    cam = cv2.VideoCapture(index, cv2.CAP_DSHOW if sys.platform == "win32" else cv2.CAP_ANY)
    cam.set(cv2.CAP_PROP_FRAME_WIDTH, int(cfg.get("frame_width", 1280)))
    cam.set(cv2.CAP_PROP_FRAME_HEIGHT, int(cfg.get("frame_height", 720)))
    if not cam.isOpened():
        return False
    # buang beberapa frame awal (auto-exposure)
    for _ in range(5):
        cam.read()
    camera = cam
    return True


def grab_jpeg():
    ok, frame = camera.read()
    if not ok or frame is None:
        return None
    quality = int(cfg.get("jpeg_quality", 85))
    ok, buf = cv2.imencode(".jpg", frame, [cv2.IMWRITE_JPEG_QUALITY, quality])
    return buf.tobytes() if ok else None


# ======================= EVENT =======================

def publish_event(event_type, severity, message):
    if publish_client is None:
        return
    payload = json.dumps({
        "event": event_type,
        "severity": severity,
        "message": message,
        "at": int(time.time()),
    })
    publish_client.publish(TOPIC("event"), payload, qos=1)


# ======================= UPLOAD =======================

def upload_photo(jpeg_bytes, request_id, source):
    url = cfg["laravel_url"].rstrip("/") + "/api/device/v1/images"
    files = {"image": ("capture.jpg", jpeg_bytes, "image/jpeg")}
    data = {"device_id": DEVICE_ID, "source": source}
    if request_id:
        data["request_id"] = request_id
    try:
        resp = requests.post(
            url,
            files=files,
            data=data,
            headers={"Authorization": f"Bearer {cfg['device_token']}"},
            timeout=30,
        )
        log(f"Upload -> {url} HTTP {resp.status_code}")
        return resp.status_code == 202
    except requests.RequestException as exc:
        log(f"Upload error: {exc}")
        return False


def do_capture(request_id, source):
    global camera_failed
    publish_event("capture_started", "info", "webcam capture requested")
    if camera is None:
        if camera_failed or not init_camera():
            camera_failed = True
            publish_event("capture_failed", "error", "webcam not available")
            return
        camera_failed = False
    jpeg = grab_jpeg()
    if jpeg is None:
        publish_event("capture_failed", "error", "webcam frame grab failed")
        return
    if not upload_photo(jpeg, request_id, source):
        publish_event("upload_failed", "error", "HTTP upload to Laravel failed")


# ======================= MQTT =======================

def on_connect(client, userdata, flags, reason_code, properties=None):
    log(f"MQTT connected: {reason_code}")
    client.subscribe(TOPIC("command"), qos=1)
    client.subscribe(TOPIC("config"), qos=1)
    publish_status(client, True)


def on_disconnect(client, userdata, *args):
    log("MQTT disconnected, reconnecting...")


def on_message(client, userdata, msg):
    try:
        payload = json.loads(msg.payload.decode("utf-8"))
    except (ValueError, UnicodeDecodeError):
        return
    topic = msg.topic

    if topic == TOPIC("command") and payload.get("action") == "capture":
        request_id = payload.get("request_id", "")
        source = payload.get("source", "test")
        if source not in ("manual", "threshold", "test"):
            source = "test"
        do_capture(request_id, source)

    elif topic == TOPIC("config"):
        # settings sinkron dari server; webcam agent tidak punya threshold sendiri,
        # trigger tetap diputuskan server, jadi cukup log saja.
        log(f"Config received (version {payload.get('version', '?')}): {payload}")


def publish_status(client, online):
    payload = json.dumps({
        "online": online,
        "firmware": "webcam-agent/1.0",
        "uptime_s": int(time.time()),
        "device_id": DEVICE_ID,
    })
    client.publish(TOPIC("status"), payload, qos=1, retain=True)


def build_client():
    client_id = f"bananasense-webcam-{DEVICE_ID}-{uuid.uuid4().hex[:8]}"
    lwt = json.dumps({"online": False, "device_id": DEVICE_ID})
    client = mqtt.Client(
        mqtt.CallbackAPIVersion.VERSION2,
        client_id=client_id,
        clean_session=True,
    )
    client.username_pw_set(cfg["mqtt_user"], cfg["mqtt_pass"])
    client.will_set(TOPIC("status"), lwt, qos=1, retain=True)
    client.on_connect = on_connect
    client.on_disconnect = on_disconnect
    client.on_message = on_message

    if cfg.get("mqtt_tls", True):
        if cfg.get("mqtt_insecure", True):
            client.tls_set(cert_reqs=ssl.CERT_NONE)
            client.tls_insecure_set(True)
        else:
            client.tls_set()
    return client


# ======================= MAIN =======================

def main():
    global publish_client
    if not all([cfg.get("mqtt_host"), cfg.get("mqtt_user"), cfg.get("device_token")]):
        print("ERROR: lengkapi config.json dulu (mqtt_host, mqtt_user, device_token, dll).")
        sys.exit(1)
    if "GANTI_" in cfg.get("device_token", ""):
        print("ERROR: device_token masih placeholder, jalankan "
              "`php artisan device:provision` di server dan salin tokennya.")
        sys.exit(1)

    if init_camera():
        log("Webcam initialized")
    else:
        log("WARNING: webcam belum tersedia sekarang; agent tetap jalan dan "
            "akan coba buka kamera saat ada perintah capture.")

    client = build_client()
    publish_client = client
    client.connect(cfg["mqtt_host"], int(cfg.get("mqtt_port", 8883)), keepalive=30)
    client.loop_start()

    heartbeat = 30
    last_beat = 0.0
    try:
        while True:
            time.sleep(1)
            if time.time() - last_beat >= heartbeat:
                last_beat = time.time()
                publish_status(client, True)
    except KeyboardInterrupt:
        log("Stopping...")
    finally:
        client.loop_stop()
        client.disconnect()
        if camera is not None:
            camera.release()


if __name__ == "__main__":
    main()
