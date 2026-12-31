<?php
/**
 * M3c D5: per-device remembered login, logout, and revoke-failure behavior.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/dev/m1_test_guard.php';
rb_m1_guard_before_sql();
$fixture = rb_m1_open_disposable_database();
fwrite(STDOUT, 'M3c remember-me disposable database: ' . $fixture['name'] . "\n");
$configPath = sys_get_temp_dir() . '/rb-m3c-remember-config-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($configPath, "<?php\nreturn " . var_export([
    'db' => [
        'host' => $fixture['host'],
        'name' => $fixture['name'],
        'user' => $fixture['user'],
        'pass' => $fixture['pass'],
    ],
    'auth' => [
        'password_reset_secret' => 'm3c-reset-secret-not-for-production',
        'remember_me_secret' => 'm3c-remember-secret-not-for-production',
    ],
], true) . ";\n");
putenv('RB_CONFIG_FILE=' . $configPath);
register_shutdown_function(static function () use ($configPath): void {
    if (is_file($configPath)) {
        unlink($configPath);
    }
});
$checks = 0;
function m3cRemember(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function m3cRememberForceRevokeFailure(array $fixture, bool $fail): void
{
    if ($fail) {
        rb_m1_admin_sql('DELETE FROM `' . $fixture['name'] . '`.consumer_remember_tokens WHERE revoked_at IS NOT NULL');
        rb_m1_admin_sql('ALTER TABLE `' . $fixture['name'] . '`.consumer_remember_tokens ADD CONSTRAINT rb_m3c_no_revoke CHECK (revoked_at IS NULL)');
        return;
    }
    rb_m1_admin_sql('ALTER TABLE `' . $fixture['name'] . '`.consumer_remember_tokens DROP CONSTRAINT rb_m3c_no_revoke');
}

$sessionBootstrap = file_get_contents($root . '/includes/session_bootstrap.php');
m3cRemember(is_string($sessionBootstrap) && !str_contains($sessionBootstrap, "ini_set('session.gc_maxlifetime'"), 'remembered login no longer extends PHP gc_maxlifetime');
m3cRemember(is_string($sessionBootstrap) && str_contains($sessionBootstrap, "'lifetime' => 0"), 'PHP session cookie stays a browser-session cookie');

require_once $root . '/includes/remember_me.php';

m3cRemember(rb_remember_secret() === 'm3c-remember-secret-not-for-production', 'remember-me uses its dedicated secret');
m3cRemember(rb_remember_parse_cookie('1') === null, 'legacy marker cookie is rejected');
m3cRemember(rb_remember_parse_cookie('v2.' . str_repeat('a', 32) . '.' . str_repeat('b', 64)) !== null, 'device cookie parses');
m3cRemember(rb_remember_parse_cookie('v2.' . str_repeat('a', 32) . '.' . str_repeat('b', 63)) === null, 'short validator is rejected');

$source = file_get_contents($root . '/includes/remember_me.php');
m3cRemember(is_string($source) && !str_contains($source, 'rb_password_reset_secret'), 'remember-me does not fall back to the password-reset secret');
m3cRemember(is_string($source) && str_contains($source, 'hash_equals'), 'validator comparison is constant-time');

$noSecretConfig = sys_get_temp_dir() . '/rb-m3c-remember-nosecret-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($noSecretConfig, "<?php\nreturn " . var_export([
    'auth' => ['password_reset_secret' => 'm3c-reset-secret-not-for-production'],
], true) . ";\n");
$noSecretOut = [];
$noSecretStatus = 0;
exec(
    'RB_CONFIG_FILE=' . escapeshellarg($noSecretConfig) . ' ' . escapeshellarg(PHP_BINARY) . ' -r '
    . escapeshellarg('require ' . var_export($root . '/includes/remember_me.php', true) . '; echo rb_remember_secret() === "" ? "disabled" : "enabled";'),
    $noSecretOut,
    $noSecretStatus
);
unlink($noSecretConfig);
m3cRemember($noSecretStatus === 0 && ($noSecretOut[0] ?? '') === 'disabled', 'remember-me stays disabled when its dedicated secret is absent');

$dbRan = false;
try {
    mysqli_report(MYSQLI_REPORT_OFF);
    $conn = @new mysqli($fixture['host'], $fixture['user'], $fixture['pass'], $fixture['name']);
    if ($conn->connect_error) {
        throw new RuntimeException('Disposable remember-me database connection failed.');
    }
    $conn->set_charset('utf8mb4');
    if ($conn->query("CREATE TABLE users (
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
    ) ENGINE=InnoDB") !== true) {
        throw new RuntimeException('Could not create disposable users table.');
    }
    $migration = file_get_contents($root . '/sql/migrations/20261231_001_remember_devices_up.sql');
    if (!is_string($migration)) {
        throw new RuntimeException('Remember-device migration is missing.');
    }
    $conn->query("CREATE TABLE schema_migrations (migration_name VARCHAR(191) NOT NULL PRIMARY KEY)");
    if ($conn->multi_query($migration) !== true) {
        throw new RuntimeException('Could not apply remember-device migration.');
    }
    do {
        if ($result = $conn->store_result()) {
            $result->free();
        }
    } while ($conn->more_results() && $conn->next_result());
    $dbRan = true;

    $email = 'm3c-remember-' . bin2hex(random_bytes(3)) . '@example.invalid';
    $hash = password_hash('RememberPass1', PASSWORD_DEFAULT);
    $name = 'M3c Remember';
    $stmt = $conn->prepare('INSERT INTO users (email, password_hash, full_name) VALUES (?, ?, ?)');
    $stmt->bind_param('sss', $email, $hash, $name);
    $stmt->execute();
    $userId = (int) $stmt->insert_id;
    $stmt->close();

    $sessionDir = sys_get_temp_dir() . '/rb-m3c-remember-' . bin2hex(random_bytes(4));
    mkdir($sessionDir, 0700);
    ini_set('session.save_path', $sessionDir);
    require_once $root . '/includes/auth_flow_helpers.php';
    rb_session_start();
    $user = ['id' => $userId, 'email' => $email, 'full_name' => $name, 'subscription_status' => 'free'];

    rb_auth_login_user($user, true);
    $deviceA = (string) ($_COOKIE['rb_remember'] ?? '');
    m3cRemember(str_starts_with($deviceA, 'v2.'), 'remembered login issues a device cookie');
    $deviceAParts = explode('.', $deviceA);
    $stored = $conn->query("SELECT validator_hash FROM consumer_remember_tokens WHERE selector = '" . $conn->real_escape_string($deviceAParts[1]) . "'")->fetch_assoc();
    m3cRemember(is_array($stored) && $stored['validator_hash'] !== $deviceAParts[2], 'database stores a hash, not the raw validator');
    m3cRemember(is_array($stored) && hash_equals((string) $stored['validator_hash'], rb_remember_validator_hash($deviceAParts[2], rb_remember_secret())), 'stored validator hash matches the cookie validator');
    m3cRemember(is_array($stored) && !str_contains((string) $stored['validator_hash'], $deviceAParts[2]), 'raw validator is not stored');

    rb_remember_issue($conn, $userId);
    $deviceB = (string) ($_COOKIE['rb_remember'] ?? '');
    m3cRemember($deviceB !== '' && $deviceB !== $deviceA, 'a second device receives its own remember record');

    $_SESSION = [];
    session_write_close();
    rb_session_start();
    $_COOKIE['rb_remember'] = $deviceA;
    rb_remember_restore($conn);
    m3cRemember(!empty($_SESSION['user_id']) && (int) $_SESSION['user_id'] === $userId, 'remembered login survives PHP session loss');
    $deviceARotated = (string) ($_COOKIE['rb_remember'] ?? '');

    m3cRemember(rb_remember_revoke_current($conn), 'ordinary logout revokes only the current device record');
    rb_session_destroy();
    rb_session_start();
    $_COOKIE['rb_remember'] = $deviceARotated;
    rb_remember_restore($conn);
    m3cRemember(empty($_SESSION['user_id']), 'a copied cookie for the logged-out device cannot restore login');

    $_COOKIE['rb_remember'] = $deviceB;
    rb_remember_restore($conn);
    m3cRemember(!empty($_SESSION['user_id']) && (int) $_SESSION['user_id'] === $userId, 'another device cookie still works after ordinary logout');

    m3cRemember(rb_remember_revoke_all($conn, $userId), 'sign out everywhere revokes every device record');
    rb_auth_bump_session_version($conn, 'users', $userId);
    $_SESSION = [];
    session_write_close();
    rb_session_start();
    $_COOKIE['rb_remember'] = $deviceB;
    rb_remember_restore($conn);
    m3cRemember(empty($_SESSION['user_id']), 'sign out everywhere makes remaining device cookies unusable');

    rb_auth_login_user($user, true);
    $deviceExpiry = (string) ($_COOKIE['rb_remember'] ?? '');
    $expirySelector = explode('.', $deviceExpiry)[1];
    $conn->query("UPDATE consumer_remember_tokens SET expires_at = '2000-01-01 00:00:00' WHERE selector = '" . $conn->real_escape_string($expirySelector) . "'");
    $_SESSION = [];
    session_write_close();
    rb_session_start();
    $_COOKIE['rb_remember'] = $deviceExpiry;
    rb_remember_restore($conn);
    m3cRemember(empty($_SESSION['user_id']), 'expired remembered login is rejected');

    rb_auth_login_user($user, true);
    $deviceC = (string) ($_COOKIE['rb_remember'] ?? '');
    m3cRememberForceRevokeFailure($fixture, true);
    $conn->close();
    $conn = new mysqli($fixture['host'], $fixture['user'], $fixture['pass'], $fixture['name']);
    $conn->set_charset('utf8mb4');
    $_COOKIE['rb_remember'] = $deviceC;
    $revokeOk = rb_remember_revoke_current($conn);
    m3cRemember($revokeOk === false, 'revoke failure is reported when the device update cannot run');
    rb_remember_clear_cookie();
    rb_session_destroy();
    rb_session_start();
    m3cRemember(empty($_SESSION['user_id']), 'local session is cleared even when device revocation fails');
    // Honest behavior: if the revoke update failed, a copied cookie can remain valid until expiry.
    $_COOKIE['rb_remember'] = $deviceC;
    rb_remember_restore($conn);
    m3cRemember(!empty($_SESSION['user_id']) && (int) $_SESSION['user_id'] === $userId, 'copied cookie may remain valid when device revocation failed');
    m3cRememberForceRevokeFailure($fixture, false);
    $conn->close();
    $conn = new mysqli($fixture['host'], $fixture['user'], $fixture['pass'], $fixture['name']);
    $conn->set_charset('utf8mb4');

    rb_auth_login_user($user, false);
    m3cRemember(!str_starts_with((string) ($_COOKIE['rb_remember'] ?? ''), 'v2.'), 'non-remember login does not issue a device cookie');

    session_write_close();

    $journeyMigration = file_get_contents($root . '/sql/migrations/20260725_001_journey_premium_m1_up.sql');
    m3cRemember(is_string($journeyMigration) && $conn->multi_query($journeyMigration) === true, 'Journey schema applies for account-page HTTP checks');
    do {
        if ($result = $conn->store_result()) {
            $result->free();
        }
    } while ($conn->more_results() && $conn->next_result());

    $httpSession = sys_get_temp_dir() . '/rb-m3c-remember-http-' . bin2hex(random_bytes(4));
    mkdir($httpSession, 0700);
    $port = 18761;
    $serverLog = sys_get_temp_dir() . '/rb-m3c-remember-server-' . bin2hex(random_bytes(4)) . '.log';
    $process = proc_open(
        [PHP_BINARY, '-d', 'session.save_path=' . $httpSession, '-S', '127.0.0.1:' . $port, '-t', $root],
        [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']],
        $pipes,
        $root,
        [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'RB_CONFIG_FILE' => $configPath,
            'RB_AUTH_RATE_DIR' => $fixture['rate_dir'],
        ]
    );
    m3cRemember(is_resource($process), 'remember-me HTTP test server started');
    register_shutdown_function(static function () use (&$process): void {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    });
    usleep(250000);
    $base = 'http://127.0.0.1:' . $port;

    $req = static function (string $url, array $opts = []): array {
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
        $location = preg_match('/^Location:\s*(.+)$/mi', $header, $m) ? trim($m[1]) : '';
        return ['status' => $status, 'body' => $body, 'location' => $location, 'header' => $header];
    };
    $csrf = static function (string $html): string {
        return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : '';
    };
    $login = static function (string $cookie) use ($req, $csrf, $base, $email): void {
        $page = $req($base . '/auth/login.php', ['cookie' => $cookie]);
        $req($base . '/auth/login.php', [
            'cookie' => $cookie,
            'post' => http_build_query([
                'csrf_token' => $csrf($page['body']),
                'email' => $email,
                'password' => 'RememberPass1',
                'remember' => '1',
            ]),
        ]);
    };
    $loggedIn = static function (string $cookie) use ($req, $base): bool {
        $api = $req($base . '/api/load_scenarios.php?calculator_type=ss-gap', ['cookie' => $cookie]);
        return !str_contains($api['body'], 'Not logged in');
    };

    $deviceACookie = tempnam(sys_get_temp_dir(), 'rma');
    $login($deviceACookie);
    m3cRemember($loggedIn($deviceACookie), 'HTTP remembered login succeeds');
    $copiedA = tempnam(sys_get_temp_dir(), 'rmc');
    copy($deviceACookie, $copiedA);

    $deviceBCookie = tempnam(sys_get_temp_dir(), 'rmb');
    $login($deviceBCookie);
    m3cRemember($loggedIn($deviceBCookie), 'second HTTP device remembered login succeeds');

    $accountA = $req($base . '/account.php', ['cookie' => $deviceACookie]);
    m3cRemember($accountA['status'] === 200 && str_contains($accountA['body'], 'Sign out everywhere'), 'account page offers Sign out everywhere');
    $logoutA = $req($base . '/auth/logout.php', [
        'cookie' => $deviceACookie,
        'post' => http_build_query(['csrf_token' => $csrf($accountA['body'])]),
    ]);
    m3cRemember($logoutA['status'] === 302, 'ordinary HTTP logout succeeds');
    m3cRemember(!$loggedIn($copiedA), 'copied cookie of the logged-out device cannot restore login');
    m3cRemember($loggedIn($deviceBCookie), 'other device cookie still works after ordinary logout');

    $accountB = $req($base . '/account.php', ['cookie' => $deviceBCookie]);
    $logoutAll = $req($base . '/auth/logout-all.php', [
        'cookie' => $deviceBCookie,
        'post' => http_build_query(['csrf_token' => $csrf($accountB['body'])]),
    ]);
    m3cRemember($logoutAll['status'] === 302 && str_contains($logoutAll['location'], 'signed_out_everywhere'), 'sign out everywhere succeeds');
    m3cRemember(!$loggedIn($deviceBCookie), 'sign out everywhere ends the current device');

    $failCookie = tempnam(sys_get_temp_dir(), 'rmf');
    $login($failCookie);
    $failCopy = tempnam(sys_get_temp_dir(), 'rmfc');
    copy($failCookie, $failCopy);
    m3cRememberForceRevokeFailure($fixture, true);
    $failAccount = $req($base . '/account.php', ['cookie' => $failCookie]);
    $failLogout = $req($base . '/auth/logout.php', [
        'cookie' => $failCookie,
        'post' => http_build_query(['csrf_token' => $csrf($failAccount['body'])]),
    ]);
    m3cRemember($failLogout['status'] === 302 && str_contains($failLogout['location'], 'logout_revoke_failed'), 'failed revoke redirects to the honest warning');
    $warn = $req($base . '/auth/login.php?msg=logout_revoke_failed', ['cookie' => $failCookie]);
    $honest = 'You are signed out on this device, but we could not confirm remembered logins were revoked; use Sign out everywhere or change your password.';
    m3cRemember(str_contains($warn['body'], $honest), 'logout failure message does not claim remembered logins were revoked');
    m3cRemember(!str_contains(strtolower($warn['body']), 'remembered logins were revoked successfully'), 'logout failure message does not claim successful revocation');
    m3cRemember($loggedIn($failCopy), 'copied cookie may remain valid after a failed device revoke');
    m3cRememberForceRevokeFailure($fixture, false);

    proc_terminate($process);
    proc_close($process);
    foreach (glob($httpSession . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($httpSession);
    if (is_file($serverLog)) {
        unlink($serverLog);
    }

    $down = file_get_contents($root . '/sql/migrations/20261231_001_remember_devices_down.sql');
    m3cRemember(is_string($down) && $conn->multi_query($down) === true, 'remember-device down migration applies');
    do {
        if ($result = $conn->store_result()) {
            $result->free();
        }
    } while ($conn->more_results() && $conn->next_result());

    $conn->query('DELETE FROM users WHERE id = ' . $userId);
    foreach (glob($sessionDir . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($sessionDir);
} catch (Throwable $e) {
    fwrite(STDERR, 'M3c remember-me DB tests failed: ' . $e->getMessage() . "\n");
    exit(1);
}

if (!$dbRan) {
    fwrite(STDERR, "M3c remember-me DB tests did not run.\n");
    exit(1);
}

$fixture['cleanup']();
echo "M3c remember-me tests passed ({$checks} checks).\n";
