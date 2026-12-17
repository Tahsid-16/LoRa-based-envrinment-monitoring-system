/*
 * LoRa Environment Monitor — SENDER / SENSOR NODE (ESP32 + BMP280 + DHT11 + SX1278 Ra-02)
 *
 * Every SEND_INTERVAL_S seconds:
 *   read BMP280 (temperature, pressure) + DHT11 (humidity, temperature) + battery voltage,
 *   build a CSV packet with node id, boot id, sequence number and CRC-8, send it over LoRa,
 *   then deep-sleep (USE_DEEP_SLEEP 1) or wait (USE_DEEP_SLEEP 0).
 *
 * Packet:  <node>,<boot>,<seq>,<t_bmp>,<t_dht>,<hum>,<press>,<vbat_mv>,<CRC8 hex>
 * Example: N1,48213,1042,27.84,28.0,61.0,1006.42,3987,A3
 *   - an empty field means that sensor could not be read this time
 *   - boot = random id picked at power-on; seq counts packets since then.
 *     The server uses gaps in seq to measure packet loss (Packet Delivery Ratio).
 *
 * Serial output (115200): one "TX,..." line per packet, used as the "sent" log in range tests.
 *
 * Wiring:  BMP280 SDA->GPIO21 SCL->GPIO22 (address 0x76, falls back to 0x77)
 *          DHT11 DATA->GPIO4
 *          SX1278 NSS->GPIO5 RST->GPIO14 DIO0->GPIO2 SCK->GPIO18 MISO->GPIO19 MOSI->GPIO23
 *          Battery voltage (optional): battery+ -> 100k -> GPIO35 -> 100k -> GND
 */
#include <SPI.h>
#include <LoRa.h>
#include <Wire.h>
#include <Adafruit_Sensor.h>
#include <Adafruit_BMP280.h>
#include "DHT.h"
#include "esp_sleep.h"

// ================= Node settings =================
#define NODE_ID          "N1"   // 1-8 characters: letters, digits, _ or -
#define SEND_INTERVAL_S  10     // seconds between packets (range test: 3 for SF7; power test: 10 / 60 / 300)
#define USE_DEEP_SLEEP   1      // 1 = deep sleep between packets (low power), 0 = stay awake (old behaviour)

// ================= Radio settings: MUST match firmware/lora_receiver =================
#define LORA_FREQ       433E6
#define LORA_SF         7       // 7..12; for the SF12 range test set 12 here AND in the receiver
#define LORA_BW         125E3
#define LORA_CR         5
#define LORA_SYNC_WORD  0x34
#define LORA_TX_DBM     17      // 2..20 dBm; keep within local regulations

// ================= Sensor calibration (fill in after the accuracy experiment) =================
#define T_BMP_OFFSET    0.0f    // added to BMP280 temperature (°C)
#define T_DHT_OFFSET    0.0f    // added to DHT11 temperature (°C)
#define HUM_OFFSET      0.0f    // added to DHT11 humidity (%)
#define PRESS_OFFSET    0.0f    // added to BMP280 pressure (hPa)

// ================= Pins =================
#define LORA_SS     5
#define LORA_RST    14
#define LORA_DIO0   2
#define DHT_PIN     4
#define DHT_TYPE    DHT11
#define VBAT_PIN    35          // set to -1 if no battery divider is fitted
#define VBAT_DIVIDER 2.0f       // 100k/100k divider halves the voltage

DHT dht(DHT_PIN, DHT_TYPE);
Adafruit_BMP280 bmp;

// RTC memory survives deep sleep and ESP.restart(), but not a power cut.
RTC_DATA_ATTR uint32_t rtcMagic = 0;
RTC_DATA_ATTR uint16_t bootId = 0;
RTC_DATA_ATTR uint32_t seq = 0;
static const uint32_t MAGIC = 0x10AA2026;

static bool bmpOk = false;
static bool loraOk = false;

// Identical function in the receiver.
uint8_t crc8(const char *data, size_t len) {
  uint8_t crc = 0x00;
  for (size_t i = 0; i < len; i++) {
    crc ^= (uint8_t)data[i];
    for (uint8_t b = 0; b < 8; b++) crc = (crc & 0x80) ? (uint8_t)((crc << 1) ^ 0x07) : (uint8_t)(crc << 1);
  }
  return crc;
}

// Appends ",<value>" or "," when the value is invalid.
void appendField(char *buf, size_t size, float v, int decimals) {
  size_t len = strlen(buf);
  if (isnan(v)) snprintf(buf + len, size - len, ",");
  else snprintf(buf + len, size - len, ",%.*f", decimals, v);
}

bool initBmp() {
  for (int attempt = 0; attempt < 3; attempt++) {
    if (bmp.begin(0x76) || bmp.begin(0x77)) {
      // Forced mode: the sensor measures once on request and sleeps otherwise (saves power).
      bmp.setSampling(Adafruit_BMP280::MODE_FORCED, Adafruit_BMP280::SAMPLING_X2,
                      Adafruit_BMP280::SAMPLING_X16, Adafruit_BMP280::FILTER_OFF,
                      Adafruit_BMP280::STANDBY_MS_1);
      return true;
    }
    delay(100);
  }
  Serial.println("# BMP280 not found - sending without temperature/pressure from BMP280");
  return false;
}

