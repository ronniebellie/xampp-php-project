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
3. Password change and reset increment `auth_session_version`. Later
   authenticated requests fail closed when the session version is stale.
   An in-account consumer password change keeps the current session and ends
   the others. A reset ends existing sessions.
4. `api/explain_results.php` rejects every request with HTTP 410 before
   reading the body or contacting OpenAI or Anthropic.
5. Calculator pages hide Explain controls and state that personalized AI
   explanations are unavailable. Browser-generated takeaways and local Roth
   and Social Security interpretation text remain.

## Production configuration needed before any later deployment

Apply `sql/migrations/20261219_001_auth_session_version_up.sql` on an isolated
copy first, then on production only after separate approval.

Configure in `/etc/ronbelisle/config.php`:

- database credentials already required by the applications
- `auth.password_reset_secret`
- `stripe.calcforadvisors_auth_secret` and `stripe.calcforadvisors_base_url`
- `email.transport = smtp` plus from-address and SMTP settings

Do not deploy the application release before the session-version migration.
Existing sessions without a bound version fail closed after the release.

## Remaining privacy exposures

M1 does not stop administrators or the server from reading stored financial
scenarios, Journey plans, exports, support messages, or backups. Session
cookies, billing metadata, and calculator requests still reach the server.
Personalized AI is off, but other server-side financial processing remains.
Hybrid local/encrypted storage is still a later milestone.

## Test results

Local verification on this development branch:

- PHP lint: no syntax errors
- `dev/test-*.php`: all runnable tests passed
- `dev/test-m1-privacy.php`: 40 checks passed, covering reset expiration,
  token reuse, session invalidation, removal of admin password replacement,
  and rejection of direct AI requests without provider calls
- `dev/test-recent-signup-deletion.php`: skipped because
  `RB_SIGNUP_TEST_SOCKET` was not set
- `node roth-conv/engine.test.js`: passed
- `node dev/test-managed-vs-vanguard-projection.js`: passed
- `node dev/test-phase7-client.js`: passed

The M1 test uses fictitious `@example.invalid` accounts and synthetic
financial text. It never prints reset tokens.

```bash
php dev/test-m1-privacy.php
```
