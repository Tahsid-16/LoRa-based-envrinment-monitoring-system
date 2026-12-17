/*
 * LoRa Environment Monitor — RECEIVER / GATEWAY NODE (ESP32 + SX1278 Ra-02)
 *
 *  1. Listens for LoRa packets from sender nodes (433 MHz).
 *  2. Checks each packet: field count, CRC-8 checksum, value ranges, duplicates.
 *  3. Adds link quality measured by the SX1278: RSSI, SNR, frequency error.
 *  4. Queues the reading and POSTs it as JSON to web/api/ingest.php with an API key.
 *     If the server or Wi-Fi is down, readings wait in a RAM buffer (QUEUE_LEN)
 *     and are retried with back-off, so nothing is lost during short outages.
 *
 *  LoRa reception runs in loop() on core 1; HTTP upload runs in its own FreeRTOS
 *  task on core 0, so a slow server never makes the gateway miss a packet.
 *
 *  Serial output (115200 baud) is machine-readable for experiments:
 *    RX,<ms>,<node>,<boot>,<seq>,<t_bmp>,<t_dht>,<hum>,<press>,<vbat_mv>,<rssi>,<snr>,<freq_err>,<status>
 *  Lines starting with '#' are comments / status. Save the output with
 *  tests/serial_logger.py to keep a local copy of every packet during range tests.
 *
 *  Wiring (same as the sender):  NSS->GPIO5  RST->GPIO14  DIO0->GPIO2
 *                                SCK->GPIO18 MISO->GPIO19 MOSI->GPIO23  3.3V, GND
 */
#include <SPI.h>
#include <LoRa.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <atomic>

#if __has_include("config.h")
#include "config.h"
#else
#warning "config.h not found: using config.example.h. Copy it to config.h and set Wi-Fi, server URL and API key."
#include "config.example.h"
#endif

// ---------------- Pins ----------------
#define LORA_SS    5
#define LORA_RST   14
#define LORA_DIO0  2

// ---------------- Radio settings: MUST match firmware/lora_sender ----------------
#define LORA_FREQ       433E6
#define LORA_SF         7        // 7 = fast/short range ... 12 = slow/long range
#define LORA_BW         125E3
#define LORA_CR         5        // coding rate 4/5
#define LORA_SYNC_WORD  0x34     // private network id; ignores other 433 MHz LoRa traffic

// ---------------- Gateway behaviour ----------------
#define QUEUE_LEN          100     // readings buffered while server/Wi-Fi is down
#define HTTP_TIMEOUT_MS    5000
#define RETRY_MIN_MS       1000
#define RETRY_MAX_MS       30000
#define STATS_EVERY_MS     60000
#define MAX_NODES          8
#define MAX_PACKET_LEN     120

struct Reading {
  char     node[9];
  uint16_t boot;
  uint32_t seq;
  float    tBmp, tDht, hum, press;   // NAN when the sender had no valid value
  int32_t  vbat;                     // -1 when not measured
  int16_t  rssi;
  float    snr;
  int32_t  freqErr;
};

struct NodeTrack { char node[9]; uint16_t boot; uint32_t lastSeq; bool used; };

static QueueHandle_t readingQueue;
static NodeTrack     nodes[MAX_NODES];

// Counters shared between the two tasks (atomic = safe across both CPU cores)
static std::atomic<uint32_t> cntRxOk{0}, cntCrc{0}, cntParse{0}, cntRange{0}, cntDup{0},
                             cntGap{0}, cntDropped{0}, cntPosted{0}, cntPostFail{0}, cntRejected{0};

// ---------------------------------------------------------------- CRC-8 (poly 0x07)
// Identical function in the sender. Covers every character before the last comma.
uint8_t crc8(const char *data, size_t len) {
  uint8_t crc = 0x00;
  for (size_t i = 0; i < len; i++) {
    crc ^= (uint8_t)data[i];
    for (uint8_t b = 0; b < 8; b++) crc = (crc & 0x80) ? (uint8_t)((crc << 1) ^ 0x07) : (uint8_t)(crc << 1);
  }
  return crc;
}

