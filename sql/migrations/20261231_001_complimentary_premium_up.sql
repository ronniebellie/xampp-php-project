-- P1: complimentary Calculator Premium and Journey Premium grants.
-- Additive only. Does not change users, Stripe subscription rows, or advisor tables.
-- Does not create Stripe customers or subscriptions.
-- Apply on an isolated copy first. Production apply requires separate approval.
-- Safe to re-run: CREATE TABLE IF NOT EXISTS / INSERT IGNORE.

CREATE TABLE IF NOT EXISTS complimentary_premium_grants (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  product_key VARCHAR(32) NOT NULL COMMENT 'calculator or journey',
  granted_at DATETIME NOT NULL,
  granted_by_admin_id INT NOT NULL,
  granted_by_email VARCHAR(255) NOT NULL,
  expires_at DATETIME NULL,
  reason VARCHAR(500) NULL,
  revoked_at DATETIME NULL,
  revoked_by_admin_id INT NULL,
  revoked_by_email VARCHAR(255) NULL,
  revoke_reason VARCHAR(500) NULL,
  PRIMARY KEY (id),
  KEY idx_comp_user_product (user_id, product_key),
  KEY idx_comp_active (user_id, product_key, revoked_at, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_entitlement_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  occurred_at DATETIME NOT NULL,
  admin_user_id INT NOT NULL,
  admin_email VARCHAR(255) NOT NULL,
  target_user_id INT NOT NULL,
  target_email VARCHAR(255) NOT NULL,
  action VARCHAR(32) NOT NULL COMMENT 'grant or revoke',
  product_key VARCHAR(32) NOT NULL,
  grant_id BIGINT UNSIGNED NULL,
  before_state TEXT NOT NULL,
  after_state TEXT NOT NULL,
  reason VARCHAR(500) NULL,
  PRIMARY KEY (id),
  KEY idx_entitlement_audit_target (target_user_id, occurred_at),
  KEY idx_entitlement_audit_occurred (occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schema_migrations (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  migration_name VARCHAR(191) NOT NULL,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_schema_migrations_name (migration_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations (migration_name)
VALUES ('20261231_001_complimentary_premium');
