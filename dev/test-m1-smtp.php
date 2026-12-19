<?php
/**
 * Encrypted SMTP checks for M1 password-reset delivery.
 * Uses local fixture servers only. Does not send production mail.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "REFUSE: M1 SMTP tests run only from the CLI.\n");
    exit(1);
}

$root = dirname(__DIR__);
$checks = 0;
function m1smtp(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$mailer = (string) file_get_contents($root . '/includes/mailer.php');
m1smtp(str_contains($mailer, "'verify_peer' => true") && str_contains($mailer, "'verify_peer_name' => true"), 'SMTP client enables certificate and hostname verification');
m1smtp(str_contains($mailer, "'allow_self_signed' => false"), 'SMTP client rejects self-signed certificates');
m1smtp(!str_contains($mailer, 'STREAM_CRYPTO_METHOD_TLS_CLIENT') || str_contains($mailer, 'STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT'), 'SMTP client requires TLS 1.2 or newer');

function m1smtp_config(array $email): string
{
    $path = sys_get_temp_dir() . '/rb-m1-smtp-config-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($path, "<?php\nreturn " . var_export(['email' => $email], true) . ";\n");
    return $path;
}

function m1smtp_child(string $configPath, string $root): array
{
    $code = 'putenv("RB_CONFIG_FILE=' . $configPath . '");'
        . ' require ' . var_export($root . '/includes/mailer.php', true) . ';'
        . ' $configured = rb_mail_configured() ? "yes" : "no";'
        . ' $sent = rb_mail_send("m1-smtp@example.invalid", "M1 SMTP", "fixture") ? "sent" : "failed";'
        . ' echo $configured . " " . $sent;';
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
    return ['configured' => str_starts_with(trim($output), 'yes'), 'sent' => str_ends_with(trim($output), 'sent')];
}

$plain = m1smtp_config([
    'transport' => 'smtp',
    'from' => 'noreply@example.invalid',
    'smtp_host' => '127.0.0.1',
    'smtp_port' => 2525,
    'smtp_secure' => '',
]);
$plainResult = m1smtp_child($plain, $root);
m1smtp(!$plainResult['configured'] && !$plainResult['sent'], 'unencrypted SMTP settings are rejected');
unlink($plain);

$none = m1smtp_config([
    'transport' => 'smtp',
    'from' => 'noreply@example.invalid',
    'smtp_host' => '127.0.0.1',
    'smtp_port' => 2525,
    'smtp_secure' => 'none',
]);
$noneResult = m1smtp_child($none, $root);
m1smtp(!$noneResult['configured'] && !$noneResult['sent'], 'unsupported SMTP security settings are rejected');
unlink($none);

$sendmail = m1smtp_config([
    'transport' => 'sendmail',
    'from' => 'noreply@example.invalid',
    'smtp_host' => '127.0.0.1',
    'smtp_port' => 587,
    'smtp_secure' => 'tls',
]);
$sendmailResult = m1smtp_child($sendmail, $root);
m1smtp(!$sendmailResult['configured'] && !$sendmailResult['sent'], 'unsupported mail transports are rejected');
unlink($sendmail);

$plainPort = 18761;
$plainLog = sys_get_temp_dir() . '/rb-m1-smtp-plain-' . bin2hex(random_bytes(4)) . '.log';
$plainServer = sys_get_temp_dir() . '/rb-m1-smtp-plain-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($plainServer, <<<'PHP'
<?php
$port = (int) $argv[1];
$log = $argv[2];
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
file_put_contents($log, "ready\n");
$fp = stream_socket_accept($server, 8);
if (!$fp) { exit(0); }
fwrite($fp, "220 fixture\r\n");
while (!feof($fp)) {
    $line = fgets($fp, 515);
    if ($line === false) { break; }
    file_put_contents($log, $line, FILE_APPEND);
    $command = strtoupper(strtok(trim($line), ' '));
    if ($command === 'EHLO' || $command === 'HELO') { fwrite($fp, "250 fixture\r\n"); continue; }
    if ($command === 'STARTTLS') { fwrite($fp, "454 TLS unavailable\r\n"); continue; }
    if ($command === 'QUIT') { fwrite($fp, "221 bye\r\n"); break; }
    fwrite($fp, "250 ignored\r\n");
}
PHP);
$plainProc = proc_open([PHP_BINARY, $plainServer, (string) $plainPort, $plainLog], [0 => ['pipe', 'r'], 1 => ['file', $plainLog, 'a'], 2 => ['file', $plainLog, 'a']], $plainPipes);
usleep(200000);
$starttlsConfig = m1smtp_config([
    'transport' => 'smtp',
    'from' => 'noreply@example.invalid',
    'smtp_host' => '127.0.0.1',
    'smtp_port' => $plainPort,
    'smtp_secure' => 'tls',
]);
$starttlsResult = m1smtp_child($starttlsConfig, $root);
$plainTranscript = is_file($plainLog) ? (string) file_get_contents($plainLog) : '';
m1smtp($starttlsResult['configured'] && !$starttlsResult['sent'], 'STARTTLS failure does not fall back to plaintext delivery');
m1smtp(!str_contains($plainTranscript, 'MAIL FROM') && !str_contains($plainTranscript, 'AUTH '), 'failed STARTTLS never sends credentials or message data');
proc_terminate($plainProc);
proc_close($plainProc);
unlink($starttlsConfig);
unlink($plainServer);
if (is_file($plainLog)) {
    unlink($plainLog);
}

$certDir = sys_get_temp_dir() . '/rb-m1-smtp-cert-' . bin2hex(random_bytes(4));
mkdir($certDir, 0700);
$cert = $certDir . '/cert.pem';
$key = $certDir . '/key.pem';
exec('openssl req -x509 -newkey rsa:2048 -keyout ' . escapeshellarg($key) . ' -out ' . escapeshellarg($cert) . ' -days 1 -nodes -subj ' . escapeshellarg('/CN=wrong.example.invalid') . ' >/dev/null 2>&1', $opensslOut, $opensslCode);
m1smtp($opensslCode === 0 && is_file($cert) && is_file($key), 'SMTP fixture certificate created');

$tlsPort = 18762;
$tlsLog = $certDir . '/tls.log';
$tlsServer = $certDir . '/server.php';
file_put_contents($tlsServer, <<<'PHP'
<?php
$port = (int) $argv[1];
$log = $argv[2];
$cert = $argv[3];
$context = stream_context_create(['ssl' => ['local_cert' => $cert, 'local_pk' => $argv[4], 'allow_self_signed' => true]]);
$server = stream_socket_server('ssl://127.0.0.1:' . $port, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
file_put_contents($log, $server ? "ready\n" : "bind-failed\n");
if (!$server) { exit(1); }
$fp = @stream_socket_accept($server, 8);
file_put_contents($log, $fp ? "accepted\n" : "handshake-failed\n", FILE_APPEND);
PHP);
$tlsProc = proc_open([PHP_BINARY, $tlsServer, (string) $tlsPort, $tlsLog, $cert, $key], [0 => ['pipe', 'r'], 1 => ['file', $tlsLog, 'a'], 2 => ['file', $tlsLog, 'a']], $tlsPipes);
usleep(250000);
$tlsConfig = m1smtp_config([
    'transport' => 'smtp',
    'from' => 'noreply@example.invalid',
    'smtp_host' => '127.0.0.1',
    'smtp_port' => $tlsPort,
    'smtp_secure' => 'ssl',
]);
$tlsResult = m1smtp_child($tlsConfig, $root);
m1smtp($tlsResult['configured'] && !$tlsResult['sent'], 'SMTP delivery fails when the certificate or hostname cannot be verified');
proc_terminate($tlsProc);
proc_close($tlsProc);
unlink($tlsConfig);
foreach (glob($certDir . '/*') ?: [] as $file) {
    unlink($file);
}
rmdir($certDir);

echo "M1 SMTP tests passed ({$checks} checks).\n";
