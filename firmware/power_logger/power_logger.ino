/*
 * POWER LOGGER — measures the sender node's current with an INA219 module (objective O5).
 *
 * Use a spare ESP32 (or temporarily the gateway board). The INA219 sits in series with the
 * sender's supply:   power source (+) -> INA219 VIN+ -> INA219 VIN- -> sender 5V/VIN pin
 *                    grounds of power source, sender, INA219 and this logger connected together.
 * INA219: SDA->GPIO21  SCL->GPIO22  VCC->3.3V  GND->GND   (I2C address 0x40, shunt 0.1 ohm "R100")
 * Important: power the sender ONLY through the INA219 during the test (unplug its USB cable),
 * otherwise the USB current bypasses the sensor.
 *
 * No extra library needed: the INA219 registers are read directly.
 *
 * Output (115200 baud), one line per WINDOW_MS:
 *   P,<t_ms>,<avg_mA>,<min_mA>,<max_mA>,<bus_V>,<total_mAh>,<overall_avg_mA>
 * Save it with:  python tests/serial_logger.py COM7 --out docs/results/power_10s_deepsleep.csv
 * Analyse with:  python analysis/power_analysis.py --log docs/results/power_10s_deepsleep.csv
 * overall_avg_mA after several full send cycles is the number to use for battery-life estimates.
 */
#include <Wire.h>

#define INA219_ADDR   0x40
#define SHUNT_OHMS    0.1f
#define WINDOW_MS     100      // averaging window per output line; 100 ms still shows each LoRa transmission

static bool writeReg(uint8_t reg, uint16_t v) {
  Wire.beginTransmission(INA219_ADDR);
  Wire.write(reg); Wire.write(v >> 8); Wire.write(v & 0xFF);
  return Wire.endTransmission() == 0;
}
static bool readReg(uint8_t reg, int16_t &out) {
  Wire.beginTransmission(INA219_ADDR);
  Wire.write(reg);
  if (Wire.endTransmission(false) != 0) return false;
  if (Wire.requestFrom((uint8_t)INA219_ADDR, (uint8_t)2) != 2) return false;
  out = (int16_t)((Wire.read() << 8) | Wire.read());
  return true;
}

double totalMAs = 0;          // charge since start, in mA*seconds
uint32_t startMs, windowStart;
double winSum = 0; float winMin = 1e9, winMax = -1e9; uint32_t winN = 0;
uint32_t lastSampleUs;

void setup() {
  Serial.begin(115200);
  Wire.begin(21, 22);
  Wire.setClock(400000);
  // 32 V bus range, +/-320 mV shunt range (+/-3.2 A with 0.1 ohm), 12-bit, continuous shunt + bus
  while (!writeReg(0x00, 0x399F)) {
    Serial.println("# INA219 not found at 0x40 - check wiring");
    delay(1000);
  }
  Serial.println("# INA219 power logger ready");
  Serial.println("#P,t_ms,avg_mA,min_mA,max_mA,bus_V,total_mAh,overall_avg_mA");
  startMs = windowStart = millis();
  lastSampleUs = micros();
}

void loop() {
  int16_t shuntRaw;
  if (!readReg(0x01, shuntRaw)) return;
  uint32_t nowUs = micros();
  float mA = shuntRaw * 0.01f / SHUNT_OHMS;          // LSB = 10 uV
  totalMAs += mA * (nowUs - lastSampleUs) / 1e6;      // integrate charge over real elapsed time
  lastSampleUs = nowUs;
  winSum += mA; winN++;
  winMin = min(winMin, mA); winMax = max(winMax, mA);

  uint32_t now = millis();
  if (now - windowStart >= WINDOW_MS) {
    int16_t busRaw = 0;
    readReg(0x02, busRaw);
    float busV = ((uint16_t)busRaw >> 3) * 0.004f;    // LSB = 4 mV
    double elapsedS = (now - startMs) / 1000.0;
    Serial.printf("P,%lu,%.2f,%.2f,%.2f,%.3f,%.5f,%.3f\n", (unsigned long)(now - startMs),
                  winSum / winN, winMin, winMax, busV, totalMAs / 3600.0,
                  elapsedS > 0 ? totalMAs / elapsedS : 0.0);
    windowStart = now; winSum = 0; winN = 0; winMin = 1e9; winMax = -1e9;
  }
}
