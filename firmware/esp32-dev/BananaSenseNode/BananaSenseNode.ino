/**
 * BananaSense - ESP32 DEV Module (sensor node) firmware
 *
 * Cocok untuk WROOM-32 / DOIT ESP32 DevKit. Berperan sebagai node sensor
 * (DHT22 + sensor gas analog di pin ADC1) dan mengirim telemetry via MQTT.
 * Mengikuti kontrak MQTT BananaSense yang sama dengan ESP32-CAM:
 *   banana/<device_id>/telemetry, /status (retained+LWT), /event, subscribe /config
 *
 * Deteksi threshold gas dilakukan DI SERVER (Laravel ThresholdTriggerService
 * dari telemetry yang dikirim node ini) — node tidak lagi mem-publish event
 * threshold_exceeded lokal agar tidak ada notifikasi dobel.
 *
 * Board (Arduino IDE): "ESP32 Dev Module" (esp32 by Espressif)
 * Library: WiFiManager (tzapu), PubSubClient (knolleary), ArduinoJson, DHT sensor library (Adafruit)
 *
 * Config portal: hubungkan ke WiFi "BananaSense-Node-Setup" (password: bananasense)
 * atau tahan tombol BOOT saat reset. Semua credential (WiFi, MQTT, device) diisi via browser.
 *
 * CATATAN: gunakan pin ADC1 (GPIO32-39) untuk sensor analog karena ADC2
 * tidak bisa dipakai saat WiFi aktif. Skema pin default:
 *   DHT22 data  : GPIO 4 (D4)
 *   Gas (MQ-*)  : GPIO 34 (D34 / ADC1_CH6)
 *   Relay Kipas : GPIO 19 (D19) - 1 Channel (Active LOW: LOW=ON, HIGH=OFF)
 */

#include <WiFiManager.h>
#include <PubSubClient.h>
#include <WiFiClientSecure.h>
#include <WiFiClient.h>
#include <ArduinoJson.h>
#include <Preferences.h>
#include <DHT.h>
#include <time.h>

// ======================= PIN =======================
#define DHT_PIN        4      // DHT22 data
#define DHT_TYPE       DHT22
#define GAS_PIN        34     // ADC1_CH6 (aman dengan WiFi)
#define FAN_PIN        19     // Relay Kipas 1-Channel di Pin D19 (Active LOW)
#define CONFIG_BTN_PIN 0      // tombol BOOT: tahan saat reset = buka config portal
#define LED_PIN        2      // LED bawaan DevKit

DHT dht(DHT_PIN, DHT_TYPE);

// ======================= STATE =======================
Preferences prefs;
WiFiClientSecure mqttSecureClient;
WiFiClient mqttPlainClient;
PubSubClient mqtt(mqttSecureClient);
bool fanState = false;        // Status relay kipas (false = OFF/HIGH, true = ON/LOW)

WiFiManager wm;               // Global agar halaman konfigurasi bisa diproses di loop()
WiFiManagerParameter* p_host  = nullptr;
WiFiManagerParameter* p_port  = nullptr;
WiFiManagerParameter* p_user  = nullptr;
WiFiManagerParameter* p_pass  = nullptr;
WiFiManagerParameter* p_devid = nullptr;
WiFiManagerParameter* p_tls   = nullptr;
WiFiManagerParameter* p_ins   = nullptr;

struct Config {
  char mqttHost[64] = "9b7d755e8d024ad08d0c39177e53c908.s1.eu.hivemq.cloud";
  uint16_t mqttPort = 8883;
  char mqttUser[40] = "bananasense";
  char mqttPass[64] = "babanana321";
  char deviceId[40] = "d36c0f89-a359-4af5-92e3-479600b94fcc";   // ganti lewat portal; UUID 36 karakter juga muat
  bool mqttTls = true;
  bool mqttInsecure = true;
} cfg;

struct Settings {
  uint16_t telemetryInterval = 5;
  uint32_t configVersion = 1;
} settings;

String bootId;
uint32_t seq = 0;
unsigned long lastTelemetryMs = 0;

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

