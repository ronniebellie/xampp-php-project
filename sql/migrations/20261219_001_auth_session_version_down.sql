-- Rollback for 20261219_001_auth_session_version.
-- Drops only the additive session-version columns.
-- Compatible with MySQL 8.0/8.4 and MariaDB. MySQL does not support
-- DROP COLUMN IF EXISTS, so each column is dropped only when present.

SET @rb_m1_users_sql := (
  SELECT IF(
    COUNT(*) = 1,
    'ALTER TABLE users DROP COLUMN auth_session_version',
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
    COUNT(*) = 1,
    'ALTER TABLE calcforadvisors_subscribers DROP COLUMN auth_session_version',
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

DELETE FROM schema_migrations
WHERE migration_name = '20261219_001_auth_session_version';
