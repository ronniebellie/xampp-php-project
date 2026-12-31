<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/dev/m1_test_guard.php';
rb_m1_guard_before_sql();

$checks = 0;
function m1http(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$fixture = rb_m1_open_disposable_database();
fwrite(STDOUT, 'M1 HTTP disposable database: ' . $fixture['name'] . "\n");
$host = $fixture['host'];
$name = $fixture['name'];
$user = $fixture['user'];
$pass = $fixture['pass'];
$rateDir = $fixture['rate_dir'];

mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($host, $user, $pass, $name);
if ($db->connect_error) {
    throw new RuntimeException('Disposable M1 HTTP database connection failed.');
}
$db->set_charset('utf8mb4');
m1http(str_starts_with($name, 'rb_m1_test_'), 'HTTP tests use a disposable database');

$sharedRateDir = sys_get_temp_dir() . '/rb-auth-attempts';
$sharedMarker = $sharedRateDir . '/m1-shared-marker-' . bin2hex(random_bytes(4));
$sharedDirExisted = is_dir($sharedRateDir);
if (!$sharedDirExisted) {
    mkdir($sharedRateDir, 0700);
}
file_put_contents($sharedMarker, 'keep');

foreach ([
    "CREATE TABLE schema_migrations (migration_name VARCHAR(191) NOT NULL PRIMARY KEY)",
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
        stripe_customer_id VARCHAR(255) NULL,
        stripe_subscription_id VARCHAR(255) NULL,
        stripe_subscription_status VARCHAR(64) NULL,
        trial_ends_at DATETIME NULL,
        access_ends_at DATETIME NULL,
        trial_used_at DATETIME NULL,
        past_due_started_at DATETIME NULL,
        portal_slug VARCHAR(64) NULL,
        cancel_at_period_end INT NOT NULL DEFAULT 0,
        last_stripe_event_created INT NULL,
        auth_session_version INT UNSIGNED NOT NULL DEFAULT 1
    )",
    "CREATE TABLE calcforadvisors_scenarios (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        subscriber_id INT UNSIGNED NOT NULL,
        calculator_type VARCHAR(64) NOT NULL,
        scenario_name VARCHAR(100) NOT NULL,
        scenario_data TEXT NULL,
        created_at DATETIME NULL,
        updated_at DATETIME NULL
    )",
    "CREATE TABLE bridge_token_redemptions (
        token_hash CHAR(64) NOT NULL PRIMARY KEY,
        redeemed_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL
    )",
] as $sql) {
    m1http($db->query($sql) === true, 'HTTP test schema: ' . substr($sql, 0, 40));
}

$consumerEmail = 'm1-http-consumer@example.invalid';
$advisorEmail = 'm1-http-advisor@example.invalid';
$consumerPass = 'HttpConsumer1';
$advisorPass = 'HttpAdvisor1';
$consumerHash = password_hash($consumerPass, PASSWORD_DEFAULT);
$advisorHash = password_hash($advisorPass, PASSWORD_DEFAULT);
$stmt = $db->prepare('INSERT INTO users (email, password_hash, full_name) VALUES (?, ?, ?)');
$consumerName = 'M1 HTTP Consumer';
$stmt->bind_param('sss', $consumerEmail, $consumerHash, $consumerName);
$stmt->execute();
$stmt->close();
$stmt = $db->prepare('INSERT INTO calcforadvisors_subscribers (email, password_hash, plan, status) VALUES (?, ?, ?, ?)');
$plan = 'monthly';
$status = 'active';
$stmt->bind_param('ssss', $advisorEmail, $advisorHash, $plan, $status);
$stmt->execute();
$advisorId = (int) $stmt->insert_id;
$stmt->close();

$mailDir = sys_get_temp_dir() . '/rb-m1-http-mail-' . bin2hex(random_bytes(4));
mkdir($mailDir, 0700);
$sessionDir = sys_get_temp_dir() . '/rb-m1-http-sess-' . bin2hex(random_bytes(4));
mkdir($sessionDir, 0700);
$configPath = sys_get_temp_dir() . '/rb-m1-http-config-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($configPath, "<?php\nreturn " . var_export([
    'db' => ['host' => $host, 'name' => $name, 'user' => $user, 'pass' => $pass],
    'auth' => [
        'password_reset_secret' => 'm1-http-reset-secret-not-for-production',
        'consumer_base_url' => 'https://ronbelisle.example.invalid',
        'allow_dev_origins' => true,
    ],
    'stripe' => [
        'calcforadvisors_auth_secret' => 'm1-http-advisor-secret-not-for-production',
        'calcforadvisors_base_url' => 'https://calcforadvisors.example.invalid',
    ],
    'email' => [
        'transport' => 'log',
        'from' => 'noreply@example.invalid',
        'from_name' => 'M1 HTTP Test',
        'log_dir' => $mailDir,
    ],
], true) . ";\n");

