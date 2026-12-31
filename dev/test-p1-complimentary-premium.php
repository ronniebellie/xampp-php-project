<?php
/**
 * P1 complimentary Calculator Premium and Journey Premium.
 * Uses a disposable database. Does not grant access to any real person.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/dev/p1_test_guard.php';
rb_p1_guard_before_sql();

putenv('RB_JOURNEY_STRIPE_MONTHLY_PRICE_ID=price_journey_monthly_test');

$checks = 0;
function p1check(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function p1apply_sql(mysqli $db, string $sql): void
{
    if ($db->multi_query($sql) !== true) {
        throw new RuntimeException('SQL batch failed: ' . $db->error);
    }
    do {
        if ($result = $db->store_result()) {
            $result->free();
        }
    } while ($db->more_results() && $db->next_result());
    if ($db->errno) {
        throw new RuntimeException('SQL batch finished with error: ' . $db->error);
    }
}

$fixture = rb_p1_open_disposable_database();
$host = $fixture['host'];
$name = $fixture['name'];
$user = $fixture['user'];
$pass = $fixture['pass'];
$rateDir = $fixture['rate_dir'];

mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($host, $user, $pass, $name);
if ($db->connect_error) {
    throw new RuntimeException('Disposable P1 database connection failed.');
}
$db->set_charset('utf8mb4');
p1check(str_starts_with($name, 'rb_p1_test_'), 'P1 tests use a disposable database');

foreach ([
    "CREATE TABLE users (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        full_name VARCHAR(255) NULL,
        subscription_status VARCHAR(32) NOT NULL DEFAULT 'free',
        subscription_end_date DATETIME NULL,
        stripe_subscription_id VARCHAR(255) NULL,
        last_login DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        auth_session_version INT UNSIGNED NOT NULL DEFAULT 1
    ) ENGINE=InnoDB",
    "CREATE TABLE consumer_subscriptions (
        id INT NOT NULL PRIMARY KEY,
        stripe_customer_id VARCHAR(255) NULL UNIQUE,
        stripe_subscription_id VARCHAR(255) NULL UNIQUE,
        stripe_subscription_created BIGINT NULL,
        stripe_subscription_status VARCHAR(30) NOT NULL DEFAULT '',
        status VARCHAR(30) NOT NULL DEFAULT 'inactive',
        plan VARCHAR(20) NOT NULL DEFAULT 'free',
        cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0,
        trial_ends_at DATETIME NULL,
        access_ends_at DATETIME NULL,
        past_due_started_at DATETIME NULL,
        trial_used_at DATETIME NULL,
        last_stripe_event_created BIGINT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB",
    "CREATE TABLE consumer_webhook_events (
        event_id VARCHAR(255) PRIMARY KEY,
        event_type VARCHAR(100) NOT NULL,
        processed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB",
    "CREATE TABLE consumer_checkout_sessions (
        request_id CHAR(48) PRIMARY KEY,
        subscriber_id INT NOT NULL,
        stripe_customer_id VARCHAR(255) NOT NULL,
        stripe_session_id VARCHAR(255) NULL UNIQUE,
        plan VARCHAR(20) NOT NULL,
        trial_end BIGINT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB",
    "CREATE TABLE user_product_subscriptions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        product_key VARCHAR(64) NOT NULL,
        stripe_customer_id VARCHAR(255) NULL,
        stripe_subscription_id VARCHAR(255) NOT NULL,
        stripe_price_id VARCHAR(255) NULL,
        stripe_product_id VARCHAR(255) NULL,
        stripe_status VARCHAR(64) NOT NULL DEFAULT '',
        entitlement_status VARCHAR(64) NOT NULL DEFAULT 'none',
        trial_start DATETIME NULL,
        trial_end DATETIME NULL,
        current_period_start DATETIME NULL,
        current_period_end DATETIME NULL,
        cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0,
        canceled_at DATETIME NULL,
        ended_at DATETIME NULL,
        latest_invoice_id VARCHAR(255) NULL,
        last_stripe_event_created BIGINT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uk_ups_stripe_subscription (stripe_subscription_id)
    ) ENGINE=InnoDB",
    "CREATE TABLE scenarios (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        calculator_type VARCHAR(64) NOT NULL,
        scenario_name VARCHAR(100) NOT NULL,
        scenario_data TEXT NULL
    ) ENGINE=InnoDB",
    "CREATE TABLE journey_plans (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        plan_json TEXT NOT NULL
    ) ENGINE=InnoDB",
    "CREATE TABLE budget_entries (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        label VARCHAR(100) NOT NULL,
        amount VARCHAR(32) NOT NULL
    ) ENGINE=InnoDB",
    "CREATE TABLE calcforadvisors_subscribers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NULL,
        plan VARCHAR(32) NOT NULL DEFAULT 'monthly',
        status VARCHAR(32) NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        auth_session_version INT UNSIGNED NOT NULL DEFAULT 1
    ) ENGINE=InnoDB",
    "CREATE TABLE journey_admin_trial_notifications (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        stripe_subscription_id VARCHAR(255) NOT NULL,
        viewed_at DATETIME NULL
    ) ENGINE=InnoDB",
] as $sql) {
    p1check($db->query($sql) === true, 'schema: ' . substr($sql, 13, 40));
}

$migration = (string) file_get_contents($root . '/sql/migrations/20261231_001_complimentary_premium_up.sql');
p1check($migration !== '', 'complimentary migration is present');
p1apply_sql($db, $migration);
p1apply_sql($db, $migration);
p1check((int) $db->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_name='20261231_001_complimentary_premium'")->fetch_row()[0] === 1, 'migration ledger row is unique');

$helperSrc = (string) file_get_contents($root . '/includes/complimentary_premium.php');
$adminSrc = (string) file_get_contents($root . '/admin/complimentary-premium.php');
p1check(!str_contains($helperSrc, 'UPDATE admin_entitlement_audit') && !str_contains($helperSrc, 'DELETE FROM admin_entitlement_audit'), 'audit helper is append-only');
p1check(!str_contains($adminSrc, 'name="password"') && !str_contains($adminSrc, 'password_hash') && !str_contains($adminSrc, 'login-as') && !str_contains($adminSrc, 'FROM scenarios') && !str_contains($adminSrc, 'FROM journey_plans') && !str_contains($adminSrc, 'FROM budget'), 'admin page has no password tools or scenario reads');
p1check(str_contains($adminSrc, 'rb_csrf_validate') && str_contains($adminSrc, "REQUEST_METHOD'] ?? 'GET') === 'POST'"), 'admin mutations require POST and CSRF');
p1check(!str_contains($adminSrc, 'Stripe\\Customer') && !str_contains($helperSrc, 'Customer::create'), 'complimentary grants never create Stripe customers');

require_once $root . '/includes/complimentary_premium.php';
require_once $root . '/includes/consumer_subscription.php';
require_once $root . '/includes/consumer_checkout.php';
require_once $root . '/includes/journey_checkout.php';
require_once $root . '/includes/journey_stripe_sync.php';
require_once $root . '/includes/has_premium_access.php';

$secretScenario = 'P1_SECRET_SCENARIO_BALANCE_987654';
$secretPlan = 'P1_SECRET_JOURNEY_PLAN_INCOME_444';
$secretBudget = 'P1_SECRET_BUDGET_RENT_3210';

$adminEmail = 'p1-admin@example.invalid';
$compEmail = 'p1-comp@example.invalid';
$paidEmail = 'p1-paid@example.invalid';
$legacyEmail = 'p1-legacy@example.invalid';
$freeEmail = 'p1-free@example.invalid';
$journeyEmail = 'p1-journey@example.invalid';
$hash = password_hash('P1TestPass1', PASSWORD_DEFAULT);

$insertUser = $db->prepare('INSERT INTO users (email, password_hash, full_name, subscription_status) VALUES (?, ?, ?, ?)');
foreach ([
    [$adminEmail, 'P1 Admin', 'free'],
    [$compEmail, 'P1 Comp', 'free'],
    [$paidEmail, 'P1 Paid', 'free'],
    [$legacyEmail, 'P1 Legacy', 'premium'],
    [$freeEmail, 'P1 Free', 'free'],
    [$journeyEmail, 'P1 Journey', 'free'],
] as $row) {
    $insertUser->bind_param('ssss', $row[0], $hash, $row[1], $row[2]);
    p1check($insertUser->execute() === true, 'insert ' . $row[0]);
}
$insertUser->close();

$ids = [];
$res = $db->query('SELECT id, email FROM users');
while ($row = $res->fetch_assoc()) {
    $ids[$row['email']] = (int) $row['id'];
}
$res->free();

$adminId = $ids[$adminEmail];
$compId = $ids[$compEmail];
$paidId = $ids[$paidEmail];
$legacyId = $ids[$legacyEmail];
$freeId = $ids[$freeEmail];
$journeyId = $ids[$journeyEmail];

$stmt = $db->prepare('INSERT INTO scenarios (user_id, calculator_type, scenario_name, scenario_data) VALUES (?, ?, ?, ?)');
$calc = 'roth-conv';
$scenarioName = 'Fictional Roth fixture';
$stmt->bind_param('isss', $compId, $calc, $scenarioName, $secretScenario);
p1check($stmt->execute() === true, 'seed fictional calculator scenario');
$stmt->close();
$stmt = $db->prepare('INSERT INTO journey_plans (user_id, plan_json) VALUES (?, ?)');
$stmt->bind_param('is', $compId, $secretPlan);
p1check($stmt->execute() === true, 'seed fictional journey plan');
$stmt->close();
$stmt = $db->prepare('INSERT INTO budget_entries (user_id, label, amount) VALUES (?, ?, ?)');
$budgetLabel = 'Fictional rent';
$stmt->bind_param('iss', $compId, $budgetLabel, $secretBudget);
p1check($stmt->execute() === true, 'seed fictional budget row');
$stmt->close();

p1check(!rb_consumer_has_premium($db, $compId), 'comp user starts without calculator premium');
p1check(!has_journey_premium_access($db, $compId), 'comp user starts without journey premium');
p1check(rb_consumer_has_premium($db, $legacyId), 'legacy manual flag still grants calculator premium');
p1check(!has_journey_premium_access($db, $legacyId), 'legacy calculator flag does not grant journey premium');

$grantCalc = rb_comp_grant($db, $compId, 'calculator', $adminId, $adminEmail, null, 'P1 calculator fixture');
p1check(!empty($grantCalc['ok']), 'grant calculator complimentary');
p1check(rb_consumer_has_premium($db, $compId), 'calculator grant gives calculator premium');
p1check(!has_journey_premium_access($db, $compId), 'calculator grant does not give journey premium');
p1check(rb_consumer_status($db, $compId)['state'] === 'complimentary', 'calculator status is complimentary');

$grantJourney = rb_comp_grant($db, $journeyId, 'journey', $adminId, $adminEmail, gmdate('Y-m-d H:i:s', time() + 86400), 'P1 journey fixture');
p1check(!empty($grantJourney['ok']), 'grant journey complimentary');
p1check(has_journey_premium_access($db, $journeyId), 'journey grant gives journey premium');
p1check(!rb_consumer_has_premium($db, $journeyId), 'journey grant does not give calculator premium');

$dup = rb_comp_grant($db, $compId, 'calculator', $adminId, $adminEmail, null, 'duplicate');
p1check(empty($dup['ok']), 'second active calculator grant is rejected');

$expiredAt = gmdate('Y-m-d H:i:s', time() - 60);
$db->query("UPDATE complimentary_premium_grants SET expires_at = '" . $db->real_escape_string($expiredAt) . "' WHERE user_id = " . $journeyId . " AND product_key = 'journey' AND revoked_at IS NULL");
p1check(!has_journey_premium_access($db, $journeyId), 'expired complimentary grant loses access');
p1check(!empty(rb_comp_revoke($db, $journeyId, 'journey', $adminId, $adminEmail, 'expired cleanup')['ok']) === false, 'expired grant is no longer active to revoke');

$regrant = rb_comp_grant($db, $journeyId, 'journey', $adminId, $adminEmail, null, 'regrant after expiry');
p1check(!empty($regrant['ok']), 'can grant again after expiry');
p1check(has_journey_premium_access($db, $journeyId), 'regranted journey access works');
p1check(!empty(rb_comp_revoke($db, $journeyId, 'journey', $adminId, $adminEmail, 'revoke journey fixture')['ok']), 'revoke journey grant');
p1check(!has_journey_premium_access($db, $journeyId), 'revoked grant loses access');
p1check(rb_consumer_has_premium($db, $compId), 'revoking journey does not remove calculator grant');

$now = time();
$paidSub = 'sub_p1paid' . bin2hex(random_bytes(3));
$paidCus = 'cus_p1paid' . bin2hex(random_bytes(3));
$db->query("INSERT INTO consumer_subscriptions (id, stripe_customer_id, stripe_subscription_id, stripe_subscription_created, stripe_subscription_status, status, plan, access_ends_at, last_stripe_event_created)
    VALUES ({$paidId}, '{$paidCus}', '{$paidSub}', {$now}, 'active', 'active', 'monthly', '" . gmdate('Y-m-d H:i:s', $now + 86400) . "', {$now})");
p1check(rb_consumer_has_premium($db, $paidId), 'paid calculator user remains entitled');
p1check(rb_consumer_status($db, $paidId)['state'] !== 'complimentary', 'paid calculator user is not labeled complimentary');

$store = new RbConsumerSubscriptionStore($db);
$subs = [
    $paidSub => [
        'id' => $paidSub,
        'customer' => $paidCus,
        'created' => $now - 100,
        'status' => 'canceled',
        'ended_at' => $now,
        'current_period_end' => $now + 86400,
        'items' => ['data' => [['price' => ['id' => 'price_Cmonthly']]]],
    ],
];
$prices = ['price_Cmonthly' => 'monthly', 'price_Cannual' => 'annual'];
$event = ['id' => 'evt_p1cancel1', 'type' => 'customer.subscription.updated', 'created' => $now + 5, 'data' => ['object' => ['id' => $paidSub]]];
p1check(cfa_process_subscription_event($store, $event, static fn(string $id): array => $subs[$id] ?? [], $prices, $now + 5) === 'processed', 'paid cancel webhook processed');
p1check(!rb_consumer_has_premium($db, $paidId), 'paid cancel removes paid access');

p1check(!empty(rb_comp_grant($db, $compId, 'journey', $adminId, $adminEmail, null, 'both products')['ok']), 'grant journey to calculator-comp user');
$compSub = 'sub_p1comp' . bin2hex(random_bytes(3));
$compCus = 'cus_p1comp' . bin2hex(random_bytes(3));
$db->query("INSERT INTO consumer_subscriptions (id, stripe_customer_id, stripe_subscription_id, stripe_subscription_created, stripe_subscription_status, status, plan, access_ends_at, last_stripe_event_created)
    VALUES ({$compId}, '{$compCus}', '{$compSub}', {$now}, 'active', 'active', 'monthly', '" . gmdate('Y-m-d H:i:s', $now + 86400) . "', {$now})");
p1check(rb_consumer_has_premium($db, $compId), 'comp user who later pays still has calculator access');
$subs[$compSub] = [
    'id' => $compSub,
    'customer' => $compCus,
    'created' => $now - 50,
    'status' => 'canceled',
    'ended_at' => $now + 20,
    'current_period_end' => $now + 86400,
    'items' => ['data' => [['price' => ['id' => 'price_Cmonthly']]]],
];
$cancelEvent = ['id' => 'evt_p1compcancel', 'type' => 'customer.subscription.deleted', 'created' => $now + 20, 'data' => ['object' => ['id' => $compSub]]];
p1check(cfa_process_subscription_event($store, $cancelEvent, static fn(string $id): array => $subs[$id] ?? [], $prices, $now + 20) === 'processed', 'comp user cancel webhook processed');
p1check(cfa_process_subscription_event($store, $cancelEvent, static fn(string $id): array => $subs[$id] ?? [], $prices, $now + 21) === 'duplicate', 'replayed cancel webhook is ignored');
$stale = ['id' => 'evt_p1compstale', 'type' => 'customer.subscription.updated', 'created' => $now + 10, 'data' => ['object' => ['id' => $compSub]]];
$subs[$compSub]['status'] = 'active';
cfa_process_subscription_event($store, $stale, static fn(string $id): array => $subs[$id] ?? [], $prices, $now + 22);
$grantRow = $db->query("SELECT revoked_at, expires_at FROM complimentary_premium_grants WHERE user_id = {$compId} AND product_key = 'calculator' ORDER BY id DESC LIMIT 1")->fetch_assoc();
p1check($grantRow && $grantRow['revoked_at'] === null, 'canceled/replayed/out-of-order webhooks do not revoke calculator grant');
p1check(rb_consumer_has_premium($db, $compId), 'comp user keeps calculator access after paid cancel');
p1check(has_journey_premium_access($db, $compId), 'comp user keeps journey access after calculator webhook');

journey_price_id_overrides_set(['monthly' => 'price_journey_monthly_test']);
$journeySubId = 'sub_p1journey' . bin2hex(random_bytes(3));
$trialing = [
    'id' => $journeySubId,
    'status' => 'active',
    'cancel_at_period_end' => false,
    'current_period_end' => $now + 86400,
    'customer' => 'cus_p1journey',
    'metadata' => ['user_id' => (string) $compId, 'product' => 'journey'],
    'items' => ['data' => [['price' => ['id' => 'price_journey_monthly_test', 'product' => 'prod_journey_test']]]],
];
p1check(!empty(journey_sync_subscription_row($db, $trialing, $compId, $now + 30, $now + 30)['ok']), 'journey paid sync');
$canceledJourney = $trialing;
$canceledJourney['status'] = 'canceled';
$canceledJourney['ended_at'] = $now + 40;
p1check(!empty(journey_sync_subscription_row($db, $canceledJourney, $compId, $now + 40, $now + 40)['ok']), 'journey cancel sync');
p1check(!empty(journey_sync_subscription_row($db, $canceledJourney, $compId, $now + 40, $now + 41)['ok']), 'journey cancel replay');
p1check(!empty(journey_sync_subscription_row($db, $trialing, $compId, $now + 35, $now + 42)['ok']), 'journey out-of-order older active');
$journeyGrant = $db->query("SELECT revoked_at FROM complimentary_premium_grants WHERE user_id = {$compId} AND product_key = 'journey' AND revoked_at IS NULL")->fetch_assoc();
p1check(is_array($journeyGrant), 'journey webhooks do not revoke complimentary journey grant');
p1check(has_journey_premium_access($db, $compId, $now + 42), 'comp journey access remains after paid cancel');

$checkoutCalls = ['create' => 0, 'customer' => 0];
$api = [
    'customer' => static function () use (&$checkoutCalls): array {
        $checkoutCalls['customer']++;
        return ['id' => 'cus_should_not_create'];
    },
    'create' => static function () use (&$checkoutCalls): array {
        $checkoutCalls['create']++;
        return ['id' => 'cs_test_should_not', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_should_not', 'customer' => 'cus_x'];
    },
    'session' => static fn(string $id): array => [],
    'subscription' => static fn(string $id): array => [],
];
$redirect = rb_consumer_start_checkout($store, $compId, 'monthly', $prices, $api, $now + 50);
p1check(str_contains($redirect, '/account.php'), 'complimentary calculator user is not sent to Stripe Checkout');
p1check($checkoutCalls === ['create' => 0, 'customer' => 0], 'complimentary checkout creates no Stripe customer or session');

$auditCount = (int) $db->query('SELECT COUNT(*) FROM admin_entitlement_audit')->fetch_row()[0];
p1check($auditCount >= 4, 'grant and revoke write audit rows');
$audit = rb_comp_audit_history($db, $compId);
p1check($audit !== [] && $audit[0]['admin_email'] === $adminEmail, 'audit records the acting administrator');
p1check(str_contains((string) $audit[0]['before_state'], 'calculator') && str_contains((string) $audit[0]['after_state'], 'calculator'), 'audit stores before and after entitlement');

p1check(rb_consumer_has_premium($db, $legacyId), 'legacy manual flag still works after complimentary grants exist');
p1check(!rb_consumer_has_premium($db, $freeId), 'free user remains unpaid');

$sessionDir = sys_get_temp_dir() . '/rb-p1-sess-' . bin2hex(random_bytes(4));
mkdir($sessionDir, 0700);
$configPath = sys_get_temp_dir() . '/rb-p1-config-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($configPath, "<?php\nreturn " . var_export([
    'db' => ['host' => $host, 'name' => $name, 'user' => $user, 'pass' => $pass],
    'admin' => ['emails' => [$adminEmail]],
    'auth' => [
        'password_reset_secret' => 'p1-reset-secret-not-for-production',
        'consumer_base_url' => 'https://ronbelisle.example.invalid',
        'allow_dev_origins' => true,
    ],
    'email' => [
        'transport' => 'log',
        'from' => 'noreply@example.invalid',
        'from_name' => 'P1 Test',
        'log_dir' => sys_get_temp_dir(),
    ],
], true) . ";\n");

$port = 18000 + random_int(100, 999);
$serverLog = sys_get_temp_dir() . '/rb-p1-server-' . bin2hex(random_bytes(4)) . '.log';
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
        'RB_JOURNEY_STRIPE_MONTHLY_PRICE_ID' => 'price_journey_monthly_test',
    ]
);
p1check(is_resource($process), 'local HTTP test server started');
register_shutdown_function(static function () use (&$process): void {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
        $process = null;
    }
});
usleep(250000);
$base = 'http://127.0.0.1:' . $port;

function p1req(string $url, array $opts = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_COOKIEJAR => $opts['cookie'] ?? '',
        CURLOPT_COOKIEFILE => $opts['cookie'] ?? '',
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

function p1csrf(string $html): string
{
    return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

function p1login(string $base, string $email, string $password): string
{
    $cookie = tempnam(sys_get_temp_dir(), 'p1');
    $page = p1req($base . '/auth/login.php', ['cookie' => $cookie]);
    $login = p1req($base . '/auth/login.php', [
        'cookie' => $cookie,
        'post' => http_build_query([
            'csrf_token' => p1csrf($page['body']),
            'email' => $email,
            'password' => $password,
        ]),
    ]);
    if ($login['status'] !== 302) {
        throw new RuntimeException('login failed for ' . $email . ' status ' . $login['status']);
    }
    return $cookie;
}

$anon = p1req($base . '/admin/complimentary-premium.php');
p1check(in_array($anon['status'], [302, 303], true), 'unauthenticated admin page redirects to login, got ' . $anon['status']);

$freeCookie = p1login($base, $freeEmail, 'P1TestPass1');
$forbidden = p1req($base . '/admin/complimentary-premium.php', ['cookie' => $freeCookie]);
p1check($forbidden['status'] === 403, 'non-admin cannot open complimentary admin page');

$adminCookie = p1login($base, $adminEmail, 'P1TestPass1');
$adminGet = p1req($base . '/admin/complimentary-premium.php?email=' . rawurlencode($compEmail), ['cookie' => $adminCookie]);
p1check($adminGet['status'] === 200, 'admin can look up a fictional account');
p1check(str_contains($adminGet['body'], $compEmail), 'admin lookup shows identity email');
p1check(!str_contains($adminGet['body'], $secretScenario), 'admin HTML does not contain saved scenario data');
p1check(!str_contains($adminGet['body'], $secretPlan), 'admin HTML does not contain saved Journey plan data');
p1check(!str_contains($adminGet['body'], $secretBudget), 'admin HTML does not contain saved budget data');
p1check(!str_contains($adminGet['body'], 'name="password"'), 'admin page has no password field');

$noCsrf = p1req($base . '/admin/complimentary-premium.php', [
    'cookie' => $adminCookie,
    'post' => http_build_query(['email' => $freeEmail, 'action' => 'grant', 'product' => 'calculator']),
]);
p1check($noCsrf['status'] === 403, 'admin POST without CSRF is rejected');
p1check(!rb_consumer_has_premium($db, $freeId), 'CSRF failure does not grant access');

$csrf = p1csrf($adminGet['body']);
$getMutate = p1req($base . '/admin/complimentary-premium.php?email=' . rawurlencode($freeEmail) . '&action=grant&product=calculator', ['cookie' => $adminCookie]);
p1check($getMutate['status'] === 200 && !rb_consumer_has_premium($db, $freeId), 'GET cannot grant complimentary access');

$grantHttp = p1req($base . '/admin/complimentary-premium.php', [
    'cookie' => $adminCookie,
    'post' => http_build_query([
        'csrf_token' => $csrf,
        'email' => $freeEmail,
        'action' => 'grant',
        'product' => 'calculator',
        'reason' => 'HTTP grant fixture',
    ]),
]);
p1check($grantHttp['status'] === 200 && str_contains($grantHttp['body'], 'Complimentary access granted.'), 'admin CSRF POST grants calculator access');
p1check(rb_consumer_has_premium($db, $freeId), 'HTTP grant entitles the fictional free user');

$compCookie = p1login($base, $compEmail, 'P1TestPass1');
$roth = p1req($base . '/roth-conv/', ['cookie' => $compCookie]);
p1check($roth['status'] === 200 && str_contains($roth['body'], 'id="rbVaultPanel"') && str_contains($roth['body'], 'Create vault'), 'complimentary calculator user receives the Roth vault UI');
p1check(str_contains($roth['body'], 'local encrypted vault'), 'complimentary Roth UI matches paid vault wording');

$paidCookie = p1login($base, $paidEmail, 'P1TestPass1');
$rothPaidCanceled = p1req($base . '/roth-conv/', ['cookie' => $paidCookie]);
p1check(!str_contains($rothPaidCanceled['body'], 'id="rbVaultPanel"'), 'canceled paid user without complimentary grant does not receive the vault UI');

$legacyCookie = p1login($base, $legacyEmail, 'P1TestPass1');
$rothLegacy = p1req($base . '/roth-conv/', ['cookie' => $legacyCookie]);
p1check(str_contains($rothLegacy['body'], 'id="rbVaultPanel"'), 'legacy manual premium still receives the Roth vault UI');

$account = p1req($base . '/account.php', ['cookie' => $compCookie]);
p1check($account['status'] === 200 && str_contains($account['body'], 'Complimentary'), 'account page labels complimentary access');
p1check(str_contains($account['body'], 'complimentary'), 'account page describes complimentary access');

$subscribe = p1req($base . '/subscribe.php', ['cookie' => $compCookie]);
p1check(in_array($subscribe['status'], [302, 303], true), 'complimentary calculator user is not shown Calculator Checkout');

$checkout = p1req($base . '/checkout.php?plan=monthly', ['cookie' => $compCookie]);
p1check(in_array($checkout['status'], [302, 303], true) && str_contains($checkout['location'], 'account.php'), 'complimentary calculator user is redirected away from Checkout');

$journeyPage = p1req($base . '/premium/journey.php', ['cookie' => $compCookie]);
p1check($journeyPage['status'] === 200 && str_contains($journeyPage['body'], 'You already have Journey Premium access.'), 'complimentary Journey user is not pushed into Journey Checkout');

$revokeCsrfPage = p1req($base . '/admin/complimentary-premium.php?email=' . rawurlencode($freeEmail), ['cookie' => $adminCookie]);
$revokeHttp = p1req($base . '/admin/complimentary-premium.php', [
    'cookie' => $adminCookie,
    'post' => http_build_query([
        'csrf_token' => p1csrf($revokeCsrfPage['body']),
        'email' => $freeEmail,
        'action' => 'revoke',
        'product' => 'calculator',
        'reason' => 'HTTP revoke fixture',
    ]),
]);
p1check($revokeHttp['status'] === 200 && str_contains($revokeHttp['body'], 'Complimentary access revoked.'), 'admin CSRF POST revokes calculator access');
p1check(!rb_consumer_has_premium($db, $freeId), 'revoked HTTP grant loses calculator access');

proc_terminate($process);
proc_close($process);
foreach (glob($sessionDir . '/*') ?: [] as $file) {
    unlink($file);
}
rmdir($sessionDir);
unlink($configPath);
if (is_file($serverLog)) {
    unlink($serverLog);
}

$down = (string) file_get_contents($root . '/sql/migrations/20261231_001_complimentary_premium_down.sql');
p1apply_sql($db, $down);
$gone = $db->query("SHOW TABLES LIKE 'complimentary_premium_grants'");
p1check($gone instanceof mysqli_result && $gone->num_rows === 0, 'down migration drops complimentary grants');

$fixture['cleanup']();
echo "P1 complimentary Premium tests passed ({$checks} checks).\n";
