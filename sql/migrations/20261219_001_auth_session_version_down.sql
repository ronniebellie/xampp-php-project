-- Rollback for 20261219_001_auth_session_version.
-- Drops only the additive session-version columns.

ALTER TABLE users
  DROP COLUMN IF EXISTS auth_session_version;

ALTER TABLE calcforadvisors_subscribers
  DROP COLUMN IF EXISTS auth_session_version;

DELETE FROM schema_migrations
WHERE migration_name = '20261219_001_auth_session_version';
