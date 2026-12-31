# M3c remembered login, migration, and token-log transition

This note documents configuration, migration, and a server plan. It does not change production. Production backup and server-hardening work remain a separate unresolved item.

## Migration files

- Up: `sql/migrations/20261231_001_remember_devices_up.sql`
- Down: `sql/migrations/20261231_001_remember_devices_down.sql`

The up migration adds `consumer_remember_tokens` and `bridge_token_redemptions`. It does not rewrite existing account or financial rows. The remember table stores `selector` and `validator_hash` only. The raw validator stays in the browser cookie and is never written to the database.

## Deployment order

Apply this order only after a separately approved production change window:

1. Take a verified database dump and record its checksum.
2. Apply the up migration.
3. Set the remember-me secret and the legacy query-token cutoff in `/etc/ronbelisle/config.php`.
4. Release the matching application code.

Why this order:

- The new code looks up device records and records bridge redemptions. If the code is released first, remember-me stays disabled and bridge handoff fails closed.
- The remember-me secret must exist before the new code issues cookies. Without it, normal login still works and remember-me stays off.
- The cutoff must be set before or with the code release. If the cutoff is missing, query-token links are refused.

## Backup requirements

Before the migration:

```bash
sudo mysqldump --single-transaction --routines --triggers ronbelisle_premium \
  > /var/backups/ronbelisle/pre-20261231_001_remember_devices.sql
sudo sha256sum /var/backups/ronbelisle/pre-20261231_001_remember_devices.sql \
  | sudo tee /var/backups/ronbelisle/pre-20261231_001_remember_devices.sql.sha256
sudo sha256sum -c /var/backups/ronbelisle/pre-20261231_001_remember_devices.sql.sha256
```

Keep the dump and checksum outside the web root. Do not treat an unverified dump as a backup. These commands are a plan only and have not been run against production.

## Rollback

1. Revert the application release to the previous artifact.
2. After the previous code is live, apply `sql/migrations/20261231_001_remember_devices_down.sql`.
3. Remembered logins issued by this release stop working. Users sign in again. Active PHP sessions continue until they expire or the user signs out.
4. If the down migration must be undone, restore the verified dump only with separate approval.

Do not drop the new tables while the new code is still serving traffic.

## Remember-me secret

Remembered login requires its own secret. It does not use the password-reset secret.

Generate a value on the server. Do not paste the generated value into chat, tickets, or git:

```bash
openssl rand -hex 32
```

Store it only in `/etc/ronbelisle/config.php`:

```php
'auth' => [
    'remember_me_secret' => 'replace-with-the-generated-value',
],
```

The environment variable `RB_REMEMBER_ME_SECRET` is accepted when the config key is absent.

Keep the config file root-owned and not world-readable. If the secret is missing or is the placeholder `replace-with-random-secret-32chars`, remember-me stays disabled, normal login still works, and the server logs that remember-me is disabled. The log line does not include the secret.

Rotating the secret invalidates every outstanding remembered login, because stored validator hashes are HMAC-SHA-256 values keyed by that secret. Users can sign in again.

## Legacy query-token cutoff

Already issued `?token=` links stay acceptable only when both of these are true:

- the token's own original expiry has not passed
- the current time is before the configured cutoff

The cutoff never extends an individual link. A reset link still expires one hour after it was issued. A trial-setup link still expires five minutes after it was issued.

Set the cutoff at deploy with this UTC formula:

```text
legacy_query_token_until = deploy_time_utc + 3600 seconds
```

`3600` is the longest remaining lifetime of a query-token link issued before this release stops issuing that format. Password-reset and bridge links last one hour. Trial-setup links last five minutes, so one hour covers the longest remaining lifetime.

Config key: `auth.legacy_query_token_until`  
Environment variable: `RB_LEGACY_QUERY_TOKEN_UNTIL`

Use a Unix timestamp or an ISO-8601 UTC time. Example shape only:

```php
'legacy_query_token_until' => '2026-12-31T03:00:00Z',
```

If the cutoff is unset, query-token acceptance fails closed. Fragment and POST handoff continue to work.

Follow-up cleanup, after the cutoff and after existing log entries have been handled: delete the query-token acceptance paths in `includes/account_token_link.php`, `calcforadvisors-bridge.php`, and `calcforadvisors/trial-setup.php`.

## Server plan for token query strings in logs

Pending approval. Do not run these commands until approved. This repository change does not edit server logs.

### Identify files

```bash
sudo ls -l /var/log/apache2 /var/log/nginx /var/log/php*-fpm.log 2>/dev/null
sudo grep -R --line-number -E 'reset-password\.php\?token=|set-password\.php\?token=|trial-setup\.php\?token=|calcforadvisors-bridge\.php\?token=' /var/log/apache2 /var/log/nginx 2>/dev/null | cut -d: -f1 | sort -u
```

Review the matching filenames only. Do not copy token values into tickets or chat.

### Stop logging query strings on token endpoints

Apache example, pending approval:

```apache
SetEnvIf Request_URI "^/auth/reset-password\.php" rb_token_endpoint
SetEnvIf Request_URI "^/calcforadvisors-bridge\.php" rb_token_endpoint
SetEnvIf Request_URI "^/set-password\.php" rb_token_endpoint
SetEnvIf Request_URI "^/trial-setup\.php" rb_token_endpoint
LogFormat "%h %l %u %t \"%m %U %H\" %>s %b" rb_token_no_query
CustomLog ${APACHE_LOG_DIR}/token-endpoints.log rb_token_no_query env=rb_token_endpoint
```

Reload Apache only after `apachectl configtest` succeeds.

Nginx example, pending approval:

```nginx
map $request_uri $rb_token_log_uri {
    ~^/auth/reset-password\.php  /auth/reset-password.php;
    ~^/calcforadvisors-bridge\.php  /calcforadvisors-bridge.php;
    ~^/set-password\.php  /set-password.php;
    ~^/trial-setup\.php  /trial-setup.php;
    default  $request_uri;
}
log_format rb_no_token_query '$remote_addr - $remote_user [$time_local] "$request_method $rb_token_log_uri $server_protocol" $status $body_bytes_sent';
```

PHP-FPM access logs, if enabled, should record the script name and not the query string.

Rollback: restore the previous vhost or `nginx.conf` from the pre-change copy, test the config, and reload.

### Existing log entries

After every outstanding query token has expired, and only with approval:

1. Rotate the affected logs.
2. Redact `token=` values in the rotated files, or securely delete those rotated files if redaction is not practical.
3. Keep the current log only if it no longer receives query tokens.

Example redaction, pending approval:

```bash
sudo cp -a /var/log/apache2/access.log.1 /var/log/apache2/access.log.1.pre-redact
sudo sed -i -E 's/([?&]token=)[^[:space:]"]+/\1REDACTED/g' /var/log/apache2/access.log.1
```

Rollback of redaction: restore the `.pre-redact` copy. Secure deletion is not reversible.

Do not delete current production logs as part of the application deploy.
