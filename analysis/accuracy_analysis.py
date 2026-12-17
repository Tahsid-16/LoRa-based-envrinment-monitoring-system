"""
Sensor accuracy analysis (objective O3, test plan 6.2).

Inputs
  --node  readings from the system: dashboard CSV export (api/readings.php?format=csv&from=...&to=...)
          or a gateway serial log made with tests/serial_logger.py
  --ref   reference readings you recorded, CSV with header:
              timestamp,temperature,humidity,pressure
              2026-12-22 10:00,26.8,63,1005.9
          Leave a cell empty if the reference has no value for it.

Options
  --tolerance 300        max seconds between a reference reading and the matched node reading
  --qnh --altitude 35    the reference pressure is sea-level pressure (QNH, e.g. from METAR);
                         convert it to station pressure at this altitude (m) before comparing

    python analysis/accuracy_analysis.py --node docs/results/accuracy_node.csv --ref docs/results/accuracy_ref.csv --out docs/results/accuracy_results

Error = node − reference. Prints bias, MAE, max deviation, RMSE and a suggested calibration offset
(put it in the *_OFFSET defines in firmware/lora_sender/lora_sender.ino).
"""
import argparse
import bisect
import csv
import math
import os
import sys

sys.path.insert(0, os.path.dirname(__file__))
from common import load_packets, parse_time, num, fmt, markdown_table, try_import_pyplot  # noqa: E402

# (node field, reference field, sensor label, datasheet accuracy, unit)
# Typical datasheet values; check them against the datasheet versions you cite in the report.
PAIRS = [
    ("t_bmp", "temperature", "Temperature – BMP280", 1.0, "°C"),
    ("t_dht", "temperature", "Temperature – DHT11", 2.0, "°C"),
    ("humidity", "humidity", "Humidity – DHT11", 5.0, "% RH"),
    ("pressure", "pressure", "Pressure – BMP280", 1.0, "hPa"),
]


def qnh_to_station(qnh_hpa, altitude_m):
    return qnh_hpa * (1 - 0.0065 * altitude_m / 288.15) ** 5.255


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--node", required=True)
    ap.add_argument("--ref", required=True)
    ap.add_argument("--tolerance", type=float, default=300)
    ap.add_argument("--qnh", action="store_true")
    ap.add_argument("--altitude", type=float, default=0.0)
    ap.add_argument("--out", default="accuracy_results")
    args = ap.parse_args()

    node, _ = load_packets(args.node)
    node = sorted((p for p in node if p["time"] is not None), key=lambda p: p["time"])
    if not node:
        sys.exit("No timestamped node readings found.")
    times = [p["time"] for p in node]

    refs = []
    with open(args.ref, newline="", encoding="utf-8") as f:
        for row in csv.DictReader(f):
            r = {"time": parse_time(row["timestamp"]), "temperature": num(row.get("temperature")),
                 "humidity": num(row.get("humidity")), "pressure": num(row.get("pressure"))}
            if args.qnh and r["pressure"] is not None:
                r["pressure"] = qnh_to_station(r["pressure"], args.altitude)
            refs.append(r)

    matched = []
    for r in refs:
        i = bisect.bisect_left(times, r["time"])
        cands = [node[j] for j in (i - 1, i) if 0 <= j < len(node)]
        best = min(cands, key=lambda p: abs((p["time"] - r["time"]).total_seconds()))
        if abs((best["time"] - r["time"]).total_seconds()) <= args.tolerance:
            matched.append((r, best))
    print(f"{len(refs)} reference readings, {len(matched)} matched within {args.tolerance:g} s")

    rows, series = [], {}
    for nf, rf, label, spec, unit in PAIRS:
        errs = [(p[nf] - r[rf]) for r, p in matched if p[nf] is not None and r[rf] is not None]
        series[label] = [(r["time"], p[nf], r[rf]) for r, p in matched if p[nf] is not None and r[rf] is not None]
        if not errs:
            rows.append([label, 0, "–", "–", "–", "–", f"±{spec:g} {unit}", "–", "–"])
            continue
        n = len(errs)
        bias = sum(errs) / n
        mae = sum(abs(e) for e in errs) / n
        mx = max(abs(e) for e in errs)
        rmse = math.sqrt(sum(e * e for e in errs) / n)
        within = 100 * sum(abs(e) <= spec for e in errs) / n
        rows.append([label, n, fmt(bias), fmt(mae), fmt(mx), fmt(rmse), f"±{spec:g} {unit}",
                     f"{within:.0f} %", fmt(-bias)])

    headers = ["Sensor", "n", "Bias", "MAE", "Max dev.", "RMSE", "Datasheet", "Readings within spec",
               "Suggested offset"]
    report = "## Sensor accuracy results\n\nError = system reading − reference.\n\n" + markdown_table(headers, rows)
    if args.qnh:
        report += f"\n\nReference pressure converted from QNH to station pressure at {args.altitude:g} m."
    print(report)
    with open(args.out + ".md", "w", encoding="utf-8") as f:
        f.write(report + "\n")
    print(f"\nSaved {args.out}.md")

    plt = try_import_pyplot()
    if plt:
        fig, axes = plt.subplots(len(PAIRS), 1, figsize=(10, 2.6 * len(PAIRS)), sharex=True)
        for ax, (_, _, label, _, unit) in zip(axes, PAIRS):
            s = series[label]
            if s:
                t, v, ref = zip(*s)
                ax.plot(t, ref, "k-", label="Reference")
                ax.plot(t, v, ".", label="System")
            ax.set(ylabel=unit, title=label)
            ax.grid(alpha=.3)
            ax.legend(loc="upper right")
        fig.tight_layout()
        fig.savefig(args.out + ".png", dpi=200)
        print(f"Saved {args.out}.png")


if __name__ == "__main__":
    main()
