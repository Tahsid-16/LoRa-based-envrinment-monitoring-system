-- Upgrade an existing v1 database (table readings with temperature/humidity/pressure).
-- Keeps the old data in readings_v1, then run database/schema.sql to create the new tables.
-- (v2 -> v3 needs no migration: just run database/schema.sql again.)
USE env_monitor_db;
RENAME TABLE readings TO readings_v1;
