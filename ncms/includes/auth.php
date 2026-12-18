<?php
/**
 * Sessions, login, roles.
 */
function auth_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name(cfg('session_name', 'glc_ncms'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function current_user(): ?array
{
    static $cache = [];
    $uid = $_SESSION['uid'] ?? null;
    if (!$uid) {
        return null;
    }
    if (!array_key_exists($uid, $cache)) {
        $cache[$uid] = fetch_one('SELECT id, name, email, role, is_active, must_change_password FROM users WHERE id = ?', [$uid]);
    }
    $u = $cache[$uid];
    if (!$u || !$u['is_active']) {
        unset($_SESSION['uid']);
        return null;
    }
    return $u;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        redirect('login.php');
    }
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($u['must_change_password'] && !in_array($script, ['account.php', 'logout.php'], true)) {
        flash('warn', 'For security, please set your own password before continuing.');
        redirect('account.php');
    }
    return $u;
}

function require_role(string ...$roles): array
{
    $u = require_login();
    if (!in_array($u['role'], $roles, true)) {
        abort(403, 'You do not have permission to open this page.');
    }
    return $u;
}

function is_role(?array $user, string ...$roles): bool
{
    return $user !== null && in_array($user['role'], $roles, true);
}

/** Guidance Counselor / Prefect of Discipline and Administrator run the case workflow. */
function can_manage_cases(?array $user): bool
{
    return is_role($user, 'counselor', 'admin');
}

function student_of_user(int $userId): ?array
{
    return fetch_one('SELECT * FROM students WHERE user_id = ?', [$userId]);
}

function login_throttled(string $email, string $ip): bool
{
    $since = date('Y-m-d H:i:s', time() - 15 * 60);
    $n = (int)fetch_val('SELECT COUNT(*) FROM login_attempts WHERE (email = ? OR ip_address = ?) AND attempted_at >= ?', [$email, $ip, $since]);
    return $n >= 8;
}

/** @return array{0:bool,1:string} */
function attempt_login(string $email, string $password): array
{
    $email = strtolower(trim($email));
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    if ($email === '' || $password === '') {
        return [false, 'Enter your email and password.'];
    }
    if (login_throttled($email, $ip)) {
        return [false, 'Too many failed attempts. Please wait 15 minutes and try again.'];
    }
    $user = fetch_one('SELECT * FROM users WHERE email = ?', [$email]);

    static $dummy = null;   // keep timing similar whether or not the account exists
    $dummy ??= password_hash('not-a-real-password', PASSWORD_DEFAULT);
    $ok = password_verify($password, $user['password_hash'] ?? $dummy);

    if (!$user || !$ok || !$user['is_active']) {
        insert('login_attempts', ['email' => $email, 'ip_address' => $ip, 'attempted_at' => now()]);
        audit($user['id'] ?? null, 'login_failed', null, null, 'email: ' . $email);
        return [false, 'Invalid email or password.'];
    }

    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [$user['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$user['id'];
    update('users', ['last_login_at' => now()], 'id = ?', [$user['id']]);
    q('DELETE FROM login_attempts WHERE email = ?', [$email]);
    audit((int)$user['id'], 'login');
    return [true, ''];
}

function do_logout(): void
{
    $uid = $_SESSION['uid'] ?? null;
    if ($uid) {
        audit((int)$uid, 'logout');
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/** Can this user open this case? Staff: all. Reporter: their own reports. Student: their own record. */
function can_view_case(array $user, array $incident): bool
{
    if (in_array($user['role'], ['counselor', 'admin', 'dean'], true)) {
        return true;
    }
    if ($user['role'] === 'reporter') {
        return (int)$incident['reporter_id'] === (int)$user['id'];
    }
    if ($user['role'] === 'student') {
        $s = student_of_user((int)$user['id']);
        return $s && (int)$s['id'] === (int)$incident['student_id'];
    }
    return false;
}
