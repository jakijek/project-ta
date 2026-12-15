/**
 * BananaSense - ESP32-CAM (AI-Thinker) firmware
 *
 * Fitur:
 *  - Config portal (WiFiManager): WiFi, MQTT, device token, Laravel URL diisi via browser
 *  - MQTT ke HiveMQ: telemetry, status (LWT retained), event, subscribe command & config
 *  - Capture on demand: kirim JPEG ke Laravel /api/device/v1/images (Authorization: Bearer <token>)
 *  - Settings sinkron dari topic config (telemetry + cooldown; versi + ACK config_applied)
 *  - Sensor gas/suhu ditangani ESP32 DEV module (BananaSenseNode), bukan board ini
 *
 * Board (Arduino IDE): "AI Thinker ESP32-CAM" (esp32 by Espressif)
 * Library: WiFiManager (tzapu), PubSubClient (knolleary), ArduinoJson (Benoit Blanchon)
 *
 * Cara pakai:
 *  1. Upload, buka Serial Monitor 115200
 *  2. Hubungkan HP/laptop ke WiFi "BananaSense-Setup" (password: bananasense)
 *  3. Isi semua kolom (MQTT host/port/user/pass, Device ID, Device Token, Laravel URL)
 *  4. Simpan -> perangkat restart dan berjalan. Tombol BOOT saat reset = buka portal lagi.
 */
#include <WiFiManager.h>   // https://github.com/tzapu/WiFiManager
#include <PubSubClient.h>  // https://github.com/knolleary/PubSubClient
#include <WiFiClientSecure.h>
#include <WiFiClient.h>
#include <HTTPClient.h>
#include <ArduinoJson.h>
#include <Preferences.h>
#include <esp_camera.h>
#include <time.h>

// ======================= PIN (AI-Thinker ESP32-CAM) =======================
#define PWDN_GPIO_NUM     32
#define RESET_GPIO_NUM    -1
#define XCLK_GPIO_NUM      0
#define SIOD_GPIO_NUM     26
#define SIOC_GPIO_NUM     27
#define Y9_GPIO_NUM       35
#define Y8_GPIO_NUM       34
#define Y7_GPIO_NUM       39
#define Y6_GPIO_NUM       36
#define Y5_GPIO_NUM       21
#define Y4_GPIO_NUM       19
#define Y3_GPIO_NUM       18
#define Y2_GPIO_NUM        5
#define VSYNC_GPIO_NUM    25
#define HREF_GPIO_NUM     23
#define PCLK_GPIO_NUM     22

#define CONFIG_BTN_PIN     0   // tombol BOOT: tahan saat reset = buka config portal
#define STATUS_LED_PIN    33   // LED merah bawaan (aktif LOW)

// ---- Sensor opsional (aktifkan dengan menghapus komentar) ----
// #define ENABLE_DHT          // DHT22 pada DHT_PIN (GPIO13) HANYA untuk telemetry tambahan.
// Sensor gas/suhu sebaiknya memakai ESP32 DEV module (BananaSenseNode) via ADC1 (GPIO34/35).
#ifdef ENABLE_DHT
  #include <DHT.h>
  #define DHT_PIN   13
  #define DHT_TYPE  DHT22
  DHT dht(DHT_PIN, DHT_TYPE);
#endif

// ======================= STATE =======================
Preferences prefs;
WiFiClientSecure mqttSecureClient;
WiFiClient mqttPlainClient;
WiFiClientSecure httpSecureClient;
WiFiClient httpPlainClient;
PubSubClient mqtt(mqttSecureClient);

WiFiManager wm;               // Global agar halaman konfigurasi bisa diproses di loop()
WiFiManagerParameter* p_host  = nullptr;
WiFiManagerParameter* p_port  = nullptr;
WiFiManagerParameter* p_user  = nullptr;
WiFiManagerParameter* p_pass  = nullptr;
WiFiManagerParameter* p_devid = nullptr;
WiFiManagerParameter* p_token = nullptr;
WiFiManagerParameter* p_url   = nullptr;
WiFiManagerParameter* p_tls   = nullptr;
WiFiManagerParameter* p_ins   = nullptr;

