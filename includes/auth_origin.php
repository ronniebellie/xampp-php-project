<?php
/**
 * Trusted origins for account-recovery links.
 * Reset destinations come only from explicit configuration, never from Host
 * or forwarded-host headers.
 */
declare(strict_types=1);

require_once __DIR__ . '/config_bootstrap.php';

function rb_auth_dev_origins_allowed(): bool
{
    $cfg = rb_config();
    $auth = is_array($cfg['auth'] ?? null) ? $cfg['auth'] : [];
    if (!empty($auth['allow_dev_origins'])) {
        return true;
    }
    return rb_env('RB_ALLOW_DEV_AUTH_ORIGIN') === '1';
}

function rb_normalize_configured_origin(?string $raw, array $productionHosts): ?string
{
    if (!is_string($raw)) {
        return null;
    }
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 253) {
        return null;
    }
    $parts = parse_url($raw);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        return null;
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path !== '' && $path !== '/') {
        return null;
    }

    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower((string) $parts['host']);
    $port = isset($parts['port']) ? (int) $parts['port'] : null;
    $productionHosts = array_map('strtolower', $productionHosts);

    if (in_array($host, $productionHosts, true)) {
        if ($scheme !== 'https' || ($port !== null && $port !== 443)) {
            return null;
        }
        $canonical = $productionHosts[0];
        return 'https://' . $canonical;
    }

    if (!rb_auth_dev_origins_allowed()) {
        return null;
    }
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }
    if ($port !== null && ($port < 1 || $port > 65535)) {
        return null;
    }
    $origin = $scheme . '://' . $host;
    if ($port !== null && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
        $origin .= ':' . $port;
    }
    return $origin;
}

function rb_consumer_reset_origin(): ?string
{
    $cfg = rb_config();
    $auth = is_array($cfg['auth'] ?? null) ? $cfg['auth'] : [];
    $configured = $auth['consumer_base_url'] ?? rb_env('RB_CONSUMER_BASE_URL');
    return rb_normalize_configured_origin(is_string($configured) ? $configured : null, ['ronbelisle.com', 'www.ronbelisle.com']);
}

/**
 * Origin used for consumer Checkout return URLs.
 * Configured consumer_base_url wins. Production falls back to https://ronbelisle.com
 * so existing live success and cancel URLs stay unchanged.
 */
function rb_consumer_configured_origin_raw(): string
{
    $cfg = rb_config();
    $auth = is_array($cfg['auth'] ?? null) ? $cfg['auth'] : [];
    $configured = $auth['consumer_base_url'] ?? rb_env('RB_CONSUMER_BASE_URL');
    return is_string($configured) ? trim($configured) : '';
}

function rb_consumer_site_origin(): string
{
    if (rb_consumer_configured_origin_raw() !== '') {
        $configured = rb_consumer_reset_origin();
        if (!is_string($configured) || $configured === '') {
            throw new RuntimeException('Consumer site origin is not valid.');
        }
        return $configured;
    }
    return 'https://ronbelisle.com';
}

/**
 * Origin used for Calc for Advisors Checkout return URLs.
 */
function rb_advisor_configured_origin_raw(): string
{
    $cfg = rb_config();
    $stripe = is_array($cfg['stripe'] ?? null) ? $cfg['stripe'] : [];
    $configured = $stripe['calcforadvisors_base_url'] ?? rb_env('RB_CALCFORADVISORS_BASE_URL');
    if (!is_string($configured) || trim($configured) === '') {
        $configured = defined('CALCFORADVISORS_BASE_URL') ? (string) CALCFORADVISORS_BASE_URL : '';
    }
    return is_string($configured) ? trim($configured) : '';
}

function rb_advisor_site_origin(): string
{
    $raw = rb_advisor_configured_origin_raw();
    if ($raw !== '') {
        $configured = rb_advisor_reset_origin();
        if (!is_string($configured) || $configured === '') {
            throw new RuntimeException('Advisor site origin is not valid.');
        }
        return $configured;
    }
    return 'https://calcforadvisors.ronbelisle.com';
}

function rb_advisor_reset_origin(): ?string
{
    $cfg = rb_config();
    $stripe = is_array($cfg['stripe'] ?? null) ? $cfg['stripe'] : [];
    $configured = $stripe['calcforadvisors_base_url'] ?? rb_env('RB_CALCFORADVISORS_BASE_URL');
    if (!is_string($configured) || trim($configured) === '') {
        $configured = defined('CALCFORADVISORS_BASE_URL') ? (string) CALCFORADVISORS_BASE_URL : '';
    }
    return rb_normalize_configured_origin(is_string($configured) ? $configured : null, ['calcforadvisors.ronbelisle.com']);
}
