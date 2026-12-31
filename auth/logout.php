<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/auth_flow_helpers.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/db_config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/remember_me.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!rb_csrf_validate($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit;
}

$redirect = '/';
if (!empty($_POST['return'])) {
    $redirect = rb_auth_safe_redirect_target((string) $_POST['return']);
}

$revokeFailed = false;
if (isset($conn) && $conn instanceof mysqli) {
    if (!rb_remember_revoke_current($conn)) {
        $revokeFailed = true;
        error_log('Logout could not revoke the remembered login for this device');
    }
}
rb_session_destroy();

if ($revokeFailed) {
    header('Location: login.php?msg=logout_revoke_failed');
    exit;
}

if ($redirect !== '' && $redirect[0] === '/' && strpos($redirect, '//') !== 0) {
    header('Location: ..' . ($redirect === '/' ? '/' : $redirect));
    exit();
}

header('Location: ' . $redirect);
exit();
