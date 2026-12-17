<?php
// Per-node health figures used by api/stats.php, the alert checks and tools/check_alerts.php.
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/**
 * For each node, over its newest $window readings:
 *   pdr  = received / expected, expected from sequence numbers (max - min + 1 per boot id)
 *   avg/min RSSI, avg SNR, typical send interval, seconds since the last packet, last reading.
 */
function compute_node_stats(int $window = 300): array
{
    $pdo = db();
    $ageExpr = db_driver() === 'sqlite'
        ? "CAST(ROUND((julianday('now','localtime') - julianday(reg_date)) * 86400) AS INTEGER)"
        : 'TIMESTAMPDIFF(SECOND, reg_date, NOW())';

    $names = node_names();
    $summary = $pdo->query('SELECT node_id, COUNT(*) AS total, MAX(id) AS last_id FROM readings GROUP BY node_id ORDER BY node_id')->fetchAll();
    $lastSt = $pdo->prepare('SELECT ' . implode(', ', array_keys(READING_COLUMNS)) . ", $ageExpr AS age_s FROM readings WHERE id = ?");
    $winSt  = $pdo->prepare('SELECT boot_id, seq, rssi, snr, reg_date FROM readings WHERE node_id = ? ORDER BY id DESC LIMIT ?');

    $nodes = [];
    foreach ($summary as $s) {
        $lastSt->execute([(int)$s['last_id']]);
        $lastRow = $lastSt->fetch();
        $age = $lastRow['age_s'] === null ? null : max(0, (int)$lastRow['age_s']);

        $winSt->bindValue(1, $s['node_id']);
        $winSt->bindValue(2, $window, PDO::PARAM_INT);
        $winSt->execute();
        $rows = $winSt->fetchAll();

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

        $gaps = [];
        for ($i = 0; $i + 1 < count($times); $i++) {
            $g = $times[$i] - $times[$i + 1];
            if ($g > 0) $gaps[] = $g;
        }
        sort($gaps);
        $interval = $gaps ? $gaps[intdiv(count($gaps), 2)] : null;

        $nodes[] = [
            'node_id'            => $s['node_id'],
            'name'               => $names[$s['node_id']]['name'] ?? $s['node_id'],
            'location'           => $names[$s['node_id']]['location'] ?? null,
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
    return $nodes;
}