bool initLoRa() {
  LoRa.setPins(LORA_SS, LORA_RST, LORA_DIO0);
  for (int attempt = 0; attempt < 3; attempt++) {
    if (LoRa.begin(LORA_FREQ)) {
      LoRa.setSpreadingFactor(LORA_SF);
      LoRa.setSignalBandwidth(LORA_BW);
      LoRa.setCodingRate4(LORA_CR);
      LoRa.setSyncWord(LORA_SYNC_WORD);
      LoRa.setTxPower(LORA_TX_DBM);
      LoRa.enableCrc();
      return true;
    }
    delay(200);
  }
  Serial.println("# LoRa init failed - check wiring");
  return false;
}

int readBatteryMv() {
  if (VBAT_PIN < 0) return -1;
  uint32_t sum = 0;
  for (int i = 0; i < 8; i++) sum += analogReadMilliVolts(VBAT_PIN);
  int mv = (int)((sum / 8) * VBAT_DIVIDER);
  return mv < 500 ? -1 : mv;   // nothing connected -> report "not measured"
}

void sendOnce() {
  // ---- read sensors ----
  float tBmp = NAN, press = NAN;
  if (bmpOk && bmp.takeForcedMeasurement()) {
    tBmp = bmp.readTemperature();
    press = bmp.readPressure() / 100.0f;
    if (isnan(tBmp) || tBmp < -40 || tBmp > 85) tBmp = NAN; else tBmp += T_BMP_OFFSET;
    if (isnan(press) || press < 300 || press > 1100) press = NAN; else press += PRESS_OFFSET;
  }

  float hum = dht.readHumidity();
  float tDht = dht.readTemperature();
  if (isnan(hum) || isnan(tDht)) {          // DHT11 sometimes misses a read: one retry after its 1 s minimum
    delay(1100);
    hum = dht.readHumidity(true);
    tDht = dht.readTemperature(false, true);
  }
  if (isnan(tDht) || tDht < -40 || tDht > 85) tDht = NAN; else tDht += T_DHT_OFFSET;
  if (isnan(hum) || hum < 0 || hum > 100) hum = NAN; else hum = constrain(hum + HUM_OFFSET, 0.0f, 100.0f);

  int vbat = readBatteryMv();

  // ---- build packet ----
  char pkt[100];
  snprintf(pkt, sizeof pkt, "%s,%u,%lu", NODE_ID, bootId, (unsigned long)seq);
  appendField(pkt, sizeof pkt, tBmp, 2);
  appendField(pkt, sizeof pkt, tDht, 1);
  appendField(pkt, sizeof pkt, hum, 1);
  appendField(pkt, sizeof pkt, press, 2);
  size_t len = strlen(pkt);
  if (vbat < 0) snprintf(pkt + len, sizeof pkt - len, ",");
  else snprintf(pkt + len, sizeof pkt - len, ",%d", vbat);
  len = strlen(pkt);
  snprintf(pkt + len, sizeof pkt - len, ",%02X", crc8(pkt, len));

  // ---- transmit ----
  bool sent = false;
  if (loraOk) {
    LoRa.beginPacket();
    LoRa.print(pkt);
    sent = LoRa.endPacket() == 1;          // blocks until the radio has finished sending
    LoRa.sleep();
  }
  Serial.printf("TX,%lu,%s,%s\n", (unsigned long)millis(), pkt, sent ? "SENT" : "FAIL");
  seq++;                                   // counts attempts, so a failed send also shows up as loss
}

void setup() {
  uint32_t wakeMs = millis();
  Serial.begin(115200);                    // no while(!Serial): the node must run on battery without USB

  if (rtcMagic != MAGIC) {                 // first start after power-on
    rtcMagic = MAGIC;
    bootId = (uint16_t)(esp_random() & 0xFFFF);
    seq = 0;
    Serial.printf("# Sender %s cold boot, boot id %u, interval %d s, deep sleep %s, SF%d\n",
                  NODE_ID, bootId, SEND_INTERVAL_S, USE_DEEP_SLEEP ? "on" : "off", LORA_SF);
    Serial.println("#TX,ms,node,boot,seq,t_bmp,t_dht,hum,press,vbat_mv,crc,status");
  }

  Wire.begin(21, 22);
  dht.begin();
  bmpOk = initBmp();
  loraOk = initLoRa();

#if USE_DEEP_SLEEP
  sendOnce();                              // if LoRa failed, the next wake re-initialises it from scratch
  uint32_t busyMs = millis() - wakeMs;
  uint64_t sleepUs = (uint64_t)SEND_INTERVAL_S * 1000000ULL;
  sleepUs = busyMs * 1000ULL < sleepUs ? sleepUs - busyMs * 1000ULL : 1000000ULL;
  Serial.flush();
  esp_sleep_enable_timer_wakeup(sleepUs);
  esp_deep_sleep_start();                  // wakes up by running setup() again
#endif
}

void loop() {
  // Only reached when USE_DEEP_SLEEP is 0.
  static uint32_t lastSend = 0;
  static bool first = true;
  if (first || millis() - lastSend >= SEND_INTERVAL_S * 1000UL) {
    first = false;
    lastSend = millis();
    if (!loraOk) loraOk = initLoRa();
    if (!bmpOk) bmpOk = initBmp();
    sendOnce();
  }
  delay(10);
}
