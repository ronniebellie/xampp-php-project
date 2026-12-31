<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/dev/m1_test_guard.php';
rb_m1_guard_before_sql();

$checks = 0;
function m1check(bool $ok, string $message): void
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
    throw new RuntimeException('Disposable M1 database connection failed.');
}
$db->set_charset('utf8mb4');

$engine = (string) $db->query('SELECT VERSION()')->fetch_row()[0];
m1check($engine !== '', 'database engine version is available');
m1check(str_starts_with($name, 'rb_m1_test_'), 'privacy tests use a disposable database');
$grants = [];
$grantResult = $db->query('SHOW GRANTS');
while ($grantResult && ($row = $grantResult->fetch_row())) {
    $grants[] = $row[0];
}
$grantText = implode("\n", $grants);
$otherDatabaseGrant = false;
foreach ($grants as $grant) {
    if (preg_match('/ ON `?([^`.\s]+)`?\.\* /', $grant, $match) && $match[1] !== '*' && $match[1] !== $name) {
        $otherDatabaseGrant = true;
    }
}
m1check(str_contains($grantText, 'ON `' . $name . '`.*') && !$otherDatabaseGrant, 'privacy test credentials are limited to the disposable database');
$foreign = @new mysqli($host, $user, $pass, 'rb_m1_privacy_test');
m1check($foreign->connect_error !== null && $foreign->connect_error !== '', 'privacy test credentials cannot open another local database');

