<?php
/**
 * Remembered consumer login without extending the PHP session lifetime.
 *
 * A signed, versioned cookie re-establishes a fresh short PHP session after
 * the server garbage-collects idle session files. The cookie is bound to the
 * user id, auth_session_version, and an absolute expiry. Logout, password
 * change, and password reset bump the version and invalidate outstanding
 * cookies. No new database table is required.
 */
declare(strict_types=1);

require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/password_reset.php';
require_once __DIR__ . '/session_version.php';

const RB_REMEMBER_COOKIE = 'rb_remember';

function rb_remember_secret(): string
{
    $cfg = rb_config();
    $auth = is_array($cfg['auth'] ?? null) ? $cfg['auth'] : [];
    $dedicated = $auth['remember_secret'] ?? rb_env('RB_REMEMBER_SECRET');
    if (is_string($dedicated) && $dedicated !== '' && $dedicated !== 'replace-with-random-secret-32chars') {
        return $dedicated;
    }
    return rb_password_reset_secret();
}

function rb_remember_hmac(int $userId, int $version, int $expires, string $secret): string
{
    return hash_hmac('sha256', 'v1|' . $userId . '|' . $version . '|' . $expires, $secret);
}

function rb_remember_cookie_value(int $userId, int $version, int $expires, string $secret): string
{
    return 'v1.' . $userId . '.' . $expires . '.' . rb_remember_hmac($userId, $version, $expires, $secret);
}

/**
 * @return array{user_id:int,expires:int,hmac:string}|null
 */
function rb_remember_parse_cookie(?string $raw): ?array
{
    if (!is_string($raw) || $raw === '' || $raw === '1') {
        return null;
    }
    $parts = explode('.', $raw);
    if (count($parts) !== 4 || $parts[0] !== 'v1' || !ctype_digit($parts[1]) || !ctype_digit($parts[2])
        || !preg_match('/^[a-f0-9]{64}$/D', $parts[3])) {
        return null;
    }
    $userId = (int) $parts[1];
    $expires = (int) $parts[2];
    if ($userId < 1 || $expires < 1) {
        return null;
    }
    return ['user_id' => $userId, 'expires' => $expires, 'hmac' => $parts[3]];
}

function rb_remember_clear_cookie(): void
{
    setcookie(RB_REMEMBER_COOKIE, '', rb_session_cookie_options(time() - 3600));
    unset($_COOKIE[RB_REMEMBER_COOKIE]);
}

function rb_remember_issue(mysqli $conn, int $userId): bool
{
    $secret = rb_remember_secret();
    $version = rb_auth_session_version($conn, 'users', $userId);
    if ($secret === '' || $version === null || $userId < 1) {
        rb_remember_clear_cookie();
        return false;
    }
    $expires = time() + RB_SESSION_REMEMBER_LIFETIME;
    $value = rb_remember_cookie_value($userId, $version, $expires, $secret);
    setcookie(RB_REMEMBER_COOKIE, $value, rb_session_cookie_options($expires));
    $_COOKIE[RB_REMEMBER_COOKIE] = $value;
    return true;
}

function rb_remember_restore(mysqli $conn): void
{
    if (session_status() !== PHP_SESSION_ACTIVE || !empty($_SESSION['user_id'])) {
        return;
    }
    $parsed = rb_remember_parse_cookie(isset($_COOKIE[RB_REMEMBER_COOKIE]) ? (string) $_COOKIE[RB_REMEMBER_COOKIE] : null);
    if ($parsed === null) {
        if (isset($_COOKIE[RB_REMEMBER_COOKIE])) {
            rb_remember_clear_cookie();
        }
        return;
    }
    if ($parsed['expires'] <= time()) {
        rb_remember_clear_cookie();
        return;
    }
    $secret = rb_remember_secret();
    $version = rb_auth_session_version($conn, 'users', $parsed['user_id']);
    if ($secret === '' || $version === null) {
        rb_remember_clear_cookie();
        return;
    }
    $expected = rb_remember_hmac($parsed['user_id'], $version, $parsed['expires'], $secret);
    if (!hash_equals($expected, $parsed['hmac'])) {
        rb_remember_clear_cookie();
        return;
    }

    $stmt = $conn->prepare('SELECT id, email, full_name, subscription_status FROM users WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('i', $parsed['user_id']);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($user)) {
        rb_remember_clear_cookie();
        return;
    }

    require_once __DIR__ . '/csrf.php';
    rb_session_regenerate_for_auth();
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_name'] = $user['full_name'];
    $_SESSION['subscription_status'] = $user['subscription_status'] ?? 'free';
    $_SESSION['remember_me'] = true;
    rb_auth_bind_consumer_session_version($conn, (int) $user['id']);
    rb_csrf_rotate();
}
