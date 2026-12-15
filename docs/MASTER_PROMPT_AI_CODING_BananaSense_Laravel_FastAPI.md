# MASTER PROMPT - BUILD BANANASENSE (LARAVEL + PYTHON FASTAPI)

Copy this entire prompt into your coding agent (GPT Codex, Claude Code, Cursor, etc.). Place the PRD and available assets inside the repository before running the agent.

---

You are a senior full-stack Laravel engineer, Python computer-vision engineer, IoT integration engineer, QA engineer, and pragmatic DevOps engineer. Your assignment is to **implement real, runnable BananaSense software**, not to produce another mockup, pseudocode, or only a plan.

## A. Project and mandatory context

Product: **BananaSense - IoT Banana Ripeness Monitoring System**.

The user develops on **native Windows first**, tests everything locally, and only after successful tests deploys to **Ubuntu VPS managed by aaPanel**. This local-first constraint is mandatory. Docker, WSL, Redis, Kubernetes, microservices orchestration, and cloud AI are NOT required for the MVP.

Available source assets (inspect actual files before modifying anything):

1. `docs/PRD_BananaSense_Laravel_Python_Local_First.md` - authoritative product requirements document. If the PRD is in the repository root or another location, find and read it.
2. `reference/bananasense_prototype(1).html` (or `bananasense_prototype(1).html` in the root) - existing polished interactive UI prototype. Preserve its visual language, responsive behavior, information architecture, and Indonesian copy. It currently contains simulated data and simulated button actions. Replace these with real Laravel-backed behavior.
3. `ai-service/models/weights.pt` (or an uploaded `weights.pt`) - existing Ultralytics checkpoint. **Do not retrain it**. Verify actual model task, class names, package compatibility, and inference behavior at runtime. Do not invent accuracy metrics or inference results.

If an asset is missing, clearly identify which file is missing and continue implementing everything not blocked by it. Never silently generate a fake YOLO model or substitute a hosted API.

**Hard constraints:**
- Backend: Laravel, PostgreSQL, Laravel Blade, Vite, modular JS/Alpine where useful.
- Auth: Laravel Breeze Blade when compatible with selected Laravel version; otherwise an official supported Laravel starter kit with equivalent Blade/session-based auth. Explain the choice.
- AI: Python 3.11 or 3.12, FastAPI, Ultralytics, PyTorch, Pillow. CPU-first; CUDA optional later.
- Communication: HiveMQ MQTT TLS for telemetry, status, config, and capture commands. ESP32-CAM image uploads use HTTP multipart to Laravel, NOT MQTT image payloads.
- Inference must run locally in Python, called by Laravel over `http://127.0.0.1:8100`. Never call Roboflow Hosted API, external inference endpoints, or paid AI services.
- Queue: Laravel database queue initially, with separate `queue:work` process; Redis is optional, not mandatory.
- Frontend: Indonesian language, responsive, professional scientific/agritech look. Avoid generic AI dashboard redesigns, excessive gradients, emoji-heavy interfaces, fake 3D art, and fabricated metrics.
- Deployability: environment-driven configuration; no hardcoded `C:\\` paths, Linux-only commands in the Windows quickstart, or fixed production domains.
- Security: CSRF/session auth, device token, internal service token, private image storage, file validation, rate limits, proper errors, no plaintext secrets in source or browser.

## B. First action: inspect, plan briefly, then implement

Before creating files:
1. Inspect repository tree, existing HTML prototype, installed PHP/Composer/Node/Python/PostgreSQL availability, and whether `weights.pt` exists.
2. Detect actual PHP version, compatible Laravel version, and Python version. Select compatible dependencies and record them.
3. Inspect the checkpoint safely and load only if it is trusted by the user; `.pt` files can invoke Python pickle behavior. Confirm `YOLO(weights_path)` works with the selected Ultralytics version, confirm `model.task == 'detect'` and `model.names`. If it is a classification checkpoint instead, report the mismatch and adjust only with explicit evidence, never pretend it has bounding boxes.
4. Show a short implementation plan and immediately execute it in phases. Do not stop after the plan unless there is a genuine blocking decision or credential.
5. Do not overwrite existing work without inspecting it. Do not delete the reference HTML.

## C. Target repository layout

