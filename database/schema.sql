-- =====================================================================
--  LoRa Environment Monitor — MySQL / MariaDB schema (v2)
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

-- ---------------------------------------------------------------------
--  Least-privilege database user for the PHP API (do not use root).
--  Change the password, then put the same values in web/config.php.
-- ---------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'lora_app'@'localhost' IDENTIFIED BY 'change-this-password';
GRANT SELECT, INSERT ON env_monitor_db.readings   TO 'lora_app'@'localhost';
GRANT SELECT, INSERT ON env_monitor_db.ingest_log TO 'lora_app'@'localhost';
GRANT SELECT         ON env_monitor_db.test_runs  TO 'lora_app'@'localhost';
FLUSH PRIVILEGES;

-- Example: mark a range-test point (run in phpMyAdmin when you start/stop it)
-- INSERT INTO test_runs (name, kind, node_id, distance_m, environment, sf, started_at)
--   VALUES ('LOS 250 m SF7', 'range', 'N1', 250, 'LOS field', 7, NOW());
-- UPDATE test_runs SET ended_at = NOW() WHERE id = 1;
