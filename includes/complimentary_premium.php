<?php
/**
 * Complimentary Calculator Premium and Journey Premium grants.
 *
 * Access is independent of Stripe. Webhooks never write these tables.
 * Administrators grant or revoke through the admin UI; this helper never
 * creates Stripe customers or subscriptions and never reads saved financial data.
 */
declare(strict_types=1);

if (defined('RB_COMPLIMENTARY_PREMIUM_LOADED')) {
    return;
}
define('RB_COMPLIMENTARY_PREMIUM_LOADED', 1);

const RB_COMP_PRODUCT_CALCULATOR = 'calculator';
const RB_COMP_PRODUCT_JOURNEY = 'journey';

/**
 * @return list<string>
 */
function rb_comp_product_keys(): array
{
    return [RB_COMP_PRODUCT_CALCULATOR, RB_COMP_PRODUCT_JOURNEY];
}

function rb_comp_is_product_key(string $product): bool
{
    return in_array($product, rb_comp_product_keys(), true);
}

function rb_comp_now_utc(?int $nowTs = null): string
{
    return gmdate('Y-m-d H:i:s', $nowTs ?? time());
}

function rb_comp_tables_ready(mysqli $db): bool
{
    try {
        $grants = $db->query("SHOW TABLES LIKE 'complimentary_premium_grants'");
        $audit = $db->query("SHOW TABLES LIKE 'admin_entitlement_audit'");
        $ready = $grants instanceof mysqli_result && $grants->num_rows === 1
            && $audit instanceof mysqli_result && $audit->num_rows === 1;
        if ($grants instanceof mysqli_result) {
            $grants->free();
        }
        if ($audit instanceof mysqli_result) {
            $audit->free();
        }
        return $ready;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * @return array<string,mixed>|null
 */
function rb_comp_query_one(mysqli $db, string $sql, string $types, array $args): ?array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        return null;
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$args);
    }
    if (!$stmt->execute()) {
        $stmt->close();
        return null;
    }
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();
    return is_array($row) ? $row : null;
}

/**
 * @return list<array<string,mixed>>
 */
function rb_comp_query_all(mysqli $db, string $sql, string $types, array $args): array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        return [];
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$args);
    }
    if (!$stmt->execute()) {
        $stmt->close();
        return [];
    }
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return is_array($rows) ? $rows : [];
}

function rb_comp_execute(mysqli $db, string $sql, string $types, array $args): bool
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        return false;
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$args);
    }
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/**
 * Active, unexpired, unrevoked grant for one product.
 *
 * @return array<string,mixed>|null
 */
function rb_comp_active_grant(mysqli $db, int $userId, string $product, ?int $nowTs = null): ?array
{
    if ($userId <= 0 || !rb_comp_is_product_key($product) || !rb_comp_tables_ready($db)) {
        return null;
    }
    $now = rb_comp_now_utc($nowTs);
    try {
        return rb_comp_query_one(
            $db,
            'SELECT id, user_id, product_key, granted_at, granted_by_admin_id, granted_by_email,
                    expires_at, reason, revoked_at, revoked_by_admin_id, revoked_by_email, revoke_reason
             FROM complimentary_premium_grants
             WHERE user_id = ? AND product_key = ? AND revoked_at IS NULL
               AND (expires_at IS NULL OR expires_at > ?)
             ORDER BY id DESC
             LIMIT 1',
            'iss',
            [$userId, $product, $now]
        );
    } catch (Throwable $e) {
        error_log('Complimentary grant lookup unavailable');
        return null;
    }
}

function rb_comp_has_access(mysqli $db, int $userId, string $product, ?int $nowTs = null): bool
{
    return rb_comp_active_grant($db, $userId, $product, $nowTs) !== null;
}

/**
 * Identity-only account lookup. Does not read saved financial records.
 *
 * @return array{id:int,email:string,full_name:?string,created_at:?string,last_login:?string}|null
 */
