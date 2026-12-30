<?php
/**
 * Local/CI MySQL administrator helper for disposable test schemas.
 * Tries RB_MYSQL_ADMIN, TCP credentials, socket mysql, then sudo mysql.
 */
declare(strict_types=1);

function rb_test_mysql_admin_command(): array
{
    $custom = getenv('RB_MYSQL_ADMIN');
    if (is_string($custom) && trim($custom) !== '') {
        return ['shell' => trim($custom)];
    }
    return ['candidates' => true];
}

function rb_test_mysql_admin_sql(string $sql): void
{
    $custom = getenv('RB_MYSQL_ADMIN');
    if (is_string($custom) && trim($custom) !== '') {
        $command = trim($custom) . ' -e ' . escapeshellarg($sql);
        exec($command . ' >/dev/null 2>&1', $output, $code);
        if ($code !== 0) {
            throw new RuntimeException('MySQL administrator command failed.');
        }
        return;
    }

    $user = getenv('RB_MYSQL_ADMIN_USER') ?: 'root';
    $pass = getenv('RB_MYSQL_ADMIN_PASS');
    if ($pass === false || $pass === '') {
        $pass = getenv('MYSQL_PWD');
    }
    $candidates = [];
    if (is_string($pass) && $pass !== '') {
        $candidates[] = 'MYSQL_PWD=' . escapeshellarg($pass) . ' mysql --protocol=tcp -h 127.0.0.1 -u ' . escapeshellarg($user) . ' --batch --skip-column-names -e ' . escapeshellarg($sql);
    } else {
        $candidates[] = 'mysql --protocol=tcp -h 127.0.0.1 -u ' . escapeshellarg($user) . ' --batch --skip-column-names -e ' . escapeshellarg($sql);
    }
    $candidates[] = 'mysql --protocol=socket --batch --skip-column-names -e ' . escapeshellarg($sql);
    $candidates[] = 'sudo -n mysql --protocol=socket --batch --skip-column-names -e ' . escapeshellarg($sql);

    foreach ($candidates as $command) {
        exec($command . ' >/dev/null 2>&1', $output, $code);
        if ($code === 0) {
            return;
        }
        $output = [];
    }
    throw new RuntimeException('MySQL administrator command failed.');
}

function rb_test_mysql_disposable_hosts(): array
{
    // GitHub Actions MySQL runs in Docker, so runner TCP connections are not seen as 127.0.0.1.
    return ['127.0.0.1', 'localhost', '%'];
}

function rb_test_mysql_create_disposable_user(string $user, string $pass, string $database, string $grants): void
{
    foreach (rb_test_mysql_disposable_hosts() as $host) {
        rb_test_mysql_admin_sql("CREATE USER '" . $user . "'@'" . $host . "' IDENTIFIED BY '" . $pass . "'");
        rb_test_mysql_admin_sql('GRANT ' . $grants . ' ON `' . $database . "`.* TO '" . $user . "'@'" . $host . "'");
    }
}

function rb_test_mysql_drop_disposable_user(string $user): void
{
    foreach (rb_test_mysql_disposable_hosts() as $host) {
        rb_test_mysql_admin_sql("DROP USER IF EXISTS '" . $user . "'@'" . $host . "'");
    }
}

function rb_test_mysql_admin_query(string $sql): array
{
    $custom = getenv('RB_MYSQL_ADMIN');
    $commands = [];
    if (is_string($custom) && trim($custom) !== '') {
        $commands[] = trim($custom) . ' --batch --skip-column-names -e ' . escapeshellarg($sql);
    } else {
        $user = getenv('RB_MYSQL_ADMIN_USER') ?: 'root';
        $pass = getenv('RB_MYSQL_ADMIN_PASS');
        if ($pass === false || $pass === '') {
            $pass = getenv('MYSQL_PWD');
        }
        if (is_string($pass) && $pass !== '') {
            $commands[] = 'MYSQL_PWD=' . escapeshellarg($pass) . ' mysql --protocol=tcp -h 127.0.0.1 -u ' . escapeshellarg($user) . ' --batch --skip-column-names -e ' . escapeshellarg($sql);
        } else {
            $commands[] = 'mysql --protocol=tcp -h 127.0.0.1 -u ' . escapeshellarg($user) . ' --batch --skip-column-names -e ' . escapeshellarg($sql);
        }
        $commands[] = 'mysql --protocol=socket --batch --skip-column-names -e ' . escapeshellarg($sql);
        $commands[] = 'sudo -n mysql --protocol=socket --batch --skip-column-names -e ' . escapeshellarg($sql);
    }
    foreach ($commands as $command) {
        $output = [];
        exec($command . ' 2>/dev/null', $output, $code);
        if ($code === 0) {
            return $output;
        }
    }
    throw new RuntimeException('MySQL administrator query failed.');
}
