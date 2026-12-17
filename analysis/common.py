"""Shared helpers for the analysis scripts (Python standard library only)."""
import csv
import datetime
import math
import statistics
import sys

# Windows consoles default to cp1252; the tables use symbols such as ± and −.
if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")


def parse_time(s):
    s = s.strip().replace("T", " ")
    for fmt in ("%Y-%m-%d %H:%M:%S.%f", "%Y-%m-%d %H:%M:%S", "%Y-%m-%d %H:%M"):
        try:
            return datetime.datetime.strptime(s, fmt)
        except ValueError:
            pass
    raise ValueError(f"Unrecognised time: {s!r} (use YYYY-MM-DD HH:MM:SS)")


def num(s):
    """'' / 'nan' / 'null' -> None, otherwise float."""
    if s is None:
        return None
    s = str(s).strip()
    if s == "" or s.lower() in ("nan", "null", "none"):
        return None
    v = float(s)
    return None if math.isnan(v) else v


def load_packets(path):
    """
    Load received packets from either
      - a dashboard CSV export (api/readings.php?format=csv), or
      - a gateway serial log (lines containing 'RX,...', optionally prefixed by serial_logger.py's timestamp).
    Returns (packets, corrupt_count). Each packet is a dict with node, boot, seq, rssi, snr, time, and sensor values.
    """
    with open(path, encoding="utf-8", errors="replace") as f:
        text = f.read().splitlines()
    packets, corrupt = [], 0
    if text and text[0].startswith("id,node_id"):
        for row in csv.DictReader(text):
            packets.append({
                "node": row["node_id"], "boot": int(row["boot_id"]), "seq": int(row["seq"]),
                "rssi": num(row["rssi"]), "snr": num(row["snr"]), "time": parse_time(row["reg_date"]),
                "t_bmp": num(row["t_bmp"]), "t_dht": num(row["t_dht"]),
                "humidity": num(row["humidity"]), "pressure": num(row["pressure"]),
            })
        return packets, corrupt

    for line in text:
        stamp = None
        if "\t" in line:
            stamp, line = line.split("\t", 1)
        if not line.startswith("RX,"):
            continue
        p = line.split(",")
        if len(p) != 14:
            continue
        status = p[13].strip()
        if status in ("CRC", "PARSE", "RANGE", "LONG"):
            corrupt += 1
            continue
        if status != "OK":          # DUP: the same packet heard twice, not a new one
            continue
        packets.append({
            "node": p[2], "boot": int(p[3]), "seq": int(p[4]),
            "t_bmp": num(p[5]), "t_dht": num(p[6]), "humidity": num(p[7]), "pressure": num(p[8]),
            "rssi": num(p[10]), "snr": num(p[11]),
            "time": parse_time(stamp) if stamp else None,
        })
    return packets, corrupt


def count_sent(path):
    """Number of 'SENT' packets in a sender serial log (TX lines)."""
    n = 0
    with open(path, encoding="utf-8", errors="replace") as f:
        for line in f:
            line = line.split("\t", 1)[-1].strip()
            if line.startswith("TX,") and line.endswith(",SENT"):
                n += 1
    return n


def mean(xs):
    return statistics.fmean(xs) if xs else None


def stdev(xs):
    return statistics.stdev(xs) if len(xs) > 1 else None


def fmt(v, d=2):
    return "–" if v is None else f"{v:.{d}f}"


def markdown_table(headers, rows):
    out = ["| " + " | ".join(headers) + " |", "|" + "|".join("---" for _ in headers) + "|"]
    out += ["| " + " | ".join(str(c) for c in r) + " |" for r in rows]
    return "\n".join(out)


def try_import_pyplot():
    try:
        import matplotlib
        matplotlib.use("Agg")
        import matplotlib.pyplot as plt
        return plt
    except ImportError:
        print("(matplotlib not installed: skipping graphs. Install with: pip install matplotlib)")
        return None
