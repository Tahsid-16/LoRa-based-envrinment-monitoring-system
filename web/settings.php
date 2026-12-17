<?php
// Administrator settings: general options, alert rules, sender node names.
declare(strict_types=1);
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/alerts.php';

$user = require_login_page('manage');
ensure_default_rules();
$pdo = db();

function num_or_null(mixed $v): ?float
{
    $v = trim((string)$v);
    return is_numeric($v) && is_finite((float)$v) ? (float)$v : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_page();
    $section = $_POST['section'] ?? '';

    if ($section === 'general') {
        $site = trim((string)($_POST['site_name'] ?? ''));
        $off = (string)($_POST['offline_minutes'] ?? '');
        $pdr = num_or_null($_POST['pdr_warning'] ?? '');
        if ($site === '' || mb_strlen($site) > 60) {
            flash('error', 'Site name must be 1–60 characters.');
        } elseif (!ctype_digit($off) || (int)$off < 1 || (int)$off > 1440) {
            flash('error', 'Offline time must be a whole number of minutes between 1 and 1440.');
        } elseif ($pdr === null || $pdr < 0 || $pdr > 100) {
            flash('error', 'Packet delivery warning level must be between 0 and 100 %.');
        } else {
            save_setting('site_name', $site);
            save_setting('offline_minutes', (string)(int)$off);
            save_setting('pdr_warning', (string)$pdr);
            audit('settings_changed', "site_name=$site, offline_minutes=$off, pdr_warning=$pdr", $user);
            flash('success', 'General settings saved.');
        }
    }

    if ($section === 'rules') {
        $errors = [];
        $changes = 0;
        foreach ((array)($_POST['rule'] ?? []) as $id => $r) {
            if (!ctype_digit((string)$id) || !is_array($r)) continue;
            if (!empty($r['delete'])) {
                $pdo->prepare('DELETE FROM alert_rules WHERE id = ?')->execute([(int)$id]);
                $pdo->prepare('UPDATE alerts SET resolved_at = ? WHERE rule_key = ? AND resolved_at IS NULL')->execute([now_str(), "rule:$id"]);
                $changes++;
                continue;
            }
            $th = num_or_null($r['threshold'] ?? '');
            $hy = num_or_null($r['hysteresis'] ?? '');
            $sev = in_array($r['severity'] ?? '', ['warning', 'critical'], true) ? $r['severity'] : null;
            $label = trim((string)($r['label'] ?? ''));
            if ($th === null || $hy === null || $hy < 0 || !$sev || $label === '' || mb_strlen($label) > 80) {
                $errors[] = "Rule #$id was not saved: check the label, limit and hysteresis.";
                continue;
            }
            $pdo->prepare('UPDATE alert_rules SET threshold = ?, hysteresis = ?, severity = ?, enabled = ?, label = ? WHERE id = ?')
                ->execute([$th, $hy, $sev, empty($r['enabled']) ? 0 : 1, $label, (int)$id]);
            if (empty($r['enabled'])) {   // a disabled rule should not keep an alert open
                $pdo->prepare('UPDATE alerts SET resolved_at = ? WHERE rule_key = ? AND resolved_at IS NULL')->execute([now_str(), "rule:$id"]);
            }
            $changes++;
        }
        $new = (array)($_POST['new'] ?? []);
        if (trim((string)($new['label'] ?? '')) !== '') {
            $th = num_or_null($new['threshold'] ?? '');
            $hy = num_or_null($new['hysteresis'] ?? '0');
            if (!isset(ALERT_METRICS[$new['metric'] ?? '']) || !in_array($new['operator'] ?? '', ['>', '<'], true)
                || $th === null || $hy === null || $hy < 0 || !in_array($new['severity'] ?? '', ['warning', 'critical'], true)) {
                $errors[] = 'The new rule was not added: fill in every field.';
            } else {
                $pdo->prepare('INSERT INTO alert_rules (metric, operator, threshold, hysteresis, severity, enabled, label) VALUES (?, ?, ?, ?, ?, 1, ?)')
                    ->execute([$new['metric'], $new['operator'], $th, $hy, $new['severity'], mb_substr(trim($new['label']), 0, 80)]);
                $changes++;
            }
        }
        audit('alert_rules_changed', "$changes rule(s) saved", $user);
        foreach ($errors as $e) flash('error', $e);
        if (!$errors) flash('success', 'Alert rules saved. They apply to the next reading that arrives.');
    }

    if ($section === 'nodes') {
        foreach ((array)($_POST['node'] ?? []) as $nid => $n) {
            if (!preg_match(NODE_ID_PATTERN, (string)$nid) || !is_array($n)) continue;
            $name = mb_substr(trim((string)($n['name'] ?? '')), 0, 60);
            $loc = mb_substr(trim((string)($n['location'] ?? '')), 0, 120);
            $pdo->prepare('DELETE FROM nodes WHERE node_id = ?')->execute([$nid]);
            if ($name !== '' || $loc !== '') {
                $pdo->prepare('INSERT INTO nodes (node_id, name, location, updated_at) VALUES (?, ?, ?, ?)')
                    ->execute([$nid, $name !== '' ? $name : $nid, $loc !== '' ? $loc : null, now_str()]);
            }
        }
        audit('nodes_changed', 'node names updated', $user);
        flash('success', 'Node names saved.');
    }
    redirect('settings.php');
}