// ---------------------------------------------------------------- number parsing
// Empty field -> NAN (sender sends an empty field when a sensor read failed).
static bool parseFloatField(const char *s, float &out) {
  if (*s == '\0') { out = NAN; return true; }
  char *end; out = strtof(s, &end);
  return *end == '\0' && !isnan(out) && !isinf(out);
}
static bool parseLongField(const char *s, long &out, bool allowEmpty) {
  if (*s == '\0') { out = -1; return allowEmpty; }
  char *end; out = strtol(s, &end, 10);
  return *end == '\0';
}
static bool inRangeOrNan(float v, float lo, float hi) { return isnan(v) || (v >= lo && v <= hi); }

// Returns nullptr on success, otherwise the rejection status for the log line.
const char *parsePacket(char *text, Reading &r) {
  size_t len = strlen(text);
  char *lastComma = strrchr(text, ',');
  if (!lastComma) return "PARSE";

  // Checksum first: covers text before the last comma.
  char *end; long rxCrc = strtol(lastComma + 1, &end, 16);
  if (*end != '\0' || end == lastComma + 1) return "PARSE";
  if ((uint8_t)rxCrc != crc8(text, lastComma - text)) return "CRC";
  (void)len;

  // Split into the 8 data fields: node,boot,seq,t_bmp,t_dht,hum,press,vbat
  *lastComma = '\0';
  char *fields[8]; int n = 0; char *p = text;
  while (n < 8) {
    fields[n++] = p;
    char *c = strchr(p, ',');
    if (!c) break;
    *c = '\0'; p = c + 1;
  }
  if (n != 8 || strchr(fields[7], ',')) return "PARSE";

  size_t nl = strlen(fields[0]);
  if (nl == 0 || nl > 8) return "PARSE";
  for (size_t i = 0; i < nl; i++) if (!isalnum((unsigned char)fields[0][i]) && fields[0][i] != '_' && fields[0][i] != '-') return "PARSE";
  strcpy(r.node, fields[0]);

  long boot, seq, vbat;
  if (!parseLongField(fields[1], boot, false) || boot < 0 || boot > 65535) return "PARSE";
  if (!parseLongField(fields[2], seq, false)  || seq < 0) return "PARSE";
  if (!parseFloatField(fields[3], r.tBmp) || !parseFloatField(fields[4], r.tDht) ||
      !parseFloatField(fields[5], r.hum)  || !parseFloatField(fields[6], r.press)) return "PARSE";
  if (!parseLongField(fields[7], vbat, true)) return "PARSE";
  r.boot = (uint16_t)boot; r.seq = (uint32_t)seq; r.vbat = vbat;

  // Same limits as the server, so obviously broken values never travel further.
  if (!inRangeOrNan(r.tBmp, -40, 85) || !inRangeOrNan(r.tDht, -40, 85) ||
      !inRangeOrNan(r.hum, 0, 100)   || !inRangeOrNan(r.press, 300, 1100) ||
      r.vbat > 6000) return "RANGE";
  if (isnan(r.tBmp) && isnan(r.tDht) && isnan(r.hum) && isnan(r.press)) return "RANGE";
  return nullptr;
}

// Duplicate / gap tracking per node. A new boot id means the sender restarted.
bool isDuplicate(const Reading &r) {
  int freeSlot = -1;
  for (int i = 0; i < MAX_NODES; i++) {
    if (!nodes[i].used) { if (freeSlot < 0) freeSlot = i; continue; }
    if (strcmp(nodes[i].node, r.node) != 0) continue;
    if (nodes[i].boot == r.boot) {
      if (r.seq <= nodes[i].lastSeq) return true;
      cntGap += r.seq - nodes[i].lastSeq - 1;      // packets lost on air
    }
    nodes[i].boot = r.boot; nodes[i].lastSeq = r.seq;
    return false;
  }
  if (freeSlot >= 0) {
    strcpy(nodes[freeSlot].node, r.node);
    nodes[freeSlot].boot = r.boot; nodes[freeSlot].lastSeq = r.seq; nodes[freeSlot].used = true;
  }
  return false;
}

