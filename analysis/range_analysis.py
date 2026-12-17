"""
Range / link-quality analysis (objective O2, test plan 6.1).

Input: a manifest CSV that lists one file per test point:

    file,distance_m,environment,sf,sent,sender_log
    docs/results/LOS_10m_SF7.csv,10,LOS,7,200,
    docs/results/LOS_250m_SF7_gateway.txt,250,LOS,7,,docs/results/LOS_250m_SF7_sender.txt

  file        gateway serial log (tests/serial_logger.py) or dashboard CSV export for that point
  sent        number of packets the sender transmitted (optional)
  sender_log  sender serial log; its TX...SENT lines are counted as "sent" (optional)
  If neither is given, "sent" is estimated from the first and last sequence numbers received
  (this misses packets lost at the very start or end, so prefer sent / sender_log).

    python analysis/range_analysis.py docs/results/range_manifest.csv --out docs/results/range_results

Writes <out>.md (table for the report), <out>.csv, and graphs if matplotlib is installed.
"""
import argparse
import csv
import math
import os
import sys
from collections import defaultdict

sys.path.insert(0, os.path.dirname(__file__))
from common import load_packets, count_sent, mean, stdev, fmt, markdown_table, try_import_pyplot  # noqa: E402


def fit_path_loss(points):
    """Least squares fit RSSI = A - 10*n*log10(d). Returns (A, n) or None."""
    pts = [(math.log10(d), r) for d, r in points if d > 0 and r is not None]
    if len(pts) < 2:
        return None
    xs, ys = zip(*pts)
    mx, my = sum(xs) / len(xs), sum(ys) / len(ys)
    sxx = sum((x - mx) ** 2 for x in xs)
    if sxx == 0:
        return None
    slope = sum((x - mx) * (y - my) for x, y in zip(xs, ys)) / sxx
    return my - slope * mx, -slope / 10


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("manifest")
    ap.add_argument("--out", default="range_results")
    args = ap.parse_args()
    base = os.path.dirname(os.path.abspath(args.manifest))

    def resolve(p):
        return p if os.path.isabs(p) or os.path.exists(p) else os.path.join(base, p)

    results = []
    with open(args.manifest, newline="", encoding="utf-8") as f:
        for row in csv.DictReader(f):
            packets, corrupt = load_packets(resolve(row["file"]))
            unique = {(p["node"], p["boot"], p["seq"]): p for p in packets}
            received = len(unique)
            if row.get("sent"):
                sent, how = int(row["sent"]), "given"
            elif row.get("sender_log"):
                sent, how = count_sent(resolve(row["sender_log"])), "sender log"
            else:
                by_boot = defaultdict(list)
                for (_, b, s) in unique:
                    by_boot[b].append(s)
                sent, how = sum(max(v) - min(v) + 1 for v in by_boot.values()), "seq range"
            rssi = [p["rssi"] for p in unique.values() if p["rssi"] is not None]
            snr = [p["snr"] for p in unique.values() if p["snr"] is not None]
            results.append({
                "distance_m": float(row["distance_m"]), "environment": row["environment"], "sf": row["sf"],
                "sent": sent, "received": received,
                "pdr": 100 * received / sent if sent else None,
                "rssi_mean": mean(rssi), "rssi_sd": stdev(rssi), "rssi_min": min(rssi) if rssi else None,
                "snr_mean": mean(snr), "corrupt": corrupt, "sent_source": how,
            })

    results.sort(key=lambda r: (r["environment"], int(r["sf"]), r["distance_m"]))
    headers = ["Distance (m)", "Environment", "SF", "Sent", "Received", "PDR (%)", "Loss (%)",
               "RSSI mean ± sd (dBm)", "RSSI min", "SNR mean (dB)", "Corrupt"]
    rows = [[f"{r['distance_m']:g}", r["environment"], r["sf"], r["sent"], r["received"], fmt(r["pdr"], 1),
             fmt(None if r["pdr"] is None else 100 - r["pdr"], 1),
             f"{fmt(r['rssi_mean'], 1)} ± {fmt(r['rssi_sd'], 1)}", fmt(r["rssi_min"], 0), fmt(r["snr_mean"], 1),
             r["corrupt"]] for r in results]

    lines = ["## Range test results", "", markdown_table(headers, rows), ""]
    groups = defaultdict(list)
    for r in results:
        groups[(r["environment"], r["sf"])].append(r)
    lines.append("### Log-distance path-loss fit  (RSSI = A − 10·n·log10(d))")
    lines.append("")
    fit_rows = []
    for (env, sf), rs in sorted(groups.items()):
        fit = fit_path_loss([(r["distance_m"], r["rssi_mean"]) for r in rs])
        fit_rows.append([env, sf, len(rs), fmt(fit[0], 1) if fit else "–", fmt(fit[1], 2) if fit else "–"])
    lines.append(markdown_table(["Environment", "SF", "Points", "A (dBm at 1 m)", "Path-loss exponent n"], fit_rows))
    lines.append("")
    lines.append("n ≈ 2 is free space; 2.7–3.5 is typical for urban / obstructed paths.")
    report = "\n".join(lines)
    print(report)

    with open(args.out + ".md", "w", encoding="utf-8") as f:
        f.write(report + "\n")
    with open(args.out + ".csv", "w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=list(results[0].keys()) if results else ["distance_m"])
        w.writeheader()
        w.writerows(results)
    print(f"\nSaved {args.out}.md and {args.out}.csv")

    plt = try_import_pyplot()
    if plt and results:
        fig, axes = plt.subplots(1, 2, figsize=(11, 4))
        for (env, sf), rs in sorted(groups.items()):
            d = [r["distance_m"] for r in rs]
            axes[0].plot(d, [r["pdr"] for r in rs], "o-", label=f"{env} SF{sf}")
            axes[1].errorbar(d, [r["rssi_mean"] for r in rs], yerr=[r["rssi_sd"] or 0 for r in rs],
                             fmt="o-", capsize=3, label=f"{env} SF{sf}")
        axes[0].set(xlabel="Distance (m)", ylabel="Packet delivery ratio (%)", ylim=(0, 105), title="PDR vs distance")
        axes[1].set(xlabel="Distance (m)", ylabel="RSSI (dBm)", title="RSSI vs distance")
        for ax in axes:
            ax.set_xscale("log")
            ax.grid(alpha=.3)
            ax.legend()
        fig.tight_layout()
        fig.savefig(args.out + ".png", dpi=200)
        print(f"Saved {args.out}.png")


if __name__ == "__main__":
    main()
