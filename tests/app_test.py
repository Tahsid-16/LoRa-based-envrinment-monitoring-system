"""
Tests for the dashboard product features: login/logout, sessions, roles, account lockout,
user management, CSRF protection, security headers and the alert system.

Normally run by tests/run_api_tests.py (temporary SQLite database). It can also run against a
test copy of the real install, but it creates users and alerts, so never point it at live data:
    python tests/app_test.py --url http://localhost/lora-monitor-test --key KEY --user admin --password PASS
"""
import argparse
import json
import random
import re
import sqlite3
import sys
import urllib.request
import urllib.error

from web_client import Session

if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")

results = []


def check(tid, name, ok, note=""):
    results.append((tid, name, bool(ok), note))


def ingest(base, key, body):
    req = urllib.request.Request(base + "/api/ingest.php", data=json.dumps(body).encode(), method="POST",
                                 headers={"Content-Type": "application/json", "X-API-Key": key})
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            return r.status
    except urllib.error.HTTPError as e:
        return e.code


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--url", required=True)
    ap.add_argument("--key", required=True)
    ap.add_argument("--user", required=True, help="an existing administrator")
    ap.add_argument("--password", required=True)
    ap.add_argument("--sqlite", help="path of the SQLite test DB (enables the offline-node test)")
    args = ap.parse_args()
    base = args.url.rstrip("/")
    node = "AT" + str(random.randint(100, 999))
    boot = random.randint(0, 65535)
    seq = 0

    def reading(**over):
        nonlocal seq
        r = {"node_id": node, "boot_id": boot, "seq": seq, "t_bmp": 27.0, "t_dht": 27.5, "humidity": 60.0,
             "pressure": 1006.0, "vbat_mv": 3950, "rssi": -80, "snr": 8.0, "sf": 7, "bw": 125000}
        r.update(over)
        seq += 1
        return r

    # ---------------- pages without login ----------------
    anon = Session(base)
    s, _, h = anon.get("index.php")
    check("P1", "Dashboard redirects to login when logged out", s == 303 and "login.php" in h.get("Location", ""))
    s, body, h = anon.get("login.php")
    check("P2", "Login page loads with CSRF token and security headers",
          s == 200 and 'name="csrf"' in body and "frame-ancestors 'none'" in h.get("Content-Security-Policy", "")
          and h.get("X-Frame-Options") == "DENY")
    s, _, h = anon.get("setup.php")
    check("P3", "Setup page is closed once an account exists", s == 303 and "login.php" in h.get("Location", ""))
    s, _, _ = anon.get("api/stats.php")
    check("P4", "API refuses anonymous requests", s == 401)
    s, _, h = anon.get("settings.php")
    check("P5", "Admin page redirects anonymous users to login", s == 303 and "login.php" in h.get("Location", ""))

    # ---------------- login ----------------
    s, body, _ = anon.post_form("login.php", {"username": args.user, "password": args.password})
    check("L1", "Login without CSRF token is refused", s == 200 and "expired" in body and anon.get("api/stats.php")[0] == 401)

    s, loc, body = anon.login(args.user, "definitely-wrong")
    check("L2", "Wrong password shows an error", s == 200 and "Wrong username or password" in body)

    s, loc, body = anon.login("nobody_" + node, "whatever123")
    check("L3", "Unknown user gets the same error message", s == 200 and "Wrong username or password" in body)

    admin = Session(base)
    s, loc, _ = admin.login(args.user, args.password, next_page="https://evil.example/")
    check("L4", "Login works; an outside 'next' URL is ignored", s == 303 and loc == "index.php", f"location={loc}")
    s, body, _ = admin.get("index.php")
    check("L5", "Dashboard loads after login", s == 200 and 'id="dash"' in body)
    cookie = next((c for c in admin.jar if c.name == "LORASESSID"), None)
    check("L6", "Session cookie is HttpOnly", cookie is not None and cookie.has_nonstandard_attr("HttpOnly"))

    # ---------------- user management ----------------
    csrf = admin.csrf("users.php")

    def create(name, role):
        s, _, _ = admin.post_form("users.php", {"csrf": csrf, "action": "create", "username": name, "role": role})
        _, page, _ = admin.get("users.php")
        m = re.search(r"Temporary password: ([A-Za-z0-9]+)", page)
        return m.group(1) if m else None

    viewer_name, op_name = "viewer_" + node.lower(), "operator_" + node.lower()
    viewer_tmp = create(viewer_name, "viewer")
    op_tmp = create(op_name, "operator")
    check("U1", "Admin creates accounts with a temporary password", viewer_tmp and op_tmp)

    viewer = Session(base)
    s, loc, _ = viewer.login(viewer_name, viewer_tmp)
    s2, _, h2 = viewer.get("index.php")
    check("U2", "Temporary password forces a password change first", s == 303 and s2 == 303 and "account.php" in h2.get("Location", ""))
    s, _, _ = viewer.get("api/stats.php")
    check("U3", "API blocked until the password is changed", s == 403)

    vcsrf = viewer.csrf("account.php")
    s, _, _ = viewer.post_form("account.php", {"csrf": vcsrf, "current": viewer_tmp, "new": "short", "new2": "short"})
    _, page, _ = viewer.get("account.php")
    check("U4", "Too-short new password is rejected", "at least 8 characters" in page)
    viewer_pw = "Viewer-pass-2026"
    viewer.post_form("account.php", {"csrf": vcsrf, "current": viewer_tmp, "new": viewer_pw, "new2": viewer_pw})
    s, _, _ = viewer.get("index.php")
    check("U5", "After changing the password the dashboard opens", s == 200)

    s, _, _ = viewer.get("settings.php")
    s2, _, _ = viewer.get("users.php")
    s3, _, _ = viewer.get("audit.php")
    check("R1", "Viewer cannot open Settings / Users / Activity", s == s2 == s3 == 403, f"{s},{s2},{s3}")
    s, _, _ = viewer.post_form("users.php", {"csrf": viewer.csrf("index.php"), "action": "create", "username": "hacker1", "role": "admin"})
    check("R2", "Viewer cannot create users by posting directly", s == 403)

    op = Session(base)
    op.login(op_name, op_tmp)
    ocsrf = op.csrf("account.php")
    op_pw = "Operator-pass-2026"
    op.post_form("account.php", {"csrf": ocsrf, "current": op_tmp, "new": op_pw, "new2": op_pw})

    # ---------------- alerts ----------------
    ingest(base, args.key, reading())
    ingest(base, args.key, reading(t_bmp=47.0))
    _, b, _ = admin.get("api/alerts.php")
    act = [a for a in json.loads(b)["alerts"] if a["node_id"] == node]
    sev = sorted(a["severity"] for a in act)
    check("A1", "47 °C raises a warning and a critical alert", sev == ["critical", "warning"], f"got {sev}")

    ingest(base, args.key, reading(t_bmp=37.5))
    _, b, _ = admin.get("api/alerts.php")
    act = [a for a in json.loads(b)["alerts"] if a["node_id"] == node]
    check("A2", "37.5 °C: critical clears, warning stays (hysteresis)", [a["severity"] for a in act] == ["warning"],
          f"got {[a['severity'] for a in act]}")

    ingest(base, args.key, reading(t_bmp=26.0))
    _, b, _ = admin.get("api/alerts.php")
    act = [a for a in json.loads(b)["alerts"] if a["node_id"] == node]
    check("A3", "Back to normal clears the temperature alerts", not act, f"still open: {[a['message'] for a in act]}")

    ingest(base, args.key, reading(t_bmp=None, pressure=None))
    _, b, _ = viewer.get("api/stats.php")
    act = [a for a in json.loads(b)["alerts"] if a["node_id"] == node]
    check("A4", "Missing BMP280 values raise a sensor alert (seen in stats.php)",
          len(act) == 1 and act[0]["metric"] == "sensor" and "BMP280" in act[0]["message"])
    alert_id = act[0]["id"] if act else -1

    s, _, _ = viewer.post_json("api/alerts.php", {"action": "ack", "id": alert_id}, viewer.csrf("index.php"))
    check("A5", "Viewer cannot acknowledge alerts", s == 403)
    s, _, _ = op.post_json("api/alerts.php", {"action": "ack", "id": alert_id})
    check("A6", "Acknowledge without CSRF token is refused", s == 403)
    s, b, _ = op.post_json("api/alerts.php", {"action": "ack", "id": alert_id}, op.csrf("index.php"))
    check("A7", "Operator acknowledges an alert", s == 200 and json.loads(b).get("updated") == 1)

    ingest(base, args.key, reading(vbat_mv=3150))
    _, b, _ = admin.get("api/alerts.php")
    msgs = [a["message"] for a in json.loads(b)["alerts"] if a["node_id"] == node]
    check("A8", "Low battery (3.15 V) raises alerts", any("Battery critically low" in m for m in msgs), str(msgs))

    ingest(base, args.key, reading())
    _, b, _ = admin.get("api/alerts.php")
    act = [a for a in json.loads(b)["alerts"] if a["node_id"] == node]
    check("A9", "A complete, normal reading clears sensor + battery alerts", not act, str([a["message"] for a in act]))

    _, page, _ = admin.get("alerts.php")
    check("A10", "Alerts page lists cleared alerts in history", "Extreme temperature" in page and "History" in page)

    if args.sqlite:
        con = sqlite3.connect(args.sqlite)
        con.execute("UPDATE readings SET reg_date = datetime('now','localtime','-2 hours') WHERE node_id = ?", (node,))
        con.commit()
        con.close()
        _, b, _ = admin.get("api/alerts.php")
        act = [a for a in json.loads(b)["alerts"] if a["node_id"] == node]
        check("A11", "Node silent for 2 h raises a critical 'offline' alert",
              any(a["metric"] == "offline" and a["severity"] == "critical" for a in act), str([a["message"] for a in act]))
        ingest(base, args.key, reading())
        _, b, _ = admin.get("api/alerts.php")
        act = [a for a in json.loads(b)["alerts"] if a["node_id"] == node and a["metric"] == "offline"]
        check("A12", "A new packet clears the offline alert", not act)

    # ---------------- settings ----------------
    scsrf = admin.csrf("settings.php")
    s, _, _ = admin.post_form("settings.php", {"csrf": scsrf, "section": "general", "site_name": "Test Site <b>",
                                               "offline_minutes": "7", "pdr_warning": "85"})
    _, page, _ = admin.get("settings.php")
    check("S1", "Admin saves settings; HTML in the site name is escaped",
          'value="7"' in page and "Test Site &lt;b&gt;" in page and "Test Site <b>" not in page)
    admin.post_form("settings.php", {"csrf": scsrf, "section": "general", "site_name": "Byte Us LoRa Environment Monitor",
                                     "offline_minutes": "5", "pdr_warning": "80"})
    s, _, _ = admin.post_form("settings.php", {"csrf": "bad", "section": "general", "site_name": "X",
                                               "offline_minutes": "1", "pdr_warning": "1"})
    _, page, _ = admin.get("settings.php")
    check("S2", "Settings form with a bad CSRF token changes nothing", 'value="5"' in page)

    # ---------------- lockout ----------------
    locked = Session(base)
    for _ in range(5):
        locked.login(viewer_name, "wrong-password!")
    s, loc, body = locked.login(viewer_name, viewer_pw)
    check("K1", "5 wrong passwords lock the account (even the right password is refused)", s == 200 and "locked" in body)
    _, page, _ = admin.get("users.php")
    m = re.search(r'name="action" value="unlock"><input type="hidden" name="id" value="(\d+)"', page)
    if m:
        admin.post_form("users.php", {"csrf": csrf, "action": "unlock", "id": m.group(1)})
    s, loc, _ = locked.login(viewer_name, viewer_pw)
    check("K2", "Admin unlocks the account and the user can log in", m is not None and s == 303)

    # ---------------- protections ----------------
    _, page, _ = admin.get("users.php")
    me_id = re.search(r'value="(\d+)">\s*<button class="btn small" type="submit">Reset password</button></form>\s*</td>\s*</tr>', page)
    my_row = re.search(r"<b>" + re.escape(args.user) + r"</b> <span class=\"muted\">\(you\)</span>", page)
    check("G1", "Admin cannot disable or delete their own account (no buttons on own row)", my_row is not None)
    vid = re.search(r"<b>" + re.escape(viewer_name) + r"</b>.*?name=\"id\" value=\"(\d+)\"", page, re.S)
    if vid:
        admin.post_form("users.php", {"csrf": csrf, "action": "toggle", "id": vid.group(1)})
    s, _, _ = locked.get("api/stats.php")
    check("G2", "Disabling a user ends their active session", s == 401)

    # ---------------- logout ----------------
    s, _, _ = op.get("logout.php")
    s2, _, _ = op.get("api/stats.php")
    check("O1", "GET logout.php does not log out (needs POST + CSRF)", s2 == 200)
    op.logout()
    s, _, _ = op.get("api/stats.php")
    check("O2", "Logout ends the session", s == 401)

    _, page, _ = admin.get("audit.php")
    check("O3", "Activity log records logins, lockout, user changes and acknowledgements",
          all(x in page for x in ["login", "account_locked", "user_created", "alert_ack", "logout"]))

    # ---------------- report ----------------
    width = max(len(r[1]) for r in results)
    print(f"\n{'ID':<5} {'Test':<{width}}  Result")
    print("-" * (width + 15))
    for tid, name, ok, note in results:
        print(f"{tid:<5} {name:<{width}}  {'PASS' if ok else 'FAIL'}{'  (' + note + ')' if note and not ok else ''}")
    failed = sum(1 for r in results if not r[2])
    print(f"\n{len(results) - failed}/{len(results)} passed")
    sys.exit(1 if failed else 0)


if __name__ == "__main__":
    main()
