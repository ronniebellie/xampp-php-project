<?php
/**
 * Single outbound email boundary for account recovery.
 * Never logs message bodies, recipients, or reset tokens.
 */
declare(strict_types=1);

require_once __DIR__ . '/config_bootstrap.php';

function rb_mail_settings(): array
{
    $cfg = rb_config();
    $email = is_array($cfg['email'] ?? null) ? $cfg['email'] : [];
    $transport = strtolower(trim((string) ($email['transport'] ?? rb_env('RB_MAIL_TRANSPORT', ''))));
    return [
        'transport' => $transport,
        'from' => (string) ($email['from'] ?? rb_env('RB_MAIL_FROM', '')),
        'from_name' => (string) ($email['from_name'] ?? rb_env('RB_MAIL_FROM_NAME', 'Ron Belisle')),
        'smtp_host' => (string) ($email['smtp_host'] ?? rb_env('RB_SMTP_HOST', '')),
        'smtp_port' => (int) ($email['smtp_port'] ?? rb_env('RB_SMTP_PORT', 587)),
        'smtp_user' => (string) ($email['smtp_user'] ?? rb_env('RB_SMTP_USER', '')),
        'smtp_pass' => (string) ($email['smtp_pass'] ?? rb_env('RB_SMTP_PASS', '')),
        'smtp_secure' => strtolower((string) ($email['smtp_secure'] ?? rb_env('RB_SMTP_SECURE', 'tls'))),
        'log_dir' => (string) ($email['log_dir'] ?? rb_env('RB_MAIL_LOG_DIR', '')),
    ];
}

function rb_mail_configured(): bool
{
    $settings = rb_mail_settings();
    if ($settings['from'] === '' || !filter_var($settings['from'], FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    if ($settings['transport'] === 'log') {
        return $settings['log_dir'] !== '' && rb_env('RB_MAIL_ALLOW_LOG') === '1';
    }
    if ($settings['transport'] === 'smtp') {
        return rb_mail_smtp_transport_allowed($settings);
    }
    return false;
}

function rb_mail_smtp_transport_allowed(array $settings): bool
{
    $host = $settings['smtp_host'];
    $secure = $settings['smtp_secure'];
    if ($host === '' || $settings['smtp_port'] < 1 || $settings['smtp_port'] > 65535) {
        return false;
    }
    if (preg_match('/[\s\/\\\\]/', $host) === 1) {
        return false;
    }
    return $secure === 'tls' || $secure === 'ssl';
}

function rb_mail_tls_context(string $host)
{
    return stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $host,
            'SNI_enabled' => true,
            'disable_compression' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ],
    ]);
}

function rb_mail_enable_verified_tls($fp, string $host): bool
{
    stream_context_set_option($fp, 'ssl', 'verify_peer', true);
    stream_context_set_option($fp, 'ssl', 'verify_peer_name', true);
    stream_context_set_option($fp, 'ssl', 'allow_self_signed', false);
    stream_context_set_option($fp, 'ssl', 'peer_name', $host);
    stream_context_set_option($fp, 'ssl', 'SNI_enabled', true);
    stream_context_set_option($fp, 'ssl', 'disable_compression', true);
    $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    return stream_socket_enable_crypto($fp, true, $method);
}

function rb_mail_send(string $to, string $subject, string $body): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || $subject === '' || $body === '') {
        return false;
    }
    if (!rb_mail_configured()) {
        error_log('Account email is not configured');
        return false;
    }

    $settings = rb_mail_settings();
    try {
        if ($settings['transport'] === 'log') {
            return rb_mail_write_log($settings['log_dir'], $to, $subject, $body);
        }
        if ($settings['transport'] === 'smtp') {
            return rb_mail_send_smtp($settings, $to, $subject, $body);
        }
    } catch (Throwable $e) {
        error_log('Account email delivery failed');
        return false;
    }
    return false;
}

function rb_mail_write_log(string $directory, string $to, string $subject, string $body): bool
{
    if ($directory === '' || str_contains($directory, "\0")) {
        return false;
    }
    if ((!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) || is_link($directory)) {
        return false;
    }
    $path = rtrim($directory, '/') . '/' . hash('sha256', strtolower($to)) . '.json';
    $payload = json_encode([
        'to' => $to,
        'subject' => $subject,
        'body' => $body,
        'sent_at' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES);
    return is_string($payload) && file_put_contents($path, $payload, LOCK_EX) !== false;
}

function rb_mail_send_smtp(array $settings, string $to, string $subject, string $body): bool
{
    if (!rb_mail_smtp_transport_allowed($settings)) {
        return false;
    }
    $host = $settings['smtp_host'];
    $port = (int) $settings['smtp_port'];
    $secure = $settings['smtp_secure'];
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $context = rb_mail_tls_context($host);
    $fp = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
    if (!is_resource($fp)) {
        return false;
    }
    stream_set_timeout($fp, 10);

    $read = static function () use ($fp): string {
        $data = '';
        while (!feof($fp)) {
            $line = fgets($fp, 515);
            if ($line === false) {
                break;
            }
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };
    $write = static function (string $command) use ($fp): void {
        fwrite($fp, $command . "\r\n");
    };
    $expect = static function (string $response, string $code): bool {
        return str_starts_with($response, $code);
    };

    try {
        if (!$expect($read(), '220')) {
            return false;
        }
        $write('EHLO ronbelisle.com');
        if (!$expect($read(), '250')) {
            return false;
        }
        if ($secure === 'tls') {
            $write('STARTTLS');
            if (!$expect($read(), '220') || !rb_mail_enable_verified_tls($fp, $host)) {
                return false;
            }
            $write('EHLO ronbelisle.com');
            if (!$expect($read(), '250')) {
                return false;
            }
        }
        if ($settings['smtp_user'] !== '') {
            $write('AUTH LOGIN');
            if (!$expect($read(), '334')) {
                return false;
            }
            $write(base64_encode($settings['smtp_user']));
            if (!$expect($read(), '334')) {
                return false;
            }
            $write(base64_encode($settings['smtp_pass']));
            if (!$expect($read(), '235')) {
                return false;
            }
        }
        $write('MAIL FROM:<' . $settings['from'] . '>');
        if (!$expect($read(), '250')) {
            return false;
        }
        $write('RCPT TO:<' . $to . '>');
        $rcpt = $read();
        if (!$expect($rcpt, '250') && !$expect($rcpt, '251')) {
            return false;
        }
        $write('DATA');
        if (!$expect($read(), '354')) {
            return false;
        }
        $fromName = trim(str_replace(["\r", "\n"], '', $settings['from_name']));
        $headers = [
            'From: ' . ($fromName !== '' ? $fromName . ' ' : '') . '<' . $settings['from'] . '>',
            'To: <' . $to . '>',
            'Subject: ' . str_replace(["\r", "\n"], '', $subject),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        $write(implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n.", "\n..", $body) . "\r\n.");
        if (!$expect($read(), '250')) {
            return false;
        }
        $write('QUIT');
        return true;
    } finally {
        fclose($fp);
    }
}
