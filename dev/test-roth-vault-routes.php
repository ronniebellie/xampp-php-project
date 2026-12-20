<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/roth_vault_routes.php';

$failed = 0;
function vault_route_check(bool $ok, string $label): void
{
    global $failed;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

vault_route_check(rb_is_roth_calculator_type('roth-conversion'), 'roth type recognized');
vault_route_check(!rb_is_roth_calculator_type('rmd-impact'), 'other calculator types stay outside the Roth gate');
vault_route_check(rb_roth_migration_enabled() === false, 'migration path stays disabled by default');

$save = file_get_contents(dirname(__DIR__) . '/api/save_scenario.php');
$load = file_get_contents(dirname(__DIR__) . '/api/load_scenarios.php');
$delete = file_get_contents(dirname(__DIR__) . '/api/delete_scenario.php');
$migrate = file_get_contents(dirname(__DIR__) . '/api/migrate_roth_scenarios.php');
vault_route_check(str_contains($save, 'rb_roth_vault_gone'), 'ordinary Roth save fails closed');
vault_route_check(str_contains($load, 'rb_roth_vault_gone'), 'ordinary Roth load fails closed');
vault_route_check(str_contains($delete, 'rb_is_roth_calculator_type'), 'ordinary Roth delete fails closed');
vault_route_check(str_contains($migrate, 'rb_roth_migration_enabled'), 'migration uses a separate gated path');
vault_route_check(str_contains($migrate, 'user_id = ? AND calculator_type = ?'), 'migration reads only the caller Roth rows');

exit($failed === 0 ? 0 : 1);
