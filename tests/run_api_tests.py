"""
Runs tests/api_test.py against a temporary SQLite database and PHP's built-in web server,
so the API can be tested without MySQL or XAMPP running.

    python tests/run_api_tests.py                       # uses C:/xampp/php/php.exe if present, else "php"
    python tests/run_api_tests.py --php C:/path/to/php.exe

Requires a PHP with the pdo_sqlite extension (XAMPP's PHP has it).
"""
import argparse
import os
import pathlib
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parent.parent
KEY = "test-key-0123456789abcdef"


def free_port():
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


def main():
    ap = argparse.ArgumentParser()
    default_php = "C:/xampp/php/php.exe" if os.path.exists("C:/xampp/php/php.exe") else "php"
    ap.add_argument("--php", default=default_php)
    args = ap.parse_args()

    tmp = pathlib.Path(tempfile.mkdtemp(prefix="lora_api_test_"))
    db = tmp / "test.sqlite"
    con = sqlite3.connect(db)
    con.executescript((ROOT / "tests" / "schema_sqlite.sql").read_text())
    con.close()

    cfg = tmp / "config.php"
    cfg.write_text(
        "<?php return ['db_dsn' => 'sqlite:" + db.as_posix() + "', 'db_user' => null, 'db_pass' => null,"
        " 'api_keys' => ['GW1' => '" + KEY + "'], 'max_body_bytes' => 2048];\n"
    )

    port = free_port()
    env = dict(os.environ, LORA_CONFIG=str(cfg))
    server = subprocess.Popen([args.php, "-S", f"127.0.0.1:{port}", "-t", str(ROOT / "web")],
                              env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(50):
            try:
                socket.create_connection(("127.0.0.1", port), timeout=0.2).close()
                break
            except OSError:
                time.sleep(0.1)
        code = subprocess.call([sys.executable, str(ROOT / "tests" / "api_test.py"),
                                "--url", f"http://127.0.0.1:{port}", "--key", KEY])
    finally:
        server.terminate()
        server.wait()
        shutil.rmtree(tmp, ignore_errors=True)
    sys.exit(code)


if __name__ == "__main__":
    main()
