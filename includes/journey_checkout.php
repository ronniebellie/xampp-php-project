<?php
/**
 * Journey Premium Checkout helpers (Milestone 3).
 *
 * Builds Stripe Checkout Session parameters for Journey-only Prices.
 * Does not grant entitlement — webhook sync remains authoritative.
 */

if (defined('JOURNEY_CHECKOUT_LOADED')) {
    return;
}
define('JOURNEY_CHECKOUT_LOADED', 1);

require_once __DIR__ . '/journey_entitlement.php';
require_once __DIR__ . '/complimentary_premium.php';

/** Card-required free trial length for Journey Premium. */
const JOURNEY_CHECKOUT_TRIAL_DAYS = 30;

/**
 * Map an internal plan key to the configured Journey Price ID.
 * Rejects unknown plans and never accepts arbitrary browser Price IDs.
 */
function journey_resolve_plan_price_id(string $plan): ?string
{
    $plan = strtolower(trim($plan));
    if ($plan === 'monthly') {
        $id = journey_stripe_monthly_price_id();
        return ($id !== '' && strpos($id, 'price_') === 0) ? $id : null;
    }
    if ($plan === 'annual') {
        $id = journey_stripe_annual_price_id();
        return ($id !== '' && strpos($id, 'price_') === 0) ? $id : null;
    }
    return null;
}

/**
 * Whether $plan is an allowed Journey plan key.
 */
function journey_is_allowed_checkout_plan(string $plan): bool
{
    return journey_resolve_plan_price_id($plan) !== null;
}

/**
 * Look up a reusable Stripe customer id for this user from Journey rows only.
 * Does not read calcforadvisors_subscribers.
 */
function journey_lookup_stripe_customer_id(mysqli $conn, int $userId): ?string
{
    if ($userId <= 0) {
        return null;
    }
    $sql = "SELECT stripe_customer_id FROM user_product_subscriptions
            WHERE user_id = ? AND product_key = ?
              AND stripe_customer_id IS NOT NULL AND stripe_customer_id != ''
            ORDER BY updated_at DESC, id DESC
            LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }
    $product = JOURNEY_PRODUCT_KEY;
    $stmt->bind_param('is', $userId, $product);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    $cid = is_array($row) ? trim((string) ($row['stripe_customer_id'] ?? '')) : '';
    return $cid !== '' ? $cid : null;
}

/**
 * Paid Journey Premium access from user_product_subscriptions only.
 * Never uses users.subscription_status or complimentary grants.
 */
function journey_has_stripe_premium_access(mysqli $conn, int $userId, ?int $nowTs = null): bool
{
    if ($userId <= 0) {
        return false;
    }
    $now = $nowTs ?? time();
    $sql = "SELECT stripe_status, entitlement_status, cancel_at_period_end, current_period_end, trial_end
            FROM user_product_subscriptions
            WHERE user_id = ? AND product_key = ?
            ORDER BY updated_at DESC, id DESC";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return false;
    }
    $product = JOURNEY_PRODUCT_KEY;
    $stmt->bind_param('is', $userId, $product);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    foreach ($rows as $row) {
        if (empty($row['entitlement_status'])) {
            $row['entitlement_status'] = journey_normalize_entitlement_status((string)($row['stripe_status'] ?? ''), !empty($row['cancel_at_period_end']), journey_parse_time_value($row['current_period_end'] ?? null), $now);
        }
        if (journey_stored_entitlement_allows_access($row, $now)) return true;
    }
    return false;
}

/**
 * Server-side Journey Premium access from paid Stripe rows or an active complimentary grant.
 * Never uses users.subscription_status.
 */
function has_journey_premium_access(mysqli $conn, int $userId, ?int $nowTs = null): bool
{
    if (journey_has_stripe_premium_access($conn, $userId, $nowTs)) {
        return true;
    }
    return rb_comp_has_access($conn, $userId, RB_COMP_PRODUCT_JOURNEY, $nowTs);
}

/**
 * Evaluate a stored entitlement defensively when its final Stripe event may be late.
 *
 * @param array<string,mixed> $row
 */
function journey_stored_entitlement_status(array $row, ?int $nowTs = null): string
{
    $now = $nowTs ?? time();
    $stripeStatus = strtolower(trim((string) ($row['stripe_status'] ?? '')));
    if ($stripeStatus === 'canceled') {
        return 'canceled';
    }
    $entitlement = strtolower(trim((string) ($row['entitlement_status'] ?? '')));
    if ($entitlement === '') $entitlement = journey_normalize_entitlement_status($stripeStatus, !empty($row['cancel_at_period_end']), journey_parse_time_value($row['current_period_end'] ?? null), $now);
    if (in_array($entitlement, ['active', 'trialing', 'canceled_grace'], true)) {
        $periodEnd = journey_parse_time_value($row['current_period_end'] ?? null);
        $trialEnd = journey_parse_time_value($row['trial_end'] ?? null);
        $deadline = $entitlement === 'trialing' ? ($trialEnd ?? $periodEnd) : $periodEnd;
        if ($deadline === null || $deadline <= $now) return 'expired';
    }

    return $entitlement;
}