function rb_comp_lookup_user_by_email(mysqli $db, string $email): ?array
{
    $email = strtolower(trim($email));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    $row = rb_comp_query_one(
        $db,
        'SELECT id, email, full_name, created_at, last_login FROM users WHERE email = ? LIMIT 1',
        's',
        [$email]
    );
    if ($row === null) {
        return null;
    }
    return [
        'id' => (int) $row['id'],
        'email' => (string) $row['email'],
        'full_name' => isset($row['full_name']) ? (string) $row['full_name'] : null,
        'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
        'last_login' => isset($row['last_login']) ? (string) $row['last_login'] : null,
    ];
}

/**
 * Entitlement snapshot for admin display and audit. No saved financial data.
 *
 * @return array<string,mixed>
 */
function rb_comp_entitlement_snapshot(mysqli $db, int $userId, ?int $nowTs = null): array
{
    require_once __DIR__ . '/consumer_subscription.php';
    require_once __DIR__ . '/journey_checkout.php';

    $calculatorPaid = false;
    $calculatorLegacy = false;
    $calculatorState = 'inactive';
    try {
        $store = new RbConsumerSubscriptionStore($db);
        $user = $store->query(
            'SELECT id,subscription_status,subscription_end_date,stripe_subscription_id FROM users WHERE id=?',
            [$userId]
        )[0] ?? [];
        $row = null;
        try {
            $row = $store->query('SELECT * FROM consumer_subscriptions WHERE id=?', [$userId])[0] ?? null;
        } catch (Throwable $e) {
            $row = null;
        }
        $evaluated = rb_consumer_evaluate($user, $row);
        $calculatorPaid = !empty($evaluated['has_premium']) && ($evaluated['state'] ?? '') !== 'manual';
        $calculatorLegacy = ($evaluated['state'] ?? '') === 'manual';
        $calculatorState = (string) ($evaluated['state'] ?? 'inactive');
    } catch (Throwable $e) {
        $calculatorState = 'unavailable';
    }

    $journeyPaid = false;
    try {
        $journeyPaid = journey_has_stripe_premium_access($db, $userId, $nowTs);
    } catch (Throwable $e) {
        $journeyPaid = false;
    }

    $calculatorGrant = rb_comp_active_grant($db, $userId, RB_COMP_PRODUCT_CALCULATOR, $nowTs);
    $journeyGrant = rb_comp_active_grant($db, $userId, RB_COMP_PRODUCT_JOURNEY, $nowTs);

    return [
        'calculator' => [
            'has_access' => $calculatorPaid || $calculatorLegacy || $calculatorGrant !== null,
            'paid' => $calculatorPaid,
            'legacy_manual' => $calculatorLegacy,
            'complimentary' => $calculatorGrant !== null,
            'state' => $calculatorGrant !== null && !$calculatorPaid && !$calculatorLegacy
                ? 'complimentary'
                : $calculatorState,
            'expires_at' => $calculatorGrant['expires_at'] ?? null,
            'grant_id' => isset($calculatorGrant['id']) ? (int) $calculatorGrant['id'] : null,
        ],
        'journey' => [
            'has_access' => $journeyPaid || $journeyGrant !== null,
            'paid' => $journeyPaid,
            'complimentary' => $journeyGrant !== null,
            'state' => $journeyGrant !== null && !$journeyPaid ? 'complimentary' : ($journeyPaid ? 'paid' : 'inactive'),
            'expires_at' => $journeyGrant['expires_at'] ?? null,
            'grant_id' => isset($journeyGrant['id']) ? (int) $journeyGrant['id'] : null,
        ],
    ];
}

function rb_comp_normalize_reason(?string $reason): ?string
{
    if ($reason === null) {
        return null;
    }
    $reason = trim($reason);
    if ($reason === '') {
        return null;
    }
    if (strlen($reason) > 500) {
        $reason = substr($reason, 0, 500);
    }
    return $reason;
}

/**
 * Parse an optional expiry. Date-only values expire at 23:59:59 UTC that day.
 */
function rb_comp_parse_expiry(?string $raw, ?int $nowTs = null): array
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return ['ok' => true, 'expires_at' => null];
    }
    $raw = str_replace('T', ' ', $raw);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        $raw .= ' 23:59:59';
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $raw)) {
        $raw .= ':00';
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, new DateTimeZone('UTC'));
    if (!$dt || $dt->format('Y-m-d H:i:s') !== $raw) {
        return ['ok' => false, 'error' => 'Enter expiry as YYYY-MM-DD or YYYY-MM-DD HH:MM UTC.'];
    }
    $now = $nowTs ?? time();
    if ($dt->getTimestamp() <= $now) {
        return ['ok' => false, 'error' => 'Expiry must be in the future.'];
    }
    return ['ok' => true, 'expires_at' => $dt->format('Y-m-d H:i:s')];
}

