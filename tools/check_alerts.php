<?php
/*
 * Runs the "node offline" and "packet loss" checks without anyone having the dashboard open.
 * Schedule it every few minutes with Windows Task Scheduler:
 *   Program:   C:\xampp\php\php.exe
 *   Arguments: "C:\path\to\repo\tools\check_alerts.php" --config=C:\xampp\htdocs\lora-monitor\config.php
 * Prints the active alerts; exit code 2 if any are critical (handy for scripts).
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--config=')) putenv('LORA_CONFIG=' . substr($a, 9));
}
require __DIR__ . '/../web/lib/stats.php';
require __DIR__ . '/../web/lib/alerts.php';

ensure_default_rules();
check_system_alerts(compute_node_stats(300));
$active = active_alerts();
echo now_str() . ' – ' . count($active) . " active alert(s)\n";
foreach ($active as $a) {
    echo sprintf("  [%s] %s (since %s)\n", strtoupper($a['severity']), $a['message'], $a['started_at']);
}
exit(array_filter($active, fn($a) => $a['severity'] === 'critical') ? 2 : 0);
