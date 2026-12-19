<?php
/**
 * CalcForAdvisors subscriber directory. Administrators cannot choose or replace passwords.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/db_config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/admin_auth.php';

rb_require_admin($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(405);
    header('Allow: GET');
    exit('Administrators cannot set subscriber passwords. Subscribers reset their own passwords by email.');
}

$subscribers = [];
$result = $conn->query(
    "SELECT id, email, plan, status, created_at,
            CASE WHEN password_hash IS NULL OR password_hash = '' THEN 0 ELSE 1 END AS has_password
     FROM calcforadvisors_subscribers
     ORDER BY created_at DESC LIMIT 250"
);
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $subscribers[] = $row;
    }
    $result->free();
}

function cfa_admin_fmt_date(?string $value): string
{
    if (!$value) {
        return '—';
    }
    try {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('America/Chicago'))
            ->format('M j, Y g:i A T');
    } catch (Throwable $e) {
        return '—';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>CalcForAdvisors Accounts — Ron Belisle</title>
    <link rel="stylesheet" href="/css/styles.css">
    <style>
        body { background: #f1f5f9; color: #1e293b; }
        .admin-wrap { max-width: 960px; margin: 32px auto; padding: 0 16px 48px; }
        .admin-card { background: #fff; border-radius: 16px; padding: 28px 30px; box-shadow: 0 2px 8px rgba(0,0,0,.08); }
        h1 { margin: 0 0 8px; font-size: 1.6rem; }
        .lede { color: #64748b; line-height: 1.5; }
        .admin-nav { margin-bottom: 22px; }
        .admin-nav a { color: #1d4ed8; font-weight: 600; text-decoration: none; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0 28px; }
        th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #e2e8f0; }
        th { color: #64748b; font-size: .8rem; text-transform: uppercase; }
        .warning { color: #64748b; font-size: .9rem; }
    </style>
</head>
<body>
<div class="admin-wrap">
    <div class="admin-nav"><a href="/admin/">← Administrator home</a></div>
    <div class="admin-card">
        <h1>CalcForAdvisors accounts</h1>
        <p class="lede">Administrators cannot choose or replace a subscriber password. Subscribers use the email reset link on the CalcForAdvisors login page. Reset tokens are never shown here.</p>

        <?php if ($subscribers === []): ?>
            <p class="warning">No CalcForAdvisors subscribers were found.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Email</th><th>Plan</th><th>Status</th><th>Password</th><th>Created</th></tr></thead>
                <tbody>
                <?php foreach ($subscribers as $subscriber): ?>
                    <tr>
                        <td><?php echo htmlspecialchars((string) $subscriber['email'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) $subscriber['plan'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) $subscriber['status'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo ((int) $subscriber['has_password'] === 1) ? 'Set' : 'Not set'; ?></td>
                        <td><?php echo htmlspecialchars(cfa_admin_fmt_date($subscriber['created_at'] ?? null), ENT_QUOTES, 'UTF-8'); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