function rb_comp_write_audit(
    mysqli $db,
    int $adminUserId,
    string $adminEmail,
    int $targetUserId,
    string $targetEmail,
    string $action,
    string $product,
    ?int $grantId,
    array $before,
    array $after,
    ?string $reason
): bool {
    $beforeJson = json_encode($before, JSON_UNESCAPED_SLASHES);
    $afterJson = json_encode($after, JSON_UNESCAPED_SLASHES);
    if (!is_string($beforeJson) || !is_string($afterJson)) {
        return false;
    }
    $occurred = rb_comp_now_utc();
    $grantIdValue = $grantId ?? 0;
    $stmt = $db->prepare(
        'INSERT INTO admin_entitlement_audit
            (occurred_at, admin_user_id, admin_email, target_user_id, target_email,
             action, product_key, grant_id, before_state, after_state, reason)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param(
        'sisisssisss',
        $occurred,
        $adminUserId,
        $adminEmail,
        $targetUserId,
        $targetEmail,
        $action,
        $product,
        $grantIdValue,
        $beforeJson,
        $afterJson,
        $reason
    );
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/**
 * @return array{ok:bool,error?:string,grant_id?:int}
 */
function rb_comp_grant(
    mysqli $db,
    int $targetUserId,
    string $product,
    int $adminUserId,
    string $adminEmail,
    ?string $expiresAt,
    ?string $reason,
    ?int $nowTs = null
): array {
    if (!rb_comp_tables_ready($db)) {
        return ['ok' => false, 'error' => 'Complimentary grant storage is not available.'];
    }
    if ($targetUserId <= 0 || $adminUserId <= 0 || !rb_comp_is_product_key($product)) {
        return ['ok' => false, 'error' => 'Choose Calculator Premium or Journey Premium.'];
    }
    $adminEmail = strtolower(trim($adminEmail));
    if ($adminEmail === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Administrator identity is unavailable.'];
    }
    $user = rb_comp_query_one($db, 'SELECT id, email FROM users WHERE id = ? LIMIT 1', 'i', [$targetUserId]);
    if ($user === null) {
        return ['ok' => false, 'error' => 'Account not found.'];
    }
    if (rb_comp_active_grant($db, $targetUserId, $product, $nowTs) !== null) {
        return ['ok' => false, 'error' => 'That product already has an active complimentary grant.'];
    }

    $reason = rb_comp_normalize_reason($reason);
    $before = rb_comp_entitlement_snapshot($db, $targetUserId, $nowTs);
    $grantedAt = rb_comp_now_utc($nowTs);
    $targetEmail = (string) $user['email'];

    if (!$db->begin_transaction()) {
        return ['ok' => false, 'error' => 'Could not start the grant transaction.'];
    }
    try {
        $stmt = $db->prepare(
            'INSERT INTO complimentary_premium_grants
                (user_id, product_key, granted_at, granted_by_admin_id, granted_by_email, expires_at, reason)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) {
            throw new RuntimeException('prepare');
        }
        $stmt->bind_param(
            'ississs',
            $targetUserId,
            $product,
            $grantedAt,
            $adminUserId,
            $adminEmail,
            $expiresAt,
            $reason
        );
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('insert');
        }
        $grantId = (int) $stmt->insert_id;
        $stmt->close();

        $after = rb_comp_entitlement_snapshot($db, $targetUserId, $nowTs);
        if (!rb_comp_write_audit(
            $db,
            $adminUserId,
            $adminEmail,
            $targetUserId,
            $targetEmail,
            'grant',
            $product,
            $grantId,
            $before,
            $after,
            $reason
        )) {
            throw new RuntimeException('audit');
        }
        if (!$db->commit()) {
            throw new RuntimeException('commit');
        }
        return ['ok' => true, 'grant_id' => $grantId];
    } catch (Throwable $e) {
        $db->rollback();
        error_log('Complimentary grant failed');
        return ['ok' => false, 'error' => 'Could not save the complimentary grant.'];
    }
}

/**
 * @return array{ok:bool,error?:string,grant_id?:int}
 */
function rb_comp_revoke(
    mysqli $db,
    int $targetUserId,
    string $product,
    int $adminUserId,
    string $adminEmail,
    ?string $reason,
    ?int $nowTs = null
): array {
    if (!rb_comp_tables_ready($db)) {
        return ['ok' => false, 'error' => 'Complimentary grant storage is not available.'];
    }
    if ($targetUserId <= 0 || $adminUserId <= 0 || !rb_comp_is_product_key($product)) {
        return ['ok' => false, 'error' => 'Choose Calculator Premium or Journey Premium.'];
    }
    $adminEmail = strtolower(trim($adminEmail));
    $grant = rb_comp_active_grant($db, $targetUserId, $product, $nowTs);
    if ($grant === null) {
        return ['ok' => false, 'error' => 'No active complimentary grant was found for that product.'];
    }
    $user = rb_comp_query_one($db, 'SELECT id, email FROM users WHERE id = ? LIMIT 1', 'i', [$targetUserId]);
    if ($user === null) {
        return ['ok' => false, 'error' => 'Account not found.'];
    }

    $reason = rb_comp_normalize_reason($reason);
    $before = rb_comp_entitlement_snapshot($db, $targetUserId, $nowTs);
    $revokedAt = rb_comp_now_utc($nowTs);
    $grantId = (int) $grant['id'];
    $targetEmail = (string) $user['email'];

    if (!$db->begin_transaction()) {
        return ['ok' => false, 'error' => 'Could not start the revoke transaction.'];
    }
    try {
        $stmt = $db->prepare(
            'UPDATE complimentary_premium_grants
             SET revoked_at = ?, revoked_by_admin_id = ?, revoked_by_email = ?, revoke_reason = ?
             WHERE id = ? AND revoked_at IS NULL'
        );
        if (!$stmt) {
            throw new RuntimeException('prepare');
        }
        $stmt->bind_param('sissi', $revokedAt, $adminUserId, $adminEmail, $reason, $grantId);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) {
            $stmt->close();
            throw new RuntimeException('update');
        }
        $stmt->close();

        $after = rb_comp_entitlement_snapshot($db, $targetUserId, $nowTs);
        if (!rb_comp_write_audit(
            $db,
            $adminUserId,
            $adminEmail,
            $targetUserId,
            $targetEmail,
            'revoke',
            $product,
            $grantId,
            $before,
            $after,
            $reason
        )) {
            throw new RuntimeException('audit');
        }
        if (!$db->commit()) {
            throw new RuntimeException('commit');
        }
        return ['ok' => true, 'grant_id' => $grantId];
    } catch (Throwable $e) {
        $db->rollback();
        error_log('Complimentary revoke failed');
        return ['ok' => false, 'error' => 'Could not revoke the complimentary grant.'];
    }
}

/**
 * @return list<array<string,mixed>>
 */
function rb_comp_audit_history(mysqli $db, int $userId, int $limit = 50): array
{
    if ($userId <= 0 || !rb_comp_tables_ready($db)) {
        return [];
    }
    $limit = max(1, min(100, $limit));
    return rb_comp_query_all(
        $db,
        'SELECT id, occurred_at, admin_user_id, admin_email, target_user_id, target_email,
                action, product_key, grant_id, before_state, after_state, reason
         FROM admin_entitlement_audit
         WHERE target_user_id = ?
         ORDER BY id DESC
         LIMIT ' . $limit,
        'i',
        [$userId]
    );
}

/**
 * @return list<array<string,mixed>>
 */
function rb_comp_grant_history(mysqli $db, int $userId): array
{
    if ($userId <= 0 || !rb_comp_tables_ready($db)) {
        return [];
    }
    return rb_comp_query_all(
        $db,
        'SELECT id, user_id, product_key, granted_at, granted_by_email, expires_at, reason,
                revoked_at, revoked_by_email, revoke_reason
         FROM complimentary_premium_grants
         WHERE user_id = ?
         ORDER BY id DESC',
        'i',
        [$userId]
    );
}
