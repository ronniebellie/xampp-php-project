<?php
/**
 * Complimentary Calculator Premium and Journey Premium grants.
 * Identity and entitlement only. No saved financial data or password tools.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/db_config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/admin_auth.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/csrf.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/journey_admin_trials.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/complimentary_premium.php';

rb_require_admin($conn);

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$adminId = (int) ($_SESSION['user_id'] ?? 0);
$adminEmail = rb_admin_session_email($conn);
$message = '';
$error = '';
$lookupEmail = '';
$account = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!rb_csrf_validate(isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $lookupEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
    $action = (string) ($_POST['action'] ?? '');
    $product = (string) ($_POST['product'] ?? '');
    $reason = isset($_POST['reason']) && is_string($_POST['reason']) ? $_POST['reason'] : null;
    $account = rb_comp_lookup_user_by_email($conn, $lookupEmail);

    if ($account === null) {
        $error = 'No consumer account matched that email.';
    } elseif ($action === 'grant') {
        $expiry = rb_comp_parse_expiry(isset($_POST['expires_at']) && is_string($_POST['expires_at']) ? $_POST['expires_at'] : '');
        if (empty($expiry['ok'])) {
            $error = (string) ($expiry['error'] ?? 'Invalid expiry.');
        } else {
            $result = rb_comp_grant(
                $conn,
                (int) $account['id'],
                $product,
                $adminId,
                $adminEmail,
                $expiry['expires_at'],
                $reason
            );
            if (!empty($result['ok'])) {
                $message = 'Complimentary access granted.';
            } else {
                $error = (string) ($result['error'] ?? 'Could not grant complimentary access.');
            }
        }
    } elseif ($action === 'revoke') {
        $result = rb_comp_revoke(
            $conn,
            (int) $account['id'],
            $product,
            $adminId,
            $adminEmail,
            $reason
        );
        if (!empty($result['ok'])) {
            $message = 'Complimentary access revoked.';
        } else {
            $error = (string) ($result['error'] ?? 'Could not revoke complimentary access.');
        }
    } else {
        $error = 'Choose grant or revoke.';
    }
} else {
    $lookupEmail = strtolower(trim((string) ($_GET['email'] ?? '')));
    if ($lookupEmail !== '') {
        $account = rb_comp_lookup_user_by_email($conn, $lookupEmail);
        if ($account === null) {
            $error = 'No consumer account matched that email.';
        }
    }
}

$snapshot = $account ? rb_comp_entitlement_snapshot($conn, (int) $account['id']) : null;
$audit = $account ? rb_comp_audit_history($conn, (int) $account['id']) : [];
$tablesReady = rb_comp_tables_ready($conn);
$pageTitle = 'Complimentary Premium';

function rb_comp_admin_yes_no(bool $value): string
{
    return $value ? 'Yes' : 'No';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?> — Ron Belisle</title>
    <link rel="stylesheet" href="/css/styles.css">
    <style>
        body { background: #f1f5f9; color: #1e293b; }
        .admin-wrap { max-width: 960px; margin: 32px auto; padding: 0 16px 48px; }
        .admin-card { background: #fff; border-radius: 16px; padding: 28px 30px; box-shadow: 0 2px 8px rgba(0,0,0,.08); }
        h1 { margin: 0 0 8px; font-size: 1.6rem; }
        h2 { margin: 28px 0 10px; font-size: 1.15rem; }
        .lede { color: #64748b; line-height: 1.5; }
        .admin-nav { display: flex; flex-wrap: wrap; gap: 12px 18px; margin-bottom: 22px; }
        .admin-nav a { color: #1d4ed8; text-decoration: none; font-weight: 600; font-size: 0.95rem; }
        .admin-nav a.is-active { color: #0f172a; text-decoration: underline; }
        label { display: block; font-weight: 600; margin: 12px 0 6px; }
        input[type="email"], input[type="text"], input[type="datetime-local"] {
            width: 100%; max-width: 420px; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px;
        }
        button, .btn-link {
            display: inline-block; margin-top: 12px; padding: 10px 14px; border: 0; border-radius: 8px;
            background: #1d4ed8; color: #fff; font-weight: 600; cursor: pointer;
        }
        button.revoke { background: #b45309; }
        table { width: 100%; border-collapse: collapse; margin: 12px 0 20px; }
        th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        th { color: #64748b; font-size: .8rem; text-transform: uppercase; }
        .ok { background: #d1fae5; color: #065f46; padding: 12px 14px; border-radius: 8px; }
        .err { background: #fee2e2; color: #991b1b; padding: 12px 14px; border-radius: 8px; }
        .note { color: #64748b; font-size: .92rem; line-height: 1.5; }
        .product-box { border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px; margin: 12px 0; }
    </style>
</head>
<body>
<div class="admin-wrap">
    <?php echo journey_admin_nav_html($conn, 'complimentary'); ?>
    <div class="admin-card">
        <h1>Complimentary Premium</h1>
        <p class="lede">Grant or revoke Calculator Premium and Journey Premium separately. Complimentary access does not create a Stripe customer or subscription. This page shows identity and entitlement only.</p>
        <p class="note">Administrators cannot set passwords, open saved scenarios, or sign in as the account holder. Do not activate a real complimentary account until the later privacy milestones are complete.</p>

        <?php if (!$tablesReady): ?>
            <p class="err">Complimentary grant storage is not available on this database yet.</p>
        <?php endif; ?>
        <?php if ($message !== ''): ?>
            <p class="ok"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></p>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <p class="err"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
        <?php endif; ?>

        <form method="get" action="/admin/complimentary-premium.php">
            <label for="lookup-email">Account email</label>
            <input id="lookup-email" type="email" name="email" required value="<?php echo htmlspecialchars($lookupEmail, ENT_QUOTES, 'UTF-8'); ?>">
            <button type="submit">Look up account</button>
        </form>

        <?php if (is_array($account) && is_array($snapshot)): ?>
            <h2>Account</h2>
            <table>
                <tbody>
                    <tr><th>Email</th><td><?php echo htmlspecialchars((string) $account['email'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
                    <tr><th>Name</th><td><?php echo htmlspecialchars((string) ($account['full_name'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td></tr>
                    <tr><th>Created</th><td><?php echo htmlspecialchars((string) ($account['created_at'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td></tr>
                    <tr><th>Last login</th><td><?php echo htmlspecialchars((string) ($account['last_login'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td></tr>
                </tbody>
            </table>

            <h2>Entitlement</h2>
            <table>
                <thead>
                    <tr><th>Product</th><th>Access</th><th>Paid</th><th>Legacy manual</th><th>Complimentary</th><th>Expiry</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Calculator Premium</td>
                        <td><?php echo rb_comp_admin_yes_no(!empty($snapshot['calculator']['has_access'])); ?></td>
                        <td><?php echo rb_comp_admin_yes_no(!empty($snapshot['calculator']['paid'])); ?></td>
                        <td><?php echo rb_comp_admin_yes_no(!empty($snapshot['calculator']['legacy_manual'])); ?></td>
                        <td><?php echo rb_comp_admin_yes_no(!empty($snapshot['calculator']['complimentary'])); ?></td>
                        <td><?php echo htmlspecialchars((string) ($snapshot['calculator']['expires_at'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                    </tr>
                    <tr>
                        <td>Journey Premium</td>
                        <td><?php echo rb_comp_admin_yes_no(!empty($snapshot['journey']['has_access'])); ?></td>
                        <td><?php echo rb_comp_admin_yes_no(!empty($snapshot['journey']['paid'])); ?></td>
                        <td>—</td>
                        <td><?php echo rb_comp_admin_yes_no(!empty($snapshot['journey']['complimentary'])); ?></td>
                        <td><?php echo htmlspecialchars((string) ($snapshot['journey']['expires_at'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                    </tr>
                </tbody>
            </table>

            <?php foreach (['calculator' => 'Calculator Premium', 'journey' => 'Journey Premium'] as $productKey => $productLabel): ?>
                <div class="product-box">
                    <h2><?php echo htmlspecialchars($productLabel, ENT_QUOTES, 'UTF-8'); ?></h2>
                    <?php if (empty($snapshot[$productKey]['complimentary'])): ?>
                        <form method="post" action="/admin/complimentary-premium.php">
                            <?php echo rb_csrf_field(); ?>
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars((string) $account['email'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="grant">
                            <input type="hidden" name="product" value="<?php echo htmlspecialchars($productKey, ENT_QUOTES, 'UTF-8'); ?>">
                            <label for="expires-<?php echo htmlspecialchars($productKey, ENT_QUOTES, 'UTF-8'); ?>">Optional expiry (UTC)</label>
                            <input id="expires-<?php echo htmlspecialchars($productKey, ENT_QUOTES, 'UTF-8'); ?>" type="text" name="expires_at" placeholder="YYYY-MM-DD or YYYY-MM-DD HH:MM">
                            <label for="reason-grant-<?php echo htmlspecialchars($productKey, ENT_QUOTES, 'UTF-8'); ?>">Reason</label>
                            <input id="reason-grant-<?php echo htmlspecialchars($productKey, ENT_QUOTES, 'UTF-8'); ?>" type="text" name="reason" maxlength="500">
                            <button type="submit">Grant complimentary <?php echo htmlspecialchars($productLabel, ENT_QUOTES, 'UTF-8'); ?></button>
                        </form>
                    <?php else: ?>
                        <form method="post" action="/admin/complimentary-premium.php">
                            <?php echo rb_csrf_field(); ?>
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars((string) $account['email'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="revoke">
                            <input type="hidden" name="product" value="<?php echo htmlspecialchars($productKey, ENT_QUOTES, 'UTF-8'); ?>">
                            <label for="reason-revoke-<?php echo htmlspecialchars($productKey, ENT_QUOTES, 'UTF-8'); ?>">Revoke reason</label>
                            <input id="reason-revoke-<?php echo htmlspecialchars($productKey, ENT_QUOTES, 'UTF-8'); ?>" type="text" name="reason" maxlength="500">
                            <button type="submit" class="revoke">Revoke complimentary <?php echo htmlspecialchars($productLabel, ENT_QUOTES, 'UTF-8'); ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <h2>Audit history</h2>
            <?php if ($audit === []): ?>
                <p class="note">No complimentary grant or revoke actions are recorded for this account.</p>
            <?php else: ?>
                <table>
                    <thead>
                        <tr><th>When (UTC)</th><th>Admin</th><th>Action</th><th>Product</th><th>Reason</th><th>Before</th><th>After</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($audit as $row): ?>
                        <tr>
                            <td><?php echo htmlspecialchars((string) $row['occurred_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) $row['admin_email'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) $row['action'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) $row['product_key'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) ($row['reason'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) $row['before_state'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) $row['after_state'], ENT_QUOTES, 'UTF-8'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
