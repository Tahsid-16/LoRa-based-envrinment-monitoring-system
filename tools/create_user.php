<?php
/*
 * Command-line account tool — create a user, or reset a password if every admin is locked out.
 *
 *   php tools/create_user.php <role> <username> [--config=PATH]       create (role: admin|operator|viewer)
 *   php tools/create_user.php --reset <username> [--config=PATH]      new temporary password + unlock
 *
 * A random temporary password is printed; the user must change it at first login.
 * Pass --password=... to set a specific password instead (no forced change; used by the automated tests).
 * --config defaults to web/config.php; on XAMPP use --config=C:\xampp\htdocs\lora-monitor\config.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$args = array_slice($argv, 1);
$opts = [];
$pos = [];
foreach ($args as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) $opts[$m[1]] = $m[2] ?? true;
    else $pos[] = $a;
}
if (isset($opts['config'])) putenv('LORA_CONFIG=' . $opts['config']);

require __DIR__ . '/../web/lib/auth.php';
require __DIR__ . '/../web/lib/alerts.php';

$cli = ['id' => null, 'username' => 'cli'];

if (isset($opts['reset'])) {
    $username = $pos[0] ?? '';
    $st = db()->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?)');
    $st->execute([$username]);
    $id = $st->fetchColumn();
    if (!$id) { fwrite(STDERR, "No user '$username'.\n"); exit(1); }
    $temp = random_password();
    db()->prepare('UPDATE users SET password_hash = ?, must_change_pw = 1, failed_logins = 0, locked_until = NULL, is_active = 1 WHERE id = ?')
        ->execute([password_hash($temp, PASSWORD_DEFAULT), $id]);
    audit('user_password_reset', "$username (command line)", $cli);
    echo "Password for '$username' reset and account unlocked.\nTemporary password: $temp\n(Must be changed at next login.)\n";
    exit(0);
}

[$role, $username] = [$pos[0] ?? '', $pos[1] ?? ''];
if (!isset(ROLES[$role]) || $username === '') {
    fwrite(STDERR, "Usage: php tools/create_user.php <admin|operator|viewer> <username> [--config=PATH]\n"
                 . "       php tools/create_user.php --reset <username> [--config=PATH]\n");
    exit(2);
}
$given = is_string($opts['password'] ?? null) ? $opts['password'] : null;
$password = $given ?? random_password();
$err = create_user($username, $password, $role, $given === null);
if ($err) { fwrite(STDERR, "Error: $err\n"); exit(1); }
ensure_default_rules();
audit('user_created', "$username as $role (command line)", $cli);
echo "Created $role '$username'.\n";
if ($given === null) echo "Temporary password: $password\n(Must be changed at first login.)\n";