// ---------------------------------------------------------------- JSON
static void jsonNum(String &s, const char *key, float v, int decimals) {
  s += '"'; s += key; s += "\":";
  if (isnan(v)) s += "null"; else s += String(v, decimals);
  s += ',';
}
String toJson(const Reading &r) {
  String s; s.reserve(320);
  s += "{\"node_id\":\""; s += r.node; s += "\",";
  s += "\"boot_id\":"; s += r.boot; s += ',';
  s += "\"seq\":"; s += r.seq; s += ',';
  jsonNum(s, "t_bmp", r.tBmp, 2);
  jsonNum(s, "t_dht", r.tDht, 2);
  jsonNum(s, "humidity", r.hum, 2);
  jsonNum(s, "pressure", r.press, 2);
  s += "\"vbat_mv\":"; if (r.vbat < 0) s += "null"; else s += r.vbat; s += ',';
  s += "\"rssi\":"; s += r.rssi; s += ',';
  jsonNum(s, "snr", r.snr, 2);
  s += "\"freq_error\":"; s += r.freqErr; s += ',';
  s += "\"sf\":"; s += LORA_SF; s += ',';
  s += "\"bw\":"; s += (long)LORA_BW; s += ',';
  s += "\"gateway_id\":\"" GATEWAY_ID "\"}";
  return s;
}

// ---------------------------------------------------------------- upload task (core 0)
void uploadTask(void *) {
  Reading r;
  uint32_t backoff = RETRY_MIN_MS;
  for (;;) {
    // Take the oldest reading out of the queue; keep retrying this one until it is accepted.
    xQueueReceive(readingQueue, &r, portMAX_DELAY);
    for (;;) {
      if (WiFi.status() != WL_CONNECTED) { vTaskDelay(pdMS_TO_TICKS(1000)); continue; }

      HTTPClient http;
      http.setTimeout(HTTP_TIMEOUT_MS);
      http.begin(SERVER_URL);
      http.addHeader("Content-Type", "application/json");
      http.addHeader("X-API-Key", API_KEY);
      int code = http.POST(toJson(r));
      String reply = (code > 0) ? http.getString() : http.errorToString(code);
      http.end();

      if ((code >= 200 && code < 300) || code == 409) {     // saved, or already saved earlier
        cntPosted++; backoff = RETRY_MIN_MS;
        break;
      }
      if (code == 400 || code == 413 || code == 415) {      // server says this reading is invalid: retrying won't help
        cntRejected++;
        Serial.printf("#POST rejected %d for %s/%u/%lu: %s\n", code, r.node, r.boot, (unsigned long)r.seq, reply.c_str());
        break;
      }
      // Network error, 5xx, or 401 (wrong API key / server config): keep the reading and retry.
      cntPostFail++;
      Serial.printf("#POST failed (%d) %s, retry in %lu ms, %u waiting\n", code, reply.c_str(),
                    (unsigned long)backoff, (unsigned)uxQueueMessagesWaiting(readingQueue));
      vTaskDelay(pdMS_TO_TICKS(backoff));
      backoff = min<uint32_t>(backoff * 2, RETRY_MAX_MS);
    }
  }
}

// ---------------------------------------------------------------- setup / loop (core 1)
void setup() {
  Serial.begin(115200);
  delay(300);
  Serial.println("# LoRa gateway starting");

  readingQueue = xQueueCreate(QUEUE_LEN, sizeof(Reading));

  LoRa.setPins(LORA_SS, LORA_RST, LORA_DIO0);
  while (!LoRa.begin(LORA_FREQ)) {
    Serial.println("# LoRa init failed - check wiring. Retrying in 2 s");
    delay(2000);
  }
  LoRa.setSpreadingFactor(LORA_SF);
  LoRa.setSignalBandwidth(LORA_BW);
  LoRa.setCodingRate4(LORA_CR);
  LoRa.setSyncWord(LORA_SYNC_WORD);
  LoRa.enableCrc();
  Serial.printf("# LoRa OK: %.0f MHz SF%d BW%.0f kHz CR4/%d sync 0x%02X\n",
                LORA_FREQ / 1e6, LORA_SF, LORA_BW / 1e3, LORA_CR, LORA_SYNC_WORD);

  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASS);
  Serial.printf("# Connecting to Wi-Fi '%s' (LoRa keeps receiving meanwhile)\n", WIFI_SSID);

  xTaskCreatePinnedToCore(uploadTask, "upload", 8192, nullptr, 1, nullptr, 0);

  Serial.println("#RX,ms,node,boot,seq,t_bmp,t_dht,hum,press,vbat_mv,rssi,snr,freq_err,status");
}

