-- Rollback for 20261231_001_complimentary_premium.
-- Drops only the additive complimentary-grant and entitlement-audit tables.
-- Does not change users, Stripe rows, or saved financial records.

DROP TABLE IF EXISTS admin_entitlement_audit;
DROP TABLE IF EXISTS complimentary_premium_grants;

DELETE FROM schema_migrations
WHERE migration_name = '20261231_001_complimentary_premium';
