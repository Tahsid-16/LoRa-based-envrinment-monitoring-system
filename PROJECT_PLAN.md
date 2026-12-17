# Project Upgrade Plan — LoRa-Based Environmental Monitoring System

**Team:** Byte Us · **Plan written:** 7 December 2026 · **Status:** Software built (WP1–WP4, WP8, analysis tools); hardware tests and report still to do

> **Progress, 7 Dec 2026.** Code for WP1 (gateway), WP2 (sender), WP3 (secure API), WP4 (dashboard) and WP8 (repo layout, schema, LICENSE, README) is in the repository, plus scripts for WP5–WP7 (`tests/serial_logger.py`, `firmware/power_logger`, `analysis/*.py`). Verified so far: all three sketches compile for ESP32; the packet encode/decode logic passes a PC test; the API passes 22/22 automated tests (`python tests/run_api_tests.py`); the dashboard was checked with simulated data. **Not yet verified on real hardware or on MySQL** — that is the first job of week 1 (milestone M1).
>
> **Progress, 17 Dec 2026 (v3).** The dashboard is now a multi-user product: login/logout, roles (admin / operator / viewer), user management with temporary passwords, account lockout, CSRF protection and security headers, configurable alert rules with hysteresis plus offline / sensor-fault / packet-loss alerts, live notifications (badge, toasts, sound), node names, settings and an activity log. 62 automated checks pass (`python tests/run_api_tests.py`). Still not run on MySQL or real hardware.

This plan turns the current prototype into a version that is complete, secure and **backed by measured evidence**. It answers each point of the reviewer feedback on the report (`232-115-147_Section-D.pdf`) and fixes the gaps found in this repository.

---

## 1. Where the project stands today

### 1.1 What is in the repository

| File | What it does | State |
|---|---|---|
| `lora_sender.ino` | Reads DHT11 + BMP280, sends `"temp,hum,press"` over LoRa 433 MHz every 5 s | Works, but has issues (see 1.3) |
| `save_reading.php` | Receives JSON by POST and inserts it into MySQL | Works, no security or validation |
| `get_data.php` | Returns the last 50 readings as JSON | Works |
| `db_connect.php` | MySQL connection (root, no password) | Works, dev-only |
| `dashboard.html` | Chart.js dashboard: cards, line chart, bar chart, theme toggle, 2 s refresh | Works |
| `README.md` | Project documentation | Out of date in several places |

### 1.2 What is missing

| Missing piece | Why it matters |
|---|---|
| **Receiver / gateway firmware (`lora_receiver.ino`)** | **The system cannot run end to end without it.** The report (Section 3.2) describes it and the README says *"not included, needs separate receiver script"*. Nothing carries data from the LoRa link to `save_reading.php`. This is the top priority. |
| Database schema file (`.sql`) | Nobody can recreate the database from the repo alone. |
| `LICENSE` file | The README links to it, but it does not exist. |
| Any test data, test scripts or results | The reviewer's main criticism: no evidence. |
| Wiring diagram | Only photos exist; no schematic. |

### 1.3 Problems found in the existing code

| # | Where | Problem | Fix |
|---|---|---|---|
| B1 | `lora_sender.ino` | Sends **DHT11** temperature, but the report says temperature comes from the **BMP280**. | Send both temperatures; use BMP280 as the main value. |
| B2 | `lora_sender.ino` | No packet sequence number or node ID → **packet loss cannot be measured**. | Add `node_id` and `seq` to every packet. |
| B3 | `lora_sender.ino` | `while (!Serial);` hangs forever when running on a battery with no USB. | Remove it, or time out after 2 s. |
| B4 | `lora_sender.ino` | `while (1);` on sensor or LoRa failure freezes the node permanently. | Retry, then `ESP.restart()`. |
| B5 | `lora_sender.ino` | `delay(5000)` keeps the ESP32 fully awake → defeats the low-power goal. | Deep-sleep between readings (Phase 4). |
| B6 | `save_reading.php` | No authentication: anyone on the network can insert fake data. | API key in a request header. |
| B7 | `save_reading.php` | No range or type checks; SQL built by string interpolation. | Validation and prepared statements. |
| B8 | `save_reading.php` / `db_connect.php` | Error responses echo the SQL query and DB error (information leak). | Generic error to the client, details to a log. |
| B9 | `README.md` | Names `save_data.php` and `index.html` (real names: `save_reading.php`, `dashboard.html`); schema uses `FLOAT` while the report says `DECIMAL`; claims "up to 2 km" with no test; status says "Completed". | Rewrite after the upgrade. |
| B10 | Report Fig. 5 | The dashboard screenshot shows empty values (`-- --`) and empty charts. | Replace with a screenshot showing live data. |

