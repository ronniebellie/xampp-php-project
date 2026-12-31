# P1 complimentary Premium

This milestone lets an administrator grant or revoke complimentary Calculator
Premium and Journey Premium independently. It does not create Stripe customers
or subscriptions. It does not merge, deploy, or change production accounts.

P1 does **not** satisfy the privacy acceptance criterion that administrators
cannot read a subscriber's saved financial data. P3–P6 remain. Do not activate
a real complimentary account until that requirement is met.

## Entitlement

Calculator Premium access is:

- existing paid Stripe evaluation, unchanged, or
- the legacy `users.subscription_status = premium` path when no Stripe
  subscription id is linked, unchanged, or
- an active, unexpired, unrevoked complimentary grant for `calculator`.

Journey Premium access is:

- existing paid Stripe evaluation in `user_product_subscriptions`, unchanged, or
- an active, unexpired, unrevoked complimentary grant for `journey`.

A complimentary user receives the same product features as a paid user,
including the local encrypted Roth vault for Calculator Premium.

Stripe webhooks, including canceled, replayed, and out-of-order events, update
only Stripe subscription rows. They never insert, update, or delete
complimentary grants. A complimentary user who later subscribes and cancels
keeps complimentary access while the grant remains active.

The legacy manual `users.subscription_status` flag continues to work. P1 does
not migrate production data.

## Schema

Apply `sql/migrations/20261231_001_complimentary_premium_up.sql` only on a test
database until a later approved production migration.

- `complimentary_premium_grants`
- `admin_entitlement_audit` (append-only from application code)

## Admin

`/admin/complimentary-premium.php` is behind existing admin authentication.
Lookups are GET. Grant and revoke are CSRF-protected POST. The page shows
identity and entitlement only.

## Checkout

A complimentary user is not sent to Stripe Checkout for that product. The
account page labels the access as complimentary and shows expiry when set.
