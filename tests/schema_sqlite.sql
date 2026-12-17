-- SQLite copy of database/schema.sql, used only by the automated API tests.
-- Keep columns in step with the MySQL schema.
CREATE TABLE readings (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  node_id TEXT NOT NULL, boot_id INTEGER NOT NULL, seq INTEGER NOT NULL,
  t_bmp REAL, t_dht REAL, humidity REAL, pressure REAL, vbat_mv INTEGER,
  rssi INTEGER, snr REAL, freq_error INTEGER, sf INTEGER, bw INTEGER, gateway_id TEXT,
  reg_date TEXT NOT NULL DEFAULT (datetime('now','localtime')),
  UNIQUE (node_id, boot_id, seq)
);
CREATE TABLE ingest_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ip TEXT, http_status INTEGER NOT NULL, reason TEXT NOT NULL, payload TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);
CREATE TABLE test_runs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'other', node_id TEXT, distance_m INTEGER,
  environment TEXT, sf INTEGER, notes TEXT, started_at TEXT NOT NULL, ended_at TEXT
);
CREATE TABLE users (
  id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'viewer', is_active INTEGER NOT NULL DEFAULT 1, must_change_pw INTEGER NOT NULL DEFAULT 0,
  failed_logins INTEGER NOT NULL DEFAULT 0, locked_until TEXT, last_login_at TEXT, created_at TEXT NOT NULL
);
CREATE TABLE login_attempts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT NOT NULL, username TEXT, success INTEGER NOT NULL, attempted_at TEXT NOT NULL
);
CREATE TABLE audit_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, username TEXT, action TEXT NOT NULL, details TEXT,
  ip TEXT, created_at TEXT NOT NULL
);
CREATE TABLE alert_rules (
  id INTEGER PRIMARY KEY AUTOINCREMENT, metric TEXT NOT NULL, operator TEXT NOT NULL, threshold REAL NOT NULL,
  hysteresis REAL NOT NULL DEFAULT 0, severity TEXT NOT NULL DEFAULT 'warning', enabled INTEGER NOT NULL DEFAULT 1,
  label TEXT NOT NULL
);
CREATE TABLE alerts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, node_id TEXT NOT NULL, rule_key TEXT NOT NULL, severity TEXT NOT NULL,
  message TEXT NOT NULL, value REAL, started_at TEXT NOT NULL, last_seen_at TEXT NOT NULL, resolved_at TEXT,
  acknowledged_by TEXT, acknowledged_at TEXT
);
CREATE TABLE nodes (node_id TEXT PRIMARY KEY, name TEXT NOT NULL, location TEXT, updated_at TEXT NOT NULL);
CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL);
