<?php
// Administrator: manage dashboard accounts.
declare(strict_types=1);
require __DIR__ . '/lib/layout.php';

$me = require_login_page('manage');
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_page();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $username = trim((string)($_POST['username'] ?? ''));
        $role = (string)($_POST['role'] ?? 'viewer');
        $temp = random_password();
        $err = create_user($username, $temp, $role, true);
        if ($err) {
            flash('error', $err);
        } else {
            audit('user_created', "$username as $role", $me);
            flash('success', "Account '$username' created. Temporary password: $temp — give it to the user; they must change it at first login. It will not be shown again.");
        }
        redirect('users.php');
    }

    $id = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    $target = $st->fetch();
    if (!$target) {
        flash('error', 'User not found.');
        redirect('users.php');
    }
    $name = $target['username'];
    $self = (int)$target['id'] === $me['id'];
    $isLastAdmin = $target['role'] === 'admin' && (int)$target['is_active'] && active_admin_count() <= 1;

    switch ($action) {
        case 'role':
            $role = (string)($_POST['role'] ?? '');
            if (!isset(ROLES[$role])) { flash('error', 'Unknown role.'); break; }
            if ($self) { flash('error', 'You cannot change your own role.'); break; }
            if ($isLastAdmin && $role !== 'admin') { flash('error', 'There must always be at least one active administrator.'); break; }
            $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
            audit('user_role', "$name -> $role", $me);
            flash('success', "$name is now " . ROLES[$role] . '.');
            break;
        case 'reset':
            $temp = random_password();
            $pdo->prepare('UPDATE users SET password_hash = ?, must_change_pw = 1, failed_logins = 0, locked_until = NULL WHERE id = ?')
                ->execute([password_hash($temp, PASSWORD_DEFAULT), $id]);
            audit('user_password_reset', $name, $me);
            flash('success', "New temporary password for $name: $temp — they must change it at next login. It will not be shown again.");
            break;
        case 'unlock':
            $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([$id]);
            audit('user_unlocked', $name, $me);
            flash('success', "$name unlocked.");
            break;
        case 'toggle':
            if ($self) { flash('error', 'You cannot disable your own account.'); break; }
            if ($isLastAdmin) { flash('error', 'There must always be at least one active administrator.'); break; }
            $newState = (int)$target['is_active'] ? 0 : 1;
            $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$newState, $id]);
            audit($newState ? 'user_enabled' : 'user_disabled', $name, $me);
            flash('success', "$name " . ($newState ? 'enabled' : 'disabled — they are logged out at their next request') . '.');
            break;
        case 'delete':
            if ($self) { flash('error', 'You cannot delete your own account.'); break; }
            if ($isLastAdmin) { flash('error', 'There must always be at least one active administrator.'); break; }
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
            audit('user_deleted', $name, $me);
            flash('success', "$name deleted.");
            break;
        default:
            flash('error', 'Unknown action.');
    }
    redirect('users.php');
}

$users = $pdo->query('SELECT id, username, role, is_active, must_change_pw, locked_until, last_login_at, created_at FROM users ORDER BY username')->fetchAll();
$now = now_str();

page_header('Users', 'users');
?>
<div class="panel">
  <h2>Add a user</h2>
  <form method="post" class="row">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <label>Username <input name="username" pattern="[A-Za-z0-9_.\-]{3,32}" required></label>
    <label>Role <select name="role">
      <option value="viewer">Viewer – read only</option>
      <option value="operator">Operator – can acknowledge alerts</option>
      <option value="admin">Administrator – full access</option>
    </select></label>
    <button class="btn primary" type="submit">Create account</button>
  </form>
  <p class="muted small">A random temporary password is generated and shown once. The user must change it when they first log in.</p>
</div>

<div class="panel">
  <h2>Accounts (<?= count($users) ?>)</h2>
  <div class="table-wrap"><table>
    <tr><th>User</th><th>Role</th><th>Status</th><th>Last login</th><th>Created</th><th>Actions</th></tr>
    <?php foreach ($users as $u): $self = (int)$u['id'] === $me['id']; $locked = $u['locked_until'] && $u['locked_until'] > $now; ?>
    <tr class="<?= (int)$u['is_active'] ? '' : 'inactive' ?>">
      <td><b><?= h($u['username']) ?></b><?= $self ? ' <span class="muted">(you)</span>' : '' ?></td>
      <td>
        <?php if ($self): ?>
          <span class="pill role-<?= h($u['role']) ?>"><?= h(ROLES[$u['role']] ?? $u['role']) ?></span>
        <?php else: ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <select name="role" aria-label="Role of <?= h($u['username']) ?>">
              <?php foreach (ROLES as $k => $label): ?><option value="<?= h($k) ?>" <?= $k === $u['role'] ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
            </select>
            <button class="btn small" type="submit">Set</button></form>
        <?php endif; ?>
      </td>
      <td>
        <?php if (!(int)$u['is_active']): ?><span class="pill off">disabled</span>
        <?php elseif ($locked): ?><span class="pill critical">locked</span>
        <?php else: ?><span class="pill ok">active</span><?php endif; ?>
        <?php if ((int)$u['must_change_pw']): ?><span class="pill warning">temp password</span><?php endif; ?>
      </td>
      <td class="nowrap"><?= h($u['last_login_at'] ?? 'never') ?></td>
      <td class="nowrap"><?= h(substr((string)$u['created_at'], 0, 10)) ?></td>
      <td class="nowrap">
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
          <button class="btn small" type="submit">Reset password</button></form>
        <?php if ($locked): ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
          <button class="btn small" type="submit">Unlock</button></form>
        <?php endif; ?>
        <?php if (!$self): ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
          <button class="btn small" type="submit"><?= (int)$u['is_active'] ? 'Disable' : 'Enable' ?></button></form>
        <form method="post" class="inline" data-confirm="Delete <?= h($u['username']) ?> permanently?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
          <button class="btn small danger" type="submit">Delete</button></form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table></div>
</div>
<?php
page_footer();
