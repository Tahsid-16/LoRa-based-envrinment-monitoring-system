-- Upgrade an existing v1 database (table readings with temperature/humidity/pressure)
-- Keeps the old data in readings_v1, then creates the v2 tables.
USE env_monitor_db;
RENAME TABLE readings TO readings_v1;
-- now run database/schema.sql
