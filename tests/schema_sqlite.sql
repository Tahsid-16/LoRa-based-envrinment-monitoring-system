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
