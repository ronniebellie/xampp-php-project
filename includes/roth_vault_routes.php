<?php
/**
 * Roth vault route policy.
 * Ordinary Roth save/load/delete fail closed. A later migration uses a separate path.
 */
declare(strict_types=1);

require_once __DIR__ . '/config_bootstrap.php';

function rb_roth_calculator_type(): string
{
    return 'roth-conversion';
}

function rb_is_roth_calculator_type(?string $calculatorType): bool
{
    return is_string($calculatorType) && $calculatorType === rb_roth_calculator_type();
}

function rb_roth_migration_enabled(): bool
{
    $cfg = rb_config();
    if (!empty($cfg['vault']['roth_migration_enabled'])) {
        return true;
    }
    return rb_env('RB_ROTH_MIGRATION_ENABLED') === '1';
}

function rb_roth_vault_gone(string $message): void
{
    http_response_code(410);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}
