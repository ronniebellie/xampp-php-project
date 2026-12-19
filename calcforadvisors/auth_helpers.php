<?php
/**
 * Auth helpers for calcforadvisors subscriber login.
 * Include this in any page that requires a logged-in subscriber.
 */
require_once __DIR__ . '/includes/session_bootstrap.php';
calcforadvisors_session_start();
require_once __DIR__ . '/includes/csrf.php';

function calcforadvisors_authenticate_subscriber(array $subscriber): void {
    $_SESSION['calcforadvisors_subscriber_id'] = (int) $subscriber['id'];
    $_SESSION['calcforadvisors_subscriber_email'] = (string) $subscriber['email'];
    $_SESSION['calcforadvisors_subscriber_plan'] = (string) $subscriber['plan'];
    $_SESSION['calcforadvisors_subscriber_status'] = (string) $subscriber['status'];
    global $conn;
    require_once dirname(__DIR__) . '/includes/session_version.php';
    if (!$conn instanceof mysqli) {
        throw new RuntimeException('Session version unavailable');
    }
    rb_auth_bind_advisor_session_version($conn, (int) $subscriber['id']);
    calcforadvisors_session_regenerate_for_auth();
    calcforadvisors_csrf_rotate();
}

function calcforadvisors_require_login() {
    if (empty($_SESSION['calcforadvisors_subscriber_id'])) {
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/account.php');
        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || $path[0] !== '/' || strpos($path, '//') === 0) {
            $path = '/account.php';
        }
        if ($path === '/create-checkout-session.php' && in_array($_GET['plan'] ?? '', ['annual', 'monthly'], true)) {
            $path .= '?plan=' . $_GET['plan'];
        }
        $_SESSION['calcforadvisors_redirect_after_login'] = $path;
        header('Location: login.php');
        exit;
    }
}

function calcforadvisors_get_subscriber() {
    if (empty($_SESSION['calcforadvisors_subscriber_id'])) {
        return null;
    }
    global $conn;
    require_once __DIR__ . '/includes/init.php';
    require_once CALCFORADVISORS_INCLUDES . '/calcforadvisors_entitlement.php';
    $row = cfa_load_advisor_subscriber_for_entitlement($conn, (int) $_SESSION['calcforadvisors_subscriber_id']);
    if ($row === null) { http_response_code(403); exit('Account unavailable.'); }
    // Identity stays logged in; billing state is refreshed on every request.
    return $row;
}
