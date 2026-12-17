"""
API security and validation tests for web/api/ingest.php (test plan T1-T9, report section 6.4),
plus checks of readings.php and stats.php.

Run against your XAMPP server (a dashboard account is needed for the read endpoints):
    python tests/api_test.py --url http://localhost/lora-monitor --key YOUR_API_KEY --user NAME --password PASS

Or run everything automatically on a throw-away SQLite database:
    python tests/run_api_tests.py

Only the Python standard library is needed. The script prints a PASS/FAIL table you can paste
into the report, and exits with code 1 if any test fails.
WARNING: it inserts test readings (node id "TEST") into whatever database the URL points at.
"""
import argparse
import json
import random
import sys
import urllib.error
import urllib.request

from web_client import Session


def request(method, url, body=None, headers=None):
    data = body if isinstance(body, (bytes, type(None))) else body.encode()
    req = urllib.request.Request(url, data=data, method=method, headers=headers or {})
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            return r.status, r.read().decode(errors="replace"), dict(r.headers)
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode(errors="replace"), dict(e.headers)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--url", required=True, help="base URL of the web folder, e.g. http://localhost/lora-monitor")
    ap.add_argument("--key", required=True, help="a valid API key from web/config.php")
    ap.add_argument("--gateway", default="GW1", help="gateway id that belongs to --key")
    ap.add_argument("--user", required=True, help="dashboard username (any role)")
    ap.add_argument("--password", required=True)
    args = ap.parse_args()

    base = args.url.rstrip("/")
    ingest = base + "/api/ingest.php"
    boot = random.randint(0, 65535)   # fresh boot id so repeated test runs don't collide
    jh = {"Content-Type": "application/json", "X-API-Key": args.key}

    def reading(seq, **over):
        r = {"node_id": "TEST", "boot_id": boot, "seq": seq, "t_bmp": 27.5, "t_dht": 28.0,
             "humidity": 61.0, "pressure": 1006.4, "vbat_mv": 3980, "rssi": -80, "snr": 8.5,
             "freq_error": -1500, "sf": 7, "bw": 125000, "gateway_id": args.gateway}
        r.update(over)
        return json.dumps(r)

    results = []

    def check(tid, name, status, expected, extra_ok=True, note=""):
        ok = status in (expected if isinstance(expected, tuple) else (expected,)) and extra_ok
        results.append((tid, name, expected, status, ok, note))

    # ---- T1-T9: ingest security and validation ----
    s, b, _ = request("POST", ingest, reading(0), jh)
    check("T1", "Valid reading + valid key", s, 201)

    s, b, _ = request("POST", ingest, reading(1), {"Content-Type": "application/json"})
    check("T2", "No API key", s, 401)

    s, b, _ = request("POST", ingest, reading(1), {"Content-Type": "application/json", "X-API-Key": "wrong-key"})
    check("T3", "Wrong API key", s, 401)

    s, b, _ = request("POST", ingest, '{"node_id": "TEST", "seq": ', jh)
    check("T4", "Malformed JSON", s, 400)

    s, b, _ = request("POST", ingest, json.dumps({"node_id": "TEST", "boot_id": boot, "t_bmp": 25.0}), jh)
    check("T5", "Missing required field (seq)", s, 400)

    s, b, _ = request("POST", ingest, reading(2, humidity=150.0), jh)
    check("T6", "Humidity out of range (150 %)", s, 400)

    s, b, _ = request("POST", ingest, reading(3, t_bmp="25'); DROP TABLE readings;--"), jh)
    sess = Session(base)
    sess.login(args.user, args.password)
    _, rb, _ = sess.get("api/readings.php?node=TEST&limit=5")
    table_ok = '"status":"ok"' in rb.replace(" ", "")
    check("T7", "SQL injection in a number field", s, 400, table_ok, "readings table still answers")

    s1, _, _ = request("POST", ingest, reading(4), jh)
    s2, b2, _ = request("POST", ingest, reading(4), jh)
    check("T8", "Same node/boot/seq sent twice", s2, 409, s1 == 201, f"first={s1}")

    s, b, h = request("GET", ingest)
    check("T9", "GET on the ingest endpoint", s, 405)

    # ---- extra validation cases ----
    s, b, _ = request("POST", ingest, reading(5), {"Content-Type": "text/plain", "X-API-Key": args.key})
    check("T11", "Wrong Content-Type", s, 415)

    s, b, _ = request("POST", ingest, reading(6, extra_field=1), jh)
    check("T12", "Unknown field in JSON", s, 400)

    s, b, _ = request("POST", ingest, reading(7, boot_id=str(boot)), jh)
    check("T13", "Number sent as a string (boot_id)", s, 400)

    s, b, _ = request("POST", ingest, reading(8, gateway_id="GW9"), jh)
    check("T14", "gateway_id not matching the key", s, 403)

    s, b, _ = request("POST", ingest, "x" * 5000, jh)
    check("T15", "Oversized body (5000 bytes)", s, 413)

    s, b, _ = request("POST", ingest, reading(9, node_id="<script>"), jh)
    check("T16", "Invalid node_id characters", s, 400)

    s, b, _ = request("POST", ingest, reading(10, t_bmp=None, t_dht=None, humidity=None, pressure=None), jh)
    check("T17", "Reading with no sensor values", s, 400)

    s, b, _ = request("POST", ingest, reading(11, t_bmp=None, vbat_mv=None), jh)
    check("T18", "Partial reading (BMP280 missing) accepted", s, 201)

    # ---- read endpoints (logged in) ----
    s, b, _ = request("GET", base + "/api/readings.php?node=TEST")
    check("R0", "Read endpoint without login", s, 401)

    # seq stored so far for this boot: 0, 4, 11  -> expected 12, received 3
    s, b, _ = sess.get("api/readings.php?node=TEST&limit=1000")
    rows = [r for r in json.loads(b).get("readings", []) if r["boot_id"] == boot] if s == 200 else []
    check("R1", "readings.php returns the stored rows", s, 200, sorted(r["seq"] for r in rows) == [0, 4, 11],
          f"seqs={sorted(r['seq'] for r in rows)}")

    s, b, h = sess.get("api/readings.php?node=TEST&format=csv&limit=10")
    check("R2", "CSV export", s, 200, b.startswith("id,node_id,boot_id,seq") and "text/csv" in h.get("Content-Type", ""))

    s, b, _ = sess.get("api/readings.php?limit=abc")
    check("R3", "Bad limit parameter rejected", s, 400)

    s, b, _ = sess.get("api/readings.php?node=x%27%20OR%201%3D1")
    check("R4", "Injection in node parameter rejected", s, 400)

    s, b, _ = sess.get("api/stats.php")
    ok = False
    if s == 200:
        st = json.loads(b)
        node = next((n for n in st["nodes"] if n["node_id"] == "TEST"), None)
        ok = node is not None and st["rejected_requests"] > 0 and node["last"]["seq"] == 11
    check("R5", "stats.php reports node + rejected requests", s, 200, ok)

    # ---- report ----
    width = max(len(r[1]) for r in results)
    print(f"\n{'ID':<5} {'Test':<{width}}  Expected  Got   Result")
    print("-" * (width + 30))
    for tid, name, exp, got, ok, note in results:
        exp_s = "/".join(map(str, exp)) if isinstance(exp, tuple) else str(exp)
        print(f"{tid:<5} {name:<{width}}  {exp_s:<8}  {got:<4}  {'PASS' if ok else 'FAIL'}{'  (' + note + ')' if note and not ok else ''}")
    failed = sum(1 for r in results if not r[4])
    print(f"\n{len(results) - failed}/{len(results)} passed")
    print("T10 (gateway buffering while the server is down) is a hardware test: see PROJECT_PLAN.md 6.4.")
    sys.exit(1 if failed else 0)


if __name__ == "__main__":
    main()
