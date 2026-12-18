<?php
/**
 * Loaded by every page: configuration, helpers, database, session.
 */
define('NCMS_ROOT', dirname(__DIR__));

function cfg(string $path, $default = null)
{
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/config.php';
    }
    $value = $config;
    foreach (explode('.', $path) as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            return $default;
        }
        $value = $value[$key];
    }
    return $value;
}

/** Folder for uploads, logs and the install lock. Overridable (used by automated tests). */
function storage_path(string $sub = ''): string
{
    $base = getenv('NCMS_STORAGE') ?: NCMS_ROOT . '/storage';
    return rtrim($base, '/\\') . ($sub !== '' ? '/' . ltrim($sub, '/\\') : '');
}

date_default_timezone_set(cfg('timezone', 'Asia/Manila'));
error_reporting(E_ALL);
ini_set('display_errors', cfg('debug') ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', storage_path('error.log'));

foreach (['helpers', 'db', 'policy', 'notify', 'workflow', 'analytics', 'auth', 'people', 'layout', 'installer'] as $file) {
    require __DIR__ . '/' . $file . '.php';
}

set_exception_handler(function (Throwable $e) {
    error_log('[' . date('c') . '] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    $detail = cfg('debug') ? '<pre>' . htmlspecialchars((string)$e, ENT_QUOTES) . '</pre>' : '';
    echo '<!doctype html><meta charset="utf-8"><title>Error</title><link rel="stylesheet" href="assets/style.css">'
       . '<div class="auth-wrap"><div class="card"><h1>Something went wrong</h1>'
       . '<p>The system could not complete your request. Please try again. If it keeps happening, tell the system administrator.</p>'
       . $detail . '<p><a href="index.php">Back to the system</a></p></div></div>';
    exit;
});

if (PHP_SAPI !== 'cli') {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'");

    // Not installed yet? Send everyone to the installer first.
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (!is_installed() && $script !== 'install.php') {
        header('Location: install.php');
        exit;
    }
    auth_start_session();
}
