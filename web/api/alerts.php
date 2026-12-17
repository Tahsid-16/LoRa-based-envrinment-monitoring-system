<?php
/*
 * /api/alerts.php — alerts for the navigation badge, toasts and dashboard (login required).
 *
 * GET                         active alerts + counts (also runs the offline / packet-loss checks)
 * POST {"action":"ack","id":5}     acknowledge one alert      (admin or operator, X-CSRF-Token header)
 * POST {"action":"ack_all"}        acknowledge every active alert
 */
declare(strict_types=1);
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/stats.php';
require __DIR__ . '/../lib/alerts.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'GET') {
    require_login_api();
    session_write_close();
    check_system_alerts(compute_node_stats(300));
    $active = active_alerts();
    json_out(200, [
        'status'       => 'ok',
        'active'       => count($active),
        'critical'     => count(array_filter($active, fn($a) => $a['severity'] === 'critical')),
        'unacked'      => count(array_filter($active, fn($a) => $a['acknowledged_at'] === null)),
        'alerts'       => $active,
    ]);
}

if ($method === 'POST') {
    $user = require_login_api('ack_alerts');
    if (!csrf_ok()) {
        json_out(403, ['status' => 'error', 'error' => 'Missing or invalid CSRF token, reload the page']);
    }
    $body = json_decode((string)file_get_contents('php://input', false, null, 0, 1024), true);
    $action = is_array($body) ? ($body['action'] ?? '') : '';
    if ($action === 'ack' && is_int($body['id'] ?? null)) {
        $st = db()->prepare('UPDATE alerts SET acknowledged_by = ?, acknowledged_at = ? WHERE id = ? AND acknowledged_at IS NULL');
        $st->execute([$user['username'], now_str(), $body['id']]);
        audit('alert_ack', 'alert #' . $body['id'], $user);
        json_out(200, ['status' => 'ok', 'updated' => $st->rowCount()]);
    }
    if ($action === 'ack_all') {
        $st = db()->prepare('UPDATE alerts SET acknowledged_by = ?, acknowledged_at = ? WHERE resolved_at IS NULL AND acknowledged_at IS NULL');
        $st->execute([$user['username'], now_str()]);
        audit('alert_ack_all', $st->rowCount() . ' alerts', $user);
        json_out(200, ['status' => 'ok', 'updated' => $st->rowCount()]);
    }
    json_out(400, ['status' => 'error', 'error' => 'Unknown action']);
}

header('Allow: GET, POST');
json_out(405, ['status' => 'error', 'error' => 'Method not allowed']);
