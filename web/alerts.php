<?php
declare(strict_types=1);
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/stats.php';
require __DIR__ . '/lib/alerts.php';

$user = require_login_page();
$canAck = can($user, 'ack_alerts');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_page();
    if (!$canAck) forbidden_page();
    if (($_POST['action'] ?? '') === 'ack' && ctype_digit((string)($_POST['id'] ?? ''))) {
        db()->prepare('UPDATE alerts SET acknowledged_by = ?, acknowledged_at = ? WHERE id = ? AND acknowledged_at IS NULL')
            ->execute([$user['username'], now_str(), (int)$_POST['id']]);
        audit('alert_ack', 'alert #' . (int)$_POST['id'], $user);
        flash('success', 'Alert acknowledged.');
    } elseif (($_POST['action'] ?? '') === 'ack_all') {
        $st = db()->prepare('UPDATE alerts SET acknowledged_by = ?, acknowledged_at = ? WHERE resolved_at IS NULL AND acknowledged_at IS NULL');
        $st->execute([$user['username'], now_str()]);
        audit('alert_ack_all', $st->rowCount() . ' alerts', $user);
        flash('success', $st->rowCount() . ' alert(s) acknowledged.');
    }
    redirect('alerts.php');
}

ensure_default_rules();
check_system_alerts(compute_node_stats(300));
$active = active_alerts();

// History with filters
$where = ['resolved_at IS NOT NULL'];
$params = [];
$fNode = (string)($_GET['node'] ?? '');
$fSev = (string)($_GET['severity'] ?? '');
if ($fNode !== '' && preg_match(NODE_ID_PATTERN, $fNode)) { $where[] = 'node_id = ?'; $params[] = $fNode; }
if (in_array($fSev, ['warning', 'critical'], true)) { $where[] = 'severity = ?'; $params[] = $fSev; }
$st = db()->prepare('SELECT ' . ALERT_COLUMNS . ' FROM alerts WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 200');
$st->execute($params);
$history = $st->fetchAll();
$nodeIds = db()->query('SELECT DISTINCT node_id FROM alerts ORDER BY node_id')->fetchAll(PDO::FETCH_COLUMN);

function duration(string $from, ?string $to): string
{
    $s = max(0, (strtotime($to ?? now_str()) - strtotime($from)));
    if ($s < 60) return $s . ' s';
    if ($s < 3600) return round($s / 60) . ' min';
    if ($s < 86400) return round($s / 3600, 1) . ' h';
    return round($s / 86400, 1) . ' days';
}

page_header('Alerts', 'alerts');
?>
<div class="panel">
  <div class="panel-head">
    <h2>Active alerts (<?= count($active) ?>)</h2>
    <?php if ($canAck && array_filter($active, fn($a) => $a['acknowledged_at'] === null)): ?>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="ack_all">
        <button class="btn small" type="submit">Acknowledge all</button></form>
    <?php endif; ?>
  </div>
  <?php if (!$active): ?>
    <p class="muted">✅ No active alerts. Everything is within its limits.</p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <tr><th>Severity</th><th>Node</th><th>Alert</th><th>Started</th><th>Duration</th><th>Acknowledged</th><th></th></tr>
    <?php foreach ($active as $a): ?>
    <tr>
      <td><span class="pill <?= h($a['severity']) ?>"><?= h($a['severity']) ?></span></td>
      <td><?= h(node_label($a['node_id'])) ?></td>
      <td><?= h($a['message']) ?></td>
      <td class="nowrap"><?= h($a['started_at']) ?></td>
      <td class="nowrap"><?= h(duration($a['started_at'], null)) ?></td>
      <td><?= $a['acknowledged_at'] ? h($a['acknowledged_by'] . ' at ' . substr($a['acknowledged_at'], 5, 11)) : '<span class="muted">no</span>' ?></td>
      <td><?php if ($canAck && !$a['acknowledged_at']): ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="ack"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
          <button class="btn small" type="submit">Acknowledge</button></form>
      <?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
  <p class="muted small">An alert clears by itself when the value returns to normal. Acknowledging only marks that someone has seen it.
    <?php if (can($user, 'manage')): ?>Change limits under <a href="settings.php">Settings</a>.<?php endif; ?></p>
</div>

<div class="panel">
  <div class="panel-head">
    <h2>History (last 200 cleared alerts)</h2>
    <form method="get" class="row">
      <label>Node <select name="node"><option value="">All</option>
        <?php foreach ($nodeIds as $n): ?><option value="<?= h($n) ?>" <?= $n === $fNode ? 'selected' : '' ?>><?= h(node_label($n)) ?></option><?php endforeach; ?>
      </select></label>
      <label>Severity <select name="severity"><option value="">All</option>
        <option value="warning" <?= $fSev === 'warning' ? 'selected' : '' ?>>Warning</option>
        <option value="critical" <?= $fSev === 'critical' ? 'selected' : '' ?>>Critical</option>
      </select></label>
      <button class="btn" type="submit">Filter</button>
    </form>
  </div>
  <?php if (!$history): ?>
    <p class="muted">No cleared alerts yet.</p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <tr><th>Severity</th><th>Node</th><th>Alert</th><th>Started</th><th>Cleared</th><th>Lasted</th><th>Acknowledged by</th></tr>
    <?php foreach ($history as $a): ?>
    <tr>
      <td><span class="pill <?= h($a['severity']) ?>"><?= h($a['severity']) ?></span></td>
      <td><?= h(node_label($a['node_id'])) ?></td>
      <td><?= h($a['message']) ?></td>
      <td class="nowrap"><?= h($a['started_at']) ?></td>
      <td class="nowrap"><?= h($a['resolved_at']) ?></td>
      <td class="nowrap"><?= h(duration($a['started_at'], $a['resolved_at'])) ?></td>
      <td><?= h($a['acknowledged_by'] ?? '–') ?></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>
<?php
page_footer();
