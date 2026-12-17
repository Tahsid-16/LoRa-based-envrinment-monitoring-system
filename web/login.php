<?php
declare(strict_types=1);
require __DIR__ . '/lib/layout.php';

if (!users_exist()) {
    redirect('setup.php');
}
if (current_user()) {
    redirect(safe_next($_GET['next'] ?? null));
}

$error = null;
$username = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if (!csrf_ok()) {
        $error = 'The login form expired. Please try again.';
    } elseif ($username === '' || $password === '') {
        $error = 'Enter your username and password.';
    } else {
        $error = attempt_login($username, $password);
        if ($error === null) {
            redirect(safe_next($_POST['next'] ?? null));
        }
    }
}

page_header('Log in', '', true);
?>
<div class="auth-box">
  <h1>📡 <?= h(setting('site_name')) ?></h1>
  <p class="muted">Sign in to view live sensor data and alerts.</p>
  <?php if ($error): ?><div class="flash error"><?= h($error) ?></div><?php endif; ?>
  <form method="post" action="login.php" class="stack">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= h(safe_next($_POST['next'] ?? $_GET['next'] ?? null)) ?>">
    <label>Username <input name="username" value="<?= h($username) ?>" autocomplete="username" required autofocus></label>
    <label>Password <input type="password" name="password" autocomplete="current-password" required></label>
    <button type="submit" class="btn primary">Log in</button>
  </form>
  <p class="muted small">Forgot your password? Ask an administrator to reset it.</p>
</div>
<?php
page_footer();
