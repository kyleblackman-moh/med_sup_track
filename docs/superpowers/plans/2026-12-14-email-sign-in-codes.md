# Email Sign-In Codes Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** After the password, everyone except the ICT Super Admin signs in with a 6-digit code emailed to them; the Super Admin keeps the authenticator app.

**Architecture:** A new permission `mfa.authenticator` (ICT Super Admin only) decides the method. `AuthenticateOrChallenge` sends authenticator users to Fortify's existing challenge and email users to a code issued by a new `App\Accounts\LoginCodes` service (hashed codes in `login_codes`). Fortify's GET `/login/verify` renders the email-code page for email users; that page posts to our own `EmailCodeController`.

**Tech Stack:** Laravel 12, Fortify, spatie/permission, Inertia + React TS, daisyUI 5 (Blueprint), Pest (DatabaseTransactions), SQL Server.

**Spec:** docs/superpowers/specs/2026-12-14-email-sign-in-codes-design.md

## Global Constraints

- Pest with DatabaseTransactions only; never RefreshDatabase, migrate:fresh, migrate:reset, db:wipe.
- SQL Server: no restrictOnDelete(), no cascades, no hard deletes. `login_codes` rows are inserted and updated, never deleted.
- Server code checks permissions, never role names. React never checks roles.
- The code never goes into an audit row, a URL, a page prop or an app log line. Audit metadata: ids and counts only.
- Code: 6 digits from `random_int`, stored as sha256, valid `mfa.email_code_minutes` (default 10), single use, 5 wrong attempts ends it.
- Resend: once per 60 seconds and at most 5 per 15 minutes per account.
- The code email is sent synchronously (not queued). Subject "Your Sign-In Code"; body: the code, the expiry time in America/Port_of_Spain, "If this wasn't you, change your password and tell ICT." No links.
- Store UTC; display America/Port_of_Spain.
- UI through the daisyui-blueprint MCP; theme tokens only; Capitalise Each Word in headings, labels and buttons.
- Never edit .env; never install a package.
- Stage commits by explicit path; leave design.md and package-lock.json unstaged.
- Before finishing: `php artisan test --filter=...` (needs SQL Server), `npx tsc --noEmit`, `npx eslint resources/js`, `npx prettier --check resources/`, Pint on changed PHP files only.

## Review Focus

1. A session whose `login.id` expired or was cleared posts a code: back to sign-in with "Your sign-in timed out. Sign in again." (Task 3 test `restarts sign-in when the pending login is gone`).
2. A code typed with spaces or a dash ("123 456", "123-456") is accepted (Task 2 test `accepts a code with spaces or a dash`).
3. An account disabled or locked between the password and the code is refused at the code step (Task 3 test `refuses the code step for an account disabled after the password`).
4. Mail server down: the user sees "We couldn't send your code. Try Send A New Code, or contact ICT." and no code is usable until one is sent (Task 3 test `tells the user when the code email could not be sent`).
5. Two tabs: the code from the first tab stops working once the second is issued (Task 2 test `cancels older codes when a new one is issued`).

---

### Task 1: Who uses which factor

**Files:**
- Modify: `app/Enums/Permission.php` (new case, label, group "Access And Pages" or the group holding the other `users.*` admin permissions)
- Modify: `app/Enums/Role.php` (SystemAdmin gets `P::MfaAuthenticator`)
- Create: `database/migrations/2026_12_14_000001_grant_mfa_authenticator.php` (same shape as `2026_12_13_000001_...`, GRANTS = `['mfa.authenticator']`)
- Modify: `app/Support/MfaEnforcement.php`
- Modify: `app/Http/Middleware/EnsureMfaEnrolled.php` (comment only; logic follows `required()`)
- Test: `tests/Feature/MfaTest.php`

**Interfaces:**
- Produces: `Permission::MfaAuthenticator` = `'mfa.authenticator'`, label "Sign In With An Authenticator App".
- Produces: `MfaEnforcement::usesAuthenticator(User $user): bool` (holds `mfa.authenticator`).
- Produces: `MfaEnforcement::required(User $user): bool` = `enforced() && usesAuthenticator($user)` (must set up the app).
- Produces: `MfaEnforcement::challengeMethod(User $user): ?string` returning `'authenticator'` (uses the app and `enrolled()`), `'email'` (enforced and not using the app), or `null` (enforcement off and no confirmed app). Replaces `challenges()`; delete `challenges()` and update its callers.

