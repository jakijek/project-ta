"""Cross-platform BananaSense ESP32-CAM simulator using real MQTT and HTTP calls."""

from __future__ import annotations

import argparse
import json
import os
import random
import ssl
import sys
import time
import uuid
from pathlib import Path

import httpx
import paho.mqtt.client as mqtt


def arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="BananaSense ESP32-CAM simulator")
    parser.add_argument("--mqtt-host", default=os.getenv("MQTT_HOST"))
    parser.add_argument("--mqtt-port", type=int, default=int(os.getenv("MQTT_PORT", "8883")))
    parser.add_argument("--mqtt-username", default=os.getenv("MQTT_USERNAME"))
    parser.add_argument("--mqtt-password", default=os.getenv("MQTT_PASSWORD"))
    parser.add_argument("--device-id", default=os.getenv("DEVICE_ID", "device01"))
    parser.add_argument("--device-token", default=os.getenv("DEVICE_TOKEN"))
    parser.add_argument("--laravel-url", default=os.getenv("LARAVEL_URL", "http://127.0.0.1:8000"))
    parser.add_argument("--sample-image", type=Path, default=os.getenv("SAMPLE_IMAGE"))
    parser.add_argument("--interval", type=int, default=5)
    parser.add_argument("--no-tls", action="store_true", help="Only for a trusted local development broker")
    parser.add_argument("--threshold-event", action="store_true")
    return parser.parse_args()


class Simulator:
    def __init__(self, args: argparse.Namespace) -> None:
        self.args = args
        self.boot_id = f"sim-{uuid.uuid4()}"
        self.seq = 0
        self.client = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id=f"bananasense-sim-{uuid.uuid4()}")
        self.client.username_pw_set(args.mqtt_username, args.mqtt_password)
        if not args.no_tls:
            self.client.tls_set(cert_reqs=ssl.CERT_REQUIRED)
        self.client.will_set(self.topic("status"), json.dumps(self.status("offline")), qos=1, retain=True)
        self.client.on_connect = self.on_connect
        self.client.on_message = self.on_message

    def topic(self, channel: str) -> str:
        return f"banana/{self.args.device_id}/{channel}"

    def status(self, value: str) -> dict[str, object]:
        return {
            "device_id": self.args.device_id,
            "status": value,
            "firmware_version": "simulator-1.0",
            "boot_id": self.boot_id,
            "simulation": True,
        }

    def on_connect(self, client: mqtt.Client, _userdata: object, _flags: object, reason_code: object, _properties: object) -> None:
        if getattr(reason_code, "value", reason_code) != 0:
            print(f"MQTT connection rejected: {reason_code}", file=sys.stderr)
            return
        client.subscribe(self.topic("command"), qos=1)
        client.publish(self.topic("status"), json.dumps(self.status("online")), qos=1, retain=True)
        print(f"Connected; listening on {self.topic('command')}")

    def on_message(self, _client: mqtt.Client, _userdata: object, message: mqtt.MQTTMessage) -> None:
        try:
            payload = json.loads(message.payload)
            if payload.get("action") == "capture":
                self.capture(str(payload["request_id"]))
        except (KeyError, ValueError, json.JSONDecodeError) as exc:
            print(f"Rejected command: {exc}", file=sys.stderr)

    def publish_event(self, event_type: str, **fields: object) -> None:
        payload = {
            "device_id": self.args.device_id,
            "event_id": str(uuid.uuid4()),
            "event_type": event_type,
            "occurred_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
            "simulation": True,
            **fields,
        }
        self.client.publish(self.topic("event"), json.dumps(payload), qos=1)

    def capture(self, request_id: str) -> None:
        self.publish_event("capture_started", request_id=request_id)
        if not self.args.sample_image or not self.args.sample_image.is_file() or not self.args.device_token:
            self.publish_event("capture_failed", request_id=request_id, severity="error", message="Simulator image or device token is missing.")
            return
        try:
            with self.args.sample_image.open("rb") as image:
                response = httpx.post(
                    f"{self.args.laravel_url.rstrip('/')}/api/device/v1/images",
                    headers={"Authorization": f"Bearer {self.args.device_token}"},
                    data={"device_id": self.args.device_id, "request_id": request_id, "source": "test"},
                    files={"image": (self.args.sample_image.name, image, "image/jpeg")},
                    timeout=30,
                )
            response.raise_for_status()
            print(f"Image accepted: {response.json()}")
        except (OSError, httpx.HTTPError) as exc:
            self.publish_event("upload_failed", request_id=request_id, severity="error", message=str(exc)[:500])

    def run(self) -> None:
        self.client.connect(self.args.mqtt_host, self.args.mqtt_port, keepalive=20)
        self.client.loop_start()
        if self.args.threshold_event:
            self.publish_event("threshold_exceeded", severity="warning")
        try:
            while True:
                self.seq += 1
                payload = {
                    "device_id": self.args.device_id,
                    "boot_id": self.boot_id,
                    "seq": self.seq,
                    "temperature_c": round(27.5 + random.uniform(-0.5, 0.5), 2),
                    "humidity_pct": round(72 + random.uniform(-2, 2), 2),
                    "gas_adc": random.randint(360, 430),
                    "rssi_dbm": random.randint(-70, -50),
                    "uptime_s": self.seq * self.args.interval,
                    "simulation": True,
                }
                self.client.publish(self.topic("telemetry"), json.dumps(payload), qos=1)
                time.sleep(self.args.interval)
        except KeyboardInterrupt:
            self.client.publish(self.topic("status"), json.dumps(self.status("offline")), qos=1, retain=True).wait_for_publish()
        finally:
            self.client.disconnect()
            self.client.loop_stop()


def main() -> int:
    args = arguments()
    missing = [name for name in ("mqtt_host", "mqtt_username", "mqtt_password") if not getattr(args, name)]
    if missing:
        print(f"Missing required configuration: {', '.join(missing)}", file=sys.stderr)
        return 2
    Simulator(args).run()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
