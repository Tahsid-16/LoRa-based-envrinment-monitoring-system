<?php
// Administrator: activity log (who did what) and rejected gateway requests.
declare(strict_types=1);
require __DIR__ . '/lib/layout.php';

require_login_page('manage');
$pdo = db();

$fUser = trim((string)($_GET['user'] ?? ''));
$fAction = (string)($_GET['action'] ?? '');
$where = [];
$params = [];
if ($fUser !== '') { $where[] = 'username = ?'; $params[] = $fUser; }
if ($fAction !== '' && preg_match('/^[a-z_]{1,40}$/', $fAction)) { $where[] = 'action = ?'; $params[] = $fAction; }
$st = $pdo->prepare('SELECT username, action, details, ip, created_at FROM audit_log'
                  . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 300');
$st->execute($params);
$rows = $st->fetchAll();
$actions = $pdo->query('SELECT DISTINCT action FROM audit_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
$rejected = $pdo->query('SELECT ip, http_status, reason, created_at FROM ingest_log ORDER BY id DESC LIMIT 50')->fetchAll();

$st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at >= ?');
$st->execute([now_str(-86400)]);
$failed24h = (int)$st->fetchColumn();

page_header('Activity', 'audit');
?>
<div class="panel">
  <div class="panel-head">
    <h2>Activity log</h2>
    <form method="get" class="row">
      <label>User <input name="user" value="<?= h($fUser) ?>" size="12"></label>
      <label>Action <select name="action"><option value="">All</option>
        <?php foreach ($actions as $a): ?><option value="<?= h($a) ?>" <?= $a === $fAction ? 'selected' : '' ?>><?= h($a) ?></option><?php endforeach; ?>
      </select></label>
      <button class="btn" type="submit">Filter</button>
    </form>
  </div>
  <p class="muted small">Failed logins in the last 24 h: <b><?= $failed24h ?></b>. Showing the newest 300 entries.</p>
  <div class="table-wrap"><table>
    <tr><th>When</th><th>User</th><th>Action</th><th>Details</th><th>IP address</th></tr>
    <?php foreach ($rows as $r): ?>
    <tr>
      <td class="nowrap"><?= h($r['created_at']) ?></td>
      <td><?= h($r['username'] ?? '–') ?></td>
      <td><?= h($r['action']) ?></td>
      <td><?= h($r['details']) ?></td>
      <td><?= h($r['ip']) ?></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
</div>

<div class="panel">
  <h2>Rejected gateway requests (newest 50)</h2>
  <p class="muted small">Requests to <code>api/ingest.php</code> that were refused: wrong API key, invalid data, oversize body… Many of these from an unknown IP may mean someone is probing the server.</p>
  <?php if (!$rejected): ?><p class="muted">None.</p><?php else: ?>
  <div class="table-wrap"><table>
    <tr><th>When</th><th>IP address</th><th>HTTP</th><th>Reason</th></tr>
    <?php foreach ($rejected as $r): ?>
    <tr><td class="nowrap"><?= h($r['created_at']) ?></td><td><?= h($r['ip']) ?></td><td><?= (int)$r['http_status'] ?></td><td><?= h($r['reason']) ?></td></tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>
<?php
page_footer();