---

## 2. Project objectives

Each objective is measurable, so we can say at the end whether it was met.

| ID | Objective | Measured by (success criterion) | Answers reviewer point |
|---|---|---|---|
| **O1** | **Complete the end-to-end pipeline** by writing the missing receiver/gateway firmware. | A reading travels sender → LoRa → gateway → PHP → MySQL → dashboard continuously for **24 h** with no manual restart. | Missing receiver code |
| **O2** | **Measure the LoRa link** (RSSI, SNR, packet delivery ratio) at increasing distances. | A range table with **≥ 6 distances**, **≥ 200 packets** per point, for **2 settings** (SF7 and SF12), in line-of-sight and obstructed paths. | #1 No range / packet-loss data |
| **O3** | **Validate sensor accuracy** against a reference. | Mean error, max deviation and RMSE for temperature, humidity and pressure over **≥ 24 h** of paired readings. | #2 No accuracy figures |
| **O4** | **Secure the ingestion path** (PHP API). | 100 % of the test cases in Section 6.4 behave as expected (bad key, malformed JSON, out-of-range values, injection attempts are rejected and logged). | #3 No security / validation |
| **O5** | **Measure power use and estimate battery life** of the sender node. | Current measured in sleep, sensor-read, TX and idle states; projected battery life for at least **3 send intervals**. | #4 No power measurements |
| **O6** | **Upgrade the dashboard** to show link quality and system health. | Dashboard shows RSSI/SNR, packet delivery ratio, last-seen time with a "stale data" warning, and CSV export. | Supports O2/O5 evidence |
| **O7** | **Clean up the repository** so anyone can rebuild the system. | A new team member can set the system up from the README alone, using the `.sql` file and a config template. | Maintainability claim |
| **O8** | **Rewrite the report** to full academic standard. | Report has abstract, literature survey (≥ 10 sources), results chapter with tables/graphs, discussion of limits, and expanded future work. | #5 Thin report |

---

## 3. Target design

### 3.1 Architecture (after upgrade)

```
 SENDER NODE (ESP32)                     GATEWAY (ESP32)                       SERVER (XAMPP)
 ┌──────────────────────┐   LoRa 433 MHz  ┌──────────────────────────┐ Wi-Fi  ┌───────────────────────────┐
 │ BMP280 (temp, press) │ ──────────────▶ │ receive + check packet    │ HTTP   │ api/ingest.php            │
 │ DHT11  (hum, temp)   │  node,seq,data  │ add RSSI, SNR, freq. err  │ POST   │  · API-key check          │
 │ battery voltage (ADC)│                 │ POST JSON with API key    │ ─────▶ │  · validate + prepared SQL│
 │ deep sleep between   │                 │ retry + local buffer if   │        │  · log rejected requests  │
 │ readings             │                 │ server is unreachable     │        │ MySQL ─▶ dashboard        │
 └──────────────────────┘                 └──────────────────────────┘        └───────────────────────────┘
```

### 3.2 New LoRa packet format

Plain CSV kept short to minimise airtime:

```
<node_id>,<boot_id>,<seq>,<t_bmp>,<t_dht>,<hum>,<press>,<vbat_mV>,<crc8>
example:  N1,48213,1042,27.84,28.0,61.0,1006.42,3987,98
```

- `boot_id` — random number chosen at each power-on; `seq` — increments every packet (kept in RTC memory through deep sleep). Gaps in `seq` within one `boot_id` = lost packets → **PDR**. Using `boot_id` means a sender restart never looks like a duplicate.
- `crc8` — CRC-8 (poly 0x07) of the text before it; the gateway drops corrupted packets and counts them. The radio's own hardware CRC is enabled as well.
- An empty field = that sensor failed this time; the other values are still used.
- LoRa sync word set to a private value (`0x34`) so we ignore other people's 433 MHz traffic.

### 3.3 Gateway → server JSON

```json
{
  "node_id": "N1", "boot_id": 48213, "seq": 1042,
  "t_bmp": 27.84, "t_dht": 28.0, "humidity": 61.0, "pressure": 1006.42,
  "vbat_mv": 3987, "rssi": -87, "snr": 7.25, "freq_error": -1520,
  "sf": 7, "bw": 125000, "gateway_id": "GW1"
}
```
Header: `X-API-Key: <secret>`.

### 3.4 Updated database schema

