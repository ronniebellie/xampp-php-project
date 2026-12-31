<?php
/**
 * Safety gate for destructive P1 complimentary-Premium tests.
 * Refuses unsafe invocation before any database connection or DROP/CREATE.
 */
declare(strict_types=1);

function rb_p1_refuse(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($code);
}

function rb_p1_production_database_names(): array
{
    return ['ronbelisle_premium', 'retirement_calculators'];
}

function rb_p1_require_cli(): void
{
    if (PHP_SAPI !== 'cli') {
        if (!headers_sent()) {
            http_response_code(403);
        }
        echo "REFUSE: P1 destructive tests run only from the CLI.\n";
        rb_p1_refuse('REFUSE: P1 destructive tests run only from the CLI.');
    }
}

function rb_p1_require_destructive_opt_in(): void
{
    if (getenv('RB_P1_ALLOW_DESTRUCTIVE_TESTS') !== '1') {
        rb_p1_refuse('REFUSE: set RB_P1_ALLOW_DESTRUCTIVE_TESTS=1 to run destructive P1 tests.', 2);
    }
}

function rb_p1_requested_database_name(): string
{
    $name = getenv('RB_P1_DB_NAME');
    return is_string($name) ? trim($name) : '';
}

function rb_p1_assert_requested_database_is_safe(): void
{
    $requested = strtolower(rb_p1_requested_database_name());
    if ($requested === '') {
        return;
    }
    if (in_array($requested, rb_p1_production_database_names(), true)) {
        rb_p1_refuse('REFUSE: production database names are not allowed for P1 tests.');
    }
    rb_p1_refuse('REFUSE: P1 tests create their own disposable database and do not reuse an existing database name.');
}

function rb_p1_guard_before_sql(): void
{
    rb_p1_require_cli();
    rb_p1_require_destructive_opt_in();
    rb_p1_assert_requested_database_is_safe();
}

function rb_p1_admin_sql(string $sql): void
{
    $command = 'sudo mysql --protocol=socket --batch --skip-column-names -e ' . escapeshellarg($sql);
    exec($command, $output, $code);
    if ($code !== 0) {
        throw new RuntimeException('P1 test database administrator command failed.');
    }
}

function rb_p1_remove_tree(string $directory): void
{
    if ($directory === '' || !is_dir($directory) || is_link($directory)) {
        return;
    }
    foreach (glob($directory . '/*') ?: [] as $path) {
        if (is_dir($path) && !is_link($path)) {
            rb_p1_remove_tree($path);
        } elseif (is_file($path) || is_link($path)) {
            unlink($path);
        }
    }
    rmdir($directory);
}

/**
 * @return array{host:string,name:string,user:string,pass:string,rate_dir:string,cleanup:callable}
 */
function rb_p1_open_disposable_database(): array
{
    rb_p1_guard_before_sql();

    $host = getenv('RB_P1_DB_HOST') ?: '127.0.0.1';
    if ($host !== '127.0.0.1' && $host !== 'localhost') {
        rb_p1_refuse('REFUSE: P1 tests use a local disposable database only.');
    }

    $suffix = bin2hex(random_bytes(8));
    $name = 'rb_p1_test_' . $suffix;
    $user = 'rb_p1_' . $suffix;
    $pass = bin2hex(random_bytes(16));
    $rateDir = sys_get_temp_dir() . '/rb-p1-rate-' . $suffix;
    if (!mkdir($rateDir, 0700) && !is_dir($rateDir)) {
        throw new RuntimeException('Could not create the isolated P1 rate-limit directory.');
    }

    $createdDatabase = false;
    $createdUser = false;
    $cleanup = static function () use (&$createdDatabase, &$createdUser, $name, $user, $rateDir): void {
        if ($createdUser) {
            try {
                rb_p1_admin_sql("DROP USER IF EXISTS '" . $user . "'@'127.0.0.1'");
                rb_p1_admin_sql("DROP USER IF EXISTS '" . $user . "'@'localhost'");
            } catch (Throwable $e) {
                fwrite(STDERR, "P1 cleanup could not drop the disposable test user.\n");
            }
            $createdUser = false;
        }
        if ($createdDatabase) {
            try {
                rb_p1_admin_sql('DROP DATABASE IF EXISTS `' . $name . '`');
            } catch (Throwable $e) {
                fwrite(STDERR, "P1 cleanup could not drop the disposable test database.\n");
            }
            $createdDatabase = false;
        }
        rb_p1_remove_tree($rateDir);
    };
    register_shutdown_function($cleanup);

    rb_p1_admin_sql('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $createdDatabase = true;
    rb_p1_admin_sql("CREATE USER '" . $user . "'@'127.0.0.1' IDENTIFIED BY '" . $pass . "'");
    $createdUser = true;
    rb_p1_admin_sql("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX, ALTER ON `" . $name . "`.* TO '" . $user . "'@'127.0.0.1'");

    putenv('RB_AUTH_RATE_DIR=' . $rateDir);
    $_ENV['RB_AUTH_RATE_DIR'] = $rateDir;

    return [
        'host' => '127.0.0.1',
        'name' => $name,
        'user' => $user,
        'pass' => $pass,
        'rate_dir' => $rateDir,
        'cleanup' => $cleanup,
    ];
}
