# CalcForAdvisors subscription events

Update the URL of the existing enabled Stripe endpoint (preserving its signing secret and enabled events) to `https://calcforadvisors.ronbelisle.com/stripe-webhook.php` for production. Keep test events on a separate sandbox host and database. Apply the advisor migrations in `sql/migrations` before enabling events.

Enable checkout.session.completed, customer.subscription.updated, customer.subscription.deleted, customer.subscription.paused, customer.subscription.resumed, invoice.paid and invoice.payment_failed. The handler verifies the signature and retrieves the current subscription before updating access.

From a private checkout with Composer dependencies installed, run `php scripts/cfa-webhook-events.php test --check` with RB_STRIPE_MODE=test, RB_CALCFORADVISORS_BASE_URL set to the sandbox HTTPS origin and RB_STRIPE_TEST_SECRET_KEY set securely. Configure RB_STRIPE_TEST_WEBHOOK_SECRET, RB_STRIPE_TEST_CALCFORADVISORS_PRICE_MONTHLY and RB_STRIPE_TEST_CALCFORADVISORS_PRICE_ANNUAL on the sandbox application. Use the signing secret for that specific endpoint.

The check exits with code 2 for missing events. Use --apply only after checking the target. This preserves all selected events and reads back the configuration. Live mode requires a separate explicit live invocation with production credentials. Verify successful event delivery separately.