- [ ] **Step 1: Write the failing tests** in `MfaTest.php`:
  - `it('gives the authenticator app to the ICT Super Admin only')`: `caseUser(Role::SystemAdmin)` → `usesAuthenticator` true, `challengeMethod` `'authenticator'`; `caseUser(Role::Cmo)` and `vendorUser(vendorOrg())` → false and `'email'`.
  - `it('sends a new ICT Super Admin without an app to setup')`: `withoutMfa(caseUser(Role::SystemAdmin))` hitting `route('dashboard')` redirects to `route('security.mfa.setup')`; `withoutMfa(caseUser(Role::Cmo))` does not.
  - `it('asks nobody for a code when enforcement is off locally')`: `config(['mfa.enforce' => false])`, CMO → `challengeMethod` null.
- [ ] **Step 2: Run** `php artisan test --filter=MfaTest`. Expected: FAIL (`usesAuthenticator` undefined).
- [ ] **Step 3: Implement** the enum case, role grant, migration, and the three `MfaEnforcement` methods. Remove the vendor special case: the method comes from the permission only.
- [ ] **Step 4: Update** existing MfaTest cases that assumed staff get the authenticator (setup redirect for CMO/Technocrat datasets → use SystemAdmin; "never sends a vendor to setup" stays true; "signs a vendor in without a code" is replaced in Task 3).
- [ ] **Step 5: Run** `php artisan test --filter=MfaTest`. Expected: PASS except tests Task 3 replaces (mark them `->todo()` with a note if needed, removed in Task 3).
- [ ] **Step 6: Commit** `feat: mfa.authenticator decides who uses the app`.

### Task 2: Login codes

**Files:**
- Create: `database/migrations/2026_12_14_000002_create_login_codes_table.php` (`id` bigint, `user_id` FK to users, no cascade, `code_hash` char(64), `expires_at` datetime2, `attempts` tinyint default 0, `used_at` nullable datetime2, `created_at` datetime2; index `(user_id, created_at)`)
- Create: `app/Models/LoginCode.php` (`UPDATED_AT = null`, casts)
- Create: `app/Accounts/LoginCodes.php`
- Create: `app/Accounts/LoginCodeResult.php` (backed enum)
- Create: `app/Notifications/LoginCode.php` (mail only, not `ShouldQueue`)
- Modify: `app/Enums/AuditAction.php` (`MfaCodeSent = 'mfa.code_sent'`, `MfaCodeVerified = 'mfa.code_verified'`, `MfaCodeFailed = 'mfa.code_failed'`, `MfaCodeLocked = 'mfa.code_expired_attempts'`)
- Note: the spec named `mfa.challenge_failed` with `method: email`; this plan uses its own `mfa.code_failed` so IT Health can count it by action (the security counts group by action, not by metadata). `mfa.challenge_failed` stays for the authenticator.
- Modify: `app/Support/AuditCatalogue.php` (the four actions in the sign-in category; `MfaCodeFailed` and `MfaCodeLocked` in `deniedActions()`)
- Modify: `config/mfa.php` (`'email_code_minutes' => (int) env('MFA_EMAIL_CODE_MINUTES', 10)`)
- Test: `tests/Feature/LoginCodesTest.php`

**Interfaces:**
- Consumes: nothing from Task 1.
- Produces: `LoginCodes::issue(User $user): bool` — cancels the user's unused codes (sets `used_at`), creates one, notifies synchronously, audits `mfa.code_sent` (metadata `['minutes' => n]`); on a mail exception logs `exception` class only, audits `mail.send_failed` (`notification: login_code`), marks the new code used, returns false.
- Produces: `LoginCodes::verify(User $user, string $input): LoginCodeResult` — strips spaces and dashes; checks the newest unused unexpired code with `hash_equals`; cases `Valid` (sets `used_at`, audits `mfa.code_verified`), `Wrong` (increments `attempts`, audits `mfa.code_failed` with `attempts`), `Locked` (5th wrong attempt or already at 5: sets `used_at`, audits `mfa.code_expired_attempts`), `None` (no usable code, including expired).
- Produces: `LoginCodes::resendWait(User $user): int` — seconds until a resend is allowed (0 = allowed), from `RateLimiter` keys `login-code:{id}:minute` (1 per 60 s) and `login-code:{id}:window` (5 per 900 s); `LoginCodes::hit(User $user): void` records one send against both.
- Produces: `LoginCodes::maskedEmail(User $user): string` — first letter, `•••`, `@` and the domain (`k•••@health.gov.tt`).