Implemented in [`database/schema.sql`](database/schema.sql): `readings` (now with `node_id`, `boot_id`, `seq`, both temperatures, battery, RSSI, SNR, frequency error, SF, gateway; unique key on `node_id + boot_id + seq` so retries cannot create duplicates), `ingest_log` (every rejected request) and `test_runs` (marks the time window of each experiment). It also creates a least-privilege MySQL user `lora_app` (SELECT/INSERT only).

---

## 4. Work packages

Owners follow the README team roles; change as the team agrees.

### WP1 — Receiver / gateway firmware ⚠ critical · Owner: Armaan (+ Tahsid)
1. Create `firmware/lora_receiver/lora_receiver.ino` (same SPI pins as sender: SS 5, RST 14, DIO0 2; 433 MHz).
2. Receive packets in a callback; read `LoRa.packetRssi()`, `LoRa.packetSnr()`, `LoRa.packetFrequencyError()`.
3. Parse and check the packet (field count, checksum, numeric ranges). Count good / bad / duplicate packets.
4. Connect to Wi-Fi with auto-reconnect; POST JSON to `api/ingest.php` with the API key.
5. If the POST fails: retry 3 times with back-off, keep up to ~100 readings in a RAM queue, send them when the server is back.
6. Print every step to Serial (useful for the report and for debugging).
7. Keep Wi-Fi SSID, password, server URL and API key in `config.h` (git-ignored) with a `config.example.h` in the repo.

**Done when:** O1's 24-hour soak test passes.

### WP2 — Sender firmware upgrade · Owner: Armaan / Akib
1. Fix B1–B4 (send both temperatures, add `node_id` + `seq`, remove blocking loops).
2. Check sensor values before sending (NaN, out-of-range) and add a status flag.
3. Measure battery voltage on an ADC pin through a 100 k / 100 k divider.
4. Put LoRa radio (`LoRa.sleep()`) and ESP32 into deep sleep between readings; send interval configurable (e.g. 10 s / 60 s / 300 s).
5. Make SF, bandwidth, coding rate and TX power configurable at the top of the file (needed for the range test).

### WP3 — Secure backend API · Owner: Aryan / Enamul
1. New `api/ingest.php` replacing `save_reading.php`:
   - accept only `POST` with `Content-Type: application/json`;
   - check `X-API-Key` with `hash_equals()`; key stored in `config.php` outside the web root / git-ignored;
   - validate every field: types, required fields, ranges (temp −40…85 °C, hum 0…100 %, press 300…1100 hPa, rssi −140…0);
   - insert with **prepared statements** (`$stmt->bind_param`);
   - return clear status codes: `201` saved, `400` bad data, `401` bad key, `409` duplicate, `500` server error — with no SQL text in responses;
   - log every rejection to `ingest_log`.
2. Create a dedicated MySQL user with only `INSERT, SELECT` rights (stop using `root` with no password).
3. Update `get_data.php`: prepared statements, optional `?limit=` and `?from=&to=` parameters, add a `stats` endpoint (PDR, mean RSSI per hour).
4. Add `database/schema.sql` with the schema from 3.4.

### WP4 — Dashboard upgrade · Owner: Aryan
1. Show both temperatures, humidity, pressure, **battery voltage**, **RSSI and SNR**.
2. Packet delivery ratio card (from `seq` gaps), "last seen X s ago" with a red **stale** badge after 3 missed intervals.
3. Date-range filter and **CSV export** (needed to make report graphs).
4. Show axis units and separate y-axes (pressure ~1000 hPa flattens the other lines on one axis).
5. Take a fresh screenshot with live data for the report (fixes B10).

### WP5 — Range and link-quality experiment · Owner: Tahsid / Akib  → O2
See test plan 6.1.

### WP6 — Sensor accuracy experiment · Owner: Enamul / Akib  → O3
See test plan 6.2.

### WP7 — Power measurement · Owner: Akib  → O5
See test plan 6.3.

### WP8 — Repository cleanup · Owner: Tahsid  → O7
1. New layout:
   ```
   firmware/lora_sender/   firmware/lora_receiver/   firmware/common/ (packet format, checksum)
   web/ (dashboard.html, api/, config.example.php)   database/schema.sql
   tests/ (api_tests.ps1 or .py, analysis notebooks)  docs/ (wiring diagram, photos, results CSVs)
   ```
2. Add `LICENSE`, `.gitignore` (config files with secrets), wiring diagram (Fritzing or draw.io).
3. Rewrite README: correct file names, real measured range, honest status, setup steps that work.

### WP9 — Report rewrite · Owner: everyone, edited by Tahsid  → O8
See Section 7.

---

## 5. Timeline (6 weeks, starting 7 Dec 2026)

