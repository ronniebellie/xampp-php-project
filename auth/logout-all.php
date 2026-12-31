<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/auth_flow_helpers.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/db_config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/remember_me.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_version.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!rb_csrf_validate($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit;
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$failed = false;
if ($userId > 0 && isset($conn) && $conn instanceof mysqli) {
    if (!rb_remember_revoke_all($conn, $userId)) {
        $failed = true;
        error_log('Sign out everywhere could not revoke remembered logins');
    }
    if (rb_auth_bump_session_version($conn, 'users', $userId) === null) {
        $failed = true;
        error_log('Sign out everywhere could not revoke other sessions');
    }
}
rb_session_destroy();

if ($failed) {
    header('Location: login.php?msg=logout_revoke_failed');
    exit;
}
header('Location: login.php?msg=signed_out_everywhere');
exit;