m1check($db->query("CREATE TABLE schema_migrations (migration_name VARCHAR(191) NOT NULL PRIMARY KEY) ENGINE=InnoDB") === true, 'schema_migrations table');
m1check($db->query("CREATE TABLE users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(255) NULL,
    subscription_status VARCHAR(32) NOT NULL DEFAULT 'free',
    last_login DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB") === true, 'users table');
m1check($db->query("CREATE TABLE calcforadvisors_subscribers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NULL,
    plan VARCHAR(32) NOT NULL DEFAULT 'monthly',
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB") === true, 'advisor table');

$migration = file_get_contents($root . '/sql/migrations/20261219_001_auth_session_version_up.sql');
m1check(is_string($migration) && $migration !== '', 'session version migration is present');
m1check($db->multi_query($migration) === true, 'session version migration applies');
do {
    if ($result = $db->store_result()) {
        $result->free();
    }
} while ($db->more_results() && $db->next_result());
m1check($db->errno === 0, 'session version migration finished without error');
m1check($db->multi_query($migration) === true, 'session version migration is safe to reapply');
do {
    if ($result = $db->store_result()) {
        $result->free();
    }
} while ($db->more_results() && $db->next_result());
m1check($db->errno === 0, 'reapplied session version migration finished without error');

$consumerEmail = 'm1-consumer@example.invalid';
$advisorEmail = 'm1-advisor@example.invalid';
$consumerHash = password_hash('ConsumerPass1', PASSWORD_DEFAULT);
$advisorHash = password_hash('AdvisorPass1', PASSWORD_DEFAULT);
$stmt = $db->prepare('INSERT INTO users (email, password_hash, full_name) VALUES (?, ?, ?)');
$consumerName = 'M1 Consumer';
$stmt->bind_param('sss', $consumerEmail, $consumerHash, $consumerName);
$stmt->execute();
$consumerId = (int) $stmt->insert_id;
$stmt->close();
$stmt = $db->prepare('INSERT INTO calcforadvisors_subscribers (email, password_hash, plan, status) VALUES (?, ?, ?, ?)');
$plan = 'monthly';
$status = 'active';
$stmt->bind_param('ssss', $advisorEmail, $advisorHash, $plan, $status);
$stmt->execute();
$advisorId = (int) $stmt->insert_id;
$stmt->close();

$adminConsumer = file_get_contents($root . '/admin/user-passwords.php');
$adminAdvisor = file_get_contents($root . '/admin/calcforadvisors-passwords.php');
m1check(is_string($adminConsumer) && is_string($adminAdvisor), 'admin account pages readable');
m1check(!str_contains($adminConsumer, 'password_hash') && !str_contains($adminConsumer, 'name="password"'), 'consumer admin page cannot replace passwords');
m1check(!str_contains($adminAdvisor, 'SET password_hash') && !str_contains($adminAdvisor, 'name="password"'), 'advisor admin page cannot replace passwords');
m1check(str_contains($adminConsumer, "REQUEST_METHOD'] === 'POST'") && str_contains($adminConsumer, 'http_response_code(405)'), 'consumer admin POST is rejected');
m1check(str_contains($adminAdvisor, "REQUEST_METHOD'] === 'POST'") && str_contains($adminAdvisor, 'http_response_code(405)'), 'advisor admin POST is rejected');
m1check(!str_contains($adminConsumer, 'reset-password.php?token') && !str_contains($adminAdvisor, 'set-password.php?token') && !str_contains($adminConsumer, 'name="token"') && !str_contains($adminAdvisor, 'name="token"'), 'admin pages do not expose reset tokens');

$before = $db->query('SELECT password_hash FROM users WHERE id = ' . $consumerId)->fetch_row()[0];
m1check($before === $consumerHash, 'fictitious consumer hash unchanged before admin checks');

$mailDir = sys_get_temp_dir() . '/rb-m1-mail-' . bin2hex(random_bytes(6));
mkdir($mailDir, 0700);
$configPath = sys_get_temp_dir() . '/rb-m1-config-' . bin2hex(random_bytes(6)) . '.php';
file_put_contents($configPath, "<?php\nreturn " . var_export([
    'db' => ['host' => $host, 'name' => $name, 'user' => $user, 'pass' => $pass],
    'auth' => [
        'password_reset_secret' => 'm1-test-reset-secret-not-for-production',
        'consumer_base_url' => 'https://ronbelisle.example.invalid',
        'allow_dev_origins' => true,
    ],
    'stripe' => [
        'calcforadvisors_auth_secret' => 'm1-test-advisor-secret-not-for-production',
        'calcforadvisors_base_url' => 'https://calcforadvisors.example.invalid',
    ],
    'email' => [
        'transport' => 'log',
        'from' => 'noreply@example.invalid',
        'from_name' => 'M1 Test',
        'log_dir' => $mailDir,
    ],
], true) . ";\n");

$issue = static function (string $email, string $product) use ($configPath, $root, $rateDir): array {
    $code = 'putenv("RB_CONFIG_FILE=' . $configPath . '"); putenv("RB_MAIL_ALLOW_LOG=1"); putenv("RB_AUTH_RATE_DIR=' . $rateDir . '");'
        . ' $_SERVER["REMOTE_ADDR"]="127.0.0.1"; $_SERVER["HTTP_HOST"]="evil.example.invalid"; $_SERVER["HTTP_X_FORWARDED_HOST"]="forwarded.example.invalid";'
        . ' require ' . var_export($root . '/includes/db_config.php', true) . ';'
        . ' require ' . var_export($root . '/includes/password_reset_request.php', true) . ';'
        . ' $ok = rb_password_reset_issue($conn, ' . var_export($email, true) . ', ' . var_export($product, true) . ');'
        . ' echo $ok ? "issued" : "failed";';
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
    return ['ok' => trim((string) $output) === 'issued'];
};

m1check($issue($consumerEmail, 'consumer')['ok'], 'consumer reset email is issued');
m1check($issue($advisorEmail, 'advisor')['ok'], 'advisor reset email is issued');
m1check($issue('missing@example.invalid', 'consumer')['ok'], 'unknown email still returns the generic success path');

$consumerMail = $mailDir . '/' . hash('sha256', $consumerEmail) . '.json';
$advisorMail = $mailDir . '/' . hash('sha256', $advisorEmail) . '.json';
m1check(is_file($consumerMail) && is_file($advisorMail), 'reset messages were written to the registered-address mailbox');
$consumerPayload = json_decode((string) file_get_contents($consumerMail), true);
$advisorPayload = json_decode((string) file_get_contents($advisorMail), true);
m1check(($consumerPayload['to'] ?? '') === $consumerEmail, 'consumer reset goes to the registered email');
m1check(($advisorPayload['to'] ?? '') === $advisorEmail, 'advisor reset goes to the registered email');
preg_match('/token=([^\\s]+)/', (string) ($consumerPayload['body'] ?? ''), $consumerMatch);
preg_match('/token=([^\\s]+)/', (string) ($advisorPayload['body'] ?? ''), $advisorMatch);
$consumerToken = isset($consumerMatch[1]) ? rawurldecode($consumerMatch[1]) : '';
$advisorToken = isset($advisorMatch[1]) ? rawurldecode($advisorMatch[1]) : '';
m1check($consumerToken !== '' && $advisorToken !== '', 'reset messages contain a token for the subscriber');
m1check(str_contains((string) ($consumerPayload['body'] ?? ''), 'https://ronbelisle.example.invalid/auth/reset-password.php#token='), 'consumer reset link uses the configured origin');
m1check(!str_contains((string) ($consumerPayload['body'] ?? ''), 'reset-password.php?token='), 'consumer reset link does not put the token in the query string');
m1check(!str_contains((string) ($consumerPayload['body'] ?? ''), 'evil.example.invalid') && !str_contains((string) ($consumerPayload['body'] ?? ''), 'forwarded.example.invalid'), 'consumer reset link ignores Host and forwarded-host');
m1check(str_contains((string) ($advisorPayload['body'] ?? ''), 'https://calcforadvisors.example.invalid/set-password.php#token='), 'advisor reset link uses the configured origin');
m1check(!str_contains((string) ($advisorPayload['body'] ?? ''), 'set-password.php?token='), 'advisor reset link does not put the token in the query string');
m1check(!str_contains((string) ($advisorPayload['body'] ?? ''), 'evil.example.invalid') && !str_contains((string) ($advisorPayload['body'] ?? ''), 'forwarded.example.invalid'), 'advisor reset link ignores Host and forwarded-host');

$missingOriginConfig = sys_get_temp_dir() . '/rb-m1-missing-origin-' . bin2hex(random_bytes(6)) . '.php';
file_put_contents($missingOriginConfig, "<?php\nreturn " . var_export([
    'db' => ['host' => $host, 'name' => $name, 'user' => $user, 'pass' => $pass],
    'auth' => ['password_reset_secret' => 'm1-test-reset-secret-not-for-production'],
    'stripe' => [
        'calcforadvisors_auth_secret' => 'm1-test-advisor-secret-not-for-production',
        'calcforadvisors_base_url' => 'https://calcforadvisors.example.invalid',
    ],
    'email' => [
        'transport' => 'log',
        'from' => 'noreply@example.invalid',
        'from_name' => 'M1 Test',
        'log_dir' => $mailDir,
    ],
], true) . ";\n");
$missingOriginIssue = static function (string $email, string $product) use ($missingOriginConfig, $root, $rateDir): bool {
    $code = 'putenv("RB_CONFIG_FILE=' . $missingOriginConfig . '"); putenv("RB_MAIL_ALLOW_LOG=1"); putenv("RB_AUTH_RATE_DIR=' . $rateDir . '");'
        . ' $_SERVER["REMOTE_ADDR"]="127.0.0.1"; $_SERVER["HTTP_HOST"]="ronbelisle.com";'
        . ' require ' . var_export($root . '/includes/db_config.php', true) . ';'
        . ' require ' . var_export($root . '/includes/password_reset_request.php', true) . ';'
        . ' echo rb_password_reset_issue($conn, ' . var_export($email, true) . ', ' . var_export($product, true) . ') ? "issued" : "failed";';
    return trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code))) === 'issued';
};
m1check(!$missingOriginIssue($consumerEmail, 'consumer'), 'consumer reset fails closed without a configured origin');
m1check(!$missingOriginIssue($advisorEmail, 'advisor'), 'advisor reset fails closed without an allowed configured origin');
unlink($missingOriginConfig);

require_once $root . '/includes/password_tokens.php';
$consumerExpiry = (int) explode('.', $consumerToken)[2];
m1check(rb_password_token_verify($consumerToken, $consumerHash, 'consumer-password', 'm1-test-reset-secret-not-for-production', $consumerExpiry - 1), 'unexpired consumer token verifies');
m1check(!rb_password_token_verify($consumerToken, $consumerHash, 'consumer-password', 'm1-test-reset-secret-not-for-production', $consumerExpiry), 'consumer token expires at the expiry timestamp');
$advisorExpiry = (int) explode('.', $advisorToken)[2];
m1check(!rb_password_token_verify($advisorToken, $advisorHash, 'advisor-password', 'm1-test-advisor-secret-not-for-production', $advisorExpiry + 1), 'advisor token expires');

$newConsumerHash = password_hash('ConsumerPass2', PASSWORD_DEFAULT);
m1check(rb_password_token_redeem($db, 'users', $consumerId, $consumerHash, $newConsumerHash), 'first consumer redemption succeeds');
m1check(!rb_password_token_redeem($db, 'users', $consumerId, $consumerHash, password_hash('ConsumerPass3', PASSWORD_DEFAULT)), 'consumer token reuse fails');
$newAdvisorHash = password_hash('AdvisorPass2', PASSWORD_DEFAULT);
m1check(rb_password_token_redeem($db, 'calcforadvisors_subscribers', $advisorId, $advisorHash, $newAdvisorHash), 'first advisor redemption succeeds');
m1check(!rb_password_token_redeem($db, 'calcforadvisors_subscribers', $advisorId, $advisorHash, password_hash('AdvisorPass3', PASSWORD_DEFAULT)), 'advisor token reuse fails');

$sessionDir = sys_get_temp_dir() . '/rb-m1-session-' . bin2hex(random_bytes(6));
mkdir($sessionDir, 0700);
ini_set('session.save_path', $sessionDir);
require_once $root . '/includes/session_bootstrap.php';
require_once $root . '/includes/session_version.php';
rb_session_start();
$_SESSION['user_id'] = $consumerId;
rb_auth_bind_consumer_session_version($db, $consumerId);
$_SESSION['calcforadvisors_subscriber_id'] = $advisorId;
rb_auth_bind_advisor_session_version($db, $advisorId);
rb_auth_enforce_session_versions($db);
m1check(!empty($_SESSION['user_id']) && !empty($_SESSION['calcforadvisors_subscriber_id']), 'bound sessions remain valid');
m1check(rb_auth_bump_session_version($db, 'users', $consumerId) !== null, 'consumer session version bumps');
m1check(rb_auth_bump_session_version($db, 'calcforadvisors_subscribers', $advisorId) !== null, 'advisor session version bumps');
rb_auth_enforce_session_versions($db);
m1check(empty($_SESSION['user_id']), 'consumer session is rejected after password reset');
m1check(empty($_SESSION['calcforadvisors_subscriber_id']), 'advisor session is rejected after password reset');

$ai = file_get_contents($root . '/api/explain_results.php');
m1check(is_string($ai) && str_contains($ai, 'http_response_code(410)'), 'AI endpoint returns unavailable');
m1check(!str_contains($ai, 'rb_read_api_json') && !str_contains($ai, 'file_get_contents(\'php://input\')') && !str_contains($ai, 'curl_init') && !str_contains($ai, 'openai') && !str_contains($ai, 'anthropic'), 'AI endpoint does not read payloads or contact providers');

$server = '127.0.0.1:18741';
$descriptor = [0 => ['pipe', 'r'], 1 => ['file', '/tmp/rb-m1-ai-server.log', 'w'], 2 => ['file', '/tmp/rb-m1-ai-server.log', 'a']];
$process = proc_open([PHP_BINARY, '-S', $server, '-t', $root], $descriptor, $pipes, $root);
m1check(is_resource($process), 'local AI rejection server started');
usleep(250000);
$ch = curl_init('http://' . $server . '/api/explain_results.php');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode([
        'calculator_type' => 'roth-conversion',
        'results_summary' => 'Fictitious balance 12345 and tax 678 for M1 rejection testing.',
    ]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 5,
]);
$body = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
proc_terminate($process);
proc_close($process);
m1check($status === 410, 'direct AI request is rejected');
m1check(is_string($body) && str_contains($body, 'Personalized AI explanations are unavailable'), 'AI rejection does not process the financial payload');
m1check(!str_contains((string) file_get_contents('/tmp/rb-m1-ai-server.log'), 'api.openai.com') && !str_contains((string) file_get_contents('/tmp/rb-m1-ai-server.log'), 'api.anthropic.com'), 'AI rejection makes no provider call');

