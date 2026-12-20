<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once __DIR__ . '/../includes/scenario_request.php';
header('Cache-Control: no-store');
$data = rb_scenario_read_request('delete');
require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/has_premium_access.php';
require_once __DIR__ . '/../includes/roth_vault_routes.php';

header('Content-Type: application/json');

$owner = get_scenario_owner();
if (!$owner) {
    echo json_encode(['success' => false, 'error' => isset($_SESSION['user_id']) || !empty($_SESSION['calcforadvisors_subscriber_id']) ? 'Premium subscription required' : 'Not logged in']);
    exit;
}

$scenario_id = (int) ($data['scenario_id'] ?? 0);

if (!$scenario_id) {
    echo json_encode(['success' => false, 'error' => 'Scenario ID required']);
    exit;
}

if ($owner['type'] === 'user') {
    $lookup = $conn->prepare("SELECT calculator_type FROM scenarios WHERE id = ? AND user_id = ?");
} else {
    $lookup = $conn->prepare("SELECT calculator_type FROM calcforadvisors_scenarios WHERE id = ? AND subscriber_id = ?");
}
$lookup->bind_param("ii", $scenario_id, $owner['id']);
$lookup->execute();
$lookup->bind_result($existingType);
$found = $lookup->fetch();
$lookup->close();
if ($found && rb_is_roth_calculator_type((string) $existingType)) {
    rb_roth_vault_gone('Roth scenarios are stored in the local encrypted vault.');
}

if ($owner['type'] === 'user') {
    $stmt = $conn->prepare("DELETE FROM scenarios WHERE id = ? AND user_id = ?");
} else {
    $stmt = $conn->prepare("DELETE FROM calcforadvisors_scenarios WHERE id = ? AND subscriber_id = ?");
}
$stmt->bind_param("ii", $scenario_id, $owner['id']);

if ($stmt->execute()) {
    echo json_encode(['success' => true]);
} else {
    echo json_encode(['success' => false, 'error' => 'Failed to delete scenario']);
}
