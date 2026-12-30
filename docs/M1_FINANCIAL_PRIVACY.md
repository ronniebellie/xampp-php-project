# M1 financial privacy: recovery, sessions, and AI shutoff

This milestone is development and testing only. It does not authorize
production deployment, production account changes, deletion of financial
records, or backup destruction. It does not activate `bbanion@msn.com`.
M1 does not satisfy the full financial privacy requirement.

## What changed

1. Administrators can no longer choose or replace consumer or advisor
   subscriber passwords. `/admin/user-passwords.php` and
   `/admin/calcforadvisors-passwords.php` are account directories. POST
   requests are rejected.
2. Subscribers can request a reset link at `/auth/forgot-password.php` and
   `/calcforadvisors/request-set-password.php`. Links expire in one hour, work
   once, and are sent only to the registered email.
3. Reset links use an explicitly configured origin. Consumer links use
   `auth.consumer_base_url`. Advisor links use
   `stripe.calcforadvisors_base_url`. Host and forwarded-host headers are
   ignored. Production origins must be HTTPS on the matching product host.
   Development origins require `auth.allow_dev_origins` or
   `RB_ALLOW_DEV_AUTH_ORIGIN=1`. Missing or untrusted origin configuration
   fails closed.
4. Password change and reset increment `auth_session_version`. Later
   authenticated requests fail closed when the session version is stale.
   An in-account consumer password change keeps the current session and ends
   the others. A reset ends existing sessions.
5. Calculator bridge tokens are issued only for a current advisor session and
   carry that session version. A token issued before a password change cannot
   be redeemed afterward.
6. `api/explain_results.php` rejects every request with HTTP 410 before
   reading the body or contacting OpenAI or Anthropic.
7. Calculator pages hide Explain controls and state that personalized AI
   explanations are unavailable. Browser-generated takeaways and local Roth
   and Social Security interpretation text remain.

## Production configuration needed before any later deployment

Apply `sql/migrations/20261219_001_auth_session_version_up.sql` on an isolated
copy first, then on production only after separate approval. The migration
uses `information_schema` checks and prepared `ALTER TABLE` statements so it
runs on MySQL 8 and MariaDB. `ADD COLUMN IF NOT EXISTS` is not used, because
that syntax is rejected by MySQL 8.

Production engine evidence available in this revision, without reading
financial records:

- `scripts/calcforadvisors-db-option-file.php` requires the configured
  production database name `ronbelisle_premium`.
- The CalcForAdvisors Phase 2 runbook requires table collation
  `utf8mb4_0900_ai_ci`.
- This development environment has no production config file and no SSH
  access, so `SELECT VERSION()` was not run against production.
- The previous `ADD COLUMN IF NOT EXISTS` form failed on MySQL
  `8.0.46`. The rewritten up and down migrations applied and reapplied on
  MySQL `8.0.46` and MariaDB `10.11.14`.

Configure in `/etc/ronbelisle/config.php`:

- database credentials already required by the applications
- `auth.password_reset_secret`
- `auth.consumer_base_url` = `https://ronbelisle.com`
- `stripe.calcforadvisors_auth_secret` and
  `stripe.calcforadvisors_base_url` = `https://calcforadvisors.ronbelisle.com`
- `email.transport = smtp` plus from-address and SMTP settings.
  `email.smtp_secure` must be `tls` or `ssl`. Unencrypted or unsupported
  transports are rejected. The SMTP client verifies the server certificate
  and hostname and does not fall back to plaintext if STARTTLS or TLS fails.

Do not set `auth.allow_dev_origins` in production.
Do not deploy the application release before the session-version migration.
Existing sessions without a bound version fail closed after the release.

## Remaining privacy exposures

M1 does not stop administrators or the server from reading stored financial
scenarios, Journey plans, exports, support messages, or backups. Session
cookies, billing metadata, and calculator requests still reach the server.
Personalized AI is off, but other server-side financial processing remains.
Hybrid local/encrypted storage is still a later milestone.

## Automated regression tests

These commands were run on this development branch against an isolated local
database and fictitious `@example.invalid` accounts:

- PHP lint: no syntax errors
- `dev/test-*.php`: all runnable tests passed
- `php dev/test-m1-guards.php`: 19 checks proving the destructive M1 tests
  refuse non-CLI execution, missing opt-in, production database names, and
  reuse of an existing database, and that those refusals happen before any
  database is created or dropped
- `php dev/test-m1-smtp.php`: 10 checks covering rejection of unencrypted or
  unsupported mail settings, certificate and hostname verification, and
  failure without plaintext fallback
- `RB_M1_ALLOW_DESTRUCTIVE_TESTS=1 php dev/test-m1-privacy.php`: 55 checks
  covering reset expiration, token reuse, helper-level session invalidation,
  configured reset origins, Host/forwarded-host rejection, missing-origin
  fail-closed behavior, admin password-page source checks, direct AI
  rejection, disposable-database credentials, and migration reapply
- `RB_M1_ALLOW_DESTRUCTIVE_TESTS=1 php dev/test-m1-http.php`: 27 checks
  covering public reset forms with spoofed Host and forwarded-host headers,
  stale advisor bridge-token requests, bridge-token redemption after a
  password change, normal bridge use, calculator API rejection after session
  invalidation, and leaving the shared rate-limit directory untouched
- `dev/test-recent-signup-deletion.php`: skipped because
  `RB_SIGNUP_TEST_SOCKET` was not set
- `node roth-conv/engine.test.js`: passed
- `node dev/test-managed-vs-vanguard-projection.js`: passed
- `node dev/test-phase7-client.js`: passed

The M1 tests never print reset tokens.

The destructive M1 tests require CLI execution and
`RB_M1_ALLOW_DESTRUCTIVE_TESTS=1`. They create a uniquely named disposable
database and a restricted local user, then remove only those resources. They
refuse `ronbelisle_premium` and `retirement_calculators`. Rate-limit files go
in an isolated directory, not `/tmp/rb-auth-attempts`.

```bash
php dev/test-m1-guards.php
php dev/test-m1-smtp.php
RB_M1_ALLOW_DESTRUCTIVE_TESTS=1 php dev/test-m1-privacy.php
RB_M1_ALLOW_DESTRUCTIVE_TESTS=1 php dev/test-m1-http.php
```

## Manual checks

No production or browser walkthrough was performed for this revision.
Independent review should still confirm the public reset forms, advisor
bridge, and calculator APIs on an isolated copy after the origin and SMTP
settings are present. Production deployment remains pending separate
approval.
