<?php
/**
 * Prove unsafe P1 test configurations are rejected before destructive SQL.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "REFUSE: P1 guard tests run only from the CLI.\n");
    exit(1);
}

$root = dirname(__DIR__);
$checks = 0;
function p1guard(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function p1guard_run(array $env): array
{
    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/dev/test-p1-complimentary-premium.php'], $descriptor, $pipes, dirname(__DIR__), $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start P1 guard subprocess.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    return ['code' => $code, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

$missing = p1guard_run(['PATH' => getenv('PATH') ?: '/usr/bin:/bin']);
p1guard($missing['code'] !== 0, 'missing opt-in is refused');
p1guard(str_contains($missing['stderr'], 'REFUSE: set RB_P1_ALLOW_DESTRUCTIVE_TESTS=1'), 'missing opt-in explains the refusal');

$named = p1guard_run([
    'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    'RB_P1_ALLOW_DESTRUCTIVE_TESTS' => '1',
    'RB_P1_DB_NAME' => 'ronbelisle_premium',
]);
p1guard($named['code'] !== 0, 'production database name is refused');
p1guard(str_contains($named['stderr'], 'REFUSE: production database names are not allowed'), 'production database refusal is explicit');

$other = p1guard_run([
    'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    'RB_P1_ALLOW_DESTRUCTIVE_TESTS' => '1',
    'RB_P1_DB_NAME' => 'some_other_db',
]);
p1guard($other['code'] !== 0, 'named disposable override is refused');

echo "P1 complimentary guard tests passed ({$checks} checks).\n";