```text
bananasense/
  backend/                      # Laravel project
    app/
      Console/Commands/         # MQTT listener, optional health tools
      Http/Controllers/
      Http/Middleware/
      Http/Requests/
      Jobs/
      Models/
      Services/                 # AI, MQTT, telemetry, capture, notifications
    database/migrations/
    database/seeders/
    resources/views/
    resources/js/
    resources/css/
    routes/web.php
    routes/api.php
    tests/
    .env.example
  ai-service/
    app/
      main.py
      config.py
      model_service.py
      schemas.py
      image_utils.py
    models/weights.pt           # User-provided, gitignored
    tests/
    requirements.txt
    .env.example
  reference/
    bananasense_prototype(1).html
  tools/
    mqtt_simulator.py
    capture_simulator.py
  scripts/
    start-local.ps1             # Optional helper; do not require admin rights
  docs/
    PRD_BananaSense_Laravel_Python_Local_First.md
    API_CONTRACT.md
    MQTT_CONTRACT.md
    LOCAL_WINDOWS.md
    DEPLOY_UBUNTU_AAPANEL.md
    TEST_PLAN.md
  README.md
  .gitignore
```

Adapt to the existing repo if one already exists; do not create duplicate Laravel projects.

## D. Phase 1 - Implement Python FastAPI inference service

Implement **real code**, not placeholders:

- Python virtualenv-compatible requirements, pinned to versions confirmed to load `weights.pt` on the user's Python environment. Document any required CPU PyTorch installation command separately if platform-specific.
- `.env.example` containing `MODEL_PATH=./models/weights.pt`, `INFERENCE_DEVICE=cpu`, `INFERENCE_CONFIDENCE=0.45`, `MAX_UPLOAD_MB=10`, `INTERNAL_API_TOKEN=`, `HOST=127.0.0.1`, `PORT=8100`.
- `GET /health` returns `status`, `model_loaded`, `model_name`, `model_task`, `class_names`; return 503 if model cannot load, and never claim healthy when weights are missing.
- `POST /predict` accepts multipart `image` and optional `confidence` and `request_id`, with `X-Internal-Token` validation; limit size to 10 MB, validate image bytes and decoded pixels, correct EXIF orientation, reject malformed files, never accept arbitrary local file paths from HTTP input.
- Load the model once per worker process, not once per request. Default to CPU; optional CUDA selected by env.
- Return JSON with original image dimensions, model metadata/version, inference_ms, object list (`class_id`, raw `class_name`, `confidence`, bbox `x1/y1/x2/y2` in original pixel coordinates), per-class counts, total object count, dominant class and confidence. If no boxes, return `unknown` with 0 objects.
- Dominant class rule: highest count; if tied, higher mean confidence; deterministic tie-break.
- Optional annotated JPEG base64 field (or a clearly documented accurate bbox-overlay alternative). Ensure Laravel can render original vs annotated without fabricated rectangles.
- Do not hardcode class_id ordering. Read `model.names` and expose raw labels; map known raw labels to Indonesian UI labels separately (`freshripe`, `freshunripe`, `overripe`, `ripe`, `rotten`, `unripe` only if present).
- Use structured error responses and appropriate HTTP status codes. Do not leak stack traces or internal paths to clients.
- Add pytest tests for valid schema with mocked model, no detections, bad token, bad image, missing model, invalid confidence, bbox validation. If a real sample image and weights exist, run a real smoke test and report the actual outcome.

Python JSON contract example (illustrative only; never show it as a real inference result):

```json
{
  "request_id": "request-uuid",
  "model": {"name": "weights.pt", "task": "detect", "version": "model-sha256-short"},
  "image": {"width": 640, "height": 480},
  "summary": {"dominant_class": "ripe", "dominant_confidence": 0.92, "total_objects": 2, "counts": {"ripe": 2}},
  "objects": [
    {"class_id": 3, "class_name": "ripe", "confidence": 0.94,
     "bbox": {"x1": 30, "y1": 40, "x2": 250, "y2": 300}}
  ],
  "annotated_image": null,
  "inference_ms": 140.0
}
```

## E. Phase 2 - Laravel foundation and PostgreSQL