| Week | Dates | Work | Milestone |
|---|---|---|---|
| 1 | 7 – 13 Dec | WP1 receiver firmware, WP2 fixes B1–B4, WP3 schema + `ingest.php` | **M1:** first reading flows end to end |
| 2 | 14 – 20 Dec | WP3 security + tests, WP4 dashboard, 24 h soak test | **M2:** O1 and O4 met |
| 3 | 21 – 27 Dec | WP5 range test (field days), WP6 accuracy logging starts | **M3:** range data collected |
| 4 | 28 Dec – 3 Jan | WP2 deep sleep, WP7 power measurement, WP6 analysis | **M4:** O3 and O5 met |
| 5 | 4 – 10 Jan | Analysis, graphs, WP8 repo cleanup, start report rewrite | **M5:** all data and graphs final |
| 6 | 11 – 17 Jan | WP9 report, final screenshots, demo rehearsal | **M6:** submission |

Adjust dates to your actual deadline; keep the order (receiver first, measurements before the report).

---

## 6. Test plans

### 6.1 Range and packet-loss test (O2)

**Setup:** sender on battery at fixed height (~1.5 m), antennas vertical; gateway on a laptop logging Serial output and posting to the server. Each point tagged in `test_runs`.

**Procedure:**
- Distances: 10, 50, 100, 250, 500, 1000 m, then further until PDR < 50 %.
- Two environments: (a) open line-of-sight (field / long road), (b) obstructed (campus buildings).
- Two radio settings: **SF7 / 125 kHz / CR 4/5** (fast, short range) and **SF12 / 125 kHz / CR 4/5** (slow, long range). Same TX power for both.
- **200 packets** per point at a fixed interval (e.g. 3 s for SF7; longer for SF12, whose airtime is around one second per packet).
- Record GPS coordinates of both ends to compute exact distance.

**Metrics:**
- PDR = received unique `seq` ÷ sent `seq` × 100 %
- Packet loss = 100 % − PDR
- Mean and standard deviation of RSSI and SNR
- Corrupted packets (checksum fail)

**Result table template:**

| Distance (m) | Environment | SF | Sent | Received | PDR (%) | RSSI mean ± sd (dBm) | SNR mean (dB) | Corrupt |
|---|---|---|---|---|---|---|---|---|
| 10 | LOS | 7 | 200 | | | | | |

**Graphs:** PDR vs distance, RSSI vs distance (with a fitted log-distance path-loss line).

### 6.2 Sensor accuracy test (O3)

**Reference:** a calibrated digital thermo-hygrometer (borrow from a lab if possible) placed next to the node; for pressure, the nearest official weather station reading (e.g. Sylhet airport METAR / BMD data). METAR gives sea-level pressure (QNH), so convert it to station pressure using the site's altitude before comparing.

**Procedure:**
1. Place node and reference together, out of direct sun, for **≥ 24 h** (covers day/night range).
2. Log reference values every 10 min (manually or from its logger) and match them to the nearest node reading by time.
3. Also compare the BMP280 temperature with the DHT11 temperature (two sensors in the same place).

**Metrics per parameter:** mean error (bias), mean absolute error, max deviation, RMSE, and compare with the datasheet accuracy (DHT11: about ±2 °C, ±5 % RH; BMP280: about ±1 °C, ±1 hPa — check the exact values in the datasheets you cite).

| Parameter | Sensor | n | Bias | MAE | Max dev. | RMSE | Datasheet spec | Within spec? |
|---|---|---|---|---|---|---|---|---|
| Temperature | BMP280 | | | | | | | |
| Temperature | DHT11 | | | | | | | |
| Humidity | DHT11 | | | | | | | |
| Pressure | BMP280 | | | | | | | |

If a constant bias is found, add an offset correction in firmware and show before/after error.

### 6.3 Power measurement (O5)

**Instrument:** INA219 current sensor in series with the sender's supply (read by a third microcontroller or the gateway), or a USB power meter / multimeter for steady states.

**States to measure:**

| State | Current (mA) | Duration per cycle (s) |
|---|---|---|
| Boot + sensor read | | |
| LoRa transmit (SF7) | | |
| LoRa transmit (SF12) | | |
| LoRa receive / listening (gateway node) | | continuous |
| Active idle (`delay`, old firmware) | | |
| Deep sleep (ESP32 + LoRa asleep) | | |

**Battery life estimate:**
average current = Σ (current × duration) ÷ cycle time; battery life (h) = capacity (mAh) × 0.8 ÷ average current.
Compute for intervals of 10 s, 60 s and 300 s, and for old firmware vs deep-sleep firmware, using e.g. a 2000 mAh 18650 cell.

