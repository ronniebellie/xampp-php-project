<?php
/**
 * Bind authenticated sessions to a per-account version.
 * Password change or reset increments the version so older sessions fail closed.
 */
declare(strict_types=1);

if (defined('RB_SESSION_VERSION_LOADED')) {
    return;
}
define('RB_SESSION_VERSION_LOADED', 1);

function rb_auth_session_table_ok(string $table): bool
{
    return in_array($table, ['users', 'calcforadvisors_subscribers'], true);
}

function rb_auth_session_version_ready(mysqli $conn, string $table): bool
{
    static $ready = [];
    if (!rb_auth_session_table_ok($table)) {
        return false;
    }
    if (array_key_exists($table, $ready)) {
        return $ready[$table];
    }
    $safe = $table === 'users' ? 'users' : 'calcforadvisors_subscribers';
    $result = $conn->query("SHOW COLUMNS FROM {$safe} LIKE 'auth_session_version'");
    $ready[$table] = $result instanceof mysqli_result && $result->num_rows === 1;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    return $ready[$table];
}

function rb_auth_session_version(mysqli $conn, string $table, int $id): ?int
{
    if ($id < 1 || !rb_auth_session_version_ready($conn, $table)) {
        return null;
    }
    $sql = $table === 'users'
        ? 'SELECT auth_session_version FROM users WHERE id = ? LIMIT 1'
        : 'SELECT auth_session_version FROM calcforadvisors_subscribers WHERE id = ? LIMIT 1';
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->bind_result($version);
    $found = $stmt->fetch();
    $stmt->close();
    return $found ? (int) $version : null;
}

function rb_auth_bump_session_version(mysqli $conn, string $table, int $id): ?int
{
    if ($id < 1 || !rb_auth_session_version_ready($conn, $table)) {
        return null;
    }
    $sql = $table === 'users'
        ? 'UPDATE users SET auth_session_version = auth_session_version + 1 WHERE id = ?'
        : 'UPDATE calcforadvisors_subscribers SET auth_session_version = auth_session_version + 1 WHERE id = ?';
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $id);
    $ok = $stmt->execute() && $stmt->affected_rows === 1;
    $stmt->close();
    return $ok ? rb_auth_session_version($conn, $table, $id) : null;
}

function rb_auth_bind_consumer_session_version(mysqli $conn, int $userId): void
{
    $version = rb_auth_session_version($conn, 'users', $userId);
    if ($version === null) {
        throw new RuntimeException('Session version unavailable');
    }
    $_SESSION['auth_session_version'] = $version;
}

function rb_auth_bind_advisor_session_version(mysqli $conn, int $subscriberId): void
{
    $version = rb_auth_session_version($conn, 'calcforadvisors_subscribers', $subscriberId);
    if ($version === null) {
        throw new RuntimeException('Session version unavailable');
    }
    $_SESSION['cfa_auth_session_version'] = $version;
}

function rb_auth_clear_consumer_session(): void
{
    unset(
        $_SESSION['user_id'],
        $_SESSION['user_email'],
        $_SESSION['user_name'],
        $_SESSION['subscription_status'],
        $_SESSION['auth_session_version']
    );
}

function rb_auth_clear_advisor_session(): void
{
    unset(
        $_SESSION['calcforadvisors_subscriber_id'],
        $_SESSION['calcforadvisors_subscriber_email'],
        $_SESSION['calcforadvisors_subscriber_plan'],
        $_SESSION['calcforadvisors_subscriber_status'],
        $_SESSION['calcforadvisors_plan'],
        $_SESSION['cfa_auth_session_version']
    );
}

function rb_auth_enforce_session_versions(?mysqli $conn): void
{
    if (!$conn instanceof mysqli || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    if (!empty($_SESSION['user_id'])) {
        $userId = (int) $_SESSION['user_id'];
        $current = rb_auth_session_version($conn, 'users', $userId);
        $bound = isset($_SESSION['auth_session_version']) ? (int) $_SESSION['auth_session_version'] : 0;
        if ($current === null || $bound !== $current) {
            rb_auth_clear_consumer_session();
        }
    }

    if (!empty($_SESSION['calcforadvisors_subscriber_id'])) {
        $subscriberId = (int) $_SESSION['calcforadvisors_subscriber_id'];
        $current = rb_auth_session_version($conn, 'calcforadvisors_subscribers', $subscriberId);
        $bound = isset($_SESSION['cfa_auth_session_version']) ? (int) $_SESSION['cfa_auth_session_version'] : 0;
        if ($current === null || $bound !== $current) {
            rb_auth_clear_advisor_session();
        }
    }
}