void setFanState(bool turnOn, const String& source = "manual") {
  fanState = turnOn;
  // Modul relay 1-channel umumnya Active LOW:
  // LOW  = relay terpicu / kontak NO menutup -> Kipas ON
  // HIGH = relay non-aktif / kontak terbuka   -> Kipas OFF
  digitalWrite(FAN_PIN, fanState ? LOW : HIGH);
  Serial.printf("[Relay Kipas D19] Status: %s (sumber: %s)\n", fanState ? "ON (MENYALA)" : "OFF (MATI)", source.c_str());

  // Kirim event perubahan status relay ke MQTT
  StaticJsonDocument<256> doc;
  doc["device_id"] = cfg.deviceId;
  doc["event_id"] = uuid4();
  doc["event_type"] = "fan_state_changed";
  doc["occurred_at"] = isoNow();
  doc["severity"] = "info";
  doc["fan_state"] = fanState ? "on" : "off";
  doc["source"] = source;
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

  if (prefs.isKey("mqttTls")) cfg.mqttTls = prefs.getBool("mqttTls", cfg.mqttTls);
  if (prefs.isKey("mqttInsecure")) cfg.mqttInsecure = prefs.getBool("mqttInsecure", cfg.mqttInsecure);

  settings.telemetryInterval  = prefs.getUShort("telInt", settings.telemetryInterval);
  settings.configVersion      = prefs.getUInt("cfgVer", settings.configVersion);
  prefs.end();
}

  // Tulis nilai bawaan firmware ke NVS bila key belum ada ATAU masih kosong.
    // Pastikan saat user membuka portal, credential bawaan (MQTT host/user/pass/
    // device id) sudah tampil terisi, dan nilai kosong sisa flash lama tidak
    // menimpa default yang ada di kode.
  void seedConfigToNvs() {
    prefs.begin("bananasense", false);
      if (prefs.getString("mqttHost", "").length() == 0) prefs.putString("mqttHost", cfg.mqttHost);
      if (prefs.getUShort("mqttPort", 0) == 0)             prefs.putUShort("mqttPort", cfg.mqttPort);
      if (prefs.getString("mqttUser", "").length() == 0)   prefs.putString("mqttUser", cfg.mqttUser);
      if (prefs.getString("mqttPass", "").length() == 0)   prefs.putString("mqttPass", cfg.mqttPass);
      if (prefs.getString("deviceId", "").length() == 0)   prefs.putString("deviceId", cfg.deviceId);
      if (!prefs.isKey("mqttTls"))      prefs.putBool("mqttTls", cfg.mqttTls);
      if (!prefs.isKey("mqttInsecure")) prefs.putBool("mqttInsecure", cfg.mqttInsecure);
    prefs.end();
  }

  void resetParametersFromConfig() {
    char portBuf[8]; snprintf(portBuf, sizeof(portBuf), "%u", cfg.mqttPort);
    char tlsBuf[2];  snprintf(tlsBuf, sizeof(tlsBuf), "%d", cfg.mqttTls ? 1 : 0);
    char insBuf[2];  snprintf(insBuf, sizeof(insBuf), "%d", cfg.mqttInsecure ? 1 : 0);

    p_host->setValue(cfg.mqttHost, 60);
    p_port->setValue(portBuf, 6);
    p_user->setValue(cfg.mqttUser, 38);
    p_pass->setValue(cfg.mqttPass, 60);
    p_devid->setValue(cfg.deviceId, 40);
    p_tls->setValue(tlsBuf, 2);
    p_ins->setValue(insBuf, 2);
  }

  // ======================= CONFIG PORTAL =======================
  void setupParameters() {
    char portBuf[8]; snprintf(portBuf, sizeof(portBuf), "%u", cfg.mqttPort);
    char tlsBuf[2];  snprintf(tlsBuf, sizeof(tlsBuf), "%d", cfg.mqttTls ? 1 : 0);
    char insBuf[2];  snprintf(insBuf, sizeof(insBuf), "%d", cfg.mqttInsecure ? 1 : 0);

    p_host  = new WiFiManagerParameter("mqtt_host", "MQTT Host (mis. xxx.s1.eu.hivemq.cloud)", cfg.mqttHost, 60);
    p_port  = new WiFiManagerParameter("mqtt_port", "MQTT Port (8883 TLS / 1883 plain)", portBuf, 6);
    p_user  = new WiFiManagerParameter("mqtt_user", "MQTT Username", cfg.mqttUser, 38);
    p_pass  = new WiFiManagerParameter("mqtt_pass", "MQTT Password", cfg.mqttPass, 60);
    p_devid = new WiFiManagerParameter("device_id", "Device ID / mqtt_key (UUID 36 karakter, mis. 550e8400-e29b-41d4-a716-446655440000)", cfg.deviceId, 40);
    p_tls   = new WiFiManagerParameter("mqtt_tls", "MQTT pakai TLS? (1 ya / 0 tidak)", tlsBuf, 2, "type=\"number\" min=\"0\" max=\"1\"");
    p_ins   = new WiFiManagerParameter("mqtt_insecure", "TLS insecure tanpa CA? (1 ya / 0 pinned)", insBuf, 2, "type=\"number\" min=\"0\" max=\"1\"");

    wm.addParameter(p_host);  wm.addParameter(p_port);
    wm.addParameter(p_user);  wm.addParameter(p_pass);
    wm.addParameter(p_devid); wm.addParameter(p_tls);
    wm.addParameter(p_ins);
  }

  // Terpanggil ketika user menekan "Save" (baik saat param ikut di halaman WiFi
  // maupun di halaman "Configure Parameters" terpisah).
  void onParamSaveCallback() {
    shouldSaveConfig = true;
  }

  // Mulai portal: AP (force) atau webserver di IP STA (tidak force).
  // Non-blocking memakai wm.process() supaya loop() tetap berjalan dan relay/MQTT
  // tidak terhenti ketika user membuka halaman konfigurasi.
  void startConfigPortal(bool force) {
    shouldSaveConfig = false;
      if (!p_host) setupParameters();      // buat parameter global sekali saja
      wm.setSaveConfigCallback(saveConfigCallback);
      wm.setSaveParamsCallback(onParamSaveCallback);
      wm.setConfigPortalBlocking(false);   // kita panggil wm.process() dari loop()
      wm.setConfigPortalTimeout(300);

      resetParametersFromConfig();         // pastikan form tampil terisi credential

      digitalWrite(LED_PIN, HIGH);

      if (force) {
        Serial.println(F("[Portal] Membuka Access Point: BananaSense-Node-Setup (password: bananasense)..."));
        wm.startConfigPortal("BananaSense-Node-Setup", "bananasense");
      } else {
        Serial.println(F("[WiFi] Menghubungkan ke WiFi (autoConnect)..."));
        if (wm.autoConnect("BananaSense-Node-Setup", "bananasense")) {
          Serial.println(F("[WiFi] Berhasil terhubung ke WiFi."));
          wm.startWebPortal();             // halaman /param dilayani di IP STA
        }
      }

      digitalWrite(LED_PIN, LOW);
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
    prefs.putBool("mqttTls", String(p_tls->getValue()).toInt() != 0);
    cfg.mqttTls = (String(p_tls->getValue()).toInt() != 0);
    prefs.putBool("mqttInsecure", String(p_ins->getValue()).toInt() != 0);
    cfg.mqttInsecure = (String(p_ins->getValue()).toInt() != 0);
    prefs.end();
        Serial.println(F("[Config] Konfigurasi berhasil disimpan! Restart untuk menerapkan..."));
        delay(300);
        ESP.restart();
      }

