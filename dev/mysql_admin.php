<?php
/**
 * Local/CI MySQL administrator helper for disposable test schemas.
 * Tries RB_MYSQL_ADMIN, TCP credentials, socket mysql, then sudo mysql.
 * Commands run as argument arrays with no shell.
 */
declare(strict_types=1);

function rb_test_mysql_admin_command(): array
{
    $custom = getenv('RB_MYSQL_ADMIN');
    if (is_string($custom) && trim($custom) !== '') {
        return rb_test_mysql_parse_admin_argv($custom);
    }
    return [];
}

function rb_test_mysql_parse_admin_argv(string $raw): array
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        throw new RuntimeException('RB_MYSQL_ADMIN is empty.');
    }
    if ($trimmed[0] === '[') {
        $parsed = json_decode($trimmed, true);
        if (!is_array($parsed) || $parsed === []) {
            throw new RuntimeException('RB_MYSQL_ADMIN must be a JSON array of non-empty strings.');
        }
        $argv = [];
        foreach ($parsed as $part) {
            if (!is_string($part) || $part === '') {
                throw new RuntimeException('RB_MYSQL_ADMIN must be a JSON array of non-empty strings.');
            }
            $argv[] = $part;
        }
        return $argv;
    }
    if (preg_match("/[|&;<>()$`\\\\\\n]/", $trimmed) === 1) {
        throw new RuntimeException('RB_MYSQL_ADMIN must not contain shell operators.');
    }
    if (!preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/', $trimmed, $matches, PREG_SET_ORDER)) {
        throw new RuntimeException('RB_MYSQL_ADMIN did not contain a command.');
    }
    $argv = [];
    foreach ($matches as $match) {
        if (isset($match[1]) && $match[1] !== '' && str_starts_with($match[0], '"')) {
            $argv[] = $match[1];
        } elseif (isset($match[2]) && str_starts_with($match[0], "'")) {
            $argv[] = $match[2];
        } else {
            $argv[] = $match[3] ?? $match[0];
        }
    }
    if ($argv === []) {
        throw new RuntimeException('RB_MYSQL_ADMIN did not contain a command.');
    }
    return $argv;
}

function rb_test_mysql_process_env(): array
{
    $env = [];
    $fromGetenv = getenv();
    if (is_array($fromGetenv)) {
        foreach ($fromGetenv as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $env[$key] = $value;
            }
        }
    }
    $pass = getenv('RB_MYSQL_ADMIN_PASS');
    if ($pass === false || $pass === '') {
        $pass = getenv('MYSQL_PWD');
    }
    if (is_string($pass) && $pass !== '') {
        $env['MYSQL_PWD'] = $pass;
    }
    if (!isset($env['PATH']) || $env['PATH'] === '') {
        $path = getenv('PATH');
        $env['PATH'] = is_string($path) && $path !== '' ? $path : '/usr/bin:/bin';
    }
    return $env;
}

/**
 * @param list<string> $argv
 * @return array{code:int,stdout:string,stderr:string}
 */
function rb_test_mysql_run(array $argv): array
{
    if ($argv === [] || $argv[0] === '') {
        throw new RuntimeException('MySQL administrator command is empty.');
    }
    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($argv, $descriptor, $pipes, null, rb_test_mysql_process_env());
    if (!is_resource($process)) {
        throw new RuntimeException('MySQL administrator command failed.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    return [
        'code' => is_int($code) ? $code : 1,
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
}

/**
 * @return list<list<string>>
 */
function rb_test_mysql_admin_candidates(bool $query): array
{
    $custom = rb_test_mysql_admin_command();
    $queryFlags = $query ? ['--batch', '--skip-column-names'] : [];
    if ($custom !== []) {
        return [array_merge($custom, $queryFlags)];
    }
    $user = getenv('RB_MYSQL_ADMIN_USER') ?: 'root';
    return [
        array_merge(['mysql', '--protocol=tcp', '-h', '127.0.0.1', '-u', $user], $queryFlags),
        array_merge(['mysql', '--protocol=socket'], $queryFlags),
        array_merge(['sudo', '-n', 'mysql', '--protocol=socket'], $queryFlags),
    ];
}

function rb_test_mysql_admin_sql(string $sql): void
{
    foreach (rb_test_mysql_admin_candidates(false) as $argv) {
        $result = rb_test_mysql_run(array_merge($argv, ['-e', $sql]));
        if ($result['code'] === 0) {
            return;
        }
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
    foreach (rb_test_mysql_admin_candidates(true) as $argv) {
        $result = rb_test_mysql_run(array_merge($argv, ['-e', $sql]));
        if ($result['code'] === 0) {
            $lines = preg_split("/\r\n|\n|\r/", rtrim($result['stdout'], "\r\n"));
            if ($lines === false || $lines === ['']) {
                return [];
            }
            return $lines;
        }
    }
    throw new RuntimeException('MySQL administrator query failed.');
}