- [ ] **Step 1: Write the failing tests** (`Notification::fake()` except where noted):
  - `issues a 6-digit code, stores only its hash and emails it`: after `issue`, one `login_codes` row, `code_hash` length 64, the notification's code matches `/^\d{6}$/` and `hash('sha256', $code) === $row->code_hash`.
  - `signs the code once only`: `verify` with the code → `Valid`, again → `None`.
  - `accepts a code with spaces or a dash`: `'123 456'`-style formatting of the real code → `Valid`.
  - `expires a code after the configured minutes`: `config(['mfa.email_code_minutes' => 10])`, `travel(11)->minutes()` → `None`.
  - `ends a code after 5 wrong attempts`: four `'000000'` (assume not the code; regenerate if equal) → `Wrong`; fifth → `Locked`; then the real code → `None`.
  - `cancels older codes when a new one is issued`: issue, capture code A, issue again → code A `None`, code B `Valid`.
  - `never writes the code to the audit log`: after issue + verify, no `audit_logs.metadata` row for the user contains the code.
  - `limits resends to one a minute and five in fifteen minutes`: `hit` → `resendWait` > 0; `travel(61)->seconds()` → 0; after 5 hits spread a minute apart, the sixth wait > 0.
  - `reports a mail failure and leaves no usable code` (no fake; `Notification::shouldReceive('send')->andThrow(new RuntimeException)` or a failing mailer via `config(['mail.default' => 'array'])` plus a listener that throws): `issue` returns false, `mail.send_failed` audited, `verify` with anything → `None`.
  - `masks the email`: `k-test@health.gov.tt` → `k•••@health.gov.tt`.
- [ ] **Step 2: Run** `php artisan test --filter=LoginCodesTest`. Expected: FAIL (class not found).
- [ ] **Step 3: Implement** the migration, model, enum, service, notification (subject and lines exactly as in Global Constraints; expiry formatted `g:i a` Port of Spain), audit actions, catalogue entries and config.
- [ ] **Step 4: Run** `php artisan test --filter=LoginCodesTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: login codes issued, emailed and verified`.

### Task 3: Sign-in flow

**Files:**
- Modify: `app/Actions/Fortify/AuthenticateOrChallenge.php`
- Modify: `app/Providers/FortifyServiceProvider.php` (`twoFactorChallengeView` picks the page; new limiter `login-code`)
- Create: `app/Http/Controllers/Auth/EmailCodeController.php`
- Modify: `routes/web.php` (two routes under `guest` middleware)
- Modify: `app/Http/Middleware/EnsureMfaEnrolled.php` (`ALLOWED` gains `login.email-code.*` if needed)
- Test: `tests/Feature/EmailSignInTest.php`; update `tests/Feature/MfaTest.php`, `tests/Feature/AuthenticationTest.php`, `tests/Feature/LoginLandingTest.php` where they log staff in with a password

**Interfaces:**
- Consumes: `MfaEnforcement::challengeMethod`, `LoginCodes::issue/verify/resendWait/hit/maskedEmail`, `LoginCodeResult`.
- Produces: session keys `login.id`, `login.remember` (false, as today) and `login.method` (`'authenticator'|'email'`); `login.code_sent` (bool, whether the last send worked).
- Produces: routes `POST /login/verify/email` → `EmailCodeController@store`, name `login.email-code.store`, middleware `throttle:two-factor`; `POST /login/verify/email/resend` → `@resend`, name `login.email-code.resend`.
- Produces: Inertia page `auth/email-code` with props `email` (masked), `minutes` (int), `resend_wait` (int seconds), `sent` (bool), `status` (flash string or null).

