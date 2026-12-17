<?php
/*
 * GET /api/readings.php — readings for the dashboard and for experiment exports.
 * Requires a logged-in dashboard user (any role).
 *
 * Parameters (all optional):
 *   node=N1                  only this sender node
 *   limit=50                 newest N readings (JSON: 1-5000, CSV: 1-100000)
 *   from=2026-12-20 10:00    start time (inclusive), format YYYY-MM-DD HH:MM[:SS] or YYYY-MM-DDTHH:MM
 *   to=2026-12-20 11:00      end time (inclusive)
 *   run=3                    use the time window (and node) of test_runs row 3
 *   format=csv               download as CSV (for Excel / analysis scripts) instead of JSON
 */
declare(strict_types=1);
require __DIR__ . '/../lib/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    json_out(405, ['status' => 'error', 'error' => 'Method not allowed, use GET']);
}
require_login_api();
session_write_close();   // release the session lock so parallel dashboard requests don't wait

function bad(string $msg): never
{
    json_out(400, ['status' => 'error', 'error' => $msg]);
}

function parse_time(string $s): string
{
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d'] as $fmt) {
        $d = DateTime::createFromFormat('!' . $fmt, $s);
        if ($d && $d->format($fmt) === $s) {
            return $d->format('Y-m-d H:i:s');
        }
    }
    bad('Invalid time, use YYYY-MM-DD HH:MM');
}

$format = $_GET['format'] ?? 'json';
if (!in_array($format, ['json', 'csv'], true)) bad('format must be json or csv');
$maxLimit = $format === 'csv' ? 100000 : 5000;

$where = [];
$params = [];

$node = $_GET['node'] ?? '';
if ($node !== '') {
    if (!is_string($node) || !preg_match(NODE_ID_PATTERN, $node)) bad('Invalid node');
    $where[] = 'node_id = ?';
    $params[] = $node;
}

$runName = null;
if (isset($_GET['run']) && $_GET['run'] !== '') {
    if (!ctype_digit((string)$_GET['run'])) bad('run must be a number');
    $st = db()->prepare('SELECT name, node_id, started_at, ended_at FROM test_runs WHERE id = ?');
    $st->execute([(int)$_GET['run']]);
    $run = $st->fetch();
    if (!$run) json_out(404, ['status' => 'error', 'error' => 'Test run not found']);
    $runName = $run['name'];
    $where[] = 'reg_date >= ?';
    $params[] = $run['started_at'];
    if ($run['ended_at'] !== null) { $where[] = 'reg_date <= ?'; $params[] = $run['ended_at']; }
    if ($node === '' && $run['node_id'] !== null) { $where[] = 'node_id = ?'; $params[] = $run['node_id']; }
}

if (!empty($_GET['from'])) { $where[] = 'reg_date >= ?'; $params[] = parse_time((string)$_GET['from']); }
if (!empty($_GET['to']))   { $where[] = 'reg_date <= ?'; $params[] = parse_time((string)$_GET['to']); }

$limitRaw = $_GET['limit'] ?? null;
if ($limitRaw === null || $limitRaw === '') {
    // A time window without a limit means "everything in the window".
    $limit = (count($where) > ($node !== '' ? 1 : 0)) ? $maxLimit : 50;
} else {
    if (!ctype_digit((string)$limitRaw)) bad('limit must be a whole number');
    $limit = max(1, min($maxLimit, (int)$limitRaw));
}

$sql = 'SELECT ' . implode(', ', array_keys(READING_COLUMNS)) . ' FROM readings'
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . ' ORDER BY id DESC LIMIT ?';
$st = db()->prepare($sql);
foreach ($params as $i => $p) $st->bindValue($i + 1, $p);
$st->bindValue(count($params) + 1, $limit, PDO::PARAM_INT);
$st->execute();
$rows = array_reverse(array_map('typed_reading', $st->fetchAll()));   // oldest first

if ($format === 'csv') {
    $name = 'readings' . ($node !== '' ? "_$node" : '') . ($runName !== null ? '_run' . (int)$_GET['run'] : '') . '_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_keys(READING_COLUMNS));
    foreach ($rows as $r) fputcsv($out, $r);
    fclose($out);
    exit;
}

json_out(200, ['status' => 'ok', 'count' => count($rows), 'readings' => $rows]);
