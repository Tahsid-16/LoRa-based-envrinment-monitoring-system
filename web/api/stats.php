<?php
/*
 * GET /api/stats.php — system health per sender node, for the dashboard (login required).
 *
 * For each node, over its newest `window` readings (default 300, 10-5000): packet delivery ratio,
 * lost packets, avg/min RSSI, avg SNR, typical send interval, seconds since the last packet,
 * friendly name and the last reading. Also runs the offline / packet-loss alert checks and
 * returns the active alerts, so the dashboard needs only one request.
 */
declare(strict_types=1);
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/stats.php';
require __DIR__ . '/../lib/alerts.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    json_out(405, ['status' => 'error', 'error' => 'Method not allowed, use GET']);
}
require_login_api();
session_write_close();

$window = $_GET['window'] ?? '300';
if (!ctype_digit((string)$window)) json_out(400, ['status' => 'error', 'error' => 'window must be a whole number']);
$window = max(10, min(5000, (int)$window));

$nodes = compute_node_stats($window);
check_system_alerts($nodes);

json_out(200, [
    'status'            => 'ok',
    'server_time'       => now_str(),
    'rejected_requests' => (int)db()->query('SELECT COUNT(*) FROM ingest_log')->fetchColumn(),
    'alerts'            => active_alerts(),
    'nodes'             => $nodes,
]);
