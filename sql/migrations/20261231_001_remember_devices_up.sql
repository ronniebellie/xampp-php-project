-- M3c: per-device remembered login and single-use bridge redemption.
-- Additive only. Does not rewrite existing account or financial rows.
-- Apply after isolated-schema verification and backup, and only with approval.
-- The application release that uses these tables must not be activated first.

CREATE TABLE IF NOT EXISTS consumer_remember_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  selector CHAR(32) NOT NULL,
  validator_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_consumer_remember_selector (selector),
  KEY idx_consumer_remember_user (user_id),
  KEY idx_consumer_remember_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bridge_token_redemptions (
  token_hash CHAR(64) NOT NULL,
  redeemed_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (token_hash),
  KEY idx_bridge_token_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations (migration_name)
VALUES ('20261231_001_remember_devices');