struct Config {
  char mqttHost[64] = "9b7d755e8d024ad08d0c39177e53c908.s1.eu.hivemq.cloud";
  uint16_t mqttPort = 8883;
  char mqttUser[40] = "bananasense";
  char mqttPass[64] = "babanana321";
  char deviceId[40] = "62163ddc-df50-4bf1-bff8-acce17622c8d";   // ganti lewat portal; UUID 36 karakter juga muat
  char deviceToken[80] = "phtf90pf9oETwvxMhDzKeZIrt2jOwJWHYFJA8BWlnC5PcAVIB19Mx8yVNWArPE3w";
  char laravelUrl[64] = "http://database.nhmedia.pro";
  bool mqttTls = true;
  bool mqttInsecure = true;   // true = tanpa verifikasi CA (dev). Produksi: false + setCACert.
} cfg;

struct Settings {
  uint16_t telemetryInterval = 5;
  uint32_t captureCooldownSec = 600;
  uint32_t configVersion = 1;
} settings;

String bootId;
uint32_t seq = 0;
unsigned long lastTelemetryMs = 0;
unsigned long lastCaptureMs = 0;
bool cameraReady = false;

// ======================= UTIL =======================
String topicFor(const String& channel) { return String("banana/") + cfg.deviceId + "/" + channel; }

String isoNow() {
  time_t now = time(NULL);
  struct tm tmv;
  gmtime_r(&now, &tmv);
  char buf[24];
  strftime(buf, sizeof(buf), "%Y-%m-%dT%H:%M:%SZ", &tmv);
  return String(buf);
}

String uuid4() {
  uint8_t b[16];
  for (auto& v : b) v = esp_random() & 0xFF;
  b[6] = (b[6] & 0x0F) | 0x40;
  b[8] = (b[8] & 0x3F) | 0x80;
  char out[37];
  sprintf(out, "%02x%02x%02x%02x-%02x%02x-%02x%02x-%02x%02x-%02x%02x%02x%02x%02x%02x",
          b[0],b[1],b[2],b[3],b[4],b[5],b[6],b[7],b[8],b[9],b[10],b[11],b[12],b[13],b[14],b[15]);
  return String(out);
}

void publishEvent(const String& eventType, const String& severity = "info",
                  const String& extraKey = "", const String& extraVal = "") {
  StaticJsonDocument<512> doc;
  doc["device_id"] = cfg.deviceId;
  doc["event_id"] = uuid4();
  doc["event_type"] = eventType;
  doc["occurred_at"] = isoNow();
  doc["severity"] = severity;
  if (extraKey.length()) doc[extraKey] = extraVal;
  String out;
  serializeJson(doc, out);
  mqtt.publish(topicFor("event").c_str(), out.c_str());
}

bool shouldSaveConfig = false;
void saveConfigCallback() {
  shouldSaveConfig = true;
}

// ======================= PREFERENCES =======================
void loadConfig() {
  prefs.begin("bananasense", true);
  String host = prefs.getString("mqttHost", "");
  if (host.length() > 0) strlcpy(cfg.mqttHost, host.c_str(), sizeof(cfg.mqttHost));

  uint16_t port = prefs.getUShort("mqttPort", 0);
  if (port != 0) cfg.mqttPort = port;

  String user = prefs.getString("mqttUser", "");
  if (user.length() > 0) strlcpy(cfg.mqttUser, user.c_str(), sizeof(cfg.mqttUser));

  String pass = prefs.getString("mqttPass", "");
  if (pass.length() > 0) strlcpy(cfg.mqttPass, pass.c_str(), sizeof(cfg.mqttPass));

  String devId = prefs.getString("deviceId", "");
  if (devId.length() > 0) strlcpy(cfg.deviceId, devId.c_str(), sizeof(cfg.deviceId));

  String token = prefs.getString("deviceToken", "");
  if (token.length() > 0) strlcpy(cfg.deviceToken, token.c_str(), sizeof(cfg.deviceToken));

  String url = prefs.getString("laravelUrl", "");
  if (url.length() > 0) strlcpy(cfg.laravelUrl, url.c_str(), sizeof(cfg.laravelUrl));

  if (prefs.isKey("mqttTls")) cfg.mqttTls = prefs.getBool("mqttTls", cfg.mqttTls);
  if (prefs.isKey("mqttInsecure")) cfg.mqttInsecure = prefs.getBool("mqttInsecure", cfg.mqttInsecure);

  settings.telemetryInterval  = prefs.getUShort("telInt", settings.telemetryInterval);
  settings.captureCooldownSec = prefs.getUInt("capCool", settings.captureCooldownSec);
  settings.configVersion      = prefs.getUInt("cfgVer", settings.configVersion);
  prefs.end();
}

