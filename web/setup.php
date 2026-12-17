<?php
/*
 * First-run setup: creates the first administrator account.
 * Only works while there are no users at all; afterwards it redirects to the login page.
 */
declare(strict_types=1);
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/alerts.php';

if (users_exist()) {
    redirect('login.php');
}

$error = null;
$username = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if (!csrf_ok()) {
        $error = 'The form expired. Please try again.';
    } elseif ($password !== (string)($_POST['password2'] ?? '')) {
        $error = 'The two passwords do not match.';
    } elseif (users_exist()) {
        redirect('login.php');
    } else {
        $error = create_user($username, $password, 'admin', false);
        if ($error === null) {
            ensure_default_rules();
            audit('setup', "first administrator '$username' created", ['id' => null, 'username' => $username]);
            attempt_login($username, $password);
            flash('success', 'Welcome! Your administrator account is ready. Default alert rules have been added — review them under Settings.');
            redirect('index.php');
        }
    }
}

page_header('First-time setup', '', true);
?>
<div class="auth-box">
  <h1>Welcome 👋</h1>
  <p class="muted">No accounts exist yet. Create the first <b>administrator</b> account. This page disappears once it is done.</p>
  <?php if ($error): ?><div class="flash error"><?= h($error) ?></div><?php endif; ?>
  <form method="post" action="setup.php" class="stack">
    <?= csrf_field() ?>
    <label>Username <input name="username" value="<?= h($username) ?>" pattern="[A-Za-z0-9_.\-]{3,32}" autocomplete="username" required autofocus></label>
    <label>Password <small class="muted">(at least <?= PASSWORD_MIN_LENGTH ?> characters)</small>
      <input type="password" name="password" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required></label>
    <label>Repeat password <input type="password" name="password2" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required></label>
    <button type="submit" class="btn primary">Create administrator</button>
  </form>
</div>
<?php
page_footer();
