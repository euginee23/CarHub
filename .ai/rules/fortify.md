---
paths:
  - 'app/Actions/Fortify/**'
---

# Fortify

## Email codes are behind AUTH_EMAIL_CODES and need real mail
config('carhub.auth.email_codes') (env AUTH_EMAIL_CODES, default false) turns on 6-digit email codes: email verification after registering, and a code at login on browsers without the trusted-device cookie (RequireEmailCode in Fortify::authenticateThrough, 30 days, invalidated by a password change). While off, User::hasVerifiedEmail() returns true so the 'verified' middleware blocks nobody. Administrators never get codes (User::usesEmailCodes()): their addresses, e.g. admin@carhub.site, are only names with no inbox, and the user decided on Dec 14, 2026 that CarHub only sends mail and receives none. Never turn it on while MAIL_MAILER=log: nobody could log in on a new device. Tests that need it set the config to true themselves.