// Tulis nilai bawaan firmware ke NVS bila key belum ada ATAU masih kosong.
// Pastikan saat user membuka portal, credential bawaan (MQTT host/user/pass,
// device id, device token, laravel url) sudah tampil terisi, dan nilai kosong
// sisa flash lama tidak menimpa default yang ada di kode.
void seedConfigToNvs() {
  prefs.begin("bananasense", false);
  if (prefs.getString("mqttHost", "").length() == 0)      prefs.putString("mqttHost", cfg.mqttHost);
  if (prefs.getUShort("mqttPort", 0) == 0)                prefs.putUShort("mqttPort", cfg.mqttPort);
  if (prefs.getString("mqttUser", "").length() == 0)      prefs.putString("mqttUser", cfg.mqttUser);
  if (prefs.getString("mqttPass", "").length() == 0)      prefs.putString("mqttPass", cfg.mqttPass);
  if (prefs.getString("deviceId", "").length() == 0)      prefs.putString("deviceId", cfg.deviceId);
  if (prefs.getString("deviceToken", "").length() == 0)   prefs.putString("deviceToken", cfg.deviceToken);
  if (prefs.getString("laravelUrl", "").length() == 0)    prefs.putString("laravelUrl", cfg.laravelUrl);
  if (!prefs.isKey("mqttTls"))                            prefs.putBool("mqttTls", cfg.mqttTls);
  if (!prefs.isKey("mqttInsecure"))                       prefs.putBool("mqttInsecure", cfg.mqttInsecure);
  prefs.end();
}

// ======================= CONFIG PORTAL =======================
void resetParametersFromConfig() {
  char portBuf[8]; snprintf(portBuf, sizeof(portBuf), "%u", cfg.mqttPort);
  char tlsBuf[2];  snprintf(tlsBuf, sizeof(tlsBuf), "%d", cfg.mqttTls ? 1 : 0);
  char insBuf[2];  snprintf(insBuf, sizeof(insBuf), "%d", cfg.mqttInsecure ? 1 : 0);

  p_host->setValue(cfg.mqttHost, 60);
  p_port->setValue(portBuf, 6);
  p_user->setValue(cfg.mqttUser, 38);
  p_pass->setValue(cfg.mqttPass, 60);
  p_devid->setValue(cfg.deviceId, 40);
  p_token->setValue(cfg.deviceToken, 76);
  p_url->setValue(cfg.laravelUrl, 60);
  p_tls->setValue(tlsBuf, 2);
  p_ins->setValue(insBuf, 2);
}

void setupParameters() {
  char portBuf[8]; snprintf(portBuf, sizeof(portBuf), "%u", cfg.mqttPort);
  char tlsBuf[2];  snprintf(tlsBuf, sizeof(tlsBuf), "%d", cfg.mqttTls ? 1 : 0);
  char insBuf[2];  snprintf(insBuf, sizeof(insBuf), "%d", cfg.mqttInsecure ? 1 : 0);

  p_host  = new WiFiManagerParameter("mqtt_host", "MQTT Host (mis. xxx.s1.eu.hivemq.cloud)", cfg.mqttHost, 60);
  p_port  = new WiFiManagerParameter("mqtt_port", "MQTT Port (8883 TLS / 1883 plain)", portBuf, 6);
  p_user  = new WiFiManagerParameter("mqtt_user", "MQTT Username", cfg.mqttUser, 38);
  p_pass  = new WiFiManagerParameter("mqtt_pass", "MQTT Password", cfg.mqttPass, 60);
  p_devid = new WiFiManagerParameter("device_id", "Device ID (mqtt_key, UUID 36 karakter, mis. 550e8400-e29b-41d4-a716-446655440000)", cfg.deviceId, 40);
  p_token = new WiFiManagerParameter("device_token", "Device Token (hasil php artisan device:provision)", cfg.deviceToken, 76);
  p_url   = new WiFiManagerParameter("laravel_url", "Laravel URL (mis. http://192.168.100.43:8000)", cfg.laravelUrl, 60);
  p_tls   = new WiFiManagerParameter("mqtt_tls", "MQTT pakai TLS? (1 ya / 0 tidak)", tlsBuf, 2, "type=\"number\" min=\"0\" max=\"1\"");
  p_ins   = new WiFiManagerParameter("mqtt_insecure", "TLS insecure tanpa CA? (1 ya / 0 pinned)", insBuf, 2, "type=\"number\" min=\"0\" max=\"1\"");

  wm.addParameter(p_host);  wm.addParameter(p_port);
  wm.addParameter(p_user);  wm.addParameter(p_pass);
  wm.addParameter(p_devid); wm.addParameter(p_token);
  wm.addParameter(p_url);   wm.addParameter(p_tls);
  wm.addParameter(p_ins);
}