- [ ] **Step 1: Write the failing tests** in `EmailSignInTest.php` (`Notification::fake()`; capture the code from the faked `LoginCode` notification):
  - `sends a staff user an emailed code after the password and signs them in with it`: POST `route('login.store')` with CMO email and password → redirect `route('two-factor.login')`, `LoginCode` sent, not authenticated; GET `/login/verify` renders `auth/email-code` with `email` masked and `minutes` 10; POST `route('login.email-code.store')` with the code → authenticated as the user, redirect to the landing page, session id changed.
  - `sends vendor users the emailed code too`: same with `vendorUser(vendorOrg())`.
  - `keeps the authenticator challenge for the ICT Super Admin`: SystemAdmin login → `/login/verify` renders `auth/two-factor-challenge`; no `LoginCode` sent.
  - `rejects a wrong code with a message and audits it`: wrong code → back with error `code` "That code is not right. Check the email and try again."; `mfa.code_failed` audited.
  - `asks for a new code after 5 wrong attempts`: fifth wrong → error "Too many wrong codes. Send a new code to try again."
  - `throttles the code step at 5 a minute`: sixth POST in a minute → 429.
  - `resends a code once a minute`: POST resend → new `LoginCode` sent, status "A new code has been sent."; immediate second resend → error "Wait 60 seconds before sending another code." (seconds from `resendWait`).
  - `restarts sign-in when the pending login is gone`: POST store without `login.id` → redirect `route('login')` with status "Your sign-in timed out. Sign in again."
  - `refuses the code step for an account disabled after the password`: log in, set `status` disabled, POST the valid code → redirect `route('login')`, not authenticated.
  - `tells the user when the code email could not be sent`: make the mail throw; login → `/login/verify` has `sent` false; the page shows the failure copy (prop check only).
  - `never puts the code in a page prop`: the `auth/email-code` props contain no 6-digit string equal to the code.
- [ ] **Step 2: Run** `php artisan test --filter=EmailSignInTest`. Expected: FAIL.
- [ ] **Step 3: Implement** `AuthenticateOrChallenge`: `match (challengeMethod($user))` — `'authenticator'` as today; `'email'` → put session keys, `LoginCodes::hit` then `issue`, store `login.code_sent`, redirect `two-factor.login`; `null` → log in.
- [ ] **Step 4: Implement** `twoFactorChallengeView`: when `session('login.method') === 'email'` and the user exists render `auth/email-code` with the props above, else `auth/two-factor-challenge`.
- [ ] **Step 5: Implement** `EmailCodeController::store(Request $request): RedirectResponse|Response` — validate `code` required string max 12; load user from `login.id` (missing → restart message); refuse unless `status === active` and not locked (`locked_until` past or null) → forget `login.*`, redirect login; `verify` → on `Valid`: `Auth::login($user, false)`, `$request->session()->regenerate()`, forget `login.*`, return `app(LoginResponse::class)->toResponse($request)`; other results → `back()->withErrors(['code' => <copy above>])` (`None`: "That code has expired. Send a new code."). `resend(Request $request)` — same user checks; `resendWait > 0` → error with the seconds; else `hit`, `issue`, flash status or the mail-failure copy.
- [ ] **Step 6: Update** existing tests that sign staff in with a password and expect the TOTP challenge or a direct login: SystemAdmin keeps TOTP; other staff now get the email step (use the captured code). Replace "signs a vendor in without a code" with the vendor test above.
- [ ] **Step 7: Run** `php artisan test --filter="EmailSignInTest|MfaTest|AuthenticationTest|LoginLandingTest"`. Expected: PASS.
- [ ] **Step 8: Commit** `feat: emailed sign-in code step for everyone but the Super Admin`.

### Task 4: Email code page

**Files:**
- Create: `resources/js/pages/auth/email-code.tsx`
- Reference: `resources/js/pages/auth/two-factor-challenge.tsx` (same auth layout)

**Interfaces:**
- Consumes: props from Task 3; POSTs to `route('login.email-code.store')` with `code`, and `route('login.email-code.resend')`.

- [ ] **Step 1: Blueprint**: setup_expert (new workflowId `email-code-20261214`), rules_enforcer, component_syntax_expert (input, button, alert, fieldset, link, loading).
- [ ] **Step 2: Build** the page in the existing auth layout: heading "Check Your Email"; line "We sent a 6-digit code to {email}. It expires in {minutes} minutes."; a single `input input-lg` with `inputMode="numeric"`, `autoComplete="one-time-code"`, `maxLength` 12, label "Sign-In Code", autofocus; error under it; primary "Verify And Sign In"; a ghost "Send A New Code" button disabled with a live countdown while `resend_wait > 0`; "Back To Sign-In" link (logs nothing, goes to `route('login')`). When `sent` is false, an error alert with "We couldn't send your code. Try Send A New Code, or contact ICT." When `status`, a success alert.
- [ ] **Step 3: Run** `npx tsc --noEmit && npx eslint resources/js && npx prettier --check resources/`. Expected: clean.
- [ ] **Step 4: Blueprint quality_inspector** `fix_changes` until `finalizationAllowed`.
- [ ] **Step 5: Commit** `feat: email code sign-in page`.