**Be honest about limits:** ESP32 dev boards have a USB-serial chip, regulator and power LED that draw several mA even in deep sleep. Report the measured value and state that a bare ESP32 module would go much lower.

### 6.4 API security tests (O4)

Script these (PowerShell `Invoke-WebRequest` or Python `requests`) so they can be re-run:

| # | Request | Expected |
|---|---|---|
| T1 | Valid JSON + valid key | 201, row saved |
| T2 | No API key | 401, logged |
| T3 | Wrong API key | 401, logged |
| T4 | Malformed JSON | 400, logged |
| T5 | Missing field | 400 |
| T6 | Humidity = 150 | 400 |
| T7 | `"temperature": "25'); DROP TABLE readings;--"` | 400, table intact |
| T8 | Same `node_id` + `seq` sent twice | Second one 409 / ignored |
| T9 | GET request to ingest endpoint | 405 |
| T10 | Server stopped, gateway keeps receiving | Gateway buffers and sends the backlog once the server is back; no gaps in `seq` |

### 6.5 Soak test (O1)

Run the whole system for 24 h. Report: total packets, PDR, gateway restarts, Wi-Fi reconnects, server errors.

---

## 7. Report rewrite (O8)

New structure:

1. **Abstract** (150–250 words, include the key measured numbers)
2. Introduction — problem, aims, objectives O1–O8, contributions
3. **Literature survey** — at least 10 sources: LoRa physical layer (SF, BW, link budget), LoRa vs LoRaWAN, published LoRa range studies, low-cost environmental sensor accuracy studies (DHT11 vs others), IoT data security, similar ESP32/LoRa monitoring systems. End with a comparison table of related work vs this project.
4. System design — architecture diagram, packet format, schema, wiring **schematic** (not only photos)
5. Implementation — sender, **gateway**, API, dashboard (short code excerpts, flowcharts)
6. **Testing and evaluation** — methods and results from 6.1–6.5 with tables and graphs
7. **Discussion** — what the numbers mean, limits (DHT11 resolution, single node, dev-board power draw, local server only)
8. Conclusion
9. **Future work** — deep-sleep scheduling refinements, LoRaWAN with a standard gateway and Adaptive Data Rate, multiple sensor nodes with collision handling, gateway failover / second gateway, cloud deployment with HTTPS, MQTT, threshold alerts (SMS/email), solar-powered node, better sensors (BME280/SHT31), payload encryption (AES), OTA firmware updates
10. References (consistent IEEE or APA style)
11. Appendices — full code links, raw data, task distribution

Also fix the cover page typo ("3nd" → "3rd") and the table of contents numbering.

---

## 8. Risks and mitigations

| Risk | Impact | Mitigation |
|---|---|---|
| Receiver takes longer than planned | Blocks everything else | Start it first; build a "fake sender" sketch for testing the gateway alone |
| No calibrated reference instrument | O3 weaker | Use weather station data for pressure; cross-compare BMP280 vs DHT11; borrow a lab instrument early |
| Bad weather / no access for field range test | O2 delayed | Book two field days in week 3; campus test as backup |
| INA219 not available | O5 delayed | Order now; USB power meter / multimeter as fallback for steady states |
| Wi-Fi at the test site unreliable | Lost data during tests | Gateway also logs every packet to Serial → save to file on the laptop |
| Radio regulations for 433 MHz | Compliance | Keep TX power and duty cycle within local ISM-band rules; state the settings used in the report |

## 9. Shopping / equipment list

- INA219 current sensor module (1–2)
- 18650 cell + holder (or LiPo) + a 3.3 V regulator suitable for battery use
- 2 × 100 kΩ resistors (battery voltage divider)
- Reference thermo-hygrometer (borrow if possible)
- Phone with GPS app for distance measurement; power bank for the gateway in the field

## 10. Definition of done

- [ ] `lora_receiver.ino` in the repo, and the 24 h soak test passed
- [ ] Sender sends `node_id`, `seq`, both temperatures and battery voltage; no blocking loops
- [ ] `api/ingest.php` passes all tests T1–T10
- [ ] Range table and graphs (SF7 + SF12, LOS + obstructed)
- [ ] Accuracy table with bias / MAE / max / RMSE
- [ ] Power table and battery-life projection
- [ ] Dashboard shows link quality, PDR, stale-data warning, CSV export
- [ ] Repo has schema file, LICENSE, config templates, accurate README
- [ ] Report rewritten with abstract, survey, evaluation chapter, expanded future work
