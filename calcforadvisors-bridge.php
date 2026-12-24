<?php
/**
 * Bridge: calcforadvisors subscribers → ronbelisle.com Premium access.
 * Validates signed token from calcforadvisors, sets session, redirects to calculators.
 * A token issued before a password change cannot restore access afterward.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once __DIR__ . '/includes/bridge_security.php';
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
require_once __DIR__ . '/includes/db_config.php';

$token = $_GET['token'] ?? '';
$redirect = $_GET['redirect'] ?? '/rmd-impact/';

if (!is_string($token) || $token === '') {
    header('Location: https://calcforadvisors.ronbelisle.com/login.php?msg=bridge_missing');
    exit;
}

$secret = null;
if (file_exists(__DIR__ . '/includes/stripe_config.php')) {
    require_once __DIR__ . '/includes/stripe_config.php';
    $secret = defined('CALCFORADVISORS_AUTH_SECRET') ? CALCFORADVISORS_AUTH_SECRET : null;
}

if (!$secret || $secret === 'replace-with-random-secret-32chars') {
    header('Location: /');
    exit;
}

$parsed = rb_bridge_token_parse($token, (string) $secret);
if ($parsed === null) {
    header('Location: https://calcforadvisors.ronbelisle.com/account.php?msg=bridge_invalid');
    exit;
}

$subId = $parsed['id'];
$expiry = $parsed['expiry'];
if ($expiry < time()) {
    header('Location: https://calcforadvisors.ronbelisle.com/account.php?msg=bridge_expired');
    exit;
}

$stmt = $conn->prepare('SELECT id, plan, status, auth_session_version FROM calcforadvisors_subscribers WHERE id = ?');
$stmt->bind_param('i', $subId);
$stmt->execute();
$stmt->bind_result($id, $plan, $status, $sessionVersion);
if (!$stmt->fetch() || $status !== 'active' || (int) $sessionVersion !== $parsed['session_version']) {
    $stmt->close();
    header('Location: https://calcforadvisors.ronbelisle.com/account.php?msg=bridge_invalid');
    exit;
}
$stmt->close();

rb_bridge_authenticate((int) $id, $plan);
require_once __DIR__ . '/includes/session_version.php';
rb_auth_bind_advisor_session_version($conn, (int) $id);

$target = rb_bridge_redirect($redirect);
header('Location: ' . $target);
exit;