function journey_stored_entitlement_allows_access(array $row, ?int $nowTs = null): bool
{
    return journey_entitlement_allows_premium_access(journey_stored_entitlement_status($row, $nowTs));
}

/**
 * Build Stripe Checkout Session::create parameters for Journey Premium.
 * Pure builder — does not call Stripe. Safe for unit tests.
 *
 * @return array{ok:bool,error?:string,params?:array<string,mixed>,price_id?:string,plan?:string}
 */
function journey_build_checkout_session_params(
    int $userId,
    string $plan,
    string $customerEmail,
    string $successUrl,
    string $cancelUrl,
    ?string $existingCustomerId = null
): array {
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'invalid_user'];
    }
    if (!journey_stripe_checkout_config_ready()) {
        return ['ok' => false, 'error' => 'catalog_not_configured'];
    }

    $plan = strtolower(trim($plan));
    $priceId = journey_resolve_plan_price_id($plan);
    if ($priceId === null) {
        return ['ok' => false, 'error' => 'invalid_plan'];
    }

    // Hard reject non-Journey Prices (defense in depth).
    if (!journey_is_journey_price_id($priceId)) {
        return ['ok' => false, 'error' => 'non_journey_price'];
    }
    if (defined('STRIPE_PRICE_MONTHLY') && STRIPE_PRICE_MONTHLY !== '' && hash_equals((string) STRIPE_PRICE_MONTHLY, $priceId)) {
        return ['ok' => false, 'error' => 'consumer_price_rejected'];
    }
    if (defined('STRIPE_PRICE_ANNUAL') && STRIPE_PRICE_ANNUAL !== '' && hash_equals((string) STRIPE_PRICE_ANNUAL, $priceId)) {
        return ['ok' => false, 'error' => 'consumer_price_rejected'];
    }
    if (defined('CALCFORADVISORS_PRICE_MONTHLY') && CALCFORADVISORS_PRICE_MONTHLY !== '' && hash_equals((string) CALCFORADVISORS_PRICE_MONTHLY, $priceId)) {
        return ['ok' => false, 'error' => 'cfa_price_rejected'];
    }
    if (defined('CALCFORADVISORS_PRICE_ANNUAL') && CALCFORADVISORS_PRICE_ANNUAL !== '' && hash_equals((string) CALCFORADVISORS_PRICE_ANNUAL, $priceId)) {
        return ['ok' => false, 'error' => 'cfa_price_rejected'];
    }

    $email = trim($customerEmail);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'invalid_email'];
    }

    $meta = [
        'product' => JOURNEY_PRODUCT_KEY,
        'product_key' => JOURNEY_PRODUCT_KEY,
        'user_id' => (string) $userId,
        'plan' => $plan,
        'source' => 'journey',
    ];

    $params = [
        'mode' => 'subscription',
        'payment_method_types' => ['card'],
        // Always collect a payment method for the card-required trial.
        'payment_method_collection' => 'always',
        'line_items' => [[
            'price' => $priceId,
            'quantity' => 1,
        ]],
        'subscription_data' => [
            'trial_period_days' => JOURNEY_CHECKOUT_TRIAL_DAYS,
            'description' => 'Retirement Planning Journey Premium',
            'metadata' => $meta,
        ],
        'custom_text' => [
            'submit' => [
                'message' => 'Starting Retirement Planning Journey Premium: 30-day free trial. A payment method is required. You will not be charged today. Cancel before the trial ends to avoid being charged.',
            ],
        ],
        'success_url' => $successUrl,
        'cancel_url' => $cancelUrl,
        'client_reference_id' => (string) $userId,
        'metadata' => $meta,
    ];

    $existing = $existingCustomerId !== null ? trim($existingCustomerId) : '';
    if ($existing !== '' && strpos($existing, 'cus_') === 0) {
        $params['customer'] = $existing;
    } else {
        $params['customer_email'] = $email;
    }

    return [
        'ok' => true,
        'params' => $params,
        'price_id' => $priceId,
        'plan' => $plan,
    ];
}

/**
 * True when a success page must not grant entitlement (documentation / tests).
 * Journey success handlers must never UPDATE users.subscription_status.
 */
function journey_success_page_grants_entitlement(): bool
{
    return false;
}
