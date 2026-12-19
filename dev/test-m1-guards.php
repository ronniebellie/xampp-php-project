<?php
/**
 * Prove unsafe M1 test configurations are rejected before destructive SQL.
 * This file does not create or drop account tables.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "REFUSE: M1 guard tests run only from the CLI.\n");
    exit(1);
}

$root = dirname(__DIR__);
$checks = 0;
function m1guard(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function m1guard_databases(): array
{
    $output = [];
    exec('sudo mysql --protocol=socket --batch --skip-column-names -e ' . escapeshellarg('SHOW DATABASES'), $output, $code);
    if ($code !== 0) {
        throw new RuntimeException('Could not list local databases for the guard check.');
    }
    sort($output);
    return $output;
}

function m1guard_run(string $script, array $env): array
{
    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open([PHP_BINARY, $script], $descriptor, $pipes, dirname(__DIR__), $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start guard subprocess.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    return ['code' => $code, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

$before = m1guard_databases();
$baseEnv = [
    'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    'RB_M1_DB_HOST' => '203.0.113.1',
];

foreach (['test-m1-privacy.php', 'test-m1-http.php'] as $script) {
    $path = $root . '/dev/' . $script;
    $missing = m1guard_run($path, $baseEnv);
    m1guard($missing['code'] === 2, $script . ' refuses to run without destructive-test opt-in');
    m1guard(str_contains($missing['stderr'], 'REFUSE: set RB_M1_ALLOW_DESTRUCTIVE_TESTS=1'), $script . ' explains the missing opt-in');
    m1guard(!str_contains($missing['stdout'], 'passed'), $script . ' does not report success without opt-in');

    $production = m1guard_run($path, $baseEnv + [
        'RB_M1_ALLOW_DESTRUCTIVE_TESTS' => '1',
        'RB_M1_DB_NAME' => 'ronbelisle_premium',
    ]);
    m1guard($production['code'] === 1, $script . ' refuses the production database name');
    m1guard(str_contains($production['stderr'], 'production database names are not allowed'), $script . ' names the production-database refusal');

    $legacy = m1guard_run($path, $baseEnv + [
        'RB_M1_ALLOW_DESTRUCTIVE_TESTS' => '1',
        'RB_M1_DB_NAME' => 'retirement_calculators',
    ]);
    m1guard($legacy['code'] === 1, $script . ' refuses the legacy production database name');

    $reuse = m1guard_run($path, $baseEnv + [
        'RB_M1_ALLOW_DESTRUCTIVE_TESTS' => '1',
        'RB_M1_DB_NAME' => 'rb_m1_privacy_test',
    ]);
    m1guard($reuse['code'] === 1, $script . ' refuses to reuse an existing database');
}

$server = '127.0.0.1:18751';
$descriptor = [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/rb-m1-guard-server.log', 'w'], 2 => ['file', sys_get_temp_dir() . '/rb-m1-guard-server.log', 'a']];
$process = proc_open([PHP_BINARY, '-S', $server, '-t', $root], $descriptor, $pipes, $root, [
    'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    'RB_M1_ALLOW_DESTRUCTIVE_TESTS' => '1',
]);
m1guard(is_resource($process), 'guard HTTP server started');
usleep(250000);
foreach (['test-m1-privacy.php', 'test-m1-http.php'] as $script) {
    $ch = curl_init('http://' . $server . '/dev/' . $script);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    m1guard($status === 403 && str_contains($body, 'REFUSE: M1 destructive tests run only from the CLI.'), $script . ' refuses non-CLI execution');
}
proc_terminate($process);
proc_close($process);

$after = m1guard_databases();
m1guard($before === $after, 'unsafe M1 test configurations do not create or drop databases');
m1guard(!in_array('ronbelisle_premium', $after, true), 'guard checks did not create the production database name');

echo "M1 guard tests passed ({$checks} checks).\n";
