<?php
// Shared page frame: security headers, <head>, navigation bar, flash messages, footer.
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

function send_page_headers(): void
{
    header("Content-Security-Policy: default-src 'self'; script-src 'self' https://cdn.jsdelivr.net; style-src 'self'; "
         . "img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
}

function theme(): string
{
    return ($_COOKIE['theme'] ?? '') === 'light' ? 'light' : 'dark';
}

/**
 * @param string $active  nav item to highlight: dashboard, alerts, settings, users, audit, account
 * @param bool   $bare    true for login/setup pages (no navigation bar)
 */
function page_header(string $title, string $active, bool $bare = false): void
{
    send_page_headers();
    $user = $bare ? null : current_user();
    $site = setting('site_name');
    ?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= h(theme()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title><?= h($title) ?> · <?= h($site) ?></title>
<link rel="stylesheet" href="assets/app.css">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Ctext y='.9em' font-size='90'%3E%F0%9F%93%A1%3C/text%3E%3C/svg%3E">
<script src="assets/app.js" defer></script>
</head>
<body class="<?= $bare ? 'bare' : '' ?>">
<?php if ($user): ?>
<nav class="topnav">
  <a class="brand" href="index.php">📡 <?= h($site) ?></a>
  <div class="nav-links">
    <a href="index.php" class="<?= $active === 'dashboard' ? 'active' : '' ?>">Dashboard</a>
    <a href="alerts.php" class="<?= $active === 'alerts' ? 'active' : '' ?>">Alerts <span id="alertBadge" class="nav-badge hidden">0</span></a>
    <?php if (can($user, 'manage')): ?>
      <a href="settings.php" class="<?= $active === 'settings' ? 'active' : '' ?>">Settings</a>
      <a href="users.php" class="<?= $active === 'users' ? 'active' : '' ?>">Users</a>
      <a href="audit.php" class="<?= $active === 'audit' ? 'active' : '' ?>">Activity</a>
    <?php endif; ?>
  </div>
  <div class="nav-user">
    <button type="button" id="soundBtn" class="icon-btn" title="Alert sound on/off">🔕</button>
    <button type="button" id="themeBtn" class="icon-btn" title="Light / dark theme">🌓</button>
    <a href="account.php" class="<?= $active === 'account' ? 'active' : '' ?>" title="My account">👤 <?= h($user['username']) ?> <small>(<?= h(ROLES[$user['role']] ?? $user['role']) ?>)</small></a>
    <form method="post" action="logout.php" class="inline">
      <?= csrf_field() ?>
      <button type="submit" class="btn small">Log out</button>
    </form>
  </div>
</nav>
<div id="toasts" class="toasts" aria-live="polite"></div>
<?php endif; ?>
<main class="container">
<?php foreach (take_flashes() as [$type, $msg]): ?>
  <div class="flash <?= h($type) ?>"><?= h($msg) ?></div>
<?php endforeach;
}

function page_footer(array $scripts = []): void
{
    ?>
</main>
<footer class="footer">
  LoRa 433 MHz · ESP32 · PHP + MySQL · Chart.js<br>
  Team Byte Us — Tahsid • Akib • Armaan • Aryan • Enamul
</footer>
<?php foreach ($scripts as $src): ?>
<script src="<?= h($src) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
<?php
}
