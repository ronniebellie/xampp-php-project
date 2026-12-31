<?php
/**
 * Per-device remembered consumer login.
 *
 * The cookie holds a random selector and validator. Only a hash of the
 * validator is stored. Ordinary logout revokes that device record.
 * Sign out everywhere, password change, and password reset revoke every
 * record for the user and bump auth_session_version.
 *
 * Remember-me requires auth.remember_me_secret or RB_REMEMBER_ME_SECRET.
 * It does not fall back to the password-reset secret.
 */
declare(strict_types=1);

require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/config_bootstrap.php';
require_once __DIR__ . '/session_version.php';

const RB_REMEMBER_COOKIE = 'rb_remember';

function rb_remember_secret(): string
{
    $cfg = rb_config();
    $auth = is_array($cfg['auth'] ?? null) ? $cfg['auth'] : [];
    $dedicated = $auth['remember_me_secret'] ?? rb_env('RB_REMEMBER_ME_SECRET');
    if (!is_string($dedicated) || $dedicated === '' || $dedicated === 'replace-with-random-secret-32chars') {
        return '';
    }
    return $dedicated;
}

function rb_remember_table_ready(mysqli $conn): bool
{
    $result = $conn->query("SHOW TABLES LIKE 'consumer_remember_tokens'");
    $ready = $result instanceof mysqli_result && $result->num_rows === 1;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    return $ready;
}

function rb_remember_validator_hash(string $validator, string $secret): string
{
    return hash_hmac('sha256', $validator, $secret);
}

/**
 * @return array{selector:string,validator:string}|null
 */
function rb_remember_parse_cookie(?string $raw): ?array
{
    if (!is_string($raw) || $raw === '' || $raw === '1') {
        return null;
    }
    $parts = explode('.', $raw);
    if (count($parts) !== 3 || $parts[0] !== 'v2'
        || !preg_match('/^[a-f0-9]{32}$/D', $parts[1])
        || !preg_match('/^[a-f0-9]{64}$/D', $parts[2])) {
        return null;
    }
    return ['selector' => $parts[1], 'validator' => $parts[2]];
}

function rb_remember_clear_cookie(): void
{
    setcookie(RB_REMEMBER_COOKIE, '', rb_session_cookie_options(time() - 3600));
    unset($_COOKIE[RB_REMEMBER_COOKIE]);
}

function rb_remember_issue(mysqli $conn, int $userId): bool
{
    $secret = rb_remember_secret();
    if ($secret === '') {
        error_log('Remember-me is disabled because its dedicated secret is not configured');
        rb_remember_clear_cookie();
        return false;
    }
    if ($userId < 1 || !rb_remember_table_ready($conn)) {
        error_log('Remember-me is disabled because its device table is unavailable');
        rb_remember_clear_cookie();
        return false;
    }

    $selector = bin2hex(random_bytes(16));
    $validator = bin2hex(random_bytes(32));
    $hash = rb_remember_validator_hash($validator, $secret);
    $now = gmdate('Y-m-d H:i:s');
    $expires = gmdate('Y-m-d H:i:s', time() + RB_SESSION_REMEMBER_LIFETIME);
    $stmt = $conn->prepare(
        'INSERT INTO consumer_remember_tokens
         (user_id, selector, validator_hash, created_at, last_used_at, expires_at, revoked_at)
         VALUES (?, ?, ?, ?, ?, ?, NULL)'
    );
    if (!$stmt) {
        rb_remember_clear_cookie();
        return false;
    }
    $stmt->bind_param('isssss', $userId, $selector, $hash, $now, $now, $expires);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        rb_remember_clear_cookie();
        return false;
    }

    $value = 'v2.' . $selector . '.' . $validator;
    setcookie(RB_REMEMBER_COOKIE, $value, rb_session_cookie_options(time() + RB_SESSION_REMEMBER_LIFETIME));
    $_COOKIE[RB_REMEMBER_COOKIE] = $value;
    $_SESSION['remember_selector'] = $selector;
    return true;
}

/**
 * Revoke only the remembered-login record for the current device cookie.
 * Returns false when the database update cannot be confirmed.
 */
