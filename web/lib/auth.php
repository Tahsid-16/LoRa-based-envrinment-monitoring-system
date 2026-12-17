<?php
/*
 * Accounts, sessions, roles, CSRF protection, login throttling and the audit trail.
 *
 * Roles:  admin    – everything: settings, alert rules, users, activity log
 *         operator – view everything and acknowledge alerts
 *         viewer   – read only
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

const ROLES = ['admin' => 'Administrator', 'operator' => 'Operator', 'viewer' => 'Viewer'];
const PERMISSIONS = [
    'view'       => ['admin', 'operator', 'viewer'],
    'ack_alerts' => ['admin', 'operator'],
    'manage'     => ['admin'],
];

const SESSION_IDLE_SECONDS = 1800;    // log out after 30 min without any request
const SESSION_MAX_SECONDS  = 43200;   // and always after 12 h
const LOCKOUT_FAILS        = 5;       // wrong passwords in a row before the account is locked
const LOCKOUT_SECONDS      = 900;     // lock for 15 min
const IP_FAIL_LIMIT        = 20;      // failed logins per IP address ...
const IP_FAIL_WINDOW       = 900;     // ... per 15 min
const USERNAME_PATTERN     = '/^[A-Za-z0-9_.-]{3,32}$/';
const PASSWORD_MIN_LENGTH  = 8;

// ---------------------------------------------------------------- session

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('LORASESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,      // JavaScript cannot read the session cookie
        'samesite' => 'Lax',     // other sites cannot make logged-in POST requests
    ]);
    session_start();
}

/** The logged-in user (fresh from the database), or null. */
function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    start_session();
    $user = null;
    if (empty($_SESSION['uid'])) {
        return null;
    }
    $t = time();
    if ($t - ($_SESSION['last_activity'] ?? 0) > SESSION_IDLE_SECONDS || $t - ($_SESSION['login_time'] ?? 0) > SESSION_MAX_SECONDS) {
        end_session();
        start_session();
        flash('info', 'Your session expired. Please log in again.');
        return null;
    }
    $st = db()->prepare('SELECT id, username, role, is_active, must_change_pw, last_login_at FROM users WHERE id = ?');
    $st->execute([(int)$_SESSION['uid']]);
    $row = $st->fetch();
    // The session must belong to this installation and this exact account (PHP keeps all sessions of a
    // computer in one folder, so another site on the same server could otherwise hand us its session).
    if (!$row || !(int)$row['is_active'] || ($_SESSION['app'] ?? '') !== app_instance_id() || ($_SESSION['uname'] ?? '') !== $row['username']) {
        end_session();
        return null;
    }
    $_SESSION['last_activity'] = $t;
    $row['id'] = (int)$row['id'];
    $row['must_change_pw'] = (bool)(int)$row['must_change_pw'];
    $user = $row;
    return $user;
}

/** Identifies this installation (its database), so sessions from another site on the same server are ignored. */
function app_instance_id(): string
{
    return hash('sha256', 'lora-monitor|' . (string)(app_config()['db_dsn'] ?? ''));
}

function can(?array $user, string $perm): bool
{
    return $user !== null && in_array($user['role'], PERMISSIONS[$perm] ?? [], true);
}

function end_session(): void
{
    start_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'],
                                       'httponly' => true, 'samesite' => 'Lax']);
    }
    session_destroy();
}

/** For HTML pages: redirect to the login page if not logged in. */
function require_login_page(string $perm = 'view'): array
{
    $user = current_user();
    if ($user === null) {
        if (users_exist() === false) {
            redirect('setup.php');
        }
        $next = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
        $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
        redirect('login.php?next=' . rawurlencode($next . ($qs !== '' ? "?$qs" : '')));
    }
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($user['must_change_pw'] && !in_array($page, ['account.php', 'logout.php'], true)) {
        flash('warning', 'Please choose a new password before continuing.');
        redirect('account.php');
    }
    if (!can($user, $perm)) {
        forbidden_page();
    }
    return $user;
}

/** For JSON endpoints used by the dashboard. */
function require_login_api(string $perm = 'view'): array
{
    $user = current_user();
    if ($user === null) {
        json_out(401, ['status' => 'error', 'error' => 'Not logged in']);
    }
    if ($user['must_change_pw']) {
        json_out(403, ['status' => 'error', 'error' => 'Password change required']);
    }
    if (!can($user, $perm)) {
        json_out(403, ['status' => 'error', 'error' => 'Not allowed for your role']);
    }
    return $user;
}

