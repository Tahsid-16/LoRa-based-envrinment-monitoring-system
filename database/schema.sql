-- =====================================================================
--  LoRa Environment Monitor — MySQL / MariaDB schema (v3)
--  Safe to run again: every statement uses IF NOT EXISTS, so running it on a
--  v2 database just adds the v3 tables (users, alerts, ...).
--  Run in phpMyAdmin (SQL tab) or:  mysql -u root -p < database/schema.sql
-- =====================================================================

CREATE DATABASE IF NOT EXISTS env_monitor_db
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE env_monitor_db;

-- One row per LoRa packet that reached the server.
CREATE TABLE IF NOT EXISTS readings (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  node_id     VARCHAR(8)        NOT NULL,              -- sender node, e.g. 'N1'
  boot_id     SMALLINT UNSIGNED NOT NULL,              -- random id chosen at each cold boot of the sender
  seq         INT UNSIGNED      NOT NULL,              -- packet counter, restarts at 0 when boot_id changes
  t_bmp       DECIMAL(5,2)      NULL,                  -- temperature from BMP280 (°C)
  t_dht       DECIMAL(5,2)      NULL,                  -- temperature from DHT11 (°C)
  humidity    DECIMAL(5,2)      NULL,                  -- DHT11 relative humidity (%)
  pressure    DECIMAL(6,2)      NULL,                  -- BMP280 station pressure (hPa)
  vbat_mv     SMALLINT UNSIGNED NULL,                  -- sender supply voltage (mV)
  rssi        SMALLINT          NULL,                  -- measured at gateway (dBm)
  snr         DECIMAL(4,2)      NULL,                  -- measured at gateway (dB)
  freq_error  INT               NULL,                  -- measured at gateway (Hz)
  sf          TINYINT UNSIGNED  NULL,                  -- spreading factor used
  bw          INT UNSIGNED      NULL,                  -- bandwidth used (Hz)
  gateway_id  VARCHAR(8)        NULL,
  reg_date    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_packet (node_id, boot_id, seq),        -- stops duplicates from gateway retries
  KEY idx_node_date (node_id, reg_date)
) ENGINE=InnoDB;