$rules = $pdo->query('SELECT * FROM alert_rules ORDER BY metric, operator, threshold')->fetchAll();
$names = node_names();
$nodeIds = array_unique(array_merge(
    $pdo->query('SELECT DISTINCT node_id FROM readings')->fetchAll(PDO::FETCH_COLUMN),
    array_keys($names)
));
sort($nodeIds);

page_header('Settings', 'settings');
?>
<div class="panel">
  <h2>General</h2>
  <form method="post" class="row">
    <?= csrf_field() ?><input type="hidden" name="section" value="general">
    <label>Site name <input name="site_name" value="<?= h(setting('site_name')) ?>" maxlength="60" required></label>
    <label>Node offline after (minutes) <input class="num" name="offline_minutes" value="<?= h(setting('offline_minutes')) ?>" inputmode="numeric" required></label>
    <label>Packet-loss warning below (% delivered) <input class="num" name="pdr_warning" value="<?= h(setting('pdr_warning')) ?>" inputmode="decimal" required></label>
    <button class="btn primary" type="submit">Save</button>
  </form>
  <p class="muted small">A node counts as offline after this many minutes without a packet, or after 3 missed send intervals if that is longer.</p>
</div>

<div class="panel">
  <h2>Alert rules</h2>
  <p class="muted small">Checked on every reading. <b>Hysteresis</b>: how far the value must come back past the limit before the alert clears
    (stops alerts flapping on and off). Temperature uses the BMP280, or the DHT11 if the BMP280 has no value.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="rules">
    <div class="table-wrap"><table>
      <tr><th>On</th><th>Name</th><th>Condition</th><th>Limit</th><th>Hysteresis</th><th>Severity</th><th>Delete</th></tr>
      <?php foreach ($rules as $r): $m = ALERT_METRICS[$r['metric']] ?? [$r['metric'], '', 1]; ?>
      <tr class="<?= (int)$r['enabled'] ? '' : 'inactive' ?>">
        <td><input type="checkbox" name="rule[<?= (int)$r['id'] ?>][enabled]" value="1" <?= (int)$r['enabled'] ? 'checked' : '' ?> aria-label="Enabled"></td>
        <td><input name="rule[<?= (int)$r['id'] ?>][label]" value="<?= h($r['label']) ?>" maxlength="80" required></td>
        <td class="nowrap"><?= h($m[0]) ?> <?= h($r['operator']) ?></td>
        <td class="nowrap"><input class="num" name="rule[<?= (int)$r['id'] ?>][threshold]" value="<?= h((float)$r['threshold']) ?>" inputmode="decimal" required> <?= h($m[1]) ?></td>
        <td><input class="num" name="rule[<?= (int)$r['id'] ?>][hysteresis]" value="<?= h((float)$r['hysteresis']) ?>" inputmode="decimal" required></td>
        <td><select name="rule[<?= (int)$r['id'] ?>][severity]">
          <option value="warning" <?= $r['severity'] === 'warning' ? 'selected' : '' ?>>Warning</option>
          <option value="critical" <?= $r['severity'] === 'critical' ? 'selected' : '' ?>>Critical</option>
        </select></td>
        <td><input type="checkbox" name="rule[<?= (int)$r['id'] ?>][delete]" value="1" aria-label="Delete rule"></td>
      </tr>
      <?php endforeach; ?>
      <tr>
        <td class="muted">new</td>
        <td><input name="new[label]" placeholder="e.g. Heat stress" maxlength="80"></td>
        <td class="nowrap"><select name="new[metric]">
          <?php foreach (ALERT_METRICS as $k => $m): ?><option value="<?= h($k) ?>"><?= h($m[0]) ?> (<?= h($m[1]) ?>)</option><?php endforeach; ?>
        </select>
        <select name="new[operator]"><option value="&gt;">&gt; above</option><option value="&lt;">&lt; below</option></select></td>
        <td><input class="num" name="new[threshold]" inputmode="decimal"></td>
        <td><input class="num" name="new[hysteresis]" value="0" inputmode="decimal"></td>
        <td><select name="new[severity]"><option value="warning">Warning</option><option value="critical">Critical</option></select></td>
        <td></td>
      </tr>
    </table></div>
    <p><button class="btn primary" type="submit">Save rules</button></p>
  </form>
  <p class="muted small">Built-in checks that always run: <b>node offline</b> (critical), <b>sensor not responding</b> (warning),
    <b>packet loss</b> below the level set above (warning).</p>
</div>

<div class="panel">
  <h2>Sender nodes</h2>
  <?php if (!$nodeIds): ?>
    <p class="muted">No node has sent data yet. Nodes appear here after their first packet.</p>
  <?php else: ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="nodes">
    <div class="table-wrap"><table>
      <tr><th>Node ID</th><th>Display name</th><th>Location</th></tr>
      <?php foreach ($nodeIds as $nid): ?>
      <tr>
        <td><b><?= h($nid) ?></b></td>
        <td><input name="node[<?= h($nid) ?>][name]" value="<?= h($names[$nid]['name'] ?? '') ?>" maxlength="60" placeholder="<?= h($nid) ?>"></td>
        <td><input name="node[<?= h($nid) ?>][location]" value="<?= h($names[$nid]['location'] ?? '') ?>" maxlength="120" placeholder="e.g. Roof of CSE building"></td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <p><button class="btn primary" type="submit">Save names</button></p>
  </form>
  <?php endif; ?>
</div>
<?php
page_footer();