function users_exist(): bool
{
    return (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

/** Only allow redirects to our own pages, e.g. "alerts.php?status=all". */
function safe_next(?string $next): string
{
    $next = (string)$next;
    return preg_match('/^[a-z_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$/', $next) ? $next : 'index.php';
}

// ---------------------------------------------------------------- CSRF

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_ok(): bool
{
    start_session();
    $given = (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return $given !== '' && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $given);
}

/** Use at the top of every POST handler on HTML pages. */
function require_csrf_page(): void
{
    if (!csrf_ok()) {
        http_response_code(400);
        flash('error', 'The form expired. Please try again.');
        redirect(basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php')));
    }
}

// ---------------------------------------------------------------- flash messages

function flash(string $type, string $message): void
{
    start_session();
    $_SESSION['flash'][] = [$type, $message];
}

function take_flashes(): array
{
    start_session();
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

// ---------------------------------------------------------------- audit trail

function audit(string $action, string $details = '', ?array $user = null): void
{
    $user ??= current_user();
    try {
        db()->prepare('INSERT INTO audit_log (user_id, username, action, details, ip, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$user['id'] ?? null, $user['username'] ?? null, $action, mb_substr($details, 0, 500), client_ip(), now_str()]);
    } catch (Throwable $e) {
        error_log('LoRa monitor: audit write failed: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------- passwords and accounts

function password_problem(string $password, string $username = ''): ?string
{
    if (strlen($password) < PASSWORD_MIN_LENGTH) return 'Password must be at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    if (strlen($password) > 200) return 'Password is too long.';
    if ($username !== '' && strcasecmp($password, $username) === 0) return 'Password must not be the same as the username.';
    if (in_array(strtolower($password), ['password', 'password1', '12345678', '123456789', 'qwertyui', 'admin123', 'lora1234'], true)) {
        return 'That password is too common.';
    }
    return null;
}

/** Creates a user. Returns null on success or an error message. */
function create_user(string $username, string $password, string $role, bool $mustChange): ?string
{
    if (!preg_match(USERNAME_PATTERN, $username)) return 'Username: 3–32 letters, digits, dot, dash or underscore.';
    if (!isset(ROLES[$role])) return 'Unknown role.';
    if ($err = password_problem($password, $username)) return $err;
    $st = db()->prepare('SELECT 1 FROM users WHERE LOWER(username) = LOWER(?)');
    $st->execute([$username]);
    if ($st->fetchColumn()) return 'That username is already taken.';
    db()->prepare('INSERT INTO users (username, password_hash, role, is_active, must_change_pw, failed_logins, created_at)
                   VALUES (?, ?, ?, 1, ?, 0, ?)')
        ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role, $mustChange ? 1 : 0, now_str()]);
    return null;
}

function random_password(): string
{
    // 12 characters without look-alikes (0/O, 1/l/I)
    $chars = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < 12; $i++) $out .= $chars[random_int(0, strlen($chars) - 1)];
    return $out;
}

function active_admin_count(): int
{
    return (int)db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
}

// ---------------------------------------------------------------- login / logout

/** Returns null on success, otherwise the message to show. */
function attempt_login(string $username, string $password): ?string
{
    $pdo = db();
    $ip = client_ip();
    $generic = 'Wrong username or password.';

    $st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND success = 0 AND attempted_at >= ?');
    $st->execute([$ip, now_str(-IP_FAIL_WINDOW)]);
    if ((int)$st->fetchColumn() >= IP_FAIL_LIMIT) {
        audit('login_blocked_ip', "username=$username", ['id' => null, 'username' => null]);
        return 'Too many failed logins from this computer. Wait 15 minutes and try again.';
    }

    $st = $pdo->prepare('SELECT * FROM users WHERE LOWER(username) = LOWER(?)');
    $st->execute([$username]);
    $u = $st->fetch() ?: null;

    $record = function (bool $ok) use ($pdo, $ip, $username) {
        $pdo->prepare('INSERT INTO login_attempts (ip, username, success, attempted_at) VALUES (?, ?, ?, ?)')
            ->execute([$ip, mb_substr($username, 0, 64), $ok ? 1 : 0, now_str()]);
    };

    if ($u === null) {
        password_hash($password, PASSWORD_DEFAULT);   // spend the same time as a real check, so timing doesn't reveal valid usernames
        $record(false);
        audit('login_failed', "unknown user '$username'", ['id' => null, 'username' => null]);
        return $generic;
    }
    if ($u['locked_until'] !== null && $u['locked_until'] > now_str()) {
        $record(false);
        audit('login_locked', 'attempt while locked', ['id' => (int)$u['id'], 'username' => $u['username']]);
        return 'This account is locked for 15 minutes after repeated wrong passwords. Try again later or ask an administrator to unlock it.';
    }
    if (!password_verify($password, $u['password_hash']) || !(int)$u['is_active']) {
        $record(false);
        $fails = (int)$u['failed_logins'] + 1;
        if ($fails >= LOCKOUT_FAILS) {
            $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = ? WHERE id = ?')->execute([now_str(LOCKOUT_SECONDS), $u['id']]);
            audit('account_locked', "after $fails failed logins", ['id' => (int)$u['id'], 'username' => $u['username']]);
        } else {
            $pdo->prepare('UPDATE users SET failed_logins = ? WHERE id = ?')->execute([$fails, $u['id']]);
            audit('login_failed', (int)$u['is_active'] ? 'wrong password' : 'account disabled', ['id' => (int)$u['id'], 'username' => $u['username']]);
        }
        return (int)$u['is_active'] ? $generic : 'This account is disabled.';
    }

    $record(true);
    $hash = $u['password_hash'];
    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
    }
    $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = ?, password_hash = ? WHERE id = ?')
        ->execute([now_str(), $hash, $u['id']]);

    start_session();
    session_regenerate_id(true);           // new session id after login (prevents session fixation)
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['uname'] = $u['username'];
    $_SESSION['app'] = app_instance_id();
    $_SESSION['login_time'] = $_SESSION['last_activity'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['prev_login'] = $u['last_login_at'];
    audit('login', '', ['id' => (int)$u['id'], 'username' => $u['username']]);
    return null;
}

function logout(): void
{
    $user = current_user();
    if ($user) {
        audit('logout', '', $user);
    }
    end_session();
}

function forbidden_page(): never
{
    http_response_code(403);
    require_once __DIR__ . '/layout.php';
    page_header('Not allowed', '');
    echo '<div class="panel"><h2>Not allowed</h2><p>Your role does not have access to this page.</p>'
       . '<p><a class="btn" href="index.php">Back to the dashboard</a></p></div>';
    page_footer();
    exit;
}
