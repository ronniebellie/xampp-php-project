<?php
/**
 * Prove a built release archive does not contain Node tooling or CI metadata.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$checks = 0;
$failures = [];

$expect = static function (bool $ok, string $message) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) {
        $failures[] = $message;
    }
};

$deployignore = (string) file_get_contents($root . '/.deployignore');
$buildScript = (string) file_get_contents($root . '/scripts/build-release.sh');
foreach (['/package.json', '/package-lock.json', 'node_modules/', '/.github/'] as $rule) {
    $expect(str_contains($deployignore, $rule), ".deployignore is missing {$rule}");
}
foreach (['package.json', 'package-lock.json', 'node_modules', '.github'] as $path) {
    $expect(str_contains($buildScript, $path), "build-release.sh does not exclude or forbid {$path}");
}

$workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
$expect(preg_match('/uses:\s+\S+@[0-9a-f]{40}\s+#\s+\S+/', $workflow) === 1, 'CI workflow does not pin actions to commit SHAs');
$expect(!preg_match('/uses:\s+\S+@v\d+/', $workflow), 'CI workflow still uses a mutable action tag');

$helperJs = (string) file_get_contents($root . '/dev/mysql-admin.js');
$helperPhp = (string) file_get_contents($root . '/dev/mysql_admin.php');
$expect(!str_contains($helperJs, 'shell: true') && !str_contains($helperJs, 'shell:true'), 'mysql-admin.js still enables a shell');
$expect(!preg_match('/\bexec\s*\(/', $helperPhp), 'mysql_admin.php still uses exec()');
$expect(str_contains($helperPhp, 'proc_open($argv'), 'mysql_admin.php does not run argument arrays');

$tmpdir = sys_get_temp_dir() . '/rb-release-exclude-' . bin2hex(random_bytes(6));
mkdir($tmpdir, 0700);
$archive = $tmpdir . '/release.tar.gz';
$extract = $tmpdir . '/extract';
mkdir($extract, 0700);

try {
    $command = [
        'bash',
        $root . '/scripts/build-release.sh',
        '--ref',
        'HEAD',
        '--output',
        $archive,
    ];
    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($command, $descriptor, $pipes, $root);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the release build.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $expect($status === 0, 'release build failed: ' . trim($stderr . "\n" . $stdout));
    $expect(is_file($archive), 'release archive was not created');

    if (is_file($archive)) {
        $listProc = proc_open(['tar', '-tzf', $archive], $descriptor, $listPipes, $root);
        if (!is_resource($listProc)) {
            throw new RuntimeException('Could not list the release archive.');
        }
        fclose($listPipes[0]);
        $listing = (string) stream_get_contents($listPipes[1]);
        fclose($listPipes[1]);
        fclose($listPipes[2]);
        $listStatus = proc_close($listProc);
        $expect($listStatus === 0, 'could not list release archive contents');

        $entries = preg_split("/\r\n|\n|\r/", trim($listing)) ?: [];
        $normalized = [];
        foreach ($entries as $entry) {
            $normalized[] = ltrim(preg_replace('#^\./#', '', $entry) ?? $entry, '/');
        }
        foreach (['package.json', 'package-lock.json', 'node_modules', 'node_modules/', '.github', '.github/'] as $forbidden) {
            $found = false;
            foreach ($normalized as $entry) {
                if ($entry === $forbidden || str_starts_with($entry, rtrim($forbidden, '/') . '/')) {
                    $found = true;
                    break;
                }
            }
            $expect(!$found, "release archive contains {$forbidden}");
        }
        $expect($normalized !== [], 'release archive listing was empty');
        $expect(in_array('index.php', $normalized, true) || in_array('./index.php', $entries, true), 'release archive is missing index.php');
    }
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpdir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($tmpdir);
}

if ($failures) {
    fwrite(STDERR, "Release exclusion tests failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Release exclusion tests passed ({$checks} checks).\n";
