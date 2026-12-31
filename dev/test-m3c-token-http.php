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
        auth_session_version INT UNSIGNED NOT NULL DEFAULT 1
    )",
] as $sql) {
    m3cHttp($db->query($sql) === true, 'HTTP test schema');
}

$consumerEmail = 'm3c-http-consumer@example.invalid';
$consumerPass = 'HttpConsumer1';
$consumerHash = password_hash($consumerPass, PASSWORD_DEFAULT);
$stmt = $db->prepare('INSERT INTO users (email, password_hash, full_name) VALUES (?, ?, ?)');
$consumerName = 'M3c HTTP Consumer';
$stmt->bind_param('sss', $consumerEmail, $consumerHash, $consumerName);
$stmt->execute();
$stmt->close();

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
$bridgeToken = rb_bridge_token_create(1, time() + 3600, 1, 'm3c-http-advisor-secret-not-for-production');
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
m3cHttp($handoffBridge['status'] === 302 && !str_contains($handoffBridge['location'], 'token='), 'bridge handoff redirect Location has no token');
m3cHttp(stripos($handoffBridge['header'], 'Cache-Control: no-store') !== false, 'bridge handoff response is no-store');
$refererBridge = m3cReq($base . '/calcforadvisors-bridge.php', [
    'cookie' => tempnam(sys_get_temp_dir(), 'brf'),
    'headers' => ['Referer: https://calcforadvisors.example.invalid/account.php'],
    'post' => http_build_query(['token' => $bridgeToken, 'redirect' => '/rmd-impact/', 'rb_bridge_handoff' => '1']),
]);
m3cHttp($refererBridge['status'] === 302 && !str_contains($refererBridge['location'], 'token='), 'bridge handoff accepts an allowlisted Referer when Origin is absent');

proc_terminate($process);
proc_close($process);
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
