<?php
/**
 * M3c D2: Checkout return URLs come from configured origin.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$checks = 0;
function m3cUrl(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function m3c_origin_probe(string $root, ?array $config): array
{
    $configFile = '';
    $env = [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    if (is_array($config)) {
        $configFile = tempnam(sys_get_temp_dir(), 'rb-m3c-origin-');
        file_put_contents($configFile, "<?php\nreturn " . var_export($config, true) . ";\n");
        $env['RB_CONFIG_FILE'] = $configFile;
    }
    $code = 'require ' . var_export($root . '/includes/auth_origin.php', true) . ';'
        . ' $out=["consumer_reset"=>rb_consumer_reset_origin(),"advisor_reset"=>rb_advisor_reset_origin()];'
        . ' try { $out["consumer"]=rb_consumer_site_origin(); } catch (Throwable $e) { $out["consumer_error"]=true; }'
        . ' try { $out["advisor"]=rb_advisor_site_origin(); } catch (Throwable $e) { $out["advisor_error"]=true; }'
        . ' echo json_encode($out);';
    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open([PHP_BINARY, '-r', $code], $descriptor, $pipes, $root, $env);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($configFile !== '') {
        unlink($configFile);
    }
    if ($status !== 0) {
        throw new RuntimeException('origin probe failed: ' . $stderr);
    }
    $decoded = json_decode((string) $stdout, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('origin probe returned invalid JSON');
    }
    return $decoded;
}

$production = m3c_origin_probe($root, null);
m3cUrl($production['consumer'] === 'https://ronbelisle.com', 'unconfigured production consumer origin stays https://ronbelisle.com');
m3cUrl($production['advisor'] === 'https://calcforadvisors.ronbelisle.com', 'unconfigured advisor origin stays on the advisor host');

$configuredProd = m3c_origin_probe($root, [
    'auth' => ['consumer_base_url' => 'https://ronbelisle.com'],
    'stripe' => ['calcforadvisors_base_url' => 'https://calcforadvisors.ronbelisle.com'],
]);
m3cUrl($configuredProd['consumer'] === 'https://ronbelisle.com', 'production consumer config yields the live origin');
m3cUrl(
    $configuredProd['consumer'] . '/success.php?session_id={CHECKOUT_SESSION_ID}' === 'https://ronbelisle.com/success.php?session_id={CHECKOUT_SESSION_ID}',
    'production consumer success URL matches the live URL'
);
m3cUrl(
    $configuredProd['consumer'] . '/subscribe.php?canceled=true' === 'https://ronbelisle.com/subscribe.php?canceled=true',
    'production consumer cancel URL matches the live URL'
);
m3cUrl(
    $configuredProd['consumer'] . '/premium/journey-success.php?session_id={CHECKOUT_SESSION_ID}' === 'https://ronbelisle.com/premium/journey-success.php?session_id={CHECKOUT_SESSION_ID}',
    'production Journey success URL matches the live URL'
);
m3cUrl(
    $configuredProd['advisor'] . '/success.php?session_id={CHECKOUT_SESSION_ID}' === 'https://calcforadvisors.ronbelisle.com/success.php?session_id={CHECKOUT_SESSION_ID}',
    'production advisor success URL matches the live URL'
);

$staging = m3c_origin_probe($root, [
    'auth' => [
        'consumer_base_url' => 'https://staging.example.invalid',
        'allow_dev_origins' => true,
    ],
    'stripe' => [
        'calcforadvisors_base_url' => 'https://cfa-staging.example.invalid',
    ],
]);
m3cUrl($staging['consumer'] === 'https://staging.example.invalid', 'staging consumer origin is used when explicitly allowed');
m3cUrl($staging['advisor'] === 'https://cfa-staging.example.invalid', 'staging advisor origin is used when explicitly allowed');

$rejectedHttp = m3c_origin_probe($root, [
    'auth' => ['consumer_base_url' => 'http://ronbelisle.com'],
]);
m3cUrl($rejectedHttp['consumer_reset'] === null, 'production consumer origin rejects http');
m3cUrl(!empty($rejectedHttp['consumer_error']), 'invalid configured consumer origin fails closed');

$rejectedHost = m3c_origin_probe($root, [
    'auth' => ['consumer_base_url' => 'https://evil.example.invalid'],
]);
m3cUrl($rejectedHost['consumer_reset'] === null, 'unallowlisted consumer origin is rejected without the dev flag');
m3cUrl(!empty($rejectedHost['consumer_error']), 'unallowlisted configured consumer origin fails closed');

$consumerSource = file_get_contents($root . '/includes/consumer_checkout.php');
$journeySource = file_get_contents($root . '/premium/journey-checkout.php');
$cfaSource = file_get_contents($root . '/calcforadvisors/create-checkout-session.php');
m3cUrl(is_string($consumerSource) && str_contains($consumerSource, 'rb_consumer_site_origin()'), 'consumer checkout builds return URLs from the configured origin');
m3cUrl(is_string($consumerSource) && !str_contains($consumerSource, 'https://ronbelisle.com/success.php'), 'consumer checkout no longer hardcodes the production success URL');
m3cUrl(is_string($journeySource) && str_contains($journeySource, 'rb_consumer_site_origin()'), 'Journey checkout builds return URLs from the configured origin');
m3cUrl(is_string($journeySource) && !str_contains($journeySource, "\$baseUrl = 'https://ronbelisle.com'"), 'Journey checkout no longer hardcodes the production origin');
m3cUrl(is_string($cfaSource) && str_contains($cfaSource, 'rb_advisor_site_origin()'), 'advisor checkout builds return URLs from the configured origin');

echo "M3c checkout URL tests passed ({$checks} checks).\n";
