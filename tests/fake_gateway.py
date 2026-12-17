"""
Simulated gateway: posts made-up readings to api/ingest.php exactly like the real ESP32 gateway.

Use it to test the server and dashboard before the hardware is ready, or to demo the dashboard.
DO NOT use its data in the report: every value it sends is simulated.
It uses node id "SIM1" by default so simulated rows are easy to tell apart (and delete).

    python tests/fake_gateway.py --url http://localhost/lora-monitor --key YOUR_KEY
    python tests/fake_gateway.py --url ... --key ... --count 100 --interval 0 --loss 0.05
"""
import argparse
import json
import math
import random
import time
import urllib.error
import urllib.request


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--url", required=True, help="base URL of the web folder")
    ap.add_argument("--key", required=True, help="API key from web/config.php")
    ap.add_argument("--gateway", default="GW1")
    ap.add_argument("--node", default="SIM1")
    ap.add_argument("--count", type=int, default=0, help="number of packets (0 = run until Ctrl+C)")
    ap.add_argument("--interval", type=float, default=5, help="seconds between packets (0 = as fast as possible)")
    ap.add_argument("--loss", type=float, default=0.03, help="fraction of packets to 'lose on air' (0-1)")
    args = ap.parse_args()

    url = args.url.rstrip("/") + "/api/ingest.php"
    boot = random.randint(0, 65535)
    seq = 0
    print(f"Simulating node {args.node}, boot id {boot} -> {url}")
    try:
        while args.count == 0 or seq < args.count:
            phase = seq / 120.0
            body = {
                "node_id": args.node, "boot_id": boot, "seq": seq,
                "t_bmp": round(27 + 2.5 * math.sin(phase) + random.gauss(0, 0.05), 2),
                "t_dht": float(round(27.6 + 2.5 * math.sin(phase) + random.gauss(0, 0.4))),
                "humidity": float(round(65 - 8 * math.sin(phase) + random.gauss(0, 0.8))),
                "pressure": round(1006 + 1.2 * math.cos(phase / 3) + random.gauss(0, 0.03), 2),
                "vbat_mv": int(4150 - seq * 0.3 + random.gauss(0, 5)),
                "rssi": int(-92 + random.gauss(0, 3)),
                "snr": round(6.5 + random.gauss(0, 1.2), 2),
                "freq_error": int(-1500 + random.gauss(0, 40)),
                "sf": 7, "bw": 125000, "gateway_id": args.gateway,
            }
            if random.random() >= args.loss:
                req = urllib.request.Request(url, data=json.dumps(body).encode(), method="POST",
                                             headers={"Content-Type": "application/json", "X-API-Key": args.key})
                try:
                    with urllib.request.urlopen(req, timeout=10) as r:
                        status = r.status
                except urllib.error.HTTPError as e:
                    status = e.code
                print(f"seq {seq}: HTTP {status}")
            else:
                print(f"seq {seq}: (simulated loss)")
            seq += 1
            if args.interval:
                time.sleep(args.interval)
    except KeyboardInterrupt:
        pass


if __name__ == "__main__":
    main()
