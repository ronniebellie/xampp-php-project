<?php
/**
 * HTTP checks for fragment-POST token exchange and legacy query compatibility.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/dev/m1_test_guard.php';
rb_m1_guard_before_sql();

$checks = 0;
function m3cHttp(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$fixture = rb_m1_open_disposable_database();
fwrite(STDOUT, 'M3c token HTTP disposable database: ' . $fixture['name'] . "\n");
$host = $fixture['host'];
$name = $fixture['name'];
$user = $fixture['user'];
$pass = $fixture['pass'];
$rateDir = $fixture['rate_dir'];

mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($host, $user, $pass, $name);
if ($db->connect_error) {
    throw new RuntimeException('Disposable M3c HTTP database connection failed.');
}
$db->set_charset('utf8mb4');

foreach ([
    "CREATE TABLE users (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        full_name VARCHAR(255) NULL,
        subscription_status VARCHAR(32) NOT NULL DEFAULT 'free',
        last_login DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        auth_session_version INT UNSIGNED NOT NULL DEFAULT 1
    )",
    "CREATE TABLE calcforadvisors_subscribers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NULL,
        plan VARCHAR(32) NOT NULL DEFAULT 'monthly',
        status VARCHAR(32) NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        trial_login_token VARCHAR(64) NULL,
        trial_login_token_expires DATETIME NULL,
        stripe_customer_id VARCHAR(255) NULL,
        stripe_subscription_id VARCHAR(255) NULL,
        auth_session_version INT UNSIGNED NOT NULL DEFAULT 1
    )",
    "CREATE TABLE bridge_token_redemptions (
        token_hash CHAR(64) NOT NULL PRIMARY KEY,
        redeemed_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL
    )",
] as $sql) {
    m3cHttp($db->query($sql) === true, 'HTTP test schema');
}
m3cHttp(str_starts_with($name, 'rb_m1_test_'), 'token HTTP tests use disposable database ' . $name);

$consumerEmail = 'm3c-http-consumer@example.invalid';
$consumerPass = 'HttpConsumer1';
$consumerHash = password_hash($consumerPass, PASSWORD_DEFAULT);
$stmt = $db->prepare('INSERT INTO users (email, password_hash, full_name) VALUES (?, ?, ?)');
$consumerName = 'M3c HTTP Consumer';
$stmt->bind_param('sss', $consumerEmail, $consumerHash, $consumerName);
$stmt->execute();
$stmt->close();

$advisorEmail = 'm3c-http-advisor@example.invalid';
$advisorPass = 'HttpAdvisor1';
$advisorHash = password_hash($advisorPass, PASSWORD_DEFAULT);
$advisorPlan = 'monthly';
$advisorStatus = 'active';
$adv = $db->prepare('INSERT INTO calcforadvisors_subscribers (email, password_hash, plan, status) VALUES (?, ?, ?, ?)');
$adv->bind_param('ssss', $advisorEmail, $advisorHash, $advisorPlan, $advisorStatus);
$adv->execute();
$advisorId = (int) $adv->insert_id;
$adv->close();

$mailDir = sys_get_temp_dir() . '/rb-m3c-http-mail-' . bin2hex(random_bytes(4));
mkdir($mailDir, 0700);
$sessionDir = sys_get_temp_dir() . '/rb-m3c-http-sess-' . bin2hex(random_bytes(4));
mkdir($sessionDir, 0700);
$configPath = sys_get_temp_dir() . '/rb-m3c-http-config-' . bin2hex(random_bytes(4)) . '.php';
$resetSecret = 'm3c-http-reset-secret-not-for-production';
file_put_contents($configPath, "<?php\nreturn " . var_export([
    'db' => ['host' => $host, 'name' => $name, 'user' => $user, 'pass' => $pass],
    'auth' => [
        'password_reset_secret' => $resetSecret,
        'remember_me_secret' => 'm3c-http-remember-secret-not-for-production',
        'legacy_query_token_until' => (string) (time() + 3600),
        'consumer_base_url' => 'https://ronbelisle.example.invalid',
        'allow_dev_origins' => true,
    ],
    'stripe' => [
        'calcforadvisors_auth_secret' => 'm3c-http-advisor-secret-not-for-production',
        'calcforadvisors_base_url' => 'https://calcforadvisors.example.invalid',
    ],
    'email' => [
        'transport' => 'log',
        'from' => 'noreply@example.invalid',
        'from_name' => 'M3c HTTP Test',
        'log_dir' => $mailDir,
    ],
], true) . ";\n");

$port = 18759;
$serverLog = sys_get_temp_dir() . '/rb-m3c-http-server-' . bin2hex(random_bytes(4)) . '.log';
$descriptor = [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']];
$process = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $sessionDir, '-S', '127.0.0.1:' . $port, '-t', $root],
    $descriptor,
    $pipes,
    $root,
    [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'RB_CONFIG_FILE' => $configPath,
        'RB_MAIL_ALLOW_LOG' => '1',
        'RB_AUTH_RATE_DIR' => $rateDir,
    ]
);
m3cHttp(is_resource($process), 'local HTTP test server started');
register_shutdown_function(static function () use (&$process): void {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
});
usleep(250000);
$base = 'http://127.0.0.1:' . $port;

function m3cReq(string $url, array $opts = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_COOKIEJAR => $opts['cookie'] ?? '',
        CURLOPT_COOKIEFILE => $opts['cookie'] ?? '',
        CURLOPT_HTTPHEADER => $opts['headers'] ?? [],
    ]);
    if (!empty($opts['post'])) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['post']);
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $header = is_string($raw) ? substr($raw, 0, $headerSize) : '';
    $body = is_string($raw) ? substr($raw, $headerSize) : '';
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $header, $m)) {
        $location = trim($m[1]);
    }
    return ['status' => $status, 'body' => $body, 'location' => $location, 'header' => $header];
}

function m3cCsrf(string $html): string
{
    return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

putenv('RB_CONFIG_FILE=' . $configPath);
require_once $root . '/includes/password_tokens.php';
$token = rb_password_token_create($consumerEmail, $consumerHash, 'consumer-password', $resetSecret, 3600);

$cookie = tempnam(sys_get_temp_dir(), 'm3c');
$landing = m3cReq($base . '/auth/reset-password.php', ['cookie' => $cookie]);
m3cHttp($landing['status'] === 200 && str_contains($landing['body'], 'rb-token-exchange'), 'reset landing page accepts the fragment-POST flow');
m3cHttp(!str_contains($landing['body'], $token), 'landing page HTML does not contain the token');
m3cHttp(str_contains($landing['header'], 'Referrer-Policy: no-referrer') || str_contains(strtolower($landing['header']), 'referrer-policy: no-referrer'), 'reset page sends Referrer-Policy no-referrer');
m3cHttp(stripos($landing['header'], 'Cache-Control: no-store') !== false, 'reset page sends Cache-Control no-store');

$csrf = m3cCsrf($landing['body']);
$exchange = m3cReq($base . '/auth/reset-password.php', [
    'cookie' => $cookie,
    'post' => http_build_query(['csrf_token' => $csrf, 'rb_token_exchange' => '1', 'token' => $token]),
]);
m3cHttp($exchange['status'] === 302 && $exchange['location'] === '/auth/reset-password.php', 'fragment POST stores the token and redirects to a clean URL');
m3cHttp(!str_contains($exchange['location'], 'token='), 'exchange Location header does not contain the token');

$form = m3cReq($base . '/auth/reset-password.php', ['cookie' => $cookie]);
m3cHttp($form['status'] === 200 && str_contains($form['body'], 'name="password"'), 'clean reset URL shows the password form after exchange');
m3cHttp(!str_contains($form['body'], $token) && !str_contains($form['body'], 'name="token"'), 'password form does not echo the token');

$legacyCookie = tempnam(sys_get_temp_dir(), 'leg');
$legacy = m3cReq($base . '/auth/reset-password.php?token=' . rawurlencode($token), ['cookie' => $legacyCookie]);
m3cHttp($legacy['status'] === 302 && $legacy['location'] === '/auth/reset-password.php', 'legacy query token is accepted and stripped');
m3cHttp(!str_contains($legacy['location'], 'token='), 'legacy Location header does not contain the token');
$legacyForm = m3cReq($base . '/auth/reset-password.php', ['cookie' => $legacyCookie]);
m3cHttp(str_contains($legacyForm['body'], 'name="password"'), 'legacy token still opens the password form during its TTL');

$save = m3cReq($base . '/auth/reset-password.php', [
    'cookie' => $cookie,
    'post' => http_build_query([
        'csrf_token' => m3cCsrf($form['body']),
        'password' => 'HttpConsumer2',
        'password_confirm' => 'HttpConsumer2',
    ]),
]);
m3cHttp($save['status'] === 302 && str_contains($save['location'], 'login.php?msg=password_reset'), 'password reset succeeds from the session-stored token');

$reuseCookie = tempnam(sys_get_temp_dir(), 'reu');
$reuseLanding = m3cReq($base . '/auth/reset-password.php', ['cookie' => $reuseCookie]);
$reuse = m3cReq($base . '/auth/reset-password.php', [
    'cookie' => $reuseCookie,
    'post' => http_build_query(['csrf_token' => m3cCsrf($reuseLanding['body']), 'rb_token_exchange' => '1', 'token' => $token]),
]);
$reuseForm = m3cReq($base . '/auth/reset-password.php', ['cookie' => $reuseCookie]);
m3cHttp(!str_contains($reuseForm['body'], 'name="password"'), 'used reset token cannot be exchanged again');

$expired = rb_password_token_create($consumerEmail, password_hash('HttpConsumer2', PASSWORD_DEFAULT), 'consumer-password', $resetSecret, 1);
sleep(2);
$expCookie = tempnam(sys_get_temp_dir(), 'exp');
$expLanding = m3cReq($base . '/auth/reset-password.php', ['cookie' => $expCookie]);
m3cReq($base . '/auth/reset-password.php', [
    'cookie' => $expCookie,
    'post' => http_build_query(['csrf_token' => m3cCsrf($expLanding['body']), 'rb_token_exchange' => '1', 'token' => $expired]),
]);
$expForm = m3cReq($base . '/auth/reset-password.php', ['cookie' => $expCookie]);
m3cHttp(!str_contains($expForm['body'], 'name="password"'), 'expired token is rejected after fragment POST');

require_once $root . '/includes/bridge_security.php';
$bridgeToken = rb_bridge_token_create($advisorId, time() + 3600, 1, 'm3c-http-advisor-secret-not-for-production');
$bareBridge = m3cReq($base . '/calcforadvisors-bridge.php', [
    'cookie' => tempnam(sys_get_temp_dir(), 'bb'),
    'post' => http_build_query(['token' => $bridgeToken, 'redirect' => '/rmd-impact/']),
]);
m3cHttp($bareBridge['status'] === 403, 'bridge POST without handoff or CSRF is rejected');
$missingOrigin = m3cReq($base . '/calcforadvisors-bridge.php', [
    'cookie' => tempnam(sys_get_temp_dir(), 'bo'),
    'post' => http_build_query(['token' => $bridgeToken, 'redirect' => '/rmd-impact/', 'rb_bridge_handoff' => '1']),
]);
m3cHttp($missingOrigin['status'] === 403, 'bridge handoff without Origin or Referer is rejected');
$badOrigin = m3cReq($base . '/calcforadvisors-bridge.php', [
    'cookie' => tempnam(sys_get_temp_dir(), 'bx'),
    'headers' => ['Origin: https://evil.example.invalid'],
    'post' => http_build_query(['token' => $bridgeToken, 'redirect' => '/rmd-impact/', 'rb_bridge_handoff' => '1']),
]);
m3cHttp($badOrigin['status'] === 403, 'bridge handoff from a disallowed Origin is rejected');
$handoffBridge = m3cReq($base . '/calcforadvisors-bridge.php', [
    'cookie' => tempnam(sys_get_temp_dir(), 'bh'),
    'headers' => ['Origin: https://calcforadvisors.example.invalid'],
    'post' => http_build_query(['token' => $bridgeToken, 'redirect' => '/rmd-impact/', 'rb_bridge_handoff' => '1']),
]);
m3cHttp($handoffBridge['status'] === 302 && str_contains($handoffBridge['location'], '/rmd-impact/') && !str_contains($handoffBridge['location'], 'token='), 'bridge handoff redirect Location has no token');
m3cHttp(stripos($handoffBridge['header'], 'Cache-Control: no-store') !== false, 'bridge handoff response is no-store');
$replayBridge = m3cReq($base . '/calcforadvisors-bridge.php', [
    'cookie' => tempnam(sys_get_temp_dir(), 'brp'),
    'headers' => ['Origin: https://calcforadvisors.example.invalid'],
    'post' => http_build_query(['token' => $bridgeToken, 'redirect' => '/rmd-impact/', 'rb_bridge_handoff' => '1']),
]);
m3cHttp($replayBridge['status'] === 302 && str_contains($replayBridge['location'], 'bridge_invalid'), 'replayed bridge token is rejected');
$refererToken = rb_bridge_token_create($advisorId, time() + 3600, 1, 'm3c-http-advisor-secret-not-for-production');
$refererBridge = m3cReq($base . '/calcforadvisors-bridge.php', [
    'cookie' => tempnam(sys_get_temp_dir(), 'brf'),
    'headers' => ['Referer: https://calcforadvisors.example.invalid/account.php'],
    'post' => http_build_query(['token' => $refererToken, 'redirect' => '/rmd-impact/', 'rb_bridge_handoff' => '1']),
]);
m3cHttp($refererBridge['status'] === 302 && !str_contains($refererBridge['location'], 'token='), 'bridge handoff accepts an allowlisted Referer when Origin is absent');
m3cHttp(stripos($refererBridge['header'], 'Referrer-Policy: no-referrer') !== false, 'bridge handoff sends Referrer-Policy no-referrer');

$shortBridge = rb_bridge_token_create($advisorId, time() + 2, 1, 'm3c-http-advisor-secret-not-for-production');
sleep(3);
$expiredBridge = m3cReq($base . '/calcforadvisors-bridge.php', [
    'cookie' => tempnam(sys_get_temp_dir(), 'bre'),
    'headers' => ['Origin: https://calcforadvisors.example.invalid'],
    'post' => http_build_query(['token' => $shortBridge, 'redirect' => '/rmd-impact/', 'rb_bridge_handoff' => '1']),
]);
m3cHttp($expiredBridge['status'] === 302 && str_contains($expiredBridge['location'], 'bridge_expired'), 'expired bridge token is rejected');

$advisorCookie = tempnam(sys_get_temp_dir(), 'adv');
$advisorLoginPage = m3cReq($base . '/calcforadvisors/login.php', ['cookie' => $advisorCookie]);
$advisorLogin = m3cReq($base . '/calcforadvisors/login.php', [
    'cookie' => $advisorCookie,
    'post' => http_build_query(['csrf_token' => m3cCsrf($advisorLoginPage['body']), 'email' => $advisorEmail, 'password' => $advisorPass]),
]);
m3cHttp($advisorLogin['status'] === 302, 'advisor login succeeds for bridge autopost checks');
$autopost = m3cReq($base . '/calcforadvisors/get-calc-bridge-token.php', ['cookie' => $advisorCookie]);
m3cHttp($autopost['status'] === 200 && str_contains($autopost['body'], 'rb-token-autopost'), 'bridge issuer returns an auto-post page');
m3cHttp(stripos($autopost['header'], 'Cache-Control: no-store') !== false, 'bridge auto-post page sends Cache-Control no-store');
m3cHttp(stripos($autopost['header'], 'Referrer-Policy: no-referrer') !== false, 'bridge auto-post page sends Referrer-Policy no-referrer');
m3cHttp(str_contains($autopost['body'], 'name="referrer" content="no-referrer"'), 'bridge auto-post page includes a no-referrer meta tag');
m3cHttp($autopost['location'] === '' || !str_contains($autopost['location'], 'token='), 'bridge auto-post Location does not contain the token');

$trialToken = bin2hex(random_bytes(24));
$trialExpires = date('Y-m-d H:i:s', time() + 300);
$trialEmail = 'm3c-http-trial@example.invalid';
$trialHash = password_hash('HttpTrial1', PASSWORD_DEFAULT);
$trialPlan = 'free';
$trialIns = $db->prepare('INSERT INTO calcforadvisors_subscribers (email, password_hash, plan, status, trial_login_token, trial_login_token_expires) VALUES (?, ?, ?, ?, ?, ?)');
$trialIns->bind_param('ssssss', $trialEmail, $trialHash, $trialPlan, $advisorStatus, $trialToken, $trialExpires);
$trialIns->execute();
$trialIns->close();
$trialCookie = tempnam(sys_get_temp_dir(), 'tr');
$trialLoginPage = m3cReq($base . '/calcforadvisors/login.php', ['cookie' => $trialCookie]);
$trialCsrf = m3cCsrf($trialLoginPage['body']);
$missingTrialCsrf = m3cReq($base . '/calcforadvisors/trial-setup.php', [
    'cookie' => $trialCookie,
    'headers' => ['Origin: https://calcforadvisors.example.invalid'],
    'post' => http_build_query(['token' => $trialToken]),
]);
m3cHttp($missingTrialCsrf['status'] === 403, 'trial auto-post without CSRF is rejected');
$missingTrialOrigin = m3cReq($base . '/calcforadvisors/trial-setup.php', [
    'cookie' => $trialCookie,
    'post' => http_build_query(['token' => $trialToken, 'csrf_token' => $trialCsrf]),
]);
m3cHttp($missingTrialOrigin['status'] === 403, 'trial auto-post without Origin or Referer is rejected');
$badTrialOrigin = m3cReq($base . '/calcforadvisors/trial-setup.php', [
    'cookie' => $trialCookie,
    'headers' => ['Origin: https://evil.example.invalid'],
    'post' => http_build_query(['token' => $trialToken, 'csrf_token' => $trialCsrf]),
]);
m3cHttp($badTrialOrigin['status'] === 403, 'trial auto-post from a disallowed Origin is rejected');
$trialPage = m3cReq($base . '/calcforadvisors/trial-setup.php', ['cookie' => $trialCookie]);
m3cHttp(stripos($trialPage['header'], 'Cache-Control: no-store') !== false, 'trial setup sends Cache-Control no-store');
m3cHttp(stripos($trialPage['header'], 'Referrer-Policy: no-referrer') !== false, 'trial setup sends Referrer-Policy no-referrer');
$trialOk = m3cReq($base . '/calcforadvisors/trial-setup.php', [
    'cookie' => $trialCookie,
    'headers' => ['Origin: https://calcforadvisors.example.invalid'],
    'post' => http_build_query(['token' => $trialToken, 'csrf_token' => $trialCsrf, 'rb_trial_autopost' => '1']),
]);
m3cHttp($trialOk['status'] === 302 && str_contains($trialOk['location'], 'trial-setup.php') && !str_contains($trialOk['location'], 'token='), 'fresh trial token is accepted once');
$trialReplay = m3cReq($base . '/calcforadvisors/trial-setup.php', [
    'cookie' => tempnam(sys_get_temp_dir(), 'trr'),
    'headers' => ['Origin: https://calcforadvisors.example.invalid'],
    'post' => http_build_query(['token' => $trialToken, 'csrf_token' => $trialCsrf, 'rb_trial_autopost' => '1']),
]);
m3cHttp($trialReplay['status'] !== 302 || !str_contains($trialReplay['location'], 'msg=welcome'), 'replayed trial token is rejected');

$expiredTrial = bin2hex(random_bytes(24));
$expiredAt = date('Y-m-d H:i:s', time() - 5);
$expiredEmail = 'm3c-http-trial-exp@example.invalid';
$expIns = $db->prepare('INSERT INTO calcforadvisors_subscribers (email, password_hash, plan, status, trial_login_token, trial_login_token_expires) VALUES (?, ?, ?, ?, ?, ?)');
$expIns->bind_param('ssssss', $expiredEmail, $trialHash, $trialPlan, $advisorStatus, $expiredTrial, $expiredAt);
$expIns->execute();
$expIns->close();
$expTrialCookie = tempnam(sys_get_temp_dir(), 'tre');
$expTrialLogin = m3cReq($base . '/calcforadvisors/login.php', ['cookie' => $expTrialCookie]);
$expiredTrialPost = m3cReq($base . '/calcforadvisors/trial-setup.php', [
    'cookie' => $expTrialCookie,
    'headers' => ['Origin: https://calcforadvisors.example.invalid'],
    'post' => http_build_query(['token' => $expiredTrial, 'csrf_token' => m3cCsrf($expTrialLogin['body'])]),
]);
m3cHttp($expiredTrialPost['status'] === 302 && !str_contains($expiredTrialPost['location'], 'msg=welcome'), 'expired trial token is rejected');

$legacyBridgeToken = rb_bridge_token_create($advisorId, time() + 3600, 1, 'm3c-http-advisor-secret-not-for-production');
$legacyBridge = m3cReq($base . '/calcforadvisors-bridge.php?token=' . rawurlencode($legacyBridgeToken), [
    'cookie' => tempnam(sys_get_temp_dir(), 'lb'),
]);
m3cHttp($legacyBridge['status'] === 302 && !str_contains($legacyBridge['location'], 'token='), 'legacy bridge query token is accepted before the cutoff');

$regCookie = tempnam(sys_get_temp_dir(), 'rg');
$regPage = m3cReq($base . '/calcforadvisors/register-free.php', ['cookie' => $regCookie]);
$regEmail = 'm3c-http-reg-' . bin2hex(random_bytes(3)) . '@example.invalid';
$regPost = m3cReq($base . '/calcforadvisors/register-free.php', [
    'cookie' => $regCookie,
    'post' => http_build_query([
        'csrf_token' => m3cCsrf($regPage['body']),
        'email' => $regEmail,
        'password' => 'HttpTrialReg1',
        'password_confirm' => 'HttpTrialReg1',
    ]),
]);
m3cHttp($regPost['status'] === 200 && str_contains($regPost['body'], 'rb-token-autopost'), 'trial registration returns an auto-post page');
m3cHttp(stripos($regPost['header'], 'Cache-Control: no-store') !== false, 'trial auto-post page sends Cache-Control no-store');
m3cHttp(stripos($regPost['header'], 'Referrer-Policy: no-referrer') !== false, 'trial auto-post page sends Referrer-Policy no-referrer');
m3cHttp(str_contains($regPost['body'], 'name="referrer" content="no-referrer"'), 'trial auto-post page includes a no-referrer meta tag');
m3cHttp(preg_match('/name="token" value="([^"]+)"/', $regPost['body'], $regTokenMatch) === 1, 'trial auto-post carries the token in the form body');
m3cHttp($regPost['location'] === '' || !str_contains($regPost['location'], 'token='), 'trial auto-post Location does not contain the token');

proc_terminate($process);
proc_close($process);

$pastConfig = sys_get_temp_dir() . '/rb-m3c-http-cutoff-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($pastConfig, "<?php\nreturn " . var_export([
    'db' => ['host' => $host, 'name' => $name, 'user' => $user, 'pass' => $pass],
    'auth' => [
        'password_reset_secret' => $resetSecret,
        'legacy_query_token_until' => (string) (time() - 10),
        'consumer_base_url' => 'https://ronbelisle.example.invalid',
        'allow_dev_origins' => true,
    ],
    'stripe' => [
        'calcforadvisors_auth_secret' => 'm3c-http-advisor-secret-not-for-production',
        'calcforadvisors_base_url' => 'https://calcforadvisors.example.invalid',
    ],
], true) . ";\n");
$pastPort = 18760;
$pastLog = sys_get_temp_dir() . '/rb-m3c-http-cutoff-server-' . bin2hex(random_bytes(4)) . '.log';
$pastProc = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $sessionDir, '-S', '127.0.0.1:' . $pastPort, '-t', $root],
    [0 => ['pipe', 'r'], 1 => ['file', $pastLog, 'w'], 2 => ['file', $pastLog, 'a']],
    $pastPipes,
    $root,
    [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'RB_CONFIG_FILE' => $pastConfig,
        'RB_AUTH_RATE_DIR' => $rateDir,
    ]
);
m3cHttp(is_resource($pastProc), 'cutoff HTTP test server started');
usleep(250000);
$pastBase = 'http://127.0.0.1:' . $pastPort;
$freshQueryToken = rb_password_token_create($consumerEmail, password_hash('HttpConsumer2', PASSWORD_DEFAULT), 'consumer-password', $resetSecret, 3600);
$afterCutoff = m3cReq($pastBase . '/auth/reset-password.php?token=' . rawurlencode($freshQueryToken), [
    'cookie' => tempnam(sys_get_temp_dir(), 'cut'),
]);
m3cHttp($afterCutoff['status'] === 302 && $afterCutoff['location'] === '/auth/reset-password.php', 'query token is refused after the cutoff even if the token itself is unexpired');
$afterForm = m3cReq($pastBase . '/auth/reset-password.php', ['cookie' => tempnam(sys_get_temp_dir(), 'cuf')]);
m3cHttp(!str_contains($afterForm['body'], 'name="password"'), 'refused query token does not open the password form');
proc_terminate($pastProc);
proc_close($pastProc);
unlink($pastConfig);
if (is_file($pastLog)) {
    unlink($pastLog);
}
foreach (glob($mailDir . '/*') ?: [] as $file) {
    unlink($file);
}
rmdir($mailDir);
foreach (glob($sessionDir . '/*') ?: [] as $file) {
    unlink($file);
}
rmdir($sessionDir);
unlink($configPath);
if (is_file($serverLog)) {
    unlink($serverLog);
}
@unlink($cookie);
@unlink($legacyCookie);
@unlink($reuseCookie);
@unlink($expCookie);
$fixture['cleanup']();

echo "M3c token HTTP tests passed ({$checks} checks).\n";
