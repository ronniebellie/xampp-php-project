<?php
/**
 * M3c D4: account tokens stay out of query strings, Location headers, and page HTML.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/account_token_link.php';
require_once $root . '/includes/password_tokens.php';
require_once $root . '/includes/bridge_security.php';

$checks = 0;
function m3cToken(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$secret = 'm3c-test-secret-not-for-production';
$hash = password_hash('TokenPass1', PASSWORD_DEFAULT);
$token = rb_password_token_create('m3c@example.invalid', $hash, 'consumer-password', $secret, 3600);
$url = rb_account_token_fragment_url('https://ronbelisle.com', '/auth/reset-password.php', $token);
m3cToken(str_contains($url, '/auth/reset-password.php#token='), 'reset links use a fragment');
m3cToken(!str_contains($url, '?token='), 'reset links do not use a query token');
m3cToken(!str_contains(parse_url($url, PHP_URL_PATH) . '?' . (string) parse_url($url, PHP_URL_QUERY), $token), 'token is not in the request-line path or query');

$advisorUrl = rb_account_token_fragment_url('https://calcforadvisors.ronbelisle.com', '/set-password.php', $token);
m3cToken(str_contains($advisorUrl, '#token=') && !str_contains($advisorUrl, '?token='), 'advisor reset links use a fragment');

$resetSource = file_get_contents($root . '/includes/password_reset_request.php');
m3cToken(is_string($resetSource) && !str_contains($resetSource, '?token='), 'reset mailer source does not emit query tokens');
m3cToken(is_string($resetSource) && str_contains($resetSource, 'rb_account_token_fragment_url'), 'reset mailer uses fragment URLs');

foreach ([
    'auth/reset-password.php',
    'calcforadvisors/set-password.php',
    'calcforadvisors/trial-setup.php',
    'calcforadvisors-bridge.php',
] as $path) {
    $source = file_get_contents($root . '/' . $path);
    m3cToken(is_string($source) && str_contains($source, 'rb_account_token_privacy_headers'), $path . ' sets token privacy headers');
    m3cToken(is_string($source) && !str_contains($source, 'name="token" value="<?php echo htmlspecialchars($token'), $path . ' does not echo the account token into HTML');
}

$bridgeIssuer = file_get_contents($root . '/calcforadvisors/get-calc-bridge-token.php');
$register = file_get_contents($root . '/calcforadvisors/register-free.php');
m3cToken(is_string($bridgeIssuer) && !str_contains($bridgeIssuer, 'calcforadvisors-bridge.php?token='), 'bridge issuer does not put the token in a Location query');
m3cToken(is_string($bridgeIssuer) && str_contains($bridgeIssuer, 'rb_account_token_autopost_page'), 'bridge issuer posts the token');
m3cToken(is_string($bridgeIssuer) && str_contains($bridgeIssuer, 'rb_consumer_site_origin()') && str_contains($bridgeIssuer, 'catch (Throwable'), 'bridge issuer catches an invalid consumer origin');
$journeyCheckout = file_get_contents($root . '/premium/journey-checkout.php');
m3cToken(is_string($journeyCheckout) && str_contains($journeyCheckout, 'rb_consumer_site_origin()') && str_contains($journeyCheckout, 'site origin unavailable'), 'Journey checkout catches an invalid consumer origin');
$logoutSource = file_get_contents($root . '/auth/logout.php');
m3cToken(is_string($logoutSource) && str_contains($logoutSource, 'rb_remember_revoke_current') && str_contains($logoutSource, 'rb_session_destroy();'), 'ordinary logout revokes only the current device record and still destroys the session');
m3cToken(is_string($logoutSource) && !str_contains($logoutSource, 'rb_auth_bump_session_version'), 'ordinary logout does not bump the global session version');
$logoutAllSource = file_get_contents($root . '/auth/logout-all.php');
m3cToken(is_string($logoutAllSource) && str_contains($logoutAllSource, 'rb_remember_revoke_all') && str_contains($logoutAllSource, 'rb_auth_bump_session_version'), 'sign out everywhere revokes every remembered login and bumps the session version');
m3cToken(rb_legacy_query_token_allowed() === false, 'query-token acceptance fails closed when the cutoff is unset');

function m3cCutoffProbe(string $root, string $until, int $now): bool
{
    $configFile = tempnam(sys_get_temp_dir(), 'rb-m3c-cutoff-');
    file_put_contents($configFile, "<?php\nreturn " . var_export([
        'auth' => ['legacy_query_token_until' => $until],
    ], true) . ";\n");
    $code = 'putenv(' . var_export('RB_CONFIG_FILE=' . $configFile, true) . ');'
        . ' require ' . var_export($root . '/includes/account_token_link.php', true) . ';'
        . ' echo rb_legacy_query_token_allowed(' . $now . ') ? "1" : "0";';
    $output = [];
    $status = 0;
    exec(PHP_BINARY . ' -r ' . escapeshellarg($code), $output, $status);
    unlink($configFile);
    return $status === 0 && ($output[0] ?? '') === '1';
}

$cutoffNow = 1_800_000_000;
m3cToken(m3cCutoffProbe($root, (string) ($cutoffNow + 3600), $cutoffNow), 'query tokens are accepted before the cutoff');
m3cToken(!m3cCutoffProbe($root, (string) $cutoffNow, $cutoffNow), 'query tokens are refused at the cutoff');
m3cToken(!m3cCutoffProbe($root, (string) ($cutoffNow - 1), $cutoffNow), 'query tokens are refused after the cutoff');
$bridgeSource = file_get_contents($root . '/calcforadvisors-bridge.php');
m3cToken(is_string($bridgeSource) && str_contains($bridgeSource, 'rb_bridge_request_origin()'), 'bridge handoff requires Origin or Referer');
m3cToken(is_string($register) && !str_contains($register, 'trial-setup.php?token='), 'trial registration does not redirect with a query token');

m3cToken(rb_password_token_verify($token, $hash, 'consumer-password', $secret), 'fresh token verifies');
m3cToken(!rb_password_token_verify($token, password_hash('changed', PASSWORD_DEFAULT), 'consumer-password', $secret), 'token is single-use after password change');
$expired = rb_password_token_create('m3c@example.invalid', $hash, 'consumer-password', $secret, 1);
$expiry = (int) explode('.', $expired)[2];
m3cToken(!rb_password_token_verify($expired, $hash, 'consumer-password', $secret, $expiry), 'token expiry is preserved');

$bridge = rb_bridge_token_create(7, time() + 3600, 1, $secret);
m3cToken(rb_bridge_token_parse($bridge, $secret)['id'] === 7, 'bridge token still parses');

$sessionDir = sys_get_temp_dir() . '/rb-m3c-token-' . bin2hex(random_bytes(4));
mkdir($sessionDir, 0700);
ini_set('session.save_path', $sessionDir);
require_once $root . '/includes/session_bootstrap.php';
rb_session_start();
rb_account_token_store('consumer-reset', $token);
m3cToken(rb_account_token_peek('consumer-reset') === $token, 'exchanged token is stored server-side');
rb_account_token_clear('consumer-reset');
m3cToken(rb_account_token_peek('consumer-reset') === '', 'redeemed token is cleared from the session');
session_write_close();
foreach (glob($sessionDir . '/*') ?: [] as $file) {
    unlink($file);
}
rmdir($sessionDir);

echo "M3c token tests passed ({$checks} checks).\n";