// Terpanggil ketika user menekan "Save".
void onParamSaveCallback() {
  shouldSaveConfig = true;
}

// Mulai portal: AP (force) atau webserver di IP STA (tidak force).
// Non-blocking memakai wm.process() supaya loop() tetap berjalan dan kamera/MQTT
// tidak terhenti ketika user membuka halaman konfigurasi.
void startConfigPortal(bool force) {
  shouldSaveConfig = false;
  if (!p_host) setupParameters();      // buat parameter global sekali saja
  wm.setSaveConfigCallback(saveConfigCallback);
  wm.setSaveParamsCallback(onParamSaveCallback);
  wm.setConfigPortalBlocking(false);   // kita panggil wm.process() dari loop()
  wm.setConfigPortalTimeout(300);

  resetParametersFromConfig();         // pastikan form tampil terisi credential

  digitalWrite(STATUS_LED_PIN, LOW);   // LED nyala = mode setup

  if (force) {
    Serial.println(F("[Portal] Membuka Access Point: BananaSense-Cam-Setup (password: bananasense)..."));
    wm.startConfigPortal("BananaSense-Cam-Setup", "bananasense");
  } else {
    Serial.println(F("[WiFi] Menghubungkan ke WiFi (autoConnect)..."));
    if (wm.autoConnect("BananaSense-Cam-Setup", "bananasense")) {
      Serial.println(F("[WiFi] Berhasil terhubung ke WiFi."));
      wm.startWebPortal();             // halaman /param dilayani di IP STA
    }
  }

  digitalWrite(STATUS_LED_PIN, HIGH);
  if (WiFi.status() == WL_CONNECTED) {
    Serial.print(F("[WebPortal] Kredensial dapat dibuka di http://"));
    Serial.print(WiFi.localIP());
    Serial.println(F("/param"));
  }
}

void savePortalConfigIfNeeded() {
  if (!shouldSaveConfig) return;
  shouldSaveConfig = false;

  Serial.println(F("[Config] Menyimpan konfigurasi dari portal web ke NVS flash..."));
  prefs.begin("bananasense", false);
  if (strlen(p_host->getValue()) > 0) {
    prefs.putString("mqttHost", p_host->getValue());
    strlcpy(cfg.mqttHost, p_host->getValue(), sizeof(cfg.mqttHost));
  }
  uint16_t port = (uint16_t) String(p_port->getValue()).toInt();
  if (port > 0) {
    prefs.putUShort("mqttPort", port);
    cfg.mqttPort = port;
  }
  if (strlen(p_user->getValue()) > 0) {
    prefs.putString("mqttUser", p_user->getValue());
    strlcpy(cfg.mqttUser, p_user->getValue(), sizeof(cfg.mqttUser));
  }
  if (strlen(p_pass->getValue()) > 0) {
    prefs.putString("mqttPass", p_pass->getValue());
    strlcpy(cfg.mqttPass, p_pass->getValue(), sizeof(cfg.mqttPass));
  }
  if (strlen(p_devid->getValue()) > 0) {
    prefs.putString("deviceId", p_devid->getValue());
    strlcpy(cfg.deviceId, p_devid->getValue(), sizeof(cfg.deviceId));
  }
  if (strlen(p_token->getValue()) > 0) {
    prefs.putString("deviceToken", p_token->getValue());
    strlcpy(cfg.deviceToken, p_token->getValue(), sizeof(cfg.deviceToken));
  }
  if (strlen(p_url->getValue()) > 0) {
    prefs.putString("laravelUrl", p_url->getValue());
    strlcpy(cfg.laravelUrl, p_url->getValue(), sizeof(cfg.laravelUrl));
  }
  prefs.putBool("mqttTls", String(p_tls->getValue()).toInt() != 0);
  cfg.mqttTls = (String(p_tls->getValue()).toInt() != 0);
  prefs.putBool("mqttInsecure", String(p_ins->getValue()).toInt() != 0);
  cfg.mqttInsecure = (String(p_ins->getValue()).toInt() != 0);
  prefs.end();
  Serial.println(F("[Config] Konfigurasi berhasil disimpan! Restart untuk menerapkan..."));
  delay(300);
  ESP.restart();
}

