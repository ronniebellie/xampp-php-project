-- Rollback for 20261231_001_remember_devices.
-- Drops only the additive remember-device and bridge-redemption tables.

DROP TABLE IF EXISTS bridge_token_redemptions;
DROP TABLE IF EXISTS consumer_remember_tokens;

DELETE FROM schema_migrations
WHERE migration_name = '20261231_001_remember_devices';
