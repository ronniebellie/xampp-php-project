<?php
/**
 * Account-token links that never put the secret in a logged request line.
 *
 * New messages use a URL fragment (#token=...), which browsers do not send to
 * the server. The landing page posts the fragment to the same URL. A short
 * compatibility window still accepts legacy ?token= query links, then stores
 * the token in the session and redirects to a clean URL. That first legacy
 * request can still be logged; new messages must not use the query form.
 */
declare(strict_types=1);

require_once __DIR__ . '/config_bootstrap.php';

function rb_legacy_query_token_allowed(?int $now = null): bool
{
    $cfg = function_exists('rb_config') ? rb_config() : [];
    $auth = is_array($cfg['auth'] ?? null) ? $cfg['auth'] : [];
    $raw = $auth['legacy_query_token_until'] ?? (function_exists('rb_env') ? rb_env('RB_LEGACY_QUERY_TOKEN_UNTIL') : null);
    if ($raw === null || $raw === '') {
        // Fail closed: query-token links are accepted only during a configured window.
        return false;
    }
    if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
        $cutoff = (int) $raw;
    } elseif (is_string($raw)) {
        $parsed = strtotime($raw);
        $cutoff = $parsed === false ? 0 : $parsed;
    } else {
        return false;
    }
    return ($now ?? time()) < $cutoff;
}

function rb_account_token_privacy_headers(): void
{
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
}

function rb_account_token_fragment_url(string $origin, string $path, string $token): string
{
    $origin = rtrim($origin, '/');
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . ltrim($path, '/');
    }
    return $origin . $path . '#token=' . rawurlencode($token);
}

function rb_account_token_session_key(string $purpose): string
{
    return 'rb_account_token_' . preg_replace('/[^a-z0-9_]/', '', strtolower($purpose));
}

function rb_account_token_store(string $purpose, string $token): void
{
    $_SESSION[rb_account_token_session_key($purpose)] = $token;
}

function rb_account_token_peek(string $purpose): string
{
    $value = $_SESSION[rb_account_token_session_key($purpose)] ?? '';
    return is_string($value) ? $value : '';
}

function rb_account_token_clear(string $purpose): void
{
    unset($_SESSION[rb_account_token_session_key($purpose)]);
}

function rb_account_token_clean_path(string $path): string
{
    $path = trim($path);
    if ($path === '' || str_contains($path, '..') || str_contains($path, "\n") || str_contains($path, "\r")) {
        return '/';
    }
    if ($path[0] === '/' && !str_starts_with($path, '//')) {
        return $path;
    }
    if (preg_match('/^[A-Za-z0-9._-]+\.php$/', $path) === 1) {
        return $path;
    }
    return '/';
}

/**
 * Consume a posted or legacy query token, store it server-side, and redirect
 * to a URL that does not contain the token.
 *
 * @param callable(?string):bool $csrfValidate
 */
function rb_account_token_consume_request(string $purpose, callable $csrfValidate, string $cleanPath): void
{
    $cleanPath = rb_account_token_clean_path($cleanPath);
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if ($method === 'POST' && isset($_POST['rb_token_exchange'])) {
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
        if (!$csrfValidate($csrf)) {
            http_response_code(403);
            exit('The form expired. Please reload the link and try again.');
        }
        $token = isset($_POST['token']) && is_string($_POST['token']) ? trim($_POST['token']) : '';
        if ($token !== '') {
            rb_account_token_store($purpose, $token);
        }
        header('Location: ' . $cleanPath);
        exit;
    }

    if ($method === 'GET' && isset($_GET['token']) && is_string($_GET['token']) && $_GET['token'] !== '') {
        if (!rb_legacy_query_token_allowed()) {
            header('Location: ' . $cleanPath);
            exit;
        }
        rb_account_token_store($purpose, trim($_GET['token']));
        header('Location: ' . $cleanPath);
        exit;
    }
}

function rb_account_token_exchange_markup(string $csrfFieldHtml, string $action): string
{
    $action = htmlspecialchars($action, ENT_QUOTES, 'UTF-8');
    return '<p id="rb-token-status">Preparing your secure link…</p>'
        . '<form id="rb-token-exchange" method="POST" action="' . $action . '">'
        . $csrfFieldHtml
        . '<input type="hidden" name="rb_token_exchange" value="1">'
        . '<input type="hidden" name="token" id="rb-token-field" value="">'
        . '<noscript><p>Enable JavaScript to continue, or request a new link.</p></noscript>'
        . '</form>'
        . '<script>(function(){'
        . 'var hash=window.location.hash||"";'
        . 'var match=hash.match(/(?:^|[&#])token=([^&]*)/);'
        . 'if(!match){var s=document.getElementById("rb-token-status");if(s)s.textContent="This link is invalid or has expired. Please request a new one.";return;}'
        . 'var token="";try{token=decodeURIComponent(match[1]);}catch(e){token=match[1];}'
        . 'if(window.history&&history.replaceState){history.replaceState(null,"",window.location.pathname+window.location.search);}'
        . 'document.getElementById("rb-token-field").value=token;'
        . 'document.getElementById("rb-token-exchange").submit();'
        . '})();</script>';
}

/**
 * Render an auto-submitting POST that carries a token without putting it in a
 * Location header or request line.
 *
 * @param array<string,string> $fields
 */
function rb_account_token_autopost_page(string $action, array $fields, string $title = 'Continuing'): void
{
    rb_account_token_privacy_headers();
    header('Content-Type: text/html; charset=UTF-8');
    $actionAttr = htmlspecialchars($action, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="referrer" content="no-referrer">';
    echo '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title></head><body>';
    echo '<form id="rb-token-autopost" method="POST" action="' . $actionAttr . '">';
    foreach ($fields as $name => $value) {
        echo '<input type="hidden" name="' . htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8') . '" value="'
            . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '">';
    }
    echo '<noscript><button type="submit">Continue</button></noscript></form>';
    echo '<script>document.getElementById("rb-token-autopost").submit();</script>';
    echo '</body></html>';
}
