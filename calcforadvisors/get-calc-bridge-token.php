<?php
/**
 * Generate signed token and redirect to ronbelisle.com calculators.
 * Requires a current calcforadvisors login. Stale sessions cannot mint a token.
 */
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/session_bootstrap.php';
calcforadvisors_session_start();
require_once CALCFORADVISORS_INCLUDES . '/db_config.php';
require_once CALCFORADVISORS_INCLUDES . '/stripe_config.php';
require_once CALCFORADVISORS_INCLUDES . '/bridge_security.php';
require_once CALCFORADVISORS_INCLUDES . '/session_version.php';

if (empty($_SESSION['calcforadvisors_subscriber_id'])) {
    $_SESSION['calcforadvisors_redirect_after_login'] = 'get-calc-bridge-token.php';
    header('Location: login.php');
    exit;
}

$subId = (int) $_SESSION['calcforadvisors_subscriber_id'];
$plan = $_SESSION['calcforadvisors_plan'] ?? 'free';
$sessionVersion = rb_auth_session_version($conn, 'calcforadvisors_subscribers', $subId);
$bound = isset($_SESSION['cfa_auth_session_version']) ? (int) $_SESSION['cfa_auth_session_version'] : 0;
if ($sessionVersion === null || $bound !== $sessionVersion) {
    rb_auth_clear_advisor_session();
    header('Location: login.php');
    exit;
}

$secret = defined('CALCFORADVISORS_AUTH_SECRET') ? (string) CALCFORADVISORS_AUTH_SECRET : '';
try {
    $token = rb_bridge_token_create($subId, time() + 3600, $sessionVersion, $secret);
} catch (Throwable $e) {
    header('Location: account.php?msg=bridge_invalid');
    exit;
}

require_once CALCFORADVISORS_INCLUDES . '/account_token_link.php';
require_once CALCFORADVISORS_INCLUDES . '/auth_origin.php';
try {
    $ronbelisle = rb_consumer_site_origin();
} catch (Throwable $e) {
    error_log('Advisor bridge: consumer origin unavailable');
    header('Location: account.php?msg=bridge_invalid');
    exit;
}
rb_account_token_autopost_page($ronbelisle . '/calcforadvisors-bridge.php', [
    'token' => $token,
    'redirect' => '/rmd-impact/',
    'rb_bridge_handoff' => '1',
], 'Opening calculators');
exit;