-- Every rejected or failed ingest request (security audit + debugging).
CREATE TABLE IF NOT EXISTS ingest_log (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip          VARCHAR(45)  NULL,
  http_status SMALLINT     NOT NULL,
  reason      VARCHAR(200) NOT NULL,
  payload     TEXT         NULL,                       -- first 1000 bytes of the request body
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Experiments (range test points, accuracy runs, power runs, soak test).
-- Readings belong to a run when their reg_date falls between started_at and ended_at.
-- Use web/api/readings.php?run=<id>&format=csv to export one run.
CREATE TABLE IF NOT EXISTS test_runs (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(60)  NOT NULL,
  kind        ENUM('range','accuracy','power','soak','other') NOT NULL DEFAULT 'other',
  node_id     VARCHAR(8)   NULL,
  distance_m  INT          NULL,
  environment VARCHAR(40)  NULL,                       -- e.g. 'LOS field', 'campus obstructed'
  sf          TINYINT      NULL,
  notes       TEXT         NULL,
  started_at  DATETIME     NOT NULL,
  ended_at    DATETIME     NULL
) ENGINE=InnoDB;

-- =====================================================================
--  v3: accounts, alerts, nodes, settings, audit trail
-- =====================================================================

-- Dashboard user accounts. Roles: admin (everything), operator (acknowledge
-- alerts), viewer (read only). Passwords are stored as PHP password_hash().
CREATE TABLE IF NOT EXISTS users (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username        VARCHAR(32)  NOT NULL UNIQUE,
  password_hash   VARCHAR(255) NOT NULL,
  role            VARCHAR(10)  NOT NULL DEFAULT 'viewer',
  is_active       TINYINT(1)   NOT NULL DEFAULT 1,
  must_change_pw  TINYINT(1)   NOT NULL DEFAULT 0,
  failed_logins   INT          NOT NULL DEFAULT 0,
  locked_until    DATETIME     NULL,
  last_login_at   DATETIME     NULL,
  created_at      DATETIME     NOT NULL
) ENGINE=InnoDB;

-- Every login attempt (used for per-IP rate limiting).
CREATE TABLE IF NOT EXISTS login_attempts (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip           VARCHAR(45) NOT NULL,
  username     VARCHAR(64) NULL,
  success      TINYINT(1)  NOT NULL,
  attempted_at DATETIME    NOT NULL,
  KEY idx_ip_time (ip, attempted_at)
) ENGINE=InnoDB;

-- Who did what: logins, logouts, settings changes, user changes, alert acknowledgements.
CREATE TABLE IF NOT EXISTS audit_log (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NULL,
  username   VARCHAR(64)  NULL,
  action     VARCHAR(40)  NOT NULL,
  details    VARCHAR(500) NULL,
  ip         VARCHAR(45)  NULL,
  created_at DATETIME     NOT NULL,
  KEY idx_created (created_at)
) ENGINE=InnoDB;

-- Threshold rules checked on every incoming reading (defaults are inserted
-- automatically by the web app the first time it runs).
CREATE TABLE IF NOT EXISTS alert_rules (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  metric     VARCHAR(20)  NOT NULL,          -- temperature, humidity, pressure, battery, rssi, snr
  operator   CHAR(1)      NOT NULL,          -- '>' or '<'
  threshold  DECIMAL(8,2) NOT NULL,
  hysteresis DECIMAL(8,2) NOT NULL DEFAULT 0,-- value must recover this far before the alert clears
  severity   VARCHAR(10)  NOT NULL DEFAULT 'warning',   -- warning | critical
  enabled    TINYINT(1)   NOT NULL DEFAULT 1,
  label      VARCHAR(80)  NOT NULL
) ENGINE=InnoDB;

-- Raised alerts. An alert is active while resolved_at IS NULL.
CREATE TABLE IF NOT EXISTS alerts (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  node_id         VARCHAR(8)   NOT NULL,
  rule_key        VARCHAR(20)  NOT NULL,     -- 'rule:<id>', 'offline', 'sensor', 'pdr'
  severity        VARCHAR(10)  NOT NULL,
  message         VARCHAR(200) NOT NULL,
  value           DECIMAL(10,2) NULL,
  started_at      DATETIME     NOT NULL,
  last_seen_at    DATETIME     NOT NULL,
  resolved_at     DATETIME     NULL,
  acknowledged_by VARCHAR(32)  NULL,
  acknowledged_at DATETIME     NULL,
  KEY idx_open (resolved_at, node_id, rule_key)
) ENGINE=InnoDB;

-- Friendly names and locations for sender nodes.
CREATE TABLE IF NOT EXISTS nodes (
  node_id    VARCHAR(8)   PRIMARY KEY,
  name       VARCHAR(60)  NOT NULL,
  location   VARCHAR(120) NULL,
  updated_at DATETIME     NOT NULL
) ENGINE=InnoDB;

-- Simple key/value settings edited on the Settings page.
CREATE TABLE IF NOT EXISTS settings (
  name  VARCHAR(40)  PRIMARY KEY,
  value VARCHAR(200) NOT NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  Least-privilege database user for the web app (do not use root).
--  It can read and write rows but cannot create, drop or alter tables.
--  Change the password, then put the same values in web/config.php.
-- ---------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'lora_app'@'localhost' IDENTIFIED BY 'change-this-password';
GRANT SELECT, INSERT, UPDATE, DELETE ON env_monitor_db.* TO 'lora_app'@'localhost';
FLUSH PRIVILEGES;

-- After this, create the first admin account: open the dashboard (it shows a
-- one-time setup page while no users exist) or run:
--   C:\xampp\php\php.exe tools\create_user.php admin yourname

-- Example: mark a range-test point (run in phpMyAdmin when you start/stop it)
-- INSERT INTO test_runs (name, kind, node_id, distance_m, environment, sf, started_at)
--   VALUES ('LOS 250 m SF7', 'range', 'N1', 250, 'LOS field', 7, NOW());
-- UPDATE test_runs SET ended_at = NOW() WHERE id = 1;
