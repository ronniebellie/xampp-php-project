# Email-dependent account flows

M1 restores subscriber-controlled password reset. Administrators cannot choose
or replace consumer or CalcForAdvisors passwords.

Reset links:

- go only to the registered account email
- expire after one hour
- are single-use because they are bound to the current password hash
- are never shown on administrator pages or written to application logs

Issuance fails closed when transactional email or the reset signing secret is
not configured. There is no administrator fallback.

Required production configuration lives in `/etc/ronbelisle/config.php` or
environment variables:

```php
'auth' => [
    'password_reset_secret' => 'replace-with-a-long-random-secret',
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

The `log` transport is for isolated tests only and also requires
`RB_MAIL_ALLOW_LOG=1`. Do not enable it in production.

CalcForAdvisors welcome and administrator notification email from the Stripe
webhook remain disabled. The free-trial registration flow can still create a
password directly in the browser.
