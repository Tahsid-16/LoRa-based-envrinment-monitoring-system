<?php
// Every user: see own account details and change password.
declare(strict_types=1);
require __DIR__ . '/lib/layout.php';

$user = require_login_page();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_page();
    $current = (string)($_POST['current'] ?? '');
    $new = (string)($_POST['new'] ?? '');
    $st = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $st->execute([$user['id']]);
    $hash = (string)$st->fetchColumn();

    if (!password_verify($current, $hash)) {
        audit('password_change_failed', 'wrong current password', $user);
        flash('error', 'Your current password is not correct.');
    } elseif ($new !== (string)($_POST['new2'] ?? '')) {
        flash('error', 'The two new passwords do not match.');
    } elseif ($new === $current) {
        flash('error', 'The new password must be different from the current one.');
    } elseif ($err = password_problem($new, $user['username'])) {
        flash('error', $err);
    } else {
        db()->prepare('UPDATE users SET password_hash = ?, must_change_pw = 0 WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
        session_regenerate_id(true);
        audit('password_changed', '', $user);
        flash('success', 'Password changed.');
        redirect($user['must_change_pw'] ? 'index.php' : 'account.php');
    }
    redirect('account.php');
}

$st = db()->prepare("SELECT action, details, ip, created_at FROM audit_log WHERE user_id = ? AND action IN ('login', 'login_failed', 'account_locked', 'password_changed') ORDER BY id DESC LIMIT 10");
$st->execute([$user['id']]);
$recent = $st->fetchAll();

page_header('My account', 'account');
?>
<div class="panel">
  <h2>My account</h2>
  <p><b><?= h($user['username']) ?></b> · <span class="pill role-<?= h($user['role']) ?>"><?= h(ROLES[$user['role']] ?? $user['role']) ?></span></p>
  <p class="muted small">
    <?= match ($user['role']) {
        'admin' => 'You can change settings and alert rules, manage users and see the activity log.',
        'operator' => 'You can view all data and acknowledge alerts.',
        default => 'You can view all data and alerts (read only).',
    } ?>
  </p>
</div>

<div class="panel">
  <h2>Change password</h2>
  <?php if ($user['must_change_pw']): ?>
    <div class="flash warning">You are using a temporary password. Choose your own password to continue.</div>
  <?php endif; ?>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <label>Current password <input type="password" name="current" autocomplete="current-password" required></label>
    <label>New password <small class="muted">(at least <?= PASSWORD_MIN_LENGTH ?> characters)</small>
      <input type="password" name="new" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required></label>
    <label>Repeat new password <input type="password" name="new2" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required></label>
    <div><button class="btn primary" type="submit">Change password</button></div>
  </form>
</div>

<div class="panel">
  <h2>Recent sign-in activity</h2>
  <p class="muted small">If you see a login you don't recognise, change your password and tell an administrator.</p>
  <div class="table-wrap"><table>
    <tr><th>When</th><th>Event</th><th>From</th></tr>
    <?php foreach ($recent as $r): ?>
      <tr><td class="nowrap"><?= h($r['created_at']) ?></td><td><?= h(str_replace('_', ' ', $r['action'])) ?><?= $r['details'] ? ' – ' . h($r['details']) : '' ?></td><td><?= h($r['ip']) ?></td></tr>
    <?php endforeach; ?>
  </table></div>
</div>
<?php
page_footer();