m1check(str_contains((string) file_get_contents($root . '/roth-conv/index.php'), 'result-takeaway'), 'Roth local takeaway markup remains');
m1check(str_contains((string) file_get_contents($root . '/ss-gap/index.php'), 'id="interpretation"'), 'Social Security local interpretation remains');
m1check(str_contains((string) file_get_contents($root . '/roth-conv/calculator.js'), 'rbExplainFetch'), 'calculator explain wiring remains for a later reviewed restoration');

require_once $root . '/includes/bridge_security.php';
$bridgeSecret = 'm1-test-advisor-secret-not-for-production';
$bridgeToken = rb_bridge_token_create($advisorId, time() + 3600, 1, $bridgeSecret);
$parsedBridge = rb_bridge_token_parse($bridgeToken, $bridgeSecret);
m1check(is_array($parsedBridge) && $parsedBridge['id'] === $advisorId && $parsedBridge['session_version'] === 1, 'bridge token carries the session version');
m1check(rb_bridge_token_parse(base64_encode((string) $advisorId) . '.' . base64_encode((string) (time() + 3600)) . '.' . str_repeat('a', 64), $bridgeSecret) === null, 'legacy bridge tokens without a session version are rejected');

foreach (glob($mailDir . '/*') ?: [] as $file) {
    unlink($file);
}
rmdir($mailDir);
unlink($configPath);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
foreach (glob($sessionDir . '/*') ?: [] as $file) {
    unlink($file);
}
rmdir($sessionDir);

$fixture['cleanup']();
echo "M1 privacy tests passed ({$checks} checks) on {$engine}.\n";
