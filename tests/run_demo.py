"""
Local demo of the monitoring website with SIMULATED sensor data — no ESP32, MySQL or XAMPP needed.

    python tests/run_demo.py            then open http://127.0.0.1:8080  (Ctrl+C to stop)

Demo login (only for this throw-away demo database):
    username: demo
    password: Demo-pass-2026

What it does:
  * creates a fresh SQLite database in tests/.tmp/ (git-ignored)
  * starts PHP's built-in web server on port 8080 using XAMPP's PHP
  * fills in the last ~10 minutes of history for two simulated nodes
  * keeps sending a new simulated reading per node every 5 s through the real api/ingest.php,
    with ~3 % packet loss; node SIM2 slowly heats up so you can watch alerts appear
Never use these values in the report: every number is made up.
"""
import argparse
import datetime
import json
import math
import os
import pathlib
import random
import sqlite3
import subprocess
import sys
import time
import urllib.error
import urllib.request

ROOT = pathlib.Path(__file__).resolve().parent.parent
TMP = ROOT / "tests" / ".tmp"
KEY = "demo-gateway-key"
USER, PASSWORD = "demo", "Demo-pass-2026"
NODES = {"SIM1": ("Roof station", "Roof of the CSE building"), "SIM2": ("Lab station", "IoT lab, room 402")}


def simulated(node, seq, t):
    """Plausible values; SIM2 warms up by ~1 °C per minute after the demo starts."""
    phase = t / 600
    if node == "SIM1":
        tb = 29 + 1.5 * math.sin(phase) + random.gauss(0, 0.05)
        hum, press, rssi, vbat = 66 - 5 * math.sin(phase), 1006.2, -96, 3980
    else:
        heat = max(0.0, (time.time() - START) / 60)
        tb = 33 + heat + random.gauss(0, 0.05)
        hum, press, rssi, vbat = 52 - heat, 1006.0, -78, 3720 - int(heat * 15)
    return {
        "node_id": node, "boot_id": BOOT[node], "seq": seq,
        "t_bmp": round(tb, 2), "t_dht": float(round(tb + 0.6 + random.gauss(0, 0.4))),
        "humidity": float(round(min(100, max(0, hum + random.gauss(0, 0.8))))),
        "pressure": round(press + random.gauss(0, 0.04), 2),
        "vbat_mv": vbat + int(random.gauss(0, 4)),
        "rssi": int(rssi + random.gauss(0, 3)), "snr": round(7 + random.gauss(0, 1.2), 2),
        "freq_error": int(-1500 + random.gauss(0, 40)), "sf": 7, "bw": 125000, "gateway_id": "GW1",
    }


def post(port, body):
    req = urllib.request.Request(f"http://127.0.0.1:{port}/api/ingest.php", data=json.dumps(body).encode(),
                                 method="POST", headers={"Content-Type": "application/json", "X-API-Key": KEY})
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            return r.status
    except urllib.error.HTTPError as e:
        return e.code
    except OSError:
        return None


def main():
    global START, BOOT
    ap = argparse.ArgumentParser()
    ap.add_argument("--port", type=int, default=8080)
    ap.add_argument("--php", default="C:/xampp/php/php.exe" if os.path.exists("C:/xampp/php/php.exe") else "php")
    args = ap.parse_args()

    TMP.mkdir(parents=True, exist_ok=True)
    db = TMP / "demo.sqlite"
    if db.exists():
        db.unlink()
    con = sqlite3.connect(db)
    con.executescript((ROOT / "tests" / "schema_sqlite.sql").read_text())
    now = datetime.datetime.now()
    for nid, (name, loc) in NODES.items():
        con.execute("INSERT INTO nodes (node_id, name, location, updated_at) VALUES (?, ?, ?, ?)",
                    (nid, name, loc, now.strftime("%Y-%m-%d %H:%M:%S")))
    con.commit()

    cfg = TMP / "demo_config.php"
    cfg.write_text("<?php return ['db_dsn' => 'sqlite:" + db.as_posix() + "', 'db_user' => null, 'db_pass' => null,"
                   " 'api_keys' => ['GW1' => '" + KEY + "'], 'max_body_bytes' => 2048, 'timezone' => 'Asia/Dhaka'];\n")
    subprocess.check_call([args.php, str(ROOT / "tools" / "create_user.php"), "admin", USER,
                           f"--password={PASSWORD}", f"--config={cfg}"], stdout=subprocess.DEVNULL)

    # History: ~10 minutes of readings at 5 s spacing, written straight into the database.
    START = time.time() + 1e9          # no heating during the backfill
    BOOT = {n: random.randint(0, 65535) for n in NODES}
    seqs = {n: 0 for n in NODES}
    cols = ["node_id", "boot_id", "seq", "t_bmp", "t_dht", "humidity", "pressure", "vbat_mv", "rssi", "snr",
            "freq_error", "sf", "bw", "gateway_id"]
    for i in range(120, 0, -1):
        ts = (now - datetime.timedelta(seconds=5 * i)).strftime("%Y-%m-%d %H:%M:%S")
        for n in NODES:
            r = simulated(n, seqs[n], -5 * i)
            seqs[n] += 1
            if random.random() < 0.03:
                continue
            con.execute(f"INSERT INTO readings ({', '.join(cols)}, reg_date) VALUES ({', '.join('?' * (len(cols) + 1))})",
                        [r[c] for c in cols] + [ts])
    con.commit()
    con.close()

    env = dict(os.environ, LORA_CONFIG=str(cfg))
    server = subprocess.Popen([args.php, "-S", f"127.0.0.1:{args.port}", "-t", str(ROOT / "web")],
                              env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    START = time.time()
    print(f"Demo running at http://127.0.0.1:{args.port}   login: {USER} / {PASSWORD}   (Ctrl+C to stop)")
    print("SIMULATED data only. SIM2 heats up ~1 °C/min, so temperature alerts appear after a few minutes.")
    try:
        time.sleep(1)
        while server.poll() is None:
            for n in NODES:
                if random.random() >= 0.03:
                    post(args.port, simulated(n, seqs[n], time.time() - START))
                seqs[n] += 1
            time.sleep(5)
    except KeyboardInterrupt:
        pass
    finally:
        server.terminate()
        server.wait()
        print("Demo stopped.")


if __name__ == "__main__":
    main()
