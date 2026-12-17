"""
Saves an ESP32's serial output to a file, adding the PC time to every line.

    pip install pyserial                      (once)
    python tests/serial_logger.py COM5 --out docs/results/range_LOS_250m_SF7_gateway.txt

Use it on the gateway during range tests (its RX lines are the "received" record), on the
sender (TX lines = "sent" record) and on the power logger. Stop with Ctrl+C.
Find the COM port in Arduino IDE (Tools > Port) or Device Manager.
"""
import argparse
import datetime
import sys

try:
    import serial  # pyserial
except ImportError:
    sys.exit("pyserial is not installed. Run:  pip install pyserial")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("port", help="e.g. COM5")
    ap.add_argument("--out", required=True, help="output text file (appended to)")
    ap.add_argument("--baud", type=int, default=115200)
    args = ap.parse_args()

    with serial.Serial(args.port, args.baud, timeout=1) as ser, open(args.out, "a", encoding="utf-8") as f:
        print(f"Logging {args.port} -> {args.out}  (Ctrl+C to stop)")
        lines = 0
        try:
            while True:
                raw = ser.readline()
                if not raw:
                    continue
                line = raw.decode("utf-8", errors="replace").rstrip("\r\n")
                stamp = datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S.%f")[:-3]
                f.write(f"{stamp}\t{line}\n")
                f.flush()
                lines += 1
                print(line)
        except KeyboardInterrupt:
            print(f"\nSaved {lines} lines to {args.out}")


if __name__ == "__main__":
    main()
