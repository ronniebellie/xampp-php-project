-- M1: session invalidation after password change or reset.
-- Additive only. Apply after isolated-schema verification and backup,
-- before activating the matching application release.
-- Does not read or rewrite financial records.

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS auth_session_version INT UNSIGNED NOT NULL DEFAULT 1;

ALTER TABLE calcforadvisors_subscribers
  ADD COLUMN IF NOT EXISTS auth_session_version INT UNSIGNED NOT NULL DEFAULT 1;

INSERT IGNORE INTO schema_migrations (migration_name)
VALUES ('20261219_001_auth_session_version');