// ======================= MQTT =======================
void onMqttMessage(char* topic, byte* payload, unsigned int length) {
  StaticJsonDocument<1024> doc;
  if (deserializeJson(doc, payload, length)) return;
  String t(topic);

  if (t == topicFor("config")) {
    uint32_t version = doc["version"] | 0;
    if (version > settings.configVersion) {
      settings.configVersion      = version;
      settings.telemetryInterval  = doc["telemetry_interval_sec"] | settings.telemetryInterval;
      prefs.begin("bananasense", false);
      prefs.putUInt("cfgVer", settings.configVersion);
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
  } else if (t == topicFor("command")) {
    const char* action = doc["action"] | "";
    if (strcmp(action, "fan") == 0) {
      const char* state = doc["state"] | "toggle";
      const char* source = doc["source"] | "remote";
      if (strcmp(state, "on") == 0) {
        setFanState(true, source);
      } else if (strcmp(state, "off") == 0) {
        setFanState(false, source);
      } else if (strcmp(state, "toggle") == 0) {
        setFanState(!fanState, source);
      }
    }
  }
}

void publishStatus(const char* status) {
  StaticJsonDocument<256> doc;
  doc["device_id"] = cfg.deviceId;
  doc["status"] = status;
  doc["firmware_version"] = "esp32dev-1.0";
  doc["boot_id"] = bootId;
  String out;
  serializeJson(doc, out);
  mqtt.publish(topicFor("status").c_str(), out.c_str(), true);
}

void publishTelemetry() {
  StaticJsonDocument<384> doc;
  doc["device_id"] = cfg.deviceId;
  doc["boot_id"] = bootId;
  doc["seq"] = ++seq;

  float t = dht.readTemperature();
  float h = dht.readHumidity();
  if (!isnan(t)) doc["temperature_c"] = t;
  if (!isnan(h)) doc["humidity_pct"] = h;

  uint32_t gas = analogRead(GAS_PIN);   // 0-4095 (12-bit)
  doc["gas_adc"] = gas;
  doc["fan_state"] = fanState ? "on" : "off";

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
    // Produksi: set insecure=0 dan gunakan mqttSecureClient.setCACert(rootCA).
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
    mqtt.subscribe(topicFor("config").c_str(), 1);
    mqtt.subscribe(topicFor("command").c_str(), 1);
  }
  return ok;
}

