<?php
// Shared helpers for the API endpoints: config, database connection, JSON responses.
declare(strict_types=1);

function app_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        // LORA_CONFIG lets the automated tests point at a test config; normally web/config.php is used.
        $path = getenv('LORA_CONFIG') ?: __DIR__ . '/../config.php';
        if (!is_file($path)) {
            json_out(500, ['status' => 'error', 'error' => 'Server not configured: copy web/config.example.php to web/config.php']);
        }
        $cfg = require $path;
        date_default_timezone_set($cfg['timezone'] ?? 'Asia/Dhaka');
    }
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $cfg = app_config();
        try {
            $pdo = new PDO($cfg['db_dsn'], $cfg['db_user'] ?? null, $cfg['db_pass'] ?? null, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,   // real prepared statements
            ]);
        } catch (PDOException $e) {
            error_log('LoRa monitor DB connect failed: ' . $e->getMessage());   // details go to the server log only
            json_out(503, ['status' => 'error', 'error' => 'Database unavailable']);
        }
    }
    return $pdo;
}

function db_driver(): string
{
    return db()->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function json_out(int $code, array $body): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

// Columns returned to clients, with their types (MySQL returns DECIMAL as strings).
const READING_COLUMNS = [
    'id' => 'int', 'node_id' => 'str', 'boot_id' => 'int', 'seq' => 'int',
    't_bmp' => 'float', 't_dht' => 'float', 'humidity' => 'float', 'pressure' => 'float',
    'vbat_mv' => 'int', 'rssi' => 'int', 'snr' => 'float', 'freq_error' => 'int',
    'sf' => 'int', 'bw' => 'int', 'gateway_id' => 'str', 'reg_date' => 'str',
];

function typed_reading(array $row): array
{
    $out = [];
    foreach (READING_COLUMNS as $col => $type) {
        $v = $row[$col] ?? null;
        if ($v !== null) {
            $v = match ($type) { 'int' => (int)$v, 'float' => (float)$v, default => (string)$v };
        }
        $out[$col] = $v;
    }
    return $out;
}

const NODE_ID_PATTERN = '/^[A-Za-z0-9_-]{1,8}$/';

// ---------------------------------------------------------------- small helpers

/** Current time as 'Y-m-d H:i:s' in the configured time zone (used for all v3 timestamps). */
function now_str(int $offsetSeconds = 0): string
{
    app_config();   // make sure the time zone is set
    return date('Y-m-d H:i:s', time() + $offsetSeconds);
}

/** Escape text for HTML output. */
function h(mixed $v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
}

/** Settings stored in the settings table, with defaults. */
const SETTING_DEFAULTS = [
    'offline_minutes' => '5',      // node "offline" alert when no packet for this long (and 3x its interval)
    'pdr_warning'     => '80',     // packet delivery ratio (%) below which a warning is raised
    'site_name'       => 'Byte Us LoRa Environment Monitor',
];

function setting(string $name): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = SETTING_DEFAULTS;
        foreach (db()->query('SELECT name, value FROM settings') as $r) {
            $cache[$r['name']] = (string)$r['value'];
        }
    }
    return $cache[$name] ?? '';
}

function save_setting(string $name, string $value): void
{
    $pdo = db();
    $st = $pdo->prepare('UPDATE settings SET value = ? WHERE name = ?');
    $st->execute([$value, $name]);
    if ($st->rowCount() === 0) {
        $exists = $pdo->prepare('SELECT 1 FROM settings WHERE name = ?');
        $exists->execute([$name]);
        if (!$exists->fetchColumn()) {
            $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute([$name, $value]);
        }
    }
}

/** Friendly node names: node_id => ['name' => ..., 'location' => ...]. */
function node_names(): array
{
    $out = [];
    foreach (db()->query('SELECT node_id, name, location FROM nodes') as $r) {
        $out[$r['node_id']] = ['name' => $r['name'], 'location' => $r['location']];
    }
    return $out;
}
