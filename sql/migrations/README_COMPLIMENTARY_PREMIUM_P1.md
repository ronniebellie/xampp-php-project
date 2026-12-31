# P1 complimentary Premium — database migration

## What this adds

- `complimentary_premium_grants` — per-user, per-product complimentary access (`calculator` or `journey`)
- `admin_entitlement_audit` — append-only grant/revoke history
- `schema_migrations` bookkeeping row `20261231_001_complimentary_premium`

## What this does **not** change

- `users.subscription_status` / `users.stripe_subscription_id`
- `consumer_subscriptions` or `user_product_subscriptions`
- Any `calcforadvisors_*` table
- Stripe customers or subscriptions
- Saved scenarios, Journey plans, or budget rows

## Local apply

```bash
mysql -u root DATABASE_NAME < sql/migrations/20261231_001_complimentary_premium_up.sql
```

Re-running the up migration is safe (`CREATE TABLE IF NOT EXISTS`, `INSERT IGNORE`).

## Local rollback

```bash
mysql -u root DATABASE_NAME < sql/migrations/20261231_001_complimentary_premium_down.sql
```

Rollback drops the two new tables. Complimentary grants recorded only in those tables would be removed. Paid Stripe entitlement is unchanged.

## Production

**Status: not applied.** Apply only after separate approval, a backup, and isolated-schema verification. Do not activate complimentary access for a real account until the later privacy milestones are complete.