// ======================= CAMERA =======================
bool initCamera() {
  camera_config_t c = {};
  c.ledc_channel = LEDC_CHANNEL_0;
  c.ledc_timer   = LEDC_TIMER_0;
  c.pin_pwdn = PWDN_GPIO_NUM;  c.pin_reset = RESET_GPIO_NUM;
  c.pin_xclk = XCLK_GPIO_NUM;  c.pin_sccb_sda = SIOD_GPIO_NUM;  c.pin_sccb_scl = SIOC_GPIO_NUM;
  c.pin_d7 = Y9_GPIO_NUM;  c.pin_d6 = Y8_GPIO_NUM;  c.pin_d5 = Y7_GPIO_NUM;
  c.pin_d4 = Y6_GPIO_NUM;  c.pin_d3 = Y5_GPIO_NUM;  c.pin_d2 = Y4_GPIO_NUM;
  c.pin_d1 = Y3_GPIO_NUM;  c.pin_d0 = Y2_GPIO_NUM;
  c.pin_vsync = VSYNC_GPIO_NUM;  c.pin_href = HREF_GPIO_NUM;  c.pin_pclk = PCLK_GPIO_NUM;
  c.xclk_freq_hz = 20000000;
  c.pixel_format = PIXFORMAT_JPEG;
  c.frame_size   = FRAMESIZE_VGA;   // 640x480, cocok dengan limit Laravel
  c.jpeg_quality = 12;
  c.fb_count     = 1;
  c.fb_location  = CAMERA_FB_IN_DRAM;
  c.grab_mode    = CAMERA_GRAB_LATEST;
  return esp_camera_init(&c) == ESP_OK;
}

// ======================= UPLOAD =======================
bool uploadPhoto(camera_fb_t* fb, const String& requestId, const String& source) {
  String url = String(cfg.laravelUrl);
  url.trim();
  if (url.endsWith("/")) url.remove(url.length() - 1);
  url += "/api/device/v1/images";

  HTTPClient http;
  if (url.startsWith("https")) { httpSecureClient.setInsecure(); http.begin(httpSecureClient, url); }
  else                         http.begin(httpPlainClient, url);

  String boundary = "----BananaSense" + String((uint32_t)esp_random(), HEX);
  http.addHeader("Content-Type", "multipart/form-data; boundary=" + boundary);
  http.addHeader("Authorization", "Bearer " + String(cfg.deviceToken));

  String head = "--" + boundary + "\r\n";
  head += "Content-Disposition: form-data; name=\"device_id\"\r\n\r\n" + String(cfg.deviceId) + "\r\n";
  head += "--" + boundary + "\r\n";
  head += "Content-Disposition: form-data; name=\"source\"\r\n\r\n" + source + "\r\n";
  if (requestId.length()) {
    head += "--" + boundary + "\r\n";
    head += "Content-Disposition: form-data; name=\"request_id\"\r\n\r\n" + requestId + "\r\n";
  }
  head += "--" + boundary + "\r\n";
  head += "Content-Disposition: form-data; name=\"image\"; filename=\"capture.jpg\"\r\n";
  head += "Content-Type: image/jpeg\r\n\r\n";
  String tail = "\r\n--" + boundary + "--\r\n";

  size_t totalLen = head.length() + fb->len + tail.length();
  uint8_t* buf = (uint8_t*) malloc(totalLen);
  if (!buf) return false;
  memcpy(buf, head.c_str(), head.length());
  memcpy(buf + head.length(), fb->buf, fb->len);
  memcpy(buf + head.length() + fb->len, tail.c_str(), tail.length());

  int code = http.POST(buf, totalLen);
  free(buf);
  http.end();
  Serial.printf("Upload %s -> HTTP %d\n", url.c_str(), code);
  return code == 202;
}