// ======================= SETUP =======================
void setup() {
  Serial.begin(115200);
  delay(1000);
  Serial.println();
  Serial.println(F("========================================"));
  Serial.println(F("  BananaSense Node (ESP32 Sensor)"));
  Serial.println(F("========================================"));

  pinMode(CONFIG_BTN_PIN, INPUT_PULLUP);
  pinMode(LED_PIN, OUTPUT);
  digitalWrite(LED_PIN, LOW);

  // Inisialisasi Relay Kipas 1-Channel Pin D19
  pinMode(FAN_PIN, OUTPUT);
  digitalWrite(FAN_PIN, HIGH);  // Active LOW: default HIGH (OFF) saat boot
  fanState = false;

  analogReadResolution(12);
  analogSetPinAttenuation(GAS_PIN, ADC_11db);  // rentang penuh ~0-3.3V
  dht.begin();

  bootId = "boot-" + String((uint32_t)(ESP.getEfuseMac() >> 32), HEX) + "-" + String((uint32_t)esp_random(), HEX);
    seedConfigToNvs();   // isi NVS dengan credential bawaan bila masih kosong
    loadConfig();

  Serial.printf("[Config] Device ID : %s\n", cfg.deviceId);
  Serial.printf("[Config] MQTT Host : %s:%u (TLS: %d)\n", cfg.mqttHost, cfg.mqttPort, cfg.mqttTls ? 1 : 0);
  Serial.printf("[Config] MQTT User : %s\n", cfg.mqttUser);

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
    Serial.print(F("[Config] Buka http://"));
    Serial.print(WiFi.localIP());
    Serial.println(F("/param untuk melihat/mengubah credential device."));

  configTime(0, 0, "pool.ntp.org", "time.nist.gov");
  Serial.println(F("[NTP] Menyinkronkan waktu UTC..."));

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

  // Proses halaman konfigurasi (AP/STA) secara non-blocking.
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

  // Telemetry berkala
  if (millis() - lastTelemetryMs >= (unsigned long)settings.telemetryInterval * 1000UL) {
    lastTelemetryMs = millis();
    publishTelemetry();
  }
}
