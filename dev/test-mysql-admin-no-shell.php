<?php
/**
 * Prove the disposable MySQL admin helper runs without a shell and can query locally.
 */
declare(strict_types=1);

require_once __DIR__ . '/mysql_admin.php';

$checks = 0;
$failures = [];
$expect = static function (bool $ok, string $message) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) {
        $failures[] = $message;
    }
};

$source = (string) file_get_contents(__DIR__ . '/mysql_admin.php');
$expect(!preg_match('/\bexec\s*\(/', $source), 'mysql_admin.php still calls exec()');
$expect(!str_contains($source, 'shell_exec'), 'mysql_admin.php still calls shell_exec()');
$expect(!str_contains($source, 'escapeshellarg'), 'mysql_admin.php still builds a shell command string');
$expect(str_contains($source, 'proc_open($argv'), 'mysql_admin.php does not use proc_open argument arrays');

$parsed = rb_test_mysql_parse_admin_argv('mysql --protocol=socket');
$expect($parsed === ['mysql', '--protocol=socket'], 'plain RB_MYSQL_ADMIN command was not split into arguments');
$json = rb_test_mysql_parse_admin_argv('["sudo","-n","mysql"]');
$expect($json === ['sudo', '-n', 'mysql'], 'JSON RB_MYSQL_ADMIN command was not preserved');

$rejected = false;
try {
    rb_test_mysql_parse_admin_argv('mysql; rm -rf /');
} catch (RuntimeException $e) {
    $rejected = true;
}
$expect($rejected, 'shell operators in RB_MYSQL_ADMIN were not rejected');

try {
    $rows = rb_test_mysql_admin_query('SELECT 1');
    $expect($rows !== [] && trim((string) $rows[0]) === '1', 'admin query did not return SELECT 1');
    rb_test_mysql_admin_sql('SELECT 1');
    $expect(true, 'admin SQL command succeeded');
} catch (Throwable $e) {
    $expect(false, 'local MySQL admin helper failed: ' . $e->getMessage());
}

if ($failures) {
    fwrite(STDERR, "MySQL admin helper tests failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "MySQL admin helper tests passed ({$checks} checks).\n";
