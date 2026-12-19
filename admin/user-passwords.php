<?php
/**
 * Consumer account directory. Administrators cannot choose or replace passwords.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/db_config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/admin_auth.php';

rb_require_admin($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(405);
    header('Allow: GET');
    exit('Administrators cannot set consumer passwords. Account holders reset their own passwords by email.');
}

$users = [];
$result = $conn->query(
    'SELECT id, email, full_name, subscription_status, last_login, created_at
     FROM users ORDER BY created_at DESC LIMIT 250'
);
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $users[] = $row;
    }
    $result->free();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Consumer Accounts — Ron Belisle</title>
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
        <h1>Consumer accounts</h1>
        <p class="lede">Administrators cannot choose or replace a customer password. Account holders use the email reset link on the login page. Reset tokens are never shown here.</p>

        <?php if ($users === []): ?>
            <p class="warning">No consumer accounts were found.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Email</th><th>Name</th><th>Status</th><th>Last login</th></tr></thead>
                <tbody>
                <?php foreach ($users as $user): ?>
                    <tr>
                        <td><?php echo htmlspecialchars((string) $user['email'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($user['full_name'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) $user['subscription_status'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($user['last_login'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