void loop() {
  static uint32_t lastStats = 0;
  static bool wasConnected = false;

  bool connected = WiFi.status() == WL_CONNECTED;
  if (connected != wasConnected) {
    if (connected) Serial.printf("# Wi-Fi connected, IP %s, posting to %s\n", WiFi.localIP().toString().c_str(), SERVER_URL);
    else Serial.println("# Wi-Fi disconnected - buffering readings");
    wasConnected = connected;
  }

  int size = LoRa.parsePacket();
  if (size > 0) {
    char buf[MAX_PACKET_LEN + 1];
    int n = 0;
    while (LoRa.available()) {
      int c = LoRa.read();
      if (n < MAX_PACKET_LEN) buf[n++] = (char)c;
    }
    buf[n] = '\0';

    Reading r = {};
    r.rssi = LoRa.packetRssi();
    r.snr = LoRa.packetSnr();
    r.freqErr = LoRa.packetFrequencyError();

    const char *status = (size > MAX_PACKET_LEN) ? "LONG" : parsePacket(buf, r);
    if (!status && isDuplicate(r)) status = "DUP";

    if (!status) {
      cntRxOk++;
      if (xQueueSend(readingQueue, &r, 0) != pdTRUE) {     // buffer full: drop the oldest, keep the newest
        Reading old;
        xQueueReceive(readingQueue, &old, 0);
        xQueueSend(readingQueue, &r, 0);
        cntDropped++;
      }
      status = "OK";
    } else if (!strcmp(status, "CRC")) cntCrc++;
    else if (!strcmp(status, "RANGE")) cntRange++;
    else if (!strcmp(status, "DUP")) cntDup++;
    else cntParse++;

    // One complete line per packet (built first so the two tasks' output never mixes).
    char line[200];
    if (!strcmp(status, "OK") || !strcmp(status, "DUP")) {
      snprintf(line, sizeof line, "RX,%lu,%s,%u,%lu,%.2f,%.2f,%.2f,%.2f,%ld,%d,%.2f,%ld,%s\n",
               (unsigned long)millis(), r.node, r.boot, (unsigned long)r.seq, r.tBmp, r.tDht, r.hum, r.press,
               (long)r.vbat, r.rssi, r.snr, (long)r.freqErr, status);
    } else {
      snprintf(line, sizeof line, "RX,%lu,,,,,,,,,%d,%.2f,%ld,%s\n",
               (unsigned long)millis(), r.rssi, r.snr, (long)r.freqErr, status);
    }
    Serial.print(line);
  }

  if (millis() - lastStats >= STATS_EVERY_MS) {
    lastStats = millis();
    Serial.printf("#STATS ok=%lu crc=%lu parse=%lu range=%lu dup=%lu lost_on_air=%lu queued=%u "
                  "posted=%lu post_fail=%lu rejected=%lu dropped=%lu wifi=%s rssi_wifi=%d\n",
                  (unsigned long)cntRxOk, (unsigned long)cntCrc, (unsigned long)cntParse, (unsigned long)cntRange,
                  (unsigned long)cntDup, (unsigned long)cntGap, (unsigned)uxQueueMessagesWaiting(readingQueue),
                  (unsigned long)cntPosted, (unsigned long)cntPostFail, (unsigned long)cntRejected,
                  (unsigned long)cntDropped, WiFi.status() == WL_CONNECTED ? "up" : "down", WiFi.RSSI());
  }
}