Implement:
- A compatible Laravel application with Blade auth and profile/password reset/email verification. Use `MAIL_MAILER=log` locally so password-reset links can be tested without SMTP. Make public registration configurable or disable it in production unless requested.
- PostgreSQL connection, migrations, factories, seeders, Eloquent relationships, form requests, policies, routes, controllers, services, and queue jobs.
- Tables and fields from the PRD: `users`, `devices`, `device_latest_states`, `sensor_readings`, `device_settings`, `capture_requests`, `detections`, `detection_objects`, `device_events`, `notification_logs`, `app_settings`.
- Seed one device with `mqtt_key=device01`, display name `ESP32-CAM 01`, optional `hardware_id=banana-device-01`. Generate a strong random device upload token through a CLI command; store only its hash in DB; print it once to the local operator and never seed a public static token.
- Store uploaded images in a private disk path and serve only via authorized Laravel controller routes. Protect image download and delete. Do not rely on a public storage symlink for private images.
- Use a database queue; `ProcessBananaDetection` job reads the saved image, calls the internal FastAPI URL using a configured token, validates the JSON response, stores detection objects, summary and optional annotated image, and updates status `queued -> processing -> completed` or `failed`.
- Use bounded HTTP timeouts and queue retries/backoff. Do not lose original images if Python is offline. Provide a retry action with authorization and idempotent status handling.
- Implement session-authenticated `POST /detections/upload` returning 202, `GET /api/detections/{id}/status`, list/history/detail/filter/pagination, and private image routes.
- Manual upload without an ESP32 must work. Its sensor snapshot must be `null`, not invented temperature/gas values.
- Implement a useful `/health` or admin health view reporting actual DB/AI/MQTT states, with `not_configured` distinct from `disconnected`.
- Use Form Requests, Services, Jobs and tests; avoid placing all business logic in one controller.

## F. Phase 3 - Integrate existing HTML prototype into real Blade UI

The provided HTML prototype is the **visual source of truth**. Keep its layout, spacing, typography, warm neutral/yellow/green palette, sidebar, mobile navigation, banana visual style, cards, and Indonesian labels as much as possible.

Implement these routes and pages:
- Public landing.
- Login, register, forgot password, reset password, email verification.
- Authenticated dashboard with temperature, humidity, gas ADC, device online status, actual last seen, Chart.js history (1h, 6h, 24h, 7d), latest YOLO detection, request capture, manual upload, recent activity.
- Detection history with search, date, class, source, status filters and pagination.
- Detection detail with original vs annotated view, real bbox overlays or stored annotated JPEG, per-object table, confidence, snapshot, retry, download, delete.
- Devices list and one device detail, settings tabs (general, sensor/threshold, camera, network, MQTT, system).
- Global settings (AI threshold, retention, notifications), profile, about, notification panel.

Important UX rules:
- No hardcoded sensor values or fake latest detection in production UI. Empty states must be honest.
- Use real request/response statuses instead of fake percentage progress bars or `setInterval` animations that pretend to run inference.
- If device is offline, disable capture with clear explanation.
- If Python is down, show actionable error and preserve uploaded image for retry.
- If Wi-Fi/MQTT remote configuration, restart, or factory reset is unsupported by firmware, show read-only/disabled controls with explanation, not fake success toasts.
- Charts must label units properly; do not put temperature, humidity and ADC on a single unlabeled scale.
- Ensure mobile layout, keyboard focus, form errors, loading states, and accessibility.
- Prefer Blade components and small JS modules over copying the prototype's monolithic `innerHTML` router or global inline onclick handlers.

## G. Phase 4 - MQTT integration and device simulator

Use a maintained PHP MQTT client and a dedicated long-running Artisan command, for example `php artisan mqtt:listen`:
- Connect to HiveMQ TLS using `.env` credentials, validate certificates, unique client ID, reconnect with bounded exponential backoff, resubscribe on reconnect, and graceful shutdown where supported.
- Subscribe to `banana/+/telemetry`, `banana/+/status`, `banana/+/event` only as allowed by broker ACL.
- Validate JSON schemas, numeric ranges, device identity, and event types. Never trust unrecognized devices. Log invalid payloads without crashing the worker.
- Upsert `device_latest_states` on each valid telemetry message; insert `sensor_readings` once per 60-second bucket per device (deterministic downsampling), keeping `received_at` server time.
- Derive online/offline using last_seen timeout (e.g. 20 seconds) plus LWT/heartbeat, avoiding stale retained-online messages.
- Implement a publisher service for `banana/{mqtt_key}/command` and `banana/{mqtt_key}/config`.
- Create `POST /devices/{id}/capture` that verifies online/not busy, creates a UUID `capture_request`, publishes `{action:"capture",request_id,source:"manual"}`, returns 202, and tracks actual ACK/upload/processing/completion/timeout.
- Implement authenticated `POST /api/device/v1/images` with Bearer device token, multipart image, device_id, source, optional request_id, optional sensor snapshot. Validate that request_id belongs to device, enforce idempotency, save image, enqueue inference, return 202.
- Handle events `capture_started`, `capture_failed`, `threshold_exceeded`, `config_applied`, and upload errors. Deduplicate by event_id and request_id.
- Implement device settings persistence with desired/applied config versions; UI shows pending until firmware ACK, and timeout/failure if no ACK.
- Write a Python CLI simulator or other simple cross-platform tool that (a) publishes telemetry and status to HiveMQ, (b) listens for capture commands, (c) uploads a provided sample JPEG to Laravel using the device token, and (d) can simulate offline and threshold events. Mark all simulator-origin data as simulation/test.
- MQTT must be optional for testing the manual upload path: no broker credentials should not prevent Laravel and Python from starting.