### Task 5: Admin screens follow the new methods

**Files:**
- Modify: `app/Http/Resources/Admin/UserView.php` (`mfa_label`/`mfa_tone`)
- Modify: `app/Http/Controllers/Admin/UserController.php` (mfa filter, `summary.mfa_missing`)
- Modify: `app/Accounts/MfaReset.php` (`allows` false unless the target `usesAuthenticator`)
- Modify: `app/Support/SystemHealth.php` (`mfa_not_enrolled` counts authenticator holders only; `MfaCodeFailed` added to `SECURITY`)
- Modify: `app/Http/Controllers/Admin/SystemHealthController.php` (security card `email_code_failures`, "Email code failures")
- Modify: `resources/js/components/admin/users/*` only if a label string is hard-coded there
- Test: `tests/Feature/AdminUsersListTest.php`, `tests/Feature/AdminUserDetailsTest.php`, `tests/Feature/SystemHealthTest.php`, `tests/Feature/MfaTest.php`

**Interfaces:**
- Consumes: `MfaEnforcement::usesAuthenticator`, `AuditAction::MfaCodeFailed`.
- Produces: `mfa_label` values `'Email Code'` (tone `neutral`), `'Authenticator'` (`success`), `'Not Set Up'` (`warning`); `mfa=no` and `mfa_missing` = active or invited authenticator holders without a confirmed app (`User::permission('mfa.authenticator')`).

- [ ] **Step 1: Write the failing tests**: CMO row `mfa_label` "Email Code"; SystemAdmin without app "Not Set Up"; `mfa=no` lists the SystemAdmin, not a CMO without `two_factor_confirmed_at`; `mfa_reset` ability false for a CMO, true for another SystemAdmin with an app; health `users.mfa_not_enrolled` delta counts a SystemAdmin without an app and not a CMO; `security` has 5 cards including key `email_code_failures`, counting `mfa.code_failed` in the last 24 h.
- [ ] **Step 2: Run** the filtered tests. Expected: FAIL.
- [ ] **Step 3: Implement.** Update the health page test `has('security', 4)` to 5.
- [ ] **Step 4: Run** `php artisan test --filter="AdminUsersListTest|AdminUserDetailsTest|SystemHealthTest|MfaTest"`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: admin screens show email codes and authenticator holders`.

### Task 6: Copy, docs and checks

**Files:**
- Modify: `app/Notifications/AccountActivation.php` (last sentence of the first line: "Each time you sign in, we will email you a code." in place of the MFA setup sentence; the Super Admin path is CLI or admin-created and reads the setup screen)
- Modify: `resources/js/pages/admin/users/create.tsx` (What Happens Next step 2: "Code Emailed At Each Sign-In" / "A 6-digit code is sent to their email every time they sign in." when the chosen role is not authenticator-based — send `authenticator: bool` per role from `UserController::create`; header badge "Sign-In Code By Email")
- Modify: `docs/spec.md` (§16 MFA row, MFA-1 note, a dated decision block; mark the 2026-12-09 vendor rule replaced)
- Modify: `.env.example` (`MFA_EMAIL_CODE_MINUTES=10`; comment lines for Microsoft 365 SMTP: `MAIL_MAILER=smtp`, `MAIL_HOST=smtp.office365.com`, `MAIL_PORT=587`, `MAIL_ENCRYPTION=tls`)
- Test: `tests/Feature/AdminUserCreateTest.php` (`options.roles.*.authenticator` present; `system_admin` true, `cmo` false)

- [ ] **Step 1: Write the failing create-page test**, run, implement, run (PASS).
- [ ] **Step 2: Update** the activation email and docs.
- [ ] **Step 3: Run** Pint on changed PHP files, `php artisan test` (whole suite, SQL Server), `php artisan test --testsuite=Unit` (baseline: 1 known ExampleTest failure), `npx tsc --noEmit`, `npx eslint resources/js`, `npx prettier --check resources/`, `npm run build`, `git diff --check`. Expected: all clean except the known Unit failure.
- [ ] **Step 4: Commit** `docs: email sign-in codes`.
