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
copy first, then on production only after separate approval.

Configure in `/etc/ronbelisle/config.php`:

- database credentials already required by the applications
- `auth.password_reset_secret`
- `auth.consumer_base_url` = `https://ronbelisle.com`
- `stripe.calcforadvisors_auth_secret` and
  `stripe.calcforadvisors_base_url` = `https://calcforadvisors.com`
- `email.transport = smtp` plus from-address and SMTP settings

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
- `php dev/test-m1-privacy.php`: 48 checks covering reset expiration, token
  reuse, helper-level session invalidation, configured reset origins,
  Host/forwarded-host rejection, missing-origin fail-closed behavior, admin
  password-page source checks, and direct AI rejection
- `php dev/test-m1-http.php`: 29 checks covering public reset forms with
  spoofed Host and forwarded-host headers, stale advisor bridge-token
  requests, bridge-token redemption after a password change, normal bridge
  use, and calculator API rejection after session invalidation
- `dev/test-recent-signup-deletion.php`: skipped because
  `RB_SIGNUP_TEST_SOCKET` was not set
- `node roth-conv/engine.test.js`: passed
- `node dev/test-managed-vs-vanguard-projection.js`: passed
- `node dev/test-phase7-client.js`: passed

The M1 tests never print reset tokens.

```bash
php dev/test-m1-privacy.php
php dev/test-m1-http.php
```

## Manual checks

No production or browser walkthrough was performed for this revision.
Independent review should still confirm the public reset forms, advisor
bridge, and calculator APIs on an isolated copy after the origin and SMTP
settings are present. Production deployment remains pending separate
approval.
