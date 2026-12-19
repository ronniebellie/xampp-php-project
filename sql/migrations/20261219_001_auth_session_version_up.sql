-- M1: session invalidation after password change or reset.
-- Additive only. Apply after isolated-schema verification and backup,
-- before activating the matching application release.
-- Does not read or rewrite financial records.
--
-- Compatible with MySQL 8.0/8.4 and MariaDB. MySQL does not support
-- ADD COLUMN IF NOT EXISTS, so each column is added only when absent.

SET @rb_m1_users_sql := (
  SELECT IF(
    COUNT(*) = 0,
    'ALTER TABLE users ADD COLUMN auth_session_version INT UNSIGNED NOT NULL DEFAULT 1',
    'SELECT 1'
  )
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'users'
    AND COLUMN_NAME = 'auth_session_version'
);
PREPARE rb_m1_users_stmt FROM @rb_m1_users_sql;
EXECUTE rb_m1_users_stmt;
DEALLOCATE PREPARE rb_m1_users_stmt;

SET @rb_m1_advisor_sql := (
  SELECT IF(
    COUNT(*) = 0,
    'ALTER TABLE calcforadvisors_subscribers ADD COLUMN auth_session_version INT UNSIGNED NOT NULL DEFAULT 1',
    'SELECT 1'
  )
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'calcforadvisors_subscribers'
    AND COLUMN_NAME = 'auth_session_version'
);
PREPARE rb_m1_advisor_stmt FROM @rb_m1_advisor_sql;
EXECUTE rb_m1_advisor_stmt;
DEALLOCATE PREPARE rb_m1_advisor_stmt;

INSERT IGNORE INTO schema_migrations (migration_name)
VALUES ('20261219_001_auth_session_version');
