<?php
/** Check or extend the existing advisor endpoint. Never create or rotate secrets. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/stripe_config.php';
require_once __DIR__ . '/../vendor/autoload.php';
$mode = $argv[1] ?? '';
$action = $argv[2] ?? '--check';
if (!in_array($mode, ['test', 'live'], true) || !in_array($action, ['--check', '--apply'], true)
    || $stripeTestMode !== ($mode === 'test') || !defined('STRIPE_SECRET_KEY')
    || !preg_match('/^[sr]k_' . $mode . '_/', STRIPE_SECRET_KEY)) {
    exit("Specify test or live with matching credentials and --check or --apply.\n");
}
$url = $mode === 'live' ? 'https://calcforadvisors.ronbelisle.com/stripe-webhook.php' : rtrim((string) getenv('RB_CALCFORADVISORS_BASE_URL'), '/') . '/stripe-webhook.php';
if ($mode === 'test' && (!str_starts_with($url, 'https://') || in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), ['calcforadvisors.com', 'www.calcforadvisors.com', 'calcforadvisors.ronbelisle.com'], true))) {
    throw new RuntimeException('Specify a separate HTTPS sandbox site.');
}
$required = ['checkout.session.completed', 'customer.subscription.updated', 'customer.subscription.deleted',
    'customer.subscription.paused', 'customer.subscription.resumed', 'invoice.paid', 'invoice.payment_failed'];
$service = (new Stripe\StripeClient(STRIPE_SECRET_KEY))->webhookEndpoints;
$matches = [];
foreach ($service->all(['limit'=>100])->autoPagingIterator() as $endpoint) {
    if ($endpoint->url === $url && $endpoint->livemode === ($mode === 'live')) $matches[] = $endpoint;
}
if (count($matches) !== 1 || $matches[0]->status !== 'enabled') throw new RuntimeException('Expected one enabled advisor endpoint.');
$endpoint = $matches[0];
$events = $endpoint->enabled_events;
$missing = in_array('*', $events, true) ? [] : array_diff($required, $events);
if (!$missing) exit("All required events enabled.\n");
echo "Missing events for $url\n", implode("\n", $missing), "\n";
if ($action !== '--apply') exit(2);
$service->update($endpoint->id, ['enabled_events'=>array_merge($events, $missing)]);
$verified = $service->retrieve($endpoint->id);
if ($verified->status !== 'enabled' || array_diff(array_merge($events, $required), $verified->enabled_events)) {
    throw new RuntimeException('Event verification failed.');
}
echo "Required and existing events verified.\n";