MQTT topics:

```text
banana/device01/telemetry
banana/device01/status
banana/device01/command
banana/device01/config
banana/device01/event
```

Sample telemetry:

```json
{"device_id":"device01","boot_id":"boot-001","seq":120,"temperature_c":27.8,"humidity_pct":72.4,"gas_adc":384,"rssi_dbm":-61,"uptime_s":8100}
```

Sample capture command:

```json
{"action":"capture","request_id":"UUID","source":"manual","requested_at":"ISO-8601 UTC"}
```

## H. Phase 5 - Thresholds, Telegram, reliability

- Store threshold settings (`gas_trigger_threshold`, `gas_reset_threshold`, `trigger_duration_sec`, `capture_cooldown_sec`, `telemetry_interval_sec`) with validation, including reset threshold < trigger threshold.
- Backend receives and records threshold events and captured images. The real-time decision to trigger the camera is performed by ESP32 firmware when integrated, not by assuming that Laravel can always command an offline device.
- Avoid repeated captures/notifications using event_id, request_id, cooldown, and unique constraints.
- Implement Telegram Bot API via Laravel notifications/service with `.env` bot token and chat ID, test notification, selectable events (gas warning, device offline, detection completed, rotten class, inference error), queueing, logging and dedup.
- Do not send Telegram if credentials are missing; UI should say `not configured`.
- Add scheduled capture timeout cleanup, stale-device detection, and optional retention cleanup. All tasks must be idempotent.

## I. Phase 6 - Tests and documentation

Create and actually run, when dependencies/environment allow:

**Laravel tests**
1. Guest cannot access dashboard/private images.
2. Manual upload valid JPG returns 202; invalid MIME/oversize rejected.
3. Mock FastAPI response persists objects and summary; FastAPI unavailable marks failed and can retry.
4. Device upload without token -> 401; wrong device/request_id -> rejected.
5. Duplicate request_id does not create duplicate detections.
6. MQTT telemetry updates latest state and downsampled history correctly.
7. Capture request publishes correct JSON; offline/busy rejected; timeout transitions work.
8. Config stays pending until ACK.
9. Notification dedup and error logging.

**Python tests**
1. Health ready/unready reflects actual model state.
2. Internal token required.
3. Valid image response conforms to schema.
4. Empty result is unknown, not fake.
5. Corrupt/oversize image and invalid confidence rejected.
6. Bounding boxes are in original pixel coordinates and within bounds.

**Documentation**
- `README.md`: architecture, prerequisites, quick start, directory map, services and troubleshooting.
- `docs/LOCAL_WINDOWS.md`: native Windows PowerShell commands to install dependencies, create PostgreSQL DB, set env, migrate, seed, start Laravel, Vite, queue worker, scheduler, MQTT listener, FastAPI, run tests. Include how to view password reset mail in logs.
- `docs/API_CONTRACT.md`: routes, auth, request/response, statuses, errors, idempotency.
- `docs/MQTT_CONTRACT.md`: topics, JSON examples, QoS, retained/LWT, ACK, configuration versioning.
- `docs/DEPLOY_UBUNTU_AAPANEL.md`: Nginx/aaPanel document root `backend/public`, PHP-FPM, PostgreSQL, venv, systemd units for FastAPI, queue worker, MQTT listener, cron for Laravel scheduler, TLS/HTTPS, file permissions, backup and smoke tests. FastAPI must bind `127.0.0.1` only.
- `docs/TEST_PLAN.md`: test cases and measured results; distinguish executed tests from tests not run.
- `.env.example` for both services with no real secrets.

