<?php
/**
 * Separately defined migration read for a subscriber's own legacy Roth scenarios.
 * Disabled unless vault.roth_migration_enabled or RB_ROTH_MIGRATION_ENABLED=1.
 * Ordinary Roth loading does not use this route.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/has_premium_access.php';
require_once __DIR__ . '/../includes/roth_vault_routes.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!rb_roth_migration_enabled()) {
    rb_roth_vault_gone('Roth migration is not enabled.');
}

$owner = get_scenario_owner();
if (!$owner) {
    echo json_encode(['success' => false, 'error' => isset($_SESSION['user_id']) || !empty($_SESSION['calcforadvisors_subscriber_id']) ? 'Premium subscription required' : 'Not logged in']);
    exit;
}

$calculatorType = rb_roth_calculator_type();
if ($owner['type'] === 'user') {
    $stmt = $conn->prepare('SELECT id, scenario_name, scenario_data, created_at, updated_at FROM scenarios WHERE user_id = ? AND calculator_type = ? ORDER BY updated_at DESC');
} else {
    $stmt = $conn->prepare('SELECT id, scenario_name, scenario_data, created_at, updated_at FROM calcforadvisors_scenarios WHERE subscriber_id = ? AND calculator_type = ? ORDER BY updated_at DESC');
}
$stmt->bind_param('is', $owner['id'], $calculatorType);
$stmt->execute();
$result = $stmt->get_result();
$scenarios = [];
while ($row = $result->fetch_assoc()) {
    $scenarios[] = [
        'id' => $row['id'],
        'scenario_name' => $row['scenario_name'],
        'data' => json_decode($row['scenario_data'], true),
        'created_at' => $row['created_at'],
        'updated_at' => $row['updated_at'],
    ];
}
$stmt->close();

echo json_encode(['success' => true, 'scenarios' => $scenarios]);