void doCapture(const String& requestId, const String& source) {
  if (lastCaptureMs != 0 && millis() - lastCaptureMs < (unsigned long)settings.captureCooldownSec * 1000UL) {
    // Kirim sebagai event capture_failed agar server menandai request sebagai failed.
    StaticJsonDocument<384> doc;
    doc["device_id"] = cfg.deviceId;
    doc["event_id"] = uuid4();
    doc["event_type"] = "capture_failed";
    doc["occurred_at"] = isoNow();
    doc["severity"] = "error";
    if (requestId.length()) doc["request_id"] = requestId;
    doc["message"] = "Capture cooldown active.";
    String out;
    serializeJson(doc, out);
    mqtt.publish(topicFor("event").c_str(), out.c_str());
    return;
  }
  publishEvent("capture_started", "info", "request_id", requestId);
  if (!cameraReady) { publishEvent("capture_failed", "error", "message", "Camera not initialized."); return; }
  camera_fb_t* fb = esp_camera_fb_get();
  if (!fb) { publishEvent("capture_failed", "error", "message", "Camera frame buffer error."); return; }
  bool ok = uploadPhoto(fb, requestId, source);
  esp_camera_fb_return(fb);
  if (!ok) publishEvent("upload_failed", "error", "message", "HTTP upload to Laravel failed.");
  else lastCaptureMs = millis();
}

// ======================= MQTT =======================
void onMqttMessage(char* topic, byte* payload, unsigned int length) {
  StaticJsonDocument<1024> doc;
  if (deserializeJson(doc, payload, length)) return;
  String t(topic);

  if (t == topicFor("command") && String((const char*)(doc["action"] | "")) == "capture") {
    String reqId  = doc["request_id"] | "";
    String source = doc["source"] | "test";
    if (source != "manual" && source != "threshold" && source != "test") source = "test";
    doCapture(reqId, source);
  }
  else if (t == topicFor("config")) {
    uint32_t version = doc["version"] | 0;
    if (version > settings.configVersion) {
      settings.configVersion     = version;
      settings.captureCooldownSec = doc["capture_cooldown_sec"] | settings.captureCooldownSec;
      settings.telemetryInterval  = doc["telemetry_interval_sec"] | settings.telemetryInterval;
      prefs.begin("bananasense", false);
      prefs.putUInt("cfgVer", settings.configVersion);
      prefs.putUInt("capCool", settings.captureCooldownSec);
      prefs.putUShort("telInt", settings.telemetryInterval);
      prefs.end();
      // ACK dengan version sebagai angka (kontrak Laravel: integer).
      StaticJsonDocument<256> ack;
      ack["device_id"] = cfg.deviceId;
      ack["event_id"] = uuid4();
      ack["event_type"] = "config_applied";
      ack["occurred_at"] = isoNow();
      ack["severity"] = "info";
      ack["version"] = version;
      String out;
      serializeJson(ack, out);
      mqtt.publish(topicFor("event").c_str(), out.c_str());
    }
  }
}

void publishStatus(const char* status) {
  StaticJsonDocument<256> doc;
  doc["device_id"] = cfg.deviceId;
  doc["status"] = status;
  doc["firmware_version"] = "esp32cam-1.0";
  doc["boot_id"] = bootId;
  String out;
  serializeJson(doc, out);
  mqtt.publish(topicFor("status").c_str(), out.c_str(), true);  // retained
}

void publishTelemetry() {
  StaticJsonDocument<384> doc;
  doc["device_id"] = cfg.deviceId;
  doc["boot_id"] = bootId;
  doc["seq"] = ++seq;
#ifdef ENABLE_DHT
  float t = dht.readTemperature();
  float h = dht.readHumidity();
  if (!isnan(t)) doc["temperature_c"] = t;
  if (!isnan(h)) doc["humidity_pct"] = h;
#endif
  doc["rssi_dbm"] = WiFi.RSSI();
  doc["uptime_s"] = (uint32_t)(millis() / 1000);
  String out;
  serializeJson(doc, out);
  mqtt.publish(topicFor("telemetry").c_str(), out.c_str());
}

