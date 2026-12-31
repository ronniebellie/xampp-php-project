<?php
/**
 * Site-wide PHP session bootstrap for ronbelisle.com.
 * "Stay logged in" uses a signed remember cookie. PHP sessions stay short-lived.
 */
if (defined('RB_SESSION_BOOTSTRAP_LOADED')) {
    return;
}
define('RB_SESSION_BOOTSTRAP_LOADED', 1);

const RB_SESSION_REMEMBER_LIFETIME = 60 * 60 * 24 * 30; // 30 days

function rb_session_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
}

function rb_session_cookie_options(int $expires): array
{
    return [
        'expires' => $expires,
        'path' => '/',
        'domain' => '',
        'secure' => rb_session_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function rb_session_remember_active(): bool
{
    $raw = $_COOKIE['rb_remember'] ?? '';
    return is_string($raw) && str_starts_with($raw, 'v1.');
}

function rb_session_start(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    // Keep the existing PHP session name for compatibility, but apply the
    // same cookie-only, host-only policy to every consumer session.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => rb_session_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

function rb_session_set_remember(bool $remember): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    if ($remember) {
        $_SESSION['remember_me'] = true;
        return;
    }

    unset($_SESSION['remember_me']);
    rb_session_clear_remember_marker();
    rb_session_refresh_standard_session_cookie();
}

function rb_session_regenerate_for_auth(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

function rb_session_clear_remember_marker(): void
{
    $expired = rb_session_cookie_options(time() - 3600);
    setcookie('rb_remember', '', $expired);
}

function rb_session_refresh_standard_session_cookie(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    setcookie(session_name(), session_id(), rb_session_cookie_options(0));
}

function rb_session_clear_remember_cookies(): void
{
    rb_session_clear_remember_marker();
    if (session_status() === PHP_SESSION_ACTIVE) {
        setcookie(session_name(), '', rb_session_cookie_options(time() - 3600));
    }
}

function rb_session_destroy(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION = [];
    rb_session_clear_remember_cookies();
    session_destroy();
}
