<?php
// Operator session: PIN verified server-side, then an httpOnly SameSite=Strict session cookie.
declare(strict_types=1);

function start_operator_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('vps_operator');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function operator_login(): void
{
    start_operator_session();
    session_regenerate_id(true);
    $_SESSION['operator'] = true;
    $_SESSION['expires'] = time() + (int) config('session_hours') * 3600;
}

function operator_logout(): void
{
    start_operator_session();
    $_SESSION = [];
    setcookie(session_name(), '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
    session_destroy();
}

function require_operator(): void
{
    start_operator_session();
    if (empty($_SESSION['operator']) || ($_SESSION['expires'] ?? 0) < time()) {
        fail(401, 'UNAUTHORIZED', 'Please sign in.');
    }
}