## J. Windows-first local commands and networking requirements

Generate accurate PowerShell instructions for the actual installed versions. The expected shape is:

```powershell
# Python service, terminal 1
cd ai-service
py -3.11 -m venv .venv
.\.venv\Scripts\python.exe -m pip install -r requirements.txt
.\.venv\Scripts\python.exe -m uvicorn app.main:app --host 127.0.0.1 --port 8100

# Laravel, terminal 2
cd backend
composer install
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000

# Frontend, terminal 3
cd backend
npm install
npm run dev

# Laravel queue, terminal 4
cd backend
php artisan queue:work --tries=3 --timeout=120

# MQTT listener, terminal 5 (only when HiveMQ env configured)
cd backend
php artisan mqtt:listen

# Scheduler, terminal 6
cd backend
php artisan schedule:work
```

These are target examples, not a substitute for checking project-specific commands and prerequisites. If migrations require `queue`/`cache` tables, generate them properly. If the checkpoint needs a specific Python or Ultralytics version, adapt and document the exact working combination.

For physical ESP32 testing on the same Wi-Fi/LAN, Laravel may temporarily listen on `0.0.0.0:8000` and Windows Firewall must allow inbound access. Configure ESP32 HTTP upload to `http://<WINDOWS_PC_LAN_IP>:8000/api/device/v1/images`. **Never set ESP32 upload URL to `127.0.0.1`**, because that points back to the ESP32 itself. Keep Python bound to PC loopback. In production, use the public HTTPS domain instead.

## K. Security and correctness rules

- No hardcoded passwords, MQTT credentials, Telegram bot tokens, internal AI tokens, device tokens, or production URLs.
- Never expose `.env`, model files, private images, Python port 8100, or database to the public web.
- Validate file signatures and decoded images, not only file extensions; limit image size and decoded dimensions; prevent path traversal.
- Use CSRF for browser session routes, proper authorization for private data, rate limits for capture/upload, secure password hashing, and hashed device tokens.
- Laravel `APP_DEBUG=false` in production; detailed errors go to logs, not API clients.
- Use UTC in DB, display Asia/Jakarta in UI.
- Gas values are raw ADC/VOC-relative values; do not label them ethylene ppm without calibration and a suitable sensor.
- Never claim model accuracy, successful tests, MQTT connectivity, or actual device readings without evidence.
- No fake `setTimeout`/`setInterval` completion flow. Poll real job status; mock/simulator data only in an explicitly labeled development mode.
- Keep code maintainable and testable, with services, dependency injection, validation, error handling and migrations.
- Do not introduce extra frameworks, AI chatbots, live streaming, billing, or firmware OTA beyond the PRD.

## L. Definition of Done

You may call the software MVP complete only when:

1. Both services start on native Windows using documented commands.
2. Python health reports actual model status; a real checkpoint + sample image can be used for a smoke test if available.
3. Authenticated manual upload reaches FastAPI, stores real results in PostgreSQL, and renders real history/detail.
4. MQTT simulator can publish telemetry and complete capture request -> image upload -> inference -> UI flow.
5. Offline, invalid image, wrong token, timeout, duplicate request, and AI unavailable scenarios behave correctly.
6. UI matches the existing BananaSense prototype closely and works on mobile.
7. Tests are executed and their pass/fail/skipped status is reported honestly.
8. Windows setup and Ubuntu aaPanel deployment guides are complete and environment-specific.

## M. Required reporting format while coding

After each phase, respond concisely with:

- **Implemented:** exact files/modules created or modified.
- **Commands executed:** exact commands and actual output summary.
- **Tests:** pass/fail/skipped and why; never invent success.
- **Blockers:** missing checkpoint, sample image, broker credentials, database, hardware, etc.
- **Next action:** what you will implement immediately next.

Do not stop at architecture diagrams or a TODO list. **Start by inspecting the existing repository and assets, then implement Phase 1 and Phase 2, and continue through the remaining phases where possible.** If you cannot execute an external dependency due to missing user credentials/hardware, implement a proper configurable integration and simulator, and explicitly label the unverified parts.

---

**User's immediate objective:** a working BananaSense Laravel + Python application on Windows, validated with a real `weights.pt` model and sample banana images, with a clean path to Ubuntu VPS + aaPanel deployment later.
