# 🌡️ LoRa Environment Monitoring System

**Byte Us Team Project** — real-time environmental monitoring with ESP32, LoRa SX1278 (433 MHz), PHP/MySQL and a web dashboard.

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)
![ESP32](https://img.shields.io/badge/ESP32-Arduino_core_3.x-green)
![LoRa](https://img.shields.io/badge/LoRa-SX1278_433MHz-blue)
![PHP](https://img.shields.io/badge/Backend-PHP_8_/_MySQL-purple)
![Status](https://img.shields.io/badge/Status-v3_in_testing-orange)

> **Version 3** turns the dashboard into a multi-user product: login/logout, roles, user management,
> configurable alerts with live notifications, node naming and an activity log.
> **Version 2** added the gateway firmware that was missing from v1, packet sequence numbers for
> packet-loss measurement, link-quality logging (RSSI/SNR), a secured ingest API, deep sleep on the
> sender, and scripts for the range, accuracy and power experiments.
> See [PROJECT_PLAN.md](PROJECT_PLAN.md) for objectives and test plans.
> Range, accuracy and power figures are **not yet measured** — fill them in from `docs/results/`.

## Contents
- [Product features](#-product-features)
- [Quick demo](#-quick-demo-no-hardware-needed)
- [How it works](#-how-it-works)
- [Repository layout](#-repository-layout)
- [Hardware and wiring](#-hardware-and-wiring)
- [Setup](#-setup)
- [Running the experiments](#-running-the-experiments)
- [API reference](#-api-reference)
- [Troubleshooting](#-troubleshooting)
- [Team](#-team)

## ✨ Product features

| Area | What you get |
|---|---|
| **Accounts** | Login / logout, first-run setup page, three roles: **Administrator** (everything), **Operator** (can acknowledge alerts), **Viewer** (read only). Admins create users with a one-time temporary password that must be changed at first login, reset passwords, change roles, disable, unlock or delete accounts. |
| **Security** | Passwords hashed with `password_hash` (bcrypt). Session cookie is HttpOnly + SameSite, new session id at login, 30 min idle / 12 h maximum session. CSRF token on every form and on POST API calls. Account locks for 15 min after 5 wrong passwords; an IP is throttled after 20 failures in 15 min. Content-Security-Policy, no framing, prepared SQL everywhere, all output escaped. Can't delete/disable yourself or remove the last admin. |
| **Alerts** | Threshold rules checked on every reading (temperature, humidity, pressure, battery, RSSI, SNR) with warning/critical severity and hysteresis so alerts don't flap. Built-in checks: **node offline**, **sensor not responding**, **packet loss**. Alerts clear automatically when the value recovers; operators acknowledge them. Defaults are created on first run and editable under **Settings**. |
| **Notifications** | Red/amber alert strip on the dashboard, affected cards outlined, alert count badge in the menu and the browser tab title, pop-up toasts for new alerts on every page, optional alert sound (🔔 button). |
| **Pages** | Dashboard · Alerts (active + history with filters) · Settings (site name, offline time, packet-loss level, alert rules, node names/locations) · Users · Activity (audit log of logins, lockouts, user and settings changes, acknowledgements, plus rejected gateway requests) · My account (change password, recent sign-ins). |
| **Tools** | `tools/create_user.php` (create users / recover a locked-out admin from the command line), `tools/check_alerts.php` (run offline checks from Windows Task Scheduler even when nobody has the dashboard open). |

## 🚀 Quick demo (no hardware needed)

```powershell
python tests/run_demo.py
```
Opens a local copy at **http://127.0.0.1:8080** with two simulated sensor nodes sending live data
(login `demo` / `Demo-pass-2026`, demo database only). Node SIM2 slowly heats up so you can watch alerts
appear. Uses XAMPP's PHP and a throw-away SQLite database in `tests/.tmp/`; stop with Ctrl+C.
The data is simulated: never use it in the report.

## 🏗️ How it works

```
 SENDER NODE (ESP32)                 GATEWAY (ESP32)                      SERVER (XAMPP)
 BMP280: temp + pressure   LoRa      check CRC-8, ranges, duplicates      api/ingest.php
 DHT11:  humidity + temp  ───────▶   add RSSI / SNR / freq. error  ─────▶  API key + validation
 battery voltage          433 MHz    queue + retry if server is down HTTP  prepared SQL → MySQL
 deep sleep between sends            (FreeRTOS upload task)        POST            │
                                                                                   ▼
                                                              index.html dashboard (Chart.js)
```

**LoRa packet** (plain text, ~45 bytes):

```
<node>,<boot>,<seq>,<t_bmp>,<t_dht>,<hum>,<press>,<vbat_mv>,<CRC-8 hex>
N1,48213,1042,27.84,28.0,61.0,1006.42,3987,98
```

- `boot` is a random number chosen each time the sender powers on; `seq` counts packets since then.
  Gaps in `seq` are packets lost on air, so the system can measure its own **Packet Delivery Ratio**.
- An empty field means that sensor failed on that reading; the rest of the packet is still used.
- The radio's hardware CRC plus our CRC-8 drop corrupted packets; a private sync word (`0x34`)
  ignores other LoRa traffic on 433 MHz.

**Gateway → server JSON** (header `X-API-Key: <key>`):

```json
{"node_id":"N1","boot_id":48213,"seq":1042,"t_bmp":27.84,"t_dht":28.0,"humidity":61.0,
 "pressure":1006.42,"vbat_mv":3987,"rssi":-87,"snr":7.25,"freq_error":-1520,"sf":7,"bw":125000,"gateway_id":"GW1"}
```

## 📁 Repository layout

```
firmware/
  lora_sender/lora_sender.ino        sensor node: BMP280 + DHT11 + battery, LoRa TX, deep sleep
  lora_receiver/lora_receiver.ino    gateway: LoRa RX, checks, RSSI/SNR, Wi-Fi upload with retry buffer
  lora_receiver/config.example.h     copy to config.h: Wi-Fi, server URL, API key (git-ignored)
  power_logger/power_logger.ino      INA219 current logger for the power experiment
web/                                 copy this folder to C:\xampp\htdocs\lora-monitor\
  index.php                          dashboard (login required)
  login.php, logout.php, setup.php   sign in / out, first-run admin creation
  alerts.php                         active alerts + history, acknowledge
  settings.php, users.php, audit.php administrator pages
  account.php                        change own password, recent sign-ins
  api/ingest.php                     POST endpoint for the gateway (API key) + alert evaluation
  api/readings.php                   readings as JSON or CSV (login required)
  api/stats.php                      per-node health + active alerts (login required)
  api/alerts.php                     alert list / acknowledge (login required)
  assets/                            app.css, app.js (theme, badge, toasts, sound), dashboard.js
  lib/                               auth, alerts, stats, layout, DB helpers (blocked from the web)
  config.example.php                 copy to config.php: DB login + API keys (git-ignored)
tools/
  create_user.php                    create users / reset a password from the command line
  check_alerts.php                   offline + packet-loss check for Windows Task Scheduler
database/
  schema.sql                         MySQL schema + least-privilege user
  migrate_v1_to_v2.sql               keeps old v1 data as readings_v1
tests/
  run_api_tests.py                   runs both test suites on a temporary SQLite DB (no MySQL needed)
  api_test.py                        gateway ingest security/validation + read endpoints
  app_test.py                        login, roles, lockout, users, CSRF, alerts (39 checks)
  web_client.py                      cookie-keeping HTTP client used by the tests
  fake_gateway.py                    sends SIMULATED readings (testing/demo only — never for the report)
  serial_logger.py                   saves ESP32 serial output with PC timestamps
analysis/
  range_analysis.py                  PDR / RSSI / SNR tables + path-loss fit
  accuracy_analysis.py               bias / MAE / max deviation / RMSE vs a reference
  power_analysis.py                  average current and battery-life projections
docs/results/                        put your raw logs and generated tables here
```

## 🛠️ Hardware and wiring

| Component | Qty | Notes |
|---|---|---|
| ESP32 dev board (ESP32-WROOM-32) + expansion board | 2 | sender + gateway |
| SX1278 Ra-02 LoRa module, 433 MHz, with antenna | 2 | never transmit without the antenna |
| BMP280 (I2C) | 1 | address 0x76 (0x77 also detected) |
| DHT11 | 1 | |
| INA219 current sensor module | 1 | power experiment only, plus a third ESP32 or reuse the gateway |
| 2 × 100 kΩ resistors | 1 pair | battery-voltage divider (optional) |
| Battery: power bank or 18650 cell + holder | 1 | to run the sender away from USB |

**Both nodes — SX1278 (SPI):**

| SX1278 | ESP32 |
|---|---|
| NSS | GPIO 5 |
| SCK | GPIO 18 |
| MISO | GPIO 19 |
| MOSI | GPIO 23 |
| RST | GPIO 14 |
| DIO0 | GPIO 2 |
| 3.3V / GND | 3.3V / GND |

**Sender only:** BMP280 SDA → GPIO 21, SCL → GPIO 22 · DHT11 DATA → GPIO 4 ·
battery + → 100 kΩ → GPIO 35 → 100 kΩ → GND (optional; set `VBAT_PIN -1` if not fitted).

## 📥 Setup

### 1. Arduino IDE
Board package **esp32 by Espressif (3.x)**, board **ESP32 Dev Module**. Libraries (Library Manager):
**LoRa** (Sandeep Mistry), **Adafruit BMP280**, **Adafruit Unified Sensor**, **DHT sensor library** (Adafruit).

### 2. Database
1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. phpMyAdmin → SQL tab → paste and run [`database/schema.sql`](database/schema.sql).
   Change the `lora_app` password in the file first.
   - Upgrading from v2? Just run `schema.sql` again — it only adds the new tables.
   - Upgrading from v1? Run [`database/migrate_v1_to_v2.sql`](database/migrate_v1_to_v2.sql) first; it keeps the old data in `readings_v1`.

### 3. Web server
1. Copy the `web` folder to `C:\xampp\htdocs\lora-monitor`.
2. Copy `config.example.php` to `config.php` and set the DB password and an API key. To generate a key:
   ```powershell
   C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(24));"
   ```
3. Open http://localhost/lora-monitor/. The first time, a **setup page** asks you to create the
   administrator account — do this straight after installing, because anyone who can reach the page
   before you could create it. Alternatively create the admin from the command line:
   ```powershell
   C:\xampp\php\php.exe tools\create_user.php admin yourname --config=C:\xampp\htdocs\lora-monitor\config.php
   ```
   Then add team members under **Users**. The dashboard shows **NO DATA** until the gateway sends something.
4. Optional: offline alerts are also checked whenever someone has the dashboard open. To check them
   when nobody is watching, add a Windows Task Scheduler job every 5 minutes running
   `C:\xampp\php\php.exe` with arguments `"<repo>\tools\check_alerts.php" --config=C:\xampp\htdocs\lora-monitor\config.php`.
5. Using it from other computers or phones on the network: open `http://<PC IP>/lora-monitor/`.
   Passwords then travel unencrypted over Wi-Fi; for anything beyond the lab LAN, enable HTTPS in
   XAMPP (the session cookie automatically becomes `Secure` over HTTPS).
6. Optional check without hardware (adds a simulated node `SIM1`; delete it afterwards with
   `DELETE FROM readings WHERE node_id='SIM1';`):
   ```powershell
   python tests/fake_gateway.py --url http://localhost/lora-monitor --key YOUR_KEY --count 50 --interval 1
   ```

### 4. Gateway (receiver)
1. Copy `firmware/lora_receiver/config.example.h` to `config.h` and fill in Wi-Fi, the API key, and
   `SERVER_URL` with the **PC's LAN IP** (`ipconfig` → IPv4 address), e.g. `http://192.168.0.105/lora-monitor/api/ingest.php`.
2. Allow Apache through Windows Firewall on private networks.
3. Upload `lora_receiver.ino`. Serial Monitor (115200) should show `# LoRa OK` and `# Wi-Fi connected`.

### 5. Sender
Upload `firmware/lora_sender/lora_sender.ino`. Settings at the top of the file:

| Setting | Default | Notes |
|---|---|---|
| `NODE_ID` | `N1` | unique per sender |
| `SEND_INTERVAL_S` | 10 | 3 for SF7 range tests; 10 / 60 / 300 for power tests |
| `USE_DEEP_SLEEP` | 1 | 0 = stay awake (the old v1 behaviour, for comparison) |
| `LORA_SF` | 7 | must be the same in sender and receiver |
| `T_BMP_OFFSET` … `PRESS_OFFSET` | 0 | calibration from the accuracy experiment |

Within one interval the gateway prints `RX,...,OK` and the dashboard turns **LIVE**.

### 6. Run the automated tests
```powershell
python tests/run_api_tests.py
```
Runs 62 checks (23 API security/validation + 39 login, roles, lockout, user management, CSRF and alert
checks) on a temporary SQLite database, using XAMPP's PHP automatically. Nothing touches your real database.

## 🔬 Running the experiments

Full procedures are in [PROJECT_PLAN.md §6](PROJECT_PLAN.md#6-test-plans). Short version:

**Range / packet loss (O2).** Sender on battery with `SEND_INTERVAL_S 3`, `USE_DEEP_SLEEP 0`.
At each distance, log the gateway for 200 packets:
```powershell
pip install pyserial
python tests/serial_logger.py COM5 --out docs/results/LOS_250m_SF7_gateway.txt
```
Write a manifest (`file,distance_m,environment,sf,sent,sender_log`) and run
`python analysis/range_analysis.py docs/results/range_manifest.csv --out docs/results/range_results`.
For SF12 set `LORA_SF 12` in **both** sketches and use an interval of at least 5 s (each packet takes over a second on air).

**Sensor accuracy (O3).** Run the node next to a reference instrument for 24 h, note reference values in
`docs/results/accuracy_ref.csv` (`timestamp,temperature,humidity,pressure`), export the node data
(`api/readings.php?format=csv&node=N1&from=...&to=...`) and run
`python analysis/accuracy_analysis.py --node <export.csv> --ref docs/results/accuracy_ref.csv --qnh --altitude <site m>`.

**Power (O5).** Wire the INA219 in series with the sender's supply, flash `power_logger.ino` on a spare
ESP32, log it with `serial_logger.py`, and run
`python analysis/power_analysis.py --log <log> --states docs/results/power_states.csv`.

Graphs are produced when matplotlib is installed: `pip install matplotlib`.

## 📡 API reference

| Endpoint | Method | Purpose |
|---|---|---|
| `api/ingest.php` | POST | store one reading. `201` saved · `400` invalid · `401` bad key · `403` gateway mismatch · `405` · `409` duplicate · `413` too large · `415` not JSON |
| `api/readings.php` | GET | `node`, `limit`, `from`, `to`, `run`, `format=csv` |
| `api/stats.php` | GET | per node: PDR, lost packets, avg/min RSSI, avg SNR, interval, seconds since last packet, active alerts |
| `api/alerts.php` | GET / POST | active alerts; POST `{"action":"ack","id":N}` or `{"action":"ack_all"}` with `X-CSRF-Token` (operator/admin) |

`ingest.php` authenticates gateways with the API key; every other endpoint needs a logged-in dashboard
session and answers `401` otherwise. Rejected ingest requests are stored in the `ingest_log` table and
shown on the **Activity** page.

## 🔧 Troubleshooting

| Symptom | Check |
|---|---|
| Gateway: `POST failed (-1)` | `SERVER_URL` must be the PC's LAN IP, not `localhost`; Apache running; firewall |
| Gateway: `POST failed (401)` | API key in `config.h` ≠ `web/config.php` |
| Gateway: `POST failed (503)` | DB login in `web/config.php` wrong, or MySQL stopped |
| Gateway prints nothing on RX | same `LORA_SF` / sync word on both nodes; antenna fitted; wiring |
| Many `CRC` lines | weak signal or interference: move closer, check antennas |
| Dashboard shows **STALE** | no packet for 3× the send interval: sender battery, range, gateway Wi-Fi |
| Sender `BMP280 not found` | SDA/SCL swapped, or 3.3 V missing; packet is still sent with the other values |
| Battery shows `--` | no divider on GPIO 35 (expected if not fitted) |
| "Account locked" | wait 15 min, or an admin clicks **Unlock** on the Users page |
| All admins locked out / password forgotten | `C:\xampp\php\php.exe tools\create_user.php --reset NAME --config=...` prints a new temporary password |
| Logged out every 30 minutes | that's the idle timeout; keeping the dashboard open keeps you logged in (up to 12 h) |
| No alert sound | click 🔕 once to turn it on; browsers only allow sound after you click something on the page |

## 👥 Team

| Name | Role |
|---|---|
| **Tahsid** | Project lead, system architecture and integration |
| **Akib** | Hardware, circuit and sensor integration |
| **Armaan** | ESP32 programming and LoRa configuration |
| **Aryan** | Dashboard and backend API |
| **Enamul** | MySQL and data management |

Course: MP&I, Metropolitan University, Sylhet.

## 📄 License
MIT — see [LICENSE](LICENSE).

## 🔗 References
- [Arduino LoRa library](https://github.com/sandeepmistry/arduino-LoRa)
- [Semtech SX1276/77/78/79 datasheet](https://www.semtech.com/products/wireless-rf/lora-connect/sx1278)
- [Chart.js documentation](https://www.chartjs.org/docs/latest/)
- [ESP32 Arduino core documentation](https://docs.espressif.com/projects/arduino-esp32/en/latest/)