bool connectMqtt() {
  String clientId = String("bananasense-") + cfg.deviceId + "-" + String((uint32_t)ESP.getEfuseMac(), HEX);
  if (cfg.mqttTls) {
    if (cfg.mqttInsecure) mqttSecureClient.setInsecure();
    // Produksi: set cfg.mqttInsecure=0 di portal dan isi mqttSecureClient.setCACert(rootCA) di sini.
    mqtt.setClient(mqttSecureClient);
    mqttPlainClient.stop();
  } else {
    mqtt.setClient(mqttPlainClient);   // koneksi plain (port 1883)
    mqttSecureClient.stop();
  }

  mqtt.setServer(cfg.mqttHost, cfg.mqttPort);
  mqtt.setBufferSize(1024);
  mqtt.setCallback(onMqttMessage);
  mqtt.setSocketTimeout(10);

  String lwt;
  StaticJsonDocument<256> doc;
  doc["device_id"] = cfg.deviceId;
  doc["status"] = "offline";
  doc["boot_id"] = bootId;
  serializeJson(doc, lwt);

  bool ok = mqtt.connect(clientId.c_str(), cfg.mqttUser, cfg.mqttPass,
                         topicFor("status").c_str(), 1, true, lwt.c_str());
  if (ok) {
    publishStatus("online");
    mqtt.subscribe(topicFor("command").c_str(), 1);
    mqtt.subscribe(topicFor("config").c_str(), 1);
  }
  return ok;
}

// ======================= SETUP =======================
void setup() {
  Serial.begin(115200);
  delay(1000);
  Serial.println();
  Serial.println(F("========================================"));
  Serial.println(F("  BananaSense Cam (ESP32-CAM)"));
  Serial.println(F("========================================"));

  pinMode(CONFIG_BTN_PIN, INPUT_PULLUP);
  pinMode(STATUS_LED_PIN, OUTPUT);
  digitalWrite(STATUS_LED_PIN, HIGH);

  bootId = "boot-" + String((uint32_t)(ESP.getEfuseMac() >> 32), HEX) + "-" + String((uint32_t)esp_random(), HEX);
  seedConfigToNvs();
  loadConfig();

  Serial.printf("[Config] Device ID : %s\n", cfg.deviceId);
  Serial.printf("[Config] MQTT Host : %s:%u (TLS: %d)\n", cfg.mqttHost, cfg.mqttPort, cfg.mqttTls ? 1 : 0);
  Serial.printf("[Config] MQTT User : %s\n", cfg.mqttUser);
  if (strlen(cfg.deviceToken) == 0) {
    Serial.println(F("[Config] PERINGATAN: Device Token belum diset."));
  }

#ifdef ENABLE_DHT
  dht.begin();
#endif

  bool btnHeld = (digitalRead(CONFIG_BTN_PIN) == LOW);
  if (btnHeld) {
    Serial.println(F("[Setup] Tombol BOOT ditahan -> membuka Config Portal AP..."));
    startConfigPortal(true);
  } else if (strlen(cfg.mqttHost) == 0) {
    Serial.println(F("[Setup] MQTT Host belum diset -> membuka Config Portal AP..."));
    startConfigPortal(true);
  } else {
    // Normal: hubungkan ke WiFi tersimpan via autoConnect
    startConfigPortal(false);
  }

  Serial.println(F("[WiFi] Berhasil terhubung ke WiFi!"));
  Serial.print(F("[WiFi] IP Address: "));
  Serial.println(WiFi.localIP());

  configTime(0, 0, "pool.ntp.org", "time.nist.gov");  // UTC untuk occurred_at
  Serial.println(F("[NTP] Menyinkronkan waktu UTC..."));

  cameraReady = initCamera();
  Serial.printf("[Camera] Inisialisasi: %s\n", cameraReady ? "OK" : "FAILED");

  Serial.println(F("[MQTT] Menghubungkan ke broker..."));
  if (!connectMqtt()) {
    Serial.println(F("[MQTT] Gagal terhubung saat boot; akan dicoba kembali dalam loop()."));
  } else {
    Serial.println(F("[MQTT] Berhasil terhubung dan subscribe!"));
  }
}

// ======================= LOOP =======================
void loop() {
  static unsigned long lastMqttAttempt = 0;

  wm.process();
  savePortalConfigIfNeeded();

  if (WiFi.status() != WL_CONNECTED) {
    if (millis() - lastMqttAttempt > 10000) { WiFi.reconnect(); lastMqttAttempt = millis(); }
    return;
  }
  if (!mqtt.connected()) {
    if (millis() - lastMqttAttempt > 5000) {
      lastMqttAttempt = millis();
      if (!connectMqtt()) return;
    } else return;
  }
  mqtt.loop();

  if (millis() - lastTelemetryMs >= (unsigned long)settings.telemetryInterval * 1000UL) {
    lastTelemetryMs = millis();
    publishTelemetry();
  }
}
