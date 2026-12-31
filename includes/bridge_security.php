<?php
require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/csrf.php';

function rb_bridge_normalize_origin(string $value): string
{
    $value = trim($value);
    if ($value === '' || strtolower($value) === 'null') {
        return '';
    }
    $parts = parse_url($value);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower((string) $parts['host']);
    if ($scheme !== 'https' && $scheme !== 'http') {
        return '';
    }
    $origin = $scheme . '://' . $host;
    if (isset($parts['port'])) {
        $port = (int) $parts['port'];
        if (!(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
            $origin .= ':' . $port;
        }
    }
    return $origin;
}

function rb_bridge_request_origin(): string
{
    $origin = rb_bridge_normalize_origin((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '') {
        return $origin;
    }
    return rb_bridge_normalize_origin((string) ($_SERVER['HTTP_REFERER'] ?? ''));
}

function rb_bridge_handoff_origin_allowed(string $origin): bool
{
    $origin = rb_bridge_normalize_origin($origin);
    if ($origin === '') {
        return false;
    }
    $allowed = ['https://calcforadvisors.ronbelisle.com'];
    if (function_exists('rb_advisor_site_origin')) {
        try {
            $configured = rb_bridge_normalize_origin(rb_advisor_site_origin());
            if ($configured !== '') {
                $allowed[] = $configured;
            }
        } catch (Throwable $e) {
            // Keep the production advisor origin if a configured value is invalid.
        }
    }
    return in_array($origin, $allowed, true);
}

function rb_bridge_redirect($redirect): string
{
    // Paths only. Reject encoded separators, dot segments, controls and protocol-relative URLs.
    if (!is_string($redirect) || !preg_match('~^/(?!/)[A-Za-z0-9/_-]*/?$~D', $redirect)) return '/rmd-impact/';
    return $redirect;
}

function rb_bridge_token_create(int $id, int $expiry, int $sessionVersion, string $secret): string
{
    if ($id < 1 || $expiry < 1 || $sessionVersion < 1 || $secret === '' || $secret === 'replace-with-random-secret-32chars') {
        throw new InvalidArgumentException('Bridge token configuration is invalid.');
    }
    $payload = base64_encode((string) $id) . '.' . base64_encode((string) $expiry) . '.' . base64_encode((string) $sessionVersion);
    return $payload . '.' . hash_hmac('sha256', $payload, $secret);
}

/** @return array{id:int,expiry:int,session_version:int}|null */
function rb_bridge_token_parse(string $token, string $secret): ?array
{
    if ($secret === '' || $secret === 'replace-with-random-secret-32chars') {
        return null;
    }
    $parts = explode('.', $token);
    if (count($parts) !== 4 || !preg_match('/^[a-f0-9]{64}$/D', $parts[3])) {
        return null;
    }
    $payload = $parts[0] . '.' . $parts[1] . '.' . $parts[2];
    if (!hash_equals(hash_hmac('sha256', $payload, $secret), $parts[3])) {
        return null;
    }
    $id = (int) base64_decode($parts[0], true);
    $expiry = (int) base64_decode($parts[1], true);
    $sessionVersion = (int) base64_decode($parts[2], true);
    if ($id < 1 || $expiry < 1 || $sessionVersion < 1) {
        return null;
    }
    return ['id' => $id, 'expiry' => $expiry, 'session_version' => $sessionVersion];
}

function rb_bridge_authenticate(int $id, string $plan): void
{
    $previousId = session_id();
    rb_session_regenerate_for_auth();
    if (session_status() !== PHP_SESSION_ACTIVE || session_id() === $previousId) {
        throw new RuntimeException('Authentication session could not be renewed.');
    }
    rb_csrf_rotate();
    $_SESSION['calcforadvisors_subscriber_id'] = $id;
    $_SESSION['calcforadvisors_plan'] = $plan;
}