$port = 18749;
$serverLog = sys_get_temp_dir() . '/rb-m1-http-server-' . bin2hex(random_bytes(4)) . '.log';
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
m1http(is_resource($process), 'local HTTP test server started');
usleep(250000);
$base = 'http://127.0.0.1:' . $port;

function m1req(string $url, array $opts = []): array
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
    return ['status' => $status, 'body' => $body, 'location' => $location];
}

function m1csrf(string $html): string
{
    return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

function m1mail_body(string $mailDir, string $email): string
{
    $path = $mailDir . '/' . hash('sha256', strtolower($email)) . '.json';
    if (!is_file($path)) {
        return '';
    }
    $payload = json_decode((string) file_get_contents($path), true);
    return is_array($payload) ? (string) ($payload['body'] ?? '') : '';
}

$spoofHeaders = ['Host: evil.example.invalid', 'X-Forwarded-Host: forwarded.example.invalid'];

$consumerForgotCookie = tempnam(sys_get_temp_dir(), 'cf');
$consumerForgotPage = m1req($base . '/auth/forgot-password.php', ['cookie' => $consumerForgotCookie, 'headers' => $spoofHeaders]);
$consumerForgotPost = m1req($base . '/auth/forgot-password.php', [
    'cookie' => $consumerForgotCookie,
    'headers' => $spoofHeaders,
    'post' => http_build_query(['csrf_token' => m1csrf($consumerForgotPage['body']), 'email' => $consumerEmail]),
]);
$consumerMail = m1mail_body($mailDir, $consumerEmail);
m1http($consumerForgotPost['status'] === 200, 'consumer forgot-password accepts a spoofed-host request');
m1http(str_contains($consumerMail, 'https://ronbelisle.example.invalid/auth/reset-password.php#token='), 'consumer reset email uses the configured origin');
m1http(!str_contains($consumerMail, 'reset-password.php?token='), 'consumer reset email keeps the token out of the query string');
m1http(!str_contains($consumerMail, 'evil.example.invalid') && !str_contains($consumerMail, 'forwarded.example.invalid'), 'consumer reset email ignores Host and forwarded-host');
m1http(!str_contains($consumerForgotPost['body'], 'reset-password.php?token='), 'consumer reset token is not shown in the public response');

$advisorForgotCookie = tempnam(sys_get_temp_dir(), 'af');
$advisorForgotPage = m1req($base . '/calcforadvisors/request-set-password.php', ['cookie' => $advisorForgotCookie, 'headers' => $spoofHeaders]);
$advisorForgotPost = m1req($base . '/calcforadvisors/request-set-password.php', [
    'cookie' => $advisorForgotCookie,
    'headers' => $spoofHeaders,
    'post' => http_build_query(['csrf_token' => m1csrf($advisorForgotPage['body']), 'email' => $advisorEmail]),
]);
$advisorMail = m1mail_body($mailDir, $advisorEmail);
m1http($advisorForgotPost['status'] === 200, 'advisor reset request accepts a spoofed-host request');
m1http(str_contains($advisorMail, 'https://calcforadvisors.example.invalid/set-password.php#token='), 'advisor reset email uses the configured origin');
m1http(!str_contains($advisorMail, 'set-password.php?token='), 'advisor reset email keeps the token out of the query string');
m1http(!str_contains($advisorMail, 'evil.example.invalid') && !str_contains($advisorMail, 'forwarded.example.invalid'), 'advisor reset email ignores Host and forwarded-host');

$advisorCookie = tempnam(sys_get_temp_dir(), 'ad');
$advisorLoginPage = m1req($base . '/calcforadvisors/login.php', ['cookie' => $advisorCookie]);
$advisorLogin = m1req($base . '/calcforadvisors/login.php', [
    'cookie' => $advisorCookie,
    'post' => http_build_query(['csrf_token' => m1csrf($advisorLoginPage['body']), 'email' => $advisorEmail, 'password' => $advisorPass]),
]);
m1http($advisorLogin['status'] === 302 && str_contains($advisorLogin['location'], 'account.php'), 'advisor login succeeds');

$currentBridge = m1req($base . '/calcforadvisors/get-calc-bridge-token.php', ['cookie' => $advisorCookie]);
m1http($currentBridge['status'] === 200 && str_contains($currentBridge['body'], 'calcforadvisors-bridge.php') && !str_contains($currentBridge['location'], 'token='), 'current advisor session receives a bridge token without a Location token');
m1http(preg_match('/name="token" value="([^"]+)"/', $currentBridge['body'], $bridgeMatch) === 1, 'bridge handoff posts the token');
$preChangeToken = html_entity_decode($bridgeMatch[1], ENT_QUOTES, 'UTF-8');
$bridgeCookie = tempnam(sys_get_temp_dir(), 'br');
$bridgeRedeem = m1req($base . '/calcforadvisors-bridge.php', ['cookie' => $bridgeCookie, 'headers' => ['Origin: https://calcforadvisors.example.invalid'], 'post' => http_build_query(['token' => $preChangeToken, 'redirect' => '/rmd-impact/', 'rb_bridge_handoff' => '1'])]);
m1http($bridgeRedeem['status'] === 302 && str_contains($bridgeRedeem['location'], '/rmd-impact/') && !str_contains($bridgeRedeem['location'], 'token='), 'current bridge token is redeemed');
$currentApi = m1req($base . '/api/load_scenarios.php?calculator_type=ss-gap', ['cookie' => $bridgeCookie]);
$currentApiJson = json_decode($currentApi['body'], true);
m1http($currentApi['status'] === 200 && !empty($currentApiJson['success']), 'current bridged session can use the calculator API');

$issuedBeforeChange = m1req($base . '/calcforadvisors/get-calc-bridge-token.php', ['cookie' => $advisorCookie]);
m1http(preg_match('/name="token" value="([^"]+)"/', $issuedBeforeChange['body'], $issuedMatch) === 1, 'bridge token issued before password change');
$issuedBeforeChangeToken = html_entity_decode($issuedMatch[1], ENT_QUOTES, 'UTF-8');
$newAdvisorHash = password_hash('HttpAdvisor2', PASSWORD_DEFAULT);
$bump = $db->prepare('UPDATE calcforadvisors_subscribers SET password_hash = ?, auth_session_version = auth_session_version + 1 WHERE id = ?');
$bump->bind_param('si', $newAdvisorHash, $advisorId);
m1http($bump->execute() && $bump->affected_rows === 1, 'advisor password change bumps the session version');
$bump->close();

$staleBridge = m1req($base . '/calcforadvisors/get-calc-bridge-token.php', ['cookie' => $advisorCookie]);
m1http($staleBridge['status'] === 302 && str_contains($staleBridge['location'], 'login.php'), 'stale advisor session cannot request a bridge token');
m1http(!str_contains($staleBridge['location'], 'token='), 'stale advisor session does not receive a bridge token');

$staleAccount = m1req($base . '/calcforadvisors/account.php', ['cookie' => $advisorCookie]);
m1http($staleAccount['status'] === 302 && str_contains($staleAccount['location'], 'login.php'), 'stale advisor session is rejected on the account page');

$replayCookie = tempnam(sys_get_temp_dir(), 'rp');
$replay = m1req($base . '/calcforadvisors-bridge.php', ['cookie' => $replayCookie, 'headers' => ['Origin: https://calcforadvisors.example.invalid'], 'post' => http_build_query(['token' => $issuedBeforeChangeToken, 'redirect' => '/rmd-impact/', 'rb_bridge_handoff' => '1'])]);
m1http($replay['status'] === 302 && str_contains($replay['location'], 'bridge_invalid') && !str_contains($replay['location'], 'token='), 'bridge token issued before a password change is rejected afterward');
$replayApi = m1req($base . '/api/load_scenarios.php?calculator_type=ss-gap', ['cookie' => $replayCookie]);
m1http(str_contains($replayApi['body'], 'Not logged in'), 'rejected bridge redemption does not create a calculator session');

$staleApi = m1req($base . '/api/load_scenarios.php?calculator_type=ss-gap', ['cookie' => $bridgeCookie]);
m1http(str_contains($staleApi['body'], 'Not logged in'), 'invalidated bridged session is rejected on the calculator API');
$staleSave = m1req($base . '/api/save_scenario.php', [
    'cookie' => $bridgeCookie,
    'headers' => ['Content-Type: application/json'],
    'post' => json_encode([
        'calculator_type' => 'ss-gap',
        'scenario_name' => 'M1 HTTP fixture',
        'scenario_data' => ['balance' => 1],
    ]),
]);
$staleSaveJson = json_decode($staleSave['body'], true);
m1http(!is_array($staleSaveJson) || empty($staleSaveJson['success']), 'invalidated bridged session cannot save calculator scenarios');

proc_terminate($process);
proc_close($process);
m1http(is_file($sharedMarker) && file_get_contents($sharedMarker) === 'keep', 'HTTP tests leave the shared rate-limit directory untouched');
unlink($sharedMarker);
if (!$sharedDirExisted && is_dir($sharedRateDir) && !(glob($sharedRateDir . '/*') ?: [])) {
    rmdir($sharedRateDir);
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

$fixture['cleanup']();
echo "M1 HTTP tests passed ({$checks} checks).\n";
