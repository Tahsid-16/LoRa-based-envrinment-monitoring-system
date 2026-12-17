"""
Power and battery-life analysis (objective O5, test plan 6.3).

Two ways to use it (you can give both):

1) --log   output of firmware/power_logger saved with tests/serial_logger.py
           -> measured average current, peak current, estimated sleep and active levels,
              battery life at the interval you measured.

2) --states  a CSV of the current you measured in each state of ONE send cycle:
                 state,current_mA,duration_s
                 boot + sensor read,45,0.35
                 LoRa TX SF7,120,0.06
                 sleep,9.5,
             Leave duration empty for the sleep state: it fills the rest of each cycle.
           -> average current and battery life for several send intervals.

    python analysis/power_analysis.py --log docs/results/power_10s.csv --states docs/results/power_states.csv \
        --capacity 2000 --intervals 10 60 300 --out docs/results/power_results

Battery life (h) = capacity (mAh) × derating ÷ average current (mA). Derating 0.8 allows for
cells not delivering their full rated capacity and for regulator losses; state this in the report.
"""
import argparse
import csv
import os
import sys

sys.path.insert(0, os.path.dirname(__file__))
from common import fmt, markdown_table, try_import_pyplot  # noqa: E402


def life_text(hours):
    return f"{hours:.0f} h ({hours / 24:.1f} days)"


def percentile(sorted_vals, p):
    if not sorted_vals:
        return None
    k = (len(sorted_vals) - 1) * p / 100
    lo, hi = int(k), min(int(k) + 1, len(sorted_vals) - 1)
    return sorted_vals[lo] + (sorted_vals[hi] - sorted_vals[lo]) * (k - lo)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--log")
    ap.add_argument("--states")
    ap.add_argument("--capacity", type=float, default=2000, help="battery capacity in mAh")
    ap.add_argument("--derate", type=float, default=0.8)
    ap.add_argument("--intervals", type=float, nargs="+", default=[10, 60, 300])
    ap.add_argument("--out", default="power_results")
    args = ap.parse_args()
    if not args.log and not args.states:
        ap.error("give --log and/or --states")

    out = ["## Power measurement results", ""]
    usable = args.capacity * args.derate

    if args.log:
        t, avg, mx, overall = [], [], [], None
        with open(args.log, encoding="utf-8", errors="replace") as f:
            for line in f:
                line = line.split("\t", 1)[-1].strip()
                if not line.startswith("P,"):
                    continue
                p = line.split(",")
                if len(p) != 8:
                    continue
                t.append(int(p[1]) / 1000)
                avg.append(float(p[2]))
                mx.append(float(p[4]))
                overall = float(p[7])
        if not avg:
            sys.exit("No 'P,' lines found in the log.")
        s = sorted(avg)
        sleep_level = percentile(s, 5)
        active_level = percentile(s, 99)
        duration = t[-1] - t[0]
        out += [f"### Measured log: `{os.path.basename(args.log)}`", "",
                markdown_table(["Quantity", "Value"], [
                    ["Duration logged", f"{duration:.0f} s"],
                    ["Average current (whole log)", f"{fmt(overall)} mA"],
                    ["Lowest level (5th percentile, ≈ sleep)", f"{fmt(sleep_level)} mA"],
                    ["Highest 100 ms average (99th percentile, ≈ active/TX)", f"{fmt(active_level)} mA"],
                    ["Peak instantaneous current", f"{fmt(max(mx))} mA"],
                    [f"Battery life at this average ({args.capacity:g} mAh × {args.derate:g})",
                     life_text(usable / overall) if overall else "–"],
                ]), "",
                "Log at least 10 full send cycles so the average is representative.", ""]

        plt = try_import_pyplot()
        if plt:
            fig, ax = plt.subplots(figsize=(11, 3.5))
            ax.plot(t, avg, lw=.8)
            ax.set(xlabel="Time (s)", ylabel="Current (mA, 100 ms average)", title="Sender node current")
            ax.grid(alpha=.3)
            fig.tight_layout()
            fig.savefig(args.out + "_trace.png", dpi=200)
            print(f"Saved {args.out}_trace.png")

    if args.states:
        states, sleep_ma = [], None
        with open(args.states, newline="", encoding="utf-8") as f:
            for row in csv.DictReader(f):
                ma = float(row["current_mA"])
                if (row.get("duration_s") or "").strip() == "":
                    sleep_ma = ma
                    states.append((row["state"], ma, None))
                else:
                    states.append((row["state"], ma, float(row["duration_s"])))
        if sleep_ma is None:
            sys.exit("States CSV needs one row with an empty duration_s (the sleep/idle state).")
        active_s = sum(d for _, _, d in states if d is not None)
        active_mas = sum(ma * d for _, ma, d in states if d is not None)

        out += ["### Current per state (one send cycle)", "",
                markdown_table(["State", "Current (mA)", "Duration per cycle (s)", "Charge (mA·s)"],
                               [[n, fmt(ma), fmt(d, 3) if d is not None else "rest of cycle",
                                 fmt(ma * d) if d is not None else "–"] for n, ma, d in states]), ""]
        rows = []
        for T in args.intervals:
            if T <= active_s:
                rows.append([f"{T:g}", "–", "interval shorter than active time", "–"])
                continue
            avg_ma = (active_mas + sleep_ma * (T - active_s)) / T
            if avg_ma <= 0:
                sys.exit("Currents in the states CSV are zero: fill in your measured values first.")
            rows.append([f"{T:g}", fmt(avg_ma, 3), life_text(usable / avg_ma), f"{100 * active_mas / (avg_ma * T):.1f} %"])
        out += [f"### Projected battery life ({args.capacity:g} mAh, derating {args.derate:g})", "",
                markdown_table(["Send interval (s)", "Average current (mA)", "Battery life", "Share used while active"], rows), "",
                f"Sleep current {fmt(sleep_ma)} mA dominates at long intervals. On an ESP32 dev board most of it is the "
                "USB-serial chip, voltage regulator and power LED; a bare ESP32 module can sleep at tens of µA.", ""]

    report = "\n".join(out)
    print(report)
    with open(args.out + ".md", "w", encoding="utf-8") as f:
        f.write(report + "\n")
    print(f"Saved {args.out}.md")


if __name__ == "__main__":
    main()
