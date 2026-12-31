<?php
/**
 * M3c D1: Journey immediate cancellation ends access at once.
 * cancel_at_period_end keeps access until the period ends.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/dev/m1_test_guard.php';
rb_m1_guard_before_sql();
$fixture = rb_m1_open_disposable_database();
fwrite(STDOUT, 'M3c Journey cancel disposable database: ' . $fixture['name'] . "\n");
putenv('RB_JOURNEY_STRIPE_MONTHLY_PRICE_ID=price_journey_monthly_test');
require_once $root . '/includes/journey_entitlement.php';
require_once $root . '/includes/journey_checkout.php';
require_once $root . '/includes/journey_stripe_sync.php';

$checks = 0;
function m3cCancel(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$now = 1_700_000_000;
$future = $now + 86400 * 10;
$past = $now - 60;
$price = 'price_journey_monthly_test';

$trialCancel = journey_evaluate_subscription_entitlement([
    'status' => 'canceled',
    'cancel_at_period_end' => false,
    'current_period_end' => $future,
    'trial_end' => $future,
    'ended_at' => $now,
    'price_id' => $price,
], $now);
m3cCancel($trialCancel['accessAllowed'] === false && $trialCancel['entitlementStatus'] === 'canceled', 'immediate cancel during trial revokes access');

$paidCancel = journey_evaluate_subscription_entitlement([
    'status' => 'canceled',
    'cancel_at_period_end' => false,
    'current_period_end' => $future,
    'ended_at' => $now,
    'price_id' => $price,
], $now);
m3cCancel($paidCancel['accessAllowed'] === false && $paidCancel['entitlementStatus'] === 'canceled', 'immediate cancel after paid period revokes access');

$scheduled = journey_evaluate_subscription_entitlement([
    'status' => 'active',
    'cancel_at_period_end' => true,
    'current_period_end' => $future,
    'price_id' => $price,
], $now);
m3cCancel($scheduled['accessAllowed'] === true && $scheduled['entitlementStatus'] === 'canceled_grace', 'cancel_at_period_end keeps access until period end');

$scheduledTrial = journey_evaluate_subscription_entitlement([
    'status' => 'trialing',
    'cancel_at_period_end' => true,
    'current_period_end' => $future,
    'trial_end' => $future,
    'price_id' => $price,
], $now);
m3cCancel($scheduledTrial['accessAllowed'] === true && $scheduledTrial['entitlementStatus'] === 'canceled_grace', 'scheduled trial cancel keeps access until trial end');

$scheduledEnded = journey_evaluate_subscription_entitlement([
    'status' => 'canceled',
    'cancel_at_period_end' => true,
    'current_period_end' => $past,
    'ended_at' => $now,
    'price_id' => $price,
], $now);
m3cCancel($scheduledEnded['accessAllowed'] === false, 'scheduled cancel after period end denies access');

$reactivated = journey_evaluate_subscription_entitlement([
    'status' => 'active',
    'cancel_at_period_end' => false,
    'current_period_end' => $future,
    'price_id' => $price,
], $now);
m3cCancel($reactivated['accessAllowed'] === true && $reactivated['entitlementStatus'] === 'active', 'reactivation restores access');

m3cCancel(
    journey_stored_entitlement_allows_access([
        'stripe_status' => 'canceled',
        'entitlement_status' => 'canceled_grace',
        'current_period_end' => gmdate('Y-m-d H:i:s', $future),
        'trial_end' => gmdate('Y-m-d H:i:s', $future),
        'cancel_at_period_end' => 0,
    ], $now) === false,
    'stored canceled_grace cannot keep access after Stripe status is canceled'
);
m3cCancel(
    journey_stored_entitlement_allows_access([
        'stripe_status' => 'active',
        'entitlement_status' => 'canceled_grace',
        'current_period_end' => gmdate('Y-m-d H:i:s', $future),
        'cancel_at_period_end' => 1,
    ], $now) === true,
    'stored scheduled cancel still grants access'
);

$dbRan = false;
try {
    mysqli_report(MYSQLI_REPORT_OFF);
    $conn = @new mysqli($fixture['host'], $fixture['user'], $fixture['pass'], $fixture['name']);
    if ($conn->connect_error) {
        throw new RuntimeException('Disposable Journey cancel database connection failed.');
    }
    $conn->set_charset('utf8mb4');
    $migration = file_get_contents($root . '/sql/migrations/20260725_001_journey_premium_m1_up.sql');
    if (!is_string($migration) || $conn->multi_query($migration) !== true) {
        throw new RuntimeException('Could not apply Journey entitlement schema.');
    }
    do {
        if ($result = $conn->store_result()) {
            $result->free();
        }
    } while ($conn->more_results() && $conn->next_result());
    $dbRan = true;
    {
        $uid = 940001;
        $subId = 'sub_m3c_cancel_' . bin2hex(random_bytes(3));
        $conn->query("DELETE FROM user_product_subscriptions WHERE user_id = {$uid} OR stripe_subscription_id LIKE 'sub_m3c_cancel_%'");

        $trialing = [
            'id' => $subId,
            'status' => 'trialing',
            'cancel_at_period_end' => false,
            'current_period_end' => $future,
            'trial_end' => $future,
            'customer' => 'cus_m3c_cancel',
            'metadata' => ['user_id' => (string) $uid, 'product' => 'journey'],
            'items' => ['data' => [['price' => ['id' => $price, 'product' => 'prod_journey_test']]]],
        ];
        m3cCancel(!empty(journey_sync_subscription_row($conn, $trialing, $uid, $now, $now)['ok']), 'trial sync');
        m3cCancel(has_journey_premium_access($conn, $uid, $now), 'trial grants access');

        $immediate = $trialing;
        $immediate['status'] = 'canceled';
        $immediate['ended_at'] = $now + 10;
        $immediate['canceled_at'] = $now + 10;
        m3cCancel(!empty(journey_sync_subscription_row($conn, $immediate, $uid, $now + 10, $now + 10)['ok']), 'immediate cancel sync');
        m3cCancel(!has_journey_premium_access($conn, $uid, $now + 10), 'immediate cancel during trial revokes DB access');

        $dup = journey_sync_subscription_row($conn, $immediate, $uid, $now + 10, $now + 11);
        m3cCancel(!empty($dup['ok']) && !has_journey_premium_access($conn, $uid, $now + 11), 'duplicate cancel webhook stays revoked');

        $staleActive = $trialing;
        $stale = journey_sync_subscription_row($conn, $staleActive, $uid, $now + 5, $now + 12);
        m3cCancel(!empty($stale['ok']) && !has_journey_premium_access($conn, $uid, $now + 12), 'out-of-order older active event cannot restore access');

        $reactivatedSub = $trialing;
        $reactivatedSub['status'] = 'active';
        $reactivatedSub['trial_end'] = null;
        $reactivatedSub['ended_at'] = null;
        m3cCancel(!empty(journey_sync_subscription_row($conn, $reactivatedSub, $uid, $now + 20, $now + 20)['ok']), 'reactivation sync');
        m3cCancel(has_journey_premium_access($conn, $uid, $now + 20), 'later reactivation restores DB access');

        $scheduledSub = $reactivatedSub;
        $scheduledSub['cancel_at_period_end'] = true;
        m3cCancel(!empty(journey_sync_subscription_row($conn, $scheduledSub, $uid, $now + 30, $now + 30)['ok']), 'scheduled cancel sync');
        m3cCancel(has_journey_premium_access($conn, $uid, $now + 30), 'scheduled cancel keeps DB access');
        m3cCancel(!has_journey_premium_access($conn, $uid, $future + 1), 'scheduled cancel expires at period end');

        $conn->query("DELETE FROM user_product_subscriptions WHERE user_id = {$uid} OR stripe_subscription_id LIKE 'sub_m3c_cancel_%'");
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'M3c Journey cancel DB tests failed: ' . $e->getMessage() . "\n");
    exit(1);
}

if (!$dbRan) {
    fwrite(STDERR, "M3c Journey cancel DB tests did not run.\n");
    exit(1);
}

$fixture['cleanup']();
echo "M3c Journey cancel tests passed ({$checks} checks).\n";
