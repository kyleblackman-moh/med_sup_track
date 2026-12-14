# Email Sign-In Codes (design)

Kyle, 2026-12-14. Short design (a small-to-medium change).

## Intent

Users should not need an authenticator app. After the password, the site
emails a one-time code and the user types it in. The ICT Super Admin keeps
the authenticator app (the strongest factor on the most powerful account).
Everyone else, staff and vendor users, signs in with an emailed code.

This replaces spec §16 "Mandatory TOTP" and reverses the 2026-12-09
decision that vendors sign in with a password alone.

## Goals

- Every non-Super-Admin sign-in: password, then a 6-digit code sent to the
  account's email.
- ICT Super Admin: password, then the authenticator code or a recovery code,
  exactly as today (setup screen, recovery codes, Admin > Reset MFA).
- Real email delivery once the Ministry's mail server is in `.env`.

## Non-goals

- No "remember this device": every sign-in asks for a code.
- No SMS.
- No change to activation, password reset or the other notification emails
  (they already exist; they only need a real mailer).

## Anti-goals

- The code never appears in the audit log, the page, the URL or the logs
  (except the local `log` mailer, which writes the whole email).
- No way to sign in past the code step while `mfa.enforce` is on.

## Approaches considered

1. **Own email-code step, keep Fortify TOTP for the Super Admin (chosen).**
   A small `login_codes` table and a code page at `/login/verify` for email
   users; the Super Admin keeps Fortify's existing challenge. Clean, codes are
   single-use and can be cancelled.
2. Make emailed codes from Fortify's TOTP machinery (email the current TOTP).
   Hacky; a code cannot be cancelled once used, and the window is fixed.
3. An email-OTP package. Needs a package install for little saved work.

## Design

**Who uses which factor.** A new permission `mfa.authenticator`, held by the
ICT Super Admin role only (data migration). Server code checks the
permission, never the role name. `MfaEnforcement`:

- `required($user)` (must set up an authenticator): enforced and holds
  `mfa.authenticator`.
- `challenges($user)`: authenticator holders with a confirmed authenticator
  get Fortify's challenge; everyone else gets the email code. With
  `mfa.enforce` off (local only), no code step.
- Someone given the Super Admin role sets up the authenticator at their next
  sign-in (`EnsureMfaEnrolled`). Someone who loses it goes back to email
  codes; their old authenticator data is left in place, unused.

**The email code.**

- Table `login_codes`: `id`, `user_id`, `code_hash` (sha256), `expires_at`,
  `attempts`, `used_at`, `created_at`. Insert and update only, never deleted.
- After the password: create a 6-digit code (`random_int`), store the hash,
  send `LoginCode` mail synchronously (not queued), and put `login.id` in the
  session as today. A new code makes earlier unused codes unusable.
- Valid for `mfa.email_code_minutes` (default 10). Single use. 5 wrong
  attempts on one code ends it; the user asks for a new one.
- "Send A New Code" is allowed once every 60 seconds and at most 5 times
  per 15 minutes per account.
- The existing challenge rate limit (5 a minute per login id and session)
  and session regeneration after success stay.
- If the mail cannot be sent, the page says so and offers Send A New Code;
  the audit log records `mail.send_failed` (already exists).
- The email: subject "Your Sign-In Code", the code, the expiry time
  (Port of Spain), and "If this wasn't you, change your password and tell
  ICT." No links.

**Pages.** `/login/verify` shows the email-code form (masked address, e.g.
k•••@health.gov.tt, code input, Send A New Code, Back To Sign-In) for email
users, and the existing authenticator form for the Super Admin. Built through
Blueprint like every screen.

**Audit.** `mfa.code_sent`, `mfa.code_verified`, `mfa.challenge_failed`
(existing, with `method: email`), `mfa.code_expired_attempts`. Metadata:
user id and attempt counts only.

**Admin screens.**

- Users list and detail: the MFA column shows "Email Code" for email users
  and "Authenticator" or "Not Set Up" for authenticator holders. The
  "MFA Not Enrolled" pill and filter count authenticator holders only.
- Reset MFA stays, for authenticator holders only.
- IT Health: the MFA Gap card counts authenticator holders without an
  authenticator; the security cards gain email code failures (24h).

**Email delivery.** Kyle sets the mail server in `.env` (e.g. Microsoft 365
SMTP: `MAIL_MAILER=smtp`, host, port 587, TLS, a sending mailbox). Until
then the `log` mailer writes every email, codes included, to
`storage/logs/laravel.log`. The code never edits `.env`.

**Docs.** spec §16 and the MFA-1 note are updated; the 2026-12-09
vendor rule is marked replaced.

## Tests

Feature tests (DatabaseTransactions): email user gets a code and signs in;
wrong code, expired code, reused code, 5 wrong attempts, resend cooldown,
older code cancelled by a new one, vendor gets the code step, Super Admin
still gets the authenticator challenge, new Super Admin is sent to setup,
the code is never in an audit row, mail failure message. Existing MFA tests
updated to match.

## Left to the builder

Exact copy on the code page, the mail template layout (use the existing
mail layout), and the code page's Blueprint composition.
