<?php
/*
 * GET /api/stats.php — system health per sender node, for the dashboard.
 *
 * For each node, over its newest `window` readings (default 300, 10-5000):
 *   pdr           Packet Delivery Ratio = received / expected, where expected comes from the
 *                 sequence numbers (max - min + 1 per boot id). Gaps = packets lost on the way.
 *   avg/min RSSI, avg SNR, typical send interval, seconds since the last packet.
 * Also returns the total number of rejected ingest requests (from ingest_log).
 */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    json_out(405, ['status' => 'error', 'error' => 'Method not allowed, use GET']);
}

$window = $_GET['window'] ?? '300';
if (!ctype_digit((string)$window)) json_out(400, ['status' => 'error', 'error' => 'window must be a whole number']);
$window = max(10, min(5000, (int)$window));

$pdo = db();
$ageExpr = db_driver() === 'sqlite'
    ? "CAST(ROUND((julianday('now','localtime') - julianday(reg_date)) * 86400) AS INTEGER)"
    : 'TIMESTAMPDIFF(SECOND, reg_date, NOW())';

$nodes = [];
$summary = $pdo->query('SELECT node_id, COUNT(*) AS total, MAX(id) AS last_id FROM readings GROUP BY node_id ORDER BY node_id')->fetchAll();

$lastSt = $pdo->prepare('SELECT ' . implode(', ', array_keys(READING_COLUMNS)) . ", $ageExpr AS age_s FROM readings WHERE id = ?");
$winSt  = $pdo->prepare('SELECT boot_id, seq, rssi, snr, reg_date FROM readings WHERE node_id = ? ORDER BY id DESC LIMIT ?');

foreach ($summary as $s) {
    $lastSt->execute([(int)$s['last_id']]);
    $lastRow = $lastSt->fetch();
    $age = $lastRow['age_s'] === null ? null : max(0, (int)$lastRow['age_s']);

    $winSt->bindValue(1, $s['node_id']);
    $winSt->bindValue(2, $window, PDO::PARAM_INT);
    $winSt->execute();
    $rows = $winSt->fetchAll();

    // Packet delivery ratio from sequence numbers, per boot session
    $byBoot = [];
    $rssi = []; $snr = []; $times = [];
    foreach ($rows as $r) {
        $b = (int)$r['boot_id']; $q = (int)$r['seq'];
        if (!isset($byBoot[$b])) $byBoot[$b] = ['min' => $q, 'max' => $q, 'n' => 0];
        $byBoot[$b]['min'] = min($byBoot[$b]['min'], $q);
        $byBoot[$b]['max'] = max($byBoot[$b]['max'], $q);
        $byBoot[$b]['n']++;
        if ($r['rssi'] !== null) $rssi[] = (int)$r['rssi'];
        if ($r['snr'] !== null) $snr[] = (float)$r['snr'];
        $times[] = strtotime((string)$r['reg_date']);
    }
    $expected = 0; $received = 0;
    foreach ($byBoot as $b) { $expected += $b['max'] - $b['min'] + 1; $received += $b['n']; }

    // Typical interval between packets = median gap between consecutive arrivals
    $gaps = [];
    for ($i = 0; $i + 1 < count($times); $i++) {
        $g = $times[$i] - $times[$i + 1];
        if ($g > 0) $gaps[] = $g;
    }
    sort($gaps);
    $interval = $gaps ? $gaps[intdiv(count($gaps), 2)] : null;

    $nodes[] = [
        'node_id'            => $s['node_id'],
        'total_readings'     => (int)$s['total'],
        'seconds_since_last' => $age,
        'interval_s'         => $interval,
        'window'             => count($rows),
        'received'           => $received,
        'expected'           => $expected,
        'lost'               => $expected - $received,
        'pdr'                => $expected > 0 ? round(100 * $received / $expected, 2) : null,
        'avg_rssi'           => $rssi ? round(array_sum($rssi) / count($rssi), 1) : null,
        'min_rssi'           => $rssi ? min($rssi) : null,
        'avg_snr'            => $snr ? round(array_sum($snr) / count($snr), 2) : null,
        'last'               => typed_reading($lastRow),
    ];
}

$rejected = (int)$pdo->query('SELECT COUNT(*) FROM ingest_log')->fetchColumn();

json_out(200, [
    'status'            => 'ok',
    'server_time'       => date('Y-m-d H:i:s'),
    'rejected_requests' => $rejected,
    'nodes'             => $nodes,
]);
