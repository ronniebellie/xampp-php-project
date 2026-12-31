<?php
require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/csrf.php';

function rb_bridge_handoff_origin_allowed(string $origin): bool
{
    $origin = strtolower(rtrim(trim($origin), '/'));
    $allowed = [
        'https://calcforadvisors.ronbelisle.com',
        'https://ronbelisle.com',
    ];
    if (function_exists('rb_advisor_site_origin')) {
        try {
            $allowed[] = strtolower(rtrim(rb_advisor_site_origin(), '/'));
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
