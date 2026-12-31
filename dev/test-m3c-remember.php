<?php
/**
 * M3c D5: remembered login survives PHP session loss without weakening cookies.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/dev/m1_test_guard.php';
rb_m1_guard_before_sql();
$fixture = rb_m1_open_disposable_database();
$configPath = sys_get_temp_dir() . '/rb-m3c-remember-config-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($configPath, "<?php\nreturn " . var_export([
    'db' => [
        'host' => $fixture['host'],
        'name' => $fixture['name'],
        'user' => $fixture['user'],
        'pass' => $fixture['pass'],
    ],
    'auth' => [
        'password_reset_secret' => 'm3c-remember-secret-not-for-production',
        'remember_secret' => 'm3c-remember-secret-not-for-production',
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

$sessionBootstrap = file_get_contents($root . '/includes/session_bootstrap.php');
m3cRemember(is_string($sessionBootstrap) && !str_contains($sessionBootstrap, "ini_set('session.gc_maxlifetime'"), 'remembered login no longer extends PHP gc_maxlifetime');
m3cRemember(is_string($sessionBootstrap) && str_contains($sessionBootstrap, "'lifetime' => 0"), 'PHP session cookie stays a browser-session cookie');
m3cRemember(is_string($sessionBootstrap) && str_contains($sessionBootstrap, "'httponly' => true") && str_contains($sessionBootstrap, "'samesite' => 'Lax'"), 'session cookies stay HttpOnly SameSite=Lax');

require_once $root . '/includes/remember_me.php';

$secret = 'm3c-remember-secret-not-for-production';
$value = rb_remember_cookie_value(12, 3, time() + 1000, $secret);
$parsed = rb_remember_parse_cookie($value);
m3cRemember(is_array($parsed) && $parsed['user_id'] === 12, 'signed remember cookie parses');
m3cRemember(rb_remember_parse_cookie('1') === null, 'legacy marker cookie is rejected');
m3cRemember(rb_remember_parse_cookie($value . '0') === null, 'tampered remember cookie is rejected');
m3cRemember(rb_remember_parse_cookie('v1.12.abc.' . str_repeat('a', 64)) === null, 'malformed remember cookie is rejected');

$goodHmac = rb_remember_hmac(12, 3, $parsed['expires'], $secret);
m3cRemember(hash_equals($goodHmac, $parsed['hmac']), 'remember HMAC binds user, version, and expiry');
m3cRemember(!hash_equals(rb_remember_hmac(12, 4, $parsed['expires'], $secret), $parsed['hmac']), 'session-version bump invalidates the remember HMAC');
m3cRemember(!hash_equals(rb_remember_hmac(13, 3, $parsed['expires'], $secret), $parsed['hmac']), 'remember HMAC is bound to the user id');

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
        auth_session_version INT UNSIGNED NOT NULL DEFAULT 1
    ) ENGINE=InnoDB") !== true) {
        throw new RuntimeException('Could not create disposable users table.');
    }
    $dbRan = true;
    {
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
        m3cRemember(!empty($_SESSION['user_id']) && (int) $_SESSION['user_id'] === $userId, 'remembered login establishes a session');
        $cookie = $_COOKIE['rb_remember'] ?? '';
        m3cRemember(is_string($cookie) && str_starts_with($cookie, 'v1.'), 'remembered login issues a signed cookie');

        $_SESSION = [];
        session_write_close();
        rb_session_start();
        m3cRemember(empty($_SESSION['user_id']), 'cleared PHP session is logged out before restore');
        $_COOKIE['rb_remember'] = $cookie;
        rb_remember_restore($conn);
        m3cRemember(!empty($_SESSION['user_id']) && (int) $_SESSION['user_id'] === $userId, 'remembered login survives PHP session loss');

        rb_session_destroy();
        rb_session_start();
        $_COOKIE['rb_remember'] = $cookie;
        $conn->query('UPDATE users SET auth_session_version = auth_session_version + 1 WHERE id = ' . $userId);
        rb_remember_restore($conn);
        m3cRemember(empty($_SESSION['user_id']), 'logout version bump revokes a copied remember cookie');

        rb_remember_clear_cookie();
        $_SESSION = [];
        session_write_close();
        rb_session_start();
        rb_remember_restore($conn);
        m3cRemember(empty($_SESSION['user_id']), 'logout cookie clear prevents restore');

        $_COOKIE['rb_remember'] = $cookie;
        rb_remember_restore($conn);
        m3cRemember(empty($_SESSION['user_id']), 'password-reset version bump revokes the remember cookie');

        $_COOKIE['rb_remember'] = substr($cookie, 0, -1) . (substr($cookie, -1) === 'a' ? 'b' : 'a');
        rb_remember_restore($conn);
        m3cRemember(empty($_SESSION['user_id']), 'tampered remember cookie is rejected at restore');

        rb_auth_login_user($user, false);
        m3cRemember(empty($_COOKIE['rb_remember']) || !str_starts_with((string) ($_COOKIE['rb_remember'] ?? ''), 'v1.'), 'non-remember login does not issue a remember cookie');
        $sid = session_id();
        $_SESSION = [];
        session_write_close();
        rb_session_start();
        m3cRemember(empty($_SESSION['user_id']) && session_id() !== '' && $sid !== '', 'non-remember session loss stays logged out');

        $conn->query('DELETE FROM users WHERE id = ' . $userId);
        session_write_close();
        foreach (glob($sessionDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($sessionDir);
    }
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
