<?php
/*
 * Alerts and warnings.
 *
 * Threshold rules (table alert_rules, edited on the Settings page) are checked on every reading
 * that arrives through api/ingest.php. System checks run whenever the dashboard polls and from
 * tools/check_alerts.php (for Windows Task Scheduler):
 *   offline  – no packet from a node for longer than the configured time
 *   sensor   – a sensor (BMP280 or DHT11) stopped returning values
 *   pdr      – packet delivery ratio below the configured level (weak / unreliable link)
 *
 * One alert stays open per node + rule until the condition clears. Hysteresis stops an alert
 * from flapping open/closed when the value hovers around the threshold.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

// metric => [label, unit, decimals]
const ALERT_METRICS = [
    'temperature' => ['Temperature', '°C', 1],
    'humidity'    => ['Humidity', '%', 0],
    'pressure'    => ['Pressure', 'hPa', 1],
    'battery'     => ['Battery', 'V', 2],
    'rssi'        => ['Signal strength (RSSI)', 'dBm', 0],
    'snr'         => ['Signal-to-noise (SNR)', 'dB', 1],
];

// Inserted the first time the app runs. Values suit an indoor/outdoor site in Bangladesh; adjust in Settings.
const DEFAULT_ALERT_RULES = [
    ['temperature', '>', 38,   1,    'warning',  'High temperature'],
    ['temperature', '>', 45,   1,    'critical', 'Extreme temperature'],
    ['temperature', '<', 8,    1,    'warning',  'Low temperature'],
    ['humidity',    '>', 90,   3,    'warning',  'Very high humidity'],
    ['humidity',    '<', 20,   3,    'warning',  'Very low humidity'],
    ['pressure',    '<', 995,  1,    'warning',  'Low pressure (possible storm)'],
    ['battery',     '<', 3.40, 0.05, 'warning',  'Battery low'],
    ['battery',     '<', 3.20, 0.05, 'critical', 'Battery critically low'],
    ['rssi',        '<', -115, 3,    'warning',  'Weak LoRa signal'],
];

const SEVERITY_RANK = ['info' => 0, 'warning' => 1, 'critical' => 2];

function ensure_default_rules(): void
{
    $pdo = db();
    if ((int)$pdo->query('SELECT COUNT(*) FROM alert_rules')->fetchColumn() > 0) {
        return;
    }
    $st = $pdo->prepare('INSERT INTO alert_rules (metric, operator, threshold, hysteresis, severity, enabled, label) VALUES (?, ?, ?, ?, ?, 1, ?)');
    foreach (DEFAULT_ALERT_RULES as $r) {
        $st->execute($r);
    }
}

function metric_value(array $reading, string $metric): ?float
{
    $v = match ($metric) {
        'temperature' => $reading['t_bmp'] ?? $reading['t_dht'] ?? null,
        'humidity'    => $reading['humidity'] ?? null,
        'pressure'    => $reading['pressure'] ?? null,
        'battery'     => isset($reading['vbat_mv']) ? $reading['vbat_mv'] / 1000 : null,
        'rssi'        => $reading['rssi'] ?? null,
        'snr'         => $reading['snr'] ?? null,
        default       => null,
    };
    return $v === null ? null : (float)$v;
}

function format_metric(string $metric, float $v): string
{
    [, $unit, $dec] = ALERT_METRICS[$metric] ?? ['', '', 1];
    return number_format($v, $dec, '.', '') . ' ' . $unit;
}

function node_label(string $nodeId): string
{
    static $names = null;
    $names ??= node_names();
    return isset($names[$nodeId]) ? $names[$nodeId]['name'] . " ($nodeId)" : $nodeId;
}

/** Opens an alert, or refreshes the one already open. Returns true if a new alert was created. */
function raise_alert(string $nodeId, string $key, string $severity, string $message, ?float $value): bool
{
    $pdo = db();
    $st = $pdo->prepare('SELECT id, severity FROM alerts WHERE node_id = ? AND rule_key = ? AND resolved_at IS NULL');
    $st->execute([$nodeId, $key]);
    $open = $st->fetch();
    if ($open) {
        // An escalation (warning -> critical) clears the acknowledgement so people notice it again.
        $escalated = (SEVERITY_RANK[$severity] ?? 0) > (SEVERITY_RANK[$open['severity']] ?? 0);
        $pdo->prepare('UPDATE alerts SET last_seen_at = ?, value = ?, message = ?, severity = ?'
                    . ($escalated ? ', acknowledged_by = NULL, acknowledged_at = NULL' : '') . ' WHERE id = ?')
            ->execute([now_str(), $value, $message, $severity, $open['id']]);
        return false;
    }
    $pdo->prepare('INSERT INTO alerts (node_id, rule_key, severity, message, value, started_at, last_seen_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$nodeId, $key, $severity, $message, $value, now_str(), now_str()]);
    return true;
}

function clear_alert(string $nodeId, string $key): void
{
    db()->prepare('UPDATE alerts SET resolved_at = ? WHERE node_id = ? AND rule_key = ? AND resolved_at IS NULL')
        ->execute([now_str(), $nodeId, $key]);
}

/** Called by api/ingest.php after a reading has been stored. */
function evaluate_reading(array $r): void
{
    ensure_default_rules();
    $node = (string)$r['node_id'];
    $label = node_label($node);

    // A new packet means the node is back online.
    clear_alert($node, 'offline');

    foreach (db()->query('SELECT * FROM alert_rules WHERE enabled = 1') as $rule) {
        $v = metric_value($r, $rule['metric']);
        if ($v === null) {
            continue;        // missing values are handled by the sensor check below
        }
        $th = (float)$rule['threshold'];
        $hy = (float)$rule['hysteresis'];
        $above = $rule['operator'] === '>';
        $key = 'rule:' . $rule['id'];
        if ($above ? $v > $th : $v < $th) {
            raise_alert($node, $key, $rule['severity'],
                sprintf('%s on %s: %s (limit %s %s)', $rule['label'], $label, format_metric($rule['metric'], $v),
                        $rule['operator'], format_metric($rule['metric'], $th)), $v);
        } elseif ($above ? $v <= $th - $hy : $v >= $th + $hy) {
            clear_alert($node, $key);
        }
    }

    $broken = [];
    if (($r['t_bmp'] ?? null) === null || ($r['pressure'] ?? null) === null) $broken[] = 'BMP280';
    if (($r['t_dht'] ?? null) === null || ($r['humidity'] ?? null) === null) $broken[] = 'DHT11';
    if ($broken) {
        raise_alert($node, 'sensor', 'warning', implode(' and ', $broken) . " not responding on $label", null);
    } else {
        clear_alert($node, 'sensor');
    }
}

/** Offline and packet-loss checks. $nodes comes from compute_node_stats(). */
function check_system_alerts(array $nodes): void
{
    $offlineMin = max(1, (int)setting('offline_minutes'));
    $pdrWarn = (float)setting('pdr_warning');
    foreach ($nodes as $n) {
        $id = $n['node_id'];
        $label = node_label($id);
        $limit = max($offlineMin * 60, 3 * (int)($n['interval_s'] ?? 0));
        $age = $n['seconds_since_last'];
        if ($age !== null && $age > $limit) {
            $mins = $age >= 3600 ? round($age / 3600, 1) . ' h' : max(1, (int)round($age / 60)) . ' min';
            raise_alert($id, 'offline', 'critical', "No data from $label for $mins (node offline or out of range)", (float)$age);
        } else {
            clear_alert($id, 'offline');
        }

        if ($n['pdr'] !== null && $n['window'] >= 20) {
            if ($n['pdr'] < $pdrWarn) {
                raise_alert($id, 'pdr', 'warning', sprintf('Packet loss on %s: only %.1f %% of packets received (%d lost of %d)',
                            $label, $n['pdr'], $n['lost'], $n['expected']), (float)$n['pdr']);
            } elseif ($n['pdr'] >= $pdrWarn + 2) {
                clear_alert($id, 'pdr');
            }
        }
    }
}

const ALERT_COLUMNS = 'id, node_id, rule_key, severity, message, value, started_at, last_seen_at, resolved_at, acknowledged_by, acknowledged_at';

function typed_alert(array $a): array
{
    static $ruleMetric = null;
    if ($ruleMetric === null) {
        $ruleMetric = [];
        foreach (db()->query('SELECT id, metric FROM alert_rules') as $r) $ruleMetric['rule:' . $r['id']] = $r['metric'];
    }
    // Which dashboard card the alert belongs to: a metric name, or offline / sensor / pdr.
    $a['metric'] = $ruleMetric[$a['rule_key']] ?? $a['rule_key'];
    $a['id'] = (int)$a['id'];
    $a['value'] = $a['value'] === null ? null : (float)$a['value'];
    $a['active'] = $a['resolved_at'] === null;
    return $a;
}

function active_alerts(): array
{
    $rows = db()->query('SELECT ' . ALERT_COLUMNS . " FROM alerts WHERE resolved_at IS NULL
                         ORDER BY CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END, started_at DESC")->fetchAll();
    return array_map('typed_alert', $rows);
}