function rb_remember_revoke_current(mysqli $conn): bool
{
    $parsed = rb_remember_parse_cookie(isset($_COOKIE[RB_REMEMBER_COOKIE]) ? (string) $_COOKIE[RB_REMEMBER_COOKIE] : null);
    if ($parsed === null) {
        return true;
    }
    if (!rb_remember_table_ready($conn)) {
        return false;
    }
    try {
        $stmt = $conn->prepare(
            'UPDATE consumer_remember_tokens
             SET revoked_at = UTC_TIMESTAMP()
             WHERE selector = ? AND revoked_at IS NULL'
        );
    } catch (Throwable $e) {
        return false;
    }
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $parsed['selector']);
    try {
        $ok = $stmt->execute();
    } catch (Throwable $e) {
        $ok = false;
    }
    $stmt->close();
    return $ok;
}

function rb_remember_revoke_all(mysqli $conn, int $userId): bool
{
    if ($userId < 1 || !rb_remember_table_ready($conn)) {
        return false;
    }
    try {
        $stmt = $conn->prepare(
            'UPDATE consumer_remember_tokens
             SET revoked_at = UTC_TIMESTAMP()
             WHERE user_id = ? AND revoked_at IS NULL'
        );
    } catch (Throwable $e) {
        return false;
    }
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $userId);
    try {
        $ok = $stmt->execute();
    } catch (Throwable $e) {
        $ok = false;
    }
    $stmt->close();
    return $ok;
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

    $secret = rb_remember_secret();
    if ($secret === '' || !rb_remember_table_ready($conn)) {
        rb_remember_clear_cookie();
        return;
    }

    $stmt = $conn->prepare(
        'SELECT id, user_id, validator_hash, expires_at, revoked_at
         FROM consumer_remember_tokens
         WHERE selector = ?
         LIMIT 1'
    );
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('s', $parsed['selector']);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $expected = rb_remember_validator_hash($parsed['validator'], $secret);
    $stored = is_array($row) ? (string) ($row['validator_hash'] ?? '') : str_repeat('0', 64);
    $valid = is_array($row)
        && hash_equals($stored, $expected)
        && empty($row['revoked_at'])
        && strtotime((string) $row['expires_at'] . ' UTC') > time();
    if (!$valid) {
        rb_remember_clear_cookie();
        return;
    }

    $userId = (int) $row['user_id'];
    $userStmt = $conn->prepare('SELECT id, email, full_name, subscription_status FROM users WHERE id = ? LIMIT 1');
    if (!$userStmt) {
        return;
    }
    $userStmt->bind_param('i', $userId);
    $userStmt->execute();
    $user = $userStmt->get_result()->fetch_assoc();
    $userStmt->close();
    if (!is_array($user)) {
        rb_remember_clear_cookie();
        return;
    }

    $newValidator = bin2hex(random_bytes(32));
    $newHash = rb_remember_validator_hash($newValidator, $secret);
    $tokenId = (int) $row['id'];
    $rotate = $conn->prepare(
        'UPDATE consumer_remember_tokens
         SET validator_hash = ?, last_used_at = UTC_TIMESTAMP()
         WHERE id = ? AND revoked_at IS NULL'
    );
    if ($rotate) {
        $rotate->bind_param('si', $newHash, $tokenId);
        $rotate->execute();
        $rotate->close();
    }

    require_once __DIR__ . '/csrf.php';
    rb_session_regenerate_for_auth();
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_name'] = $user['full_name'];
    $_SESSION['subscription_status'] = $user['subscription_status'] ?? 'free';
    $_SESSION['remember_me'] = true;
    $_SESSION['remember_selector'] = $parsed['selector'];
    rb_auth_bind_consumer_session_version($conn, (int) $user['id']);
    rb_csrf_rotate();

    $value = 'v2.' . $parsed['selector'] . '.' . $newValidator;
    setcookie(RB_REMEMBER_COOKIE, $value, rb_session_cookie_options(time() + RB_SESSION_REMEMBER_LIFETIME));
    $_COOKIE[RB_REMEMBER_COOKIE] = $value;
}
