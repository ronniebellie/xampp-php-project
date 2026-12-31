<?php
/**
 * Bridge: calcforadvisors subscribers → ronbelisle.com Premium access.
 * Validates signed token from calcforadvisors, sets session, redirects to calculators.
 * A token issued before a password change cannot restore access afterward.
 * New bridge handoff posts the token; the token is never placed in a Location header.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once __DIR__ . '/includes/bridge_security.php';
require_once __DIR__ . '/includes/account_token_link.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/auth_origin.php';
rb_account_token_privacy_headers();
require_once __DIR__ . '/includes/db_config.php';

$token = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $posted = isset($_POST['token']) && is_string($_POST['token']) ? trim($_POST['token']) : '';
    if (isset($_POST['rb_token_exchange'])) {
        if (!rb_csrf_validate(isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null)) {
            http_response_code(403);
            exit('The form expired. Please reload the link and try again.');
        }
        $token = $posted;
    } elseif (isset($_POST['rb_bridge_handoff'])) {
        // Cross-origin handoff from Calc for Advisors. The signed bridge token is
        // the authenticator; consumer CSRF cannot be minted on the advisor host.
        // Require an allowlisted Origin, or Referer when Origin is absent.
        $requestOrigin = rb_bridge_request_origin();
        if ($requestOrigin === '' || !rb_bridge_handoff_origin_allowed($requestOrigin)) {
            http_response_code(403);
            exit('Invalid bridge handoff.');
        }
        $token = $posted;
    } else {
        http_response_code(403);
        exit('Invalid bridge handoff.');
    }
} elseif (isset($_GET['token']) && is_string($_GET['token'])) {
    // Legacy query links remain redeemable for their one-hour TTL until the cutoff.
    if (!rb_legacy_query_token_allowed()) {
        header('Location: https://calcforadvisors.ronbelisle.com/login.php?msg=bridge_missing');
        exit;
    }
    $token = trim($_GET['token']);
}
$redirect = $_POST['redirect'] ?? $_GET['redirect'] ?? '/rmd-impact/';

if (!is_string($token) || $token === '') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && empty($_GET['token'])) {
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="referrer" content="no-referrer">';
        echo '<title>Continue to calculators</title></head><body>';
        echo rb_account_token_exchange_markup(rb_csrf_field(), 'calcforadvisors-bridge.php');
        echo '</body></html>';
        exit;
    }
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

$tokenHash = hash('sha256', $token);
$redeem = $conn->prepare('INSERT INTO bridge_token_redemptions (token_hash, redeemed_at, expires_at) VALUES (?, UTC_TIMESTAMP(), FROM_UNIXTIME(?))');
if (!$redeem) {
    header('Location: https://calcforadvisors.ronbelisle.com/account.php?msg=bridge_invalid');
    exit;
}
$redeem->bind_param('si', $tokenHash, $expiry);
try {
    $redeemed = $redeem->execute();
} catch (Throwable $e) {
    $redeemed = false;
}
$redeem->close();
if (!$redeemed) {
    header('Location: https://calcforadvisors.ronbelisle.com/account.php?msg=bridge_invalid');
    exit;
}

rb_bridge_authenticate((int) $id, $plan);
require_once __DIR__ . '/includes/session_version.php';
rb_auth_bind_advisor_session_version($conn, (int) $id);

$target = rb_bridge_redirect($redirect);
header('Location: ' . $target);
exit;
