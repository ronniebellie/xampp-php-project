# Email-dependent account flows

M1 restores subscriber-controlled password reset. Administrators cannot choose
or replace consumer or CalcForAdvisors passwords.

Reset links:

- go only to the registered account email
- use an explicitly configured origin, never the request Host or
  forwarded-host header
- expire after one hour
- are single-use because they are bound to the current password hash
- are never shown on administrator pages or written to application logs

Issuance fails closed when transactional email, the reset signing secret, or
the required reset origin is not configured. There is no administrator
fallback.

Required production configuration lives in `/etc/ronbelisle/config.php` or
environment variables:

```php
'auth' => [
    'password_reset_secret' => 'replace-with-a-long-random-secret',
    'consumer_base_url' => 'https://ronbelisle.com',
],
'stripe' => [
    'calcforadvisors_base_url' => 'https://calcforadvisors.ronbelisle.com',
],
'email' => [
    'transport' => 'smtp',
    'from' => 'noreply@your-domain',
    'from_name' => 'Ron Belisle',
    'smtp_host' => 'smtp.example.invalid',
    'smtp_port' => 587,
    'smtp_user' => '',
    'smtp_pass' => '',
    'smtp_secure' => 'tls',
],
```

Production password-reset delivery requires encrypted SMTP. `smtp_secure`
must be `tls` (STARTTLS) or `ssl` (implicit TLS). Empty, `none`, and other
values are rejected, as are transports other than `smtp`. The client verifies
the server certificate and hostname. If STARTTLS or TLS negotiation fails,
delivery fails and does not continue in plaintext. The project mailer is the
existing `includes/mailer.php` boundary; no additional mail library is
installed.

Development origins are accepted only when they are configured explicitly and
`auth.allow_dev_origins` or `RB_ALLOW_DEV_AUTH_ORIGIN=1` is set. Do not enable
that flag in production.

The `log` transport is for isolated tests only and also requires
`RB_MAIL_ALLOW_LOG=1`. Do not enable it in production.

CalcForAdvisors welcome and administrator notification email from the Stripe
webhook remain disabled. The free-trial registration flow can still create a
password directly in the browser.
