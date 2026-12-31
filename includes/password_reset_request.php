<?php
/**
 * Issue a single-use password reset message to the registered account email.
 * The public response stays generic. Tokens are never logged.
 */
declare(strict_types=1);

require_once __DIR__ . '/password_reset.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/auth_rate_limit.php';
require_once __DIR__ . '/stripe_config.php';
require_once __DIR__ . '/auth_origin.php';
require_once __DIR__ . '/account_token_link.php';

function rb_password_reset_origin_ready(string $product): bool
{
    if ($product === 'consumer') {
        return rb_consumer_reset_origin() !== null;
    }
    if ($product === 'advisor') {
        return rb_advisor_reset_origin() !== null;
    }
    return false;
}

const RB_PASSWORD_RESET_TTL_SECONDS = 3600;

function rb_password_reset_generic_message(): string
{
    return 'If that email is registered, a reset link has been sent. The link expires in one hour and can be used once.';
}

function rb_password_reset_issue(mysqli $conn, string $email, string $product): bool
{
    $email = strtolower(trim($email));
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    if (!in_array($product, ['consumer', 'advisor'], true)) {
        return false;
    }
    if (!rb_password_reset_configured() || !rb_mail_configured() || !rb_password_reset_origin_ready($product)) {
        error_log('Password reset email is unavailable');
        return false;
    }

    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (!rb_auth_rate_allow('reset:ip:' . $ip, 8, 300) || !rb_auth_rate_allow('reset:email:' . $product . ':' . $email, 4, 300)) {
        return false;
    }

    if ($product === 'consumer') {
        $stmt = $conn->prepare('SELECT id, email, password_hash FROM users WHERE email = ? LIMIT 1');
    } else {
        $stmt = $conn->prepare("SELECT id, email, password_hash FROM calcforadvisors_subscribers WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) AND status = 'active' LIMIT 1");
    }
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row)) {
        return true;
    }

    $accountEmail = (string) $row['email'];
    $hash = isset($row['password_hash']) ? (string) $row['password_hash'] : null;
    if ($hash === '') {
        $hash = null;
    }

    try {
        if ($product === 'consumer') {
            $token = rb_password_reset_create_token($accountEmail, $hash, RB_PASSWORD_RESET_TTL_SECONDS);
            $url = rb_account_token_fragment_url(rb_auth_base_url(), '/auth/reset-password.php', $token);
            $subject = 'Reset your RonBelisle.com password';
        } else {
            $secret = defined('CALCFORADVISORS_AUTH_SECRET') ? (string) CALCFORADVISORS_AUTH_SECRET : '';
            $token = rb_password_token_create($accountEmail, $hash, 'advisor-password', $secret, RB_PASSWORD_RESET_TTL_SECONDS);
            $base = rb_advisor_reset_origin();
            if ($base === null) {
                throw new RuntimeException('Password reset origin is not configured.');
            }
            $url = rb_account_token_fragment_url($base, '/set-password.php', $token);
            $subject = 'Reset your CalcForAdvisors password';
        }
    } catch (Throwable $e) {
        error_log('Password reset token could not be created');
        return false;
    }

    $body = "A password reset was requested for this account.\n\n"
        . "Open this link to choose a new password. It expires in one hour and can be used once:\n"
        . $url . "\n\n"
        . "If you did not request this, you can ignore this message.\n";

    return rb_mail_send($accountEmail, $subject, $body);
}
