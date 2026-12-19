# Act As Page, Create Test Account, Delete User Permanently — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give the ICT Super Admin, before go-live, an Act As page, a Create Test Account pop-up on Users, and Delete Permanently for any user.

**Architecture:** The erase logic in `TestAccounts::erase()` becomes a general `AccountEraser` that deletes given users plus every case they touched (whole cases), with the append-only triggers off inside one transaction. Test accounts are marked by a new `users.is_test_account` flag instead of the email domain. A new `ActAsController` page lists every switchable account by role and hosts the Test Roles panel (moved from Roles & Permissions).

**Tech Stack:** Laravel 12, Inertia v2, React 19 TS, daisyUI 5 (Blueprint MCP), SQL Server, Pest (DatabaseTransactions).

**Spec:** docs/superpowers/specs/2026-12-14-act-as-page-and-user-deletion-design.md

## Global Constraints

- Create Test Account, Delete Permanently and the Test Roles controls: never in production. Gate = `TestAccounts::allowed($actor)` (not production AND `users.grant_admin`). Endpoints `abort_unless(..., 404)`.
- The Act As page itself is not a test tool: it shows for anyone with `users.switch` (production too); only its Test Roles panel is gated.
- Test-account passwords: `required|string|min:8|confirmed` only (Kyle, 2026-12-14: "relax for test").
- Never delete yourself; never the last active account holding `users.grant_admin`.
- Whole cases go, never part of a case.
- The deletion leaves one audit row: `AuditAction::UserErased` (`user.erased`), metadata counts only (`cases`, `rows`), never the email or name.
- Every change route sits behind `admin.confirm` and `throttle:20,1`.
- UI through the Blueprint MCP; theme tokens only; headings/buttons `capitalize`; buttons in a footer row, secondary first.
- Tests: Pest + DatabaseTransactions; feature tests cannot run on this machine (no SQL Server) — `php -l`, Pint and Unit stand in; Kyle runs `php artisan test --filter=...`.

## Review Focus

1. Deleting a user who touched a case another real user also worked on → the whole case goes; the other user stays, with no dangling rows (test: `erases a shared case but keeps the other user`).
2. Deleting a user who created letter templates or invited/disabled other users → templates refuse with a clear message; `invited_by` / `disabled_by` on other users are nulled (test: `nulls who invited other users`, `refuses when the user made a letter template`).
3. Many cases (more than 2,000) → no 2,100-parameter failure: case ids are selected by subquery or chunked (test: none possible here; reviewer checks every `whereIn` over case ids).
4. Typed confirmation email differs only in case or spaces → accepted (trim, case-insensitive); anything else refused, nothing deleted (test: `requires the user's email to confirm`).
5. Create Test Account with an email already in use, or a Vendor role with no organisation → validation errors, no account (test: `rejects a taken email`, `needs an organisation for a vendor`).

---

### Task 1: AccountEraser and the test-account flag

**Files:**
- Create: `app/Accounts/AccountEraser.php`
- Create: `database/migrations/2026_12_14_000004_add_is_test_account_to_users.php`
- Modify: `app/Accounts/TestAccounts.php` (erase delegates; `isTest`, `create`, `panel` use the flag)
- Modify: `app/Models/User.php` (cast `is_test_account` bool)
- Modify: `app/Enums/AuditAction.php` (add `UserErased = 'user.erased'`)
- Modify: `CLAUDE.md` (the exception line now names `AccountEraser`, any user, non-production only)
- Test: `tests/Feature/AccountEraserTest.php`; update `tests/Feature/TestAccountsTest.php`

**Interfaces:**
- Produces:
  - `AccountEraser::casesTouchedBy(array $userIds): Builder` — query of `cases.id` where any `CASE_USER_COLUMNS` or any case child table's user column (the existing `CASE_TABLES` map plus `query_messages`) is in `$userIds`.
  - `AccountEraser::preview(array $userIds): array{cases:int, audit:int}`
  - `AccountEraser::erase(User $actor, array $userIds, ?string $deleteOrganisationId = null): array{users:int, cases:int, rows:int}`
  - `AccountEraser::refusal(User $actor, array $userIds): ?string` — the reason it would refuse, or null.
  - `TestAccounts::erase(User $actor)` keeps its signature and return shape; it now passes every `is_test_account` user and the Test Vendor org.
  - `users.is_test_account` (bool, default false, not null).

- [ ] **Step 1: Write the failing tests** in `AccountEraserTest.php`:
  - `erases a user and every case they touched`: CMO assigned to case A (`assign`), case B untouched → after erase, user and A gone (cases, case_assignments, case_transitions, audit_logs with case_id A), B remains.
  - `erases a shared case but keeps the other user`: CMO and Technocrat both assigned to A; erase CMO → A gone, Technocrat row exists, no `case_assignments` row left for A.
  - `nulls who invited other users`: real user with `invited_by` = erased user → still exists, `invited_by` null.
  - `refuses when the user made a letter template`: `refusal()` returns a string naming letter templates; `erase` throws `ValidationException` key `user`; user still exists.
  - `refuses yourself and the last Super Admin`: `refusal($admin, [$admin->id])` not null; with one other active grant_admin holder, erasing them returns not null only when they are the last active one.
  - `leaves one audit row`: after erase, exactly one `audit_logs` row with action `user.erased`, metadata keys `cases`,`rows` only.
  - In `TestAccountsTest.php`: replace the "refuses when a test Technocrat is assigned to a real case" test with `deletes a real case a test account worked on` (case gone, real submitting vendor user remains). Keep the coverage test, now against `AccountEraser::COVERED`.

- [ ] **Step 2: Run** `php -l` on both test files. Expected: no syntax errors. (Red/green runs on Kyle's machine.)

- [ ] **Step 3: Implement.**
  - Move `PROTECTED`, `CASE_TABLES`, `QUERY_MESSAGE_USER_COLUMNS`, `CASE_USER_COLUMNS`, `USER_TABLES`, `COVERED`, `withoutAppendOnlyTriggers`, `deleteFiles` into `AccountEraser`.
  - Case ids by subquery (`whereIn('case_id', $casesQuery)`), never a bound list (Review Focus 3).
  - Order inside the transaction: compute refusal → collect storage keys → null blocking links → delete case child rows and cases → audit rows (actor in users, case in erased cases, subject user in users) → null `users.invited_by` / `users.disabled_by` pointing at erased users → `USER_TABLES`, notifications, spatie pivots, sessions, passkeys (cascade) → users → org if given → `Audit::record(UserErased, ...)` with `$actor` → files after commit.
  - `refusal`: production; actor among `$userIds`; would leave no active `users.grant_admin` holder; any `letter_templates.created_by` in users ("This user made letter templates. Reassign or remove them first.").
  - Migration: add column, then `update(['is_test_account' => true])` where email ends `@moh-test-accounts.test`. `down()` drops it.
  - `TestAccounts::create` sets `is_test_account = true`.

- [ ] **Step 4: Verify** `php -l` all changed PHP, `vendor/bin/pint` on them, `php artisan test --testsuite=Unit`. Expected: Pint passed; Unit 149 passed / 1 known failure.

- [ ] **Step 5: Commit** (only when Kyle asks) the files above by explicit path.

### Task 2: Delete Permanently

**Files:**
- Modify: `app/Http/Controllers/Admin/UserController.php` (`show` props, new `destroy`)
- Modify: `routes/web.php` (inside the users `admin.confirm` group: `Route::delete('{user}', 'destroy')->name('destroy')`)
- Modify: `resources/js/components/admin/users/user-actions.tsx` (Delete Permanently section + dialog)
- Modify: `resources/js/components/admin/users/manage-drawer.tsx` (a "Delete Permanently" link to `admin.users.show` with `?delete=1`)
- Test: `tests/Feature/AdminUserEraseTest.php`

**Interfaces:**
- Consumes: `AccountEraser::preview`, `refusal`, `erase` (Task 1).
- Produces: route `admin.users.destroy` (DELETE, body `confirm_email`); show prop `erase: {cases:int, audit:int, refusal:string|null} | null` (null when `TestAccounts::allowed` is false).

- [ ] **Step 1: Write the failing tests:**
  - `deletes a user after the email is confirmed`: DELETE with `confirm_email` = `'  ' . strtoupper($user->email)` → redirect to `admin.users.index`, flash `"User deleted, with {n} cases."`, user gone.
  - `requires the user's email to confirm`: wrong email → session error `confirm_email`, user exists.
  - `is not found in production and for a CMO`: both 404.
  - `shows what will be deleted`: show page prop `erase.cases` equals touched cases count; null in production.
  - `refuses while acting as someone`: not reachable (admin.console 404s while switched) — assert 404 with a real switch via `UserSwitch::start`.

- [ ] **Step 2: Run** `php -l`. Expected: clean.

- [ ] **Step 3: Implement** `destroy(Request $request, User $user, AccountEraser $eraser): RedirectResponse` — `abort_unless(TestAccounts::allowed($actor), 404)`; validate `confirm_email` required string; compare `mb_strtolower(trim(...))`; `erase($actor, [$user->id])`.
  - UI: a section "Delete Permanently" at the end of user-actions (`btn-soft btn-error`), shown only when `erase` is not null. Dialog: "This deletes {name}, {cases} cases they worked on, with all their history, documents and messages, and {audit} audit log entries. It cannot be undone." When `erase.refusal` is set, show it in an `alert-warning` and no delete button. Email input labelled "Type {email} To Confirm"; the button stays disabled until it matches (trim, case-insensitive). Opens automatically when the URL has `delete=1`.
  - Blueprint: rules_enforcer, component_syntax_expert (modal, input, alert, button), quality_inspector `fix_changes`.

- [ ] **Step 4: Verify** tsc, eslint, prettier --check, Pint, Unit, `npm run build`, `git diff --check`. Expected: all clean, build has only the 5 known CSS warnings.

- [ ] **Step 5: Commit** (when Kyle asks).

### Task 3: Create Test Account on Users

**Files:**
- Modify: `app/Http/Controllers/Admin/TestAccountController.php` (new `storeOne`)
- Modify: `routes/web.php` (`Route::post('users/test-account', ...)->name('users.test-account.store')` in the admin group, `admin.confirm` + throttle)
- Modify: `app/Http/Controllers/Admin/UserController.php` (`index` prop `test_account_form`)
- Create: `resources/js/components/admin/users/create-test-account-dialog.tsx`
- Modify: `resources/js/pages/admin/users/index.tsx` (header button)
- Test: `tests/Feature/CreateTestAccountTest.php`

**Interfaces:**
- Consumes: `is_test_account` (Task 1); `PasswordChecklist` component, fed one rule "At least 8 characters" (Kyle: relaxed for test accounts).
- Produces: `test_account_form: {roles: {value,label,vendor:bool}[], organisations: {id,name}[], password_rules: PasswordRule[]} | null`.

- [ ] **Step 1: Write the failing tests:**
  - `creates an active test account`: POST `{name:'', email:'tester1@example.test', password, password_confirmation, role:'technocrat'}` → user active, `is_test_account` true, role technocrat, name `"Test – Technocrat"`, `password_change_required` false, no `AccountActivation` notification, redirect to `admin.users.show`.
  - `rejects a taken email`, `needs an organisation for a vendor` (role `vendor_applicant` without `organisation_id` → error `organisation_id`), `accepts P@ssword! but rejects a password under 8 characters` (Kyle, 2026-12-14: test accounts use a relaxed rule, `min:8` only, not `Password::defaults()`), `cannot make a Super Admin` (role `system_admin` → error `role`).
  - `is not found in production`.

- [ ] **Step 2: Run** `php -l`. Expected: clean.

- [ ] **Step 3: Implement.** Roles offered: every `Role` except those holding `users.switch` or `users.grant_admin` (so Act As works). Staff go in the MOH organisation; vendors in the chosen VENDOR organisation (validated `exists` with type VENDOR). Audit `TestAccountsCreated` with `['created' => 1]`.
  - UI: "Create Test Account" button in the Users header (only when `test_account_form` is not null) → dialog with Name (optional, placeholder "Test – {Role}"), Email, Role (select), Organisation (select, only for a vendor role), Password + Confirm Password with `PasswordChecklist`. Footer: Cancel, Create Test Account. Help line: "Active at once. No email is sent. Deleted with Delete Test Accounts."
  - Blueprint steps as Task 2 (modal, select, input, fieldset).

- [ ] **Step 4: Verify** as Task 2 Step 4.

- [ ] **Step 5: Commit** (when Kyle asks).

### Task 4: Act As page

**Files:**
- Create: `app/Http/Controllers/Admin/ActAsController.php`
- Create: `resources/js/pages/admin/act-as/index.tsx`
- Modify: `routes/web.php` (`Route::get('act-as', [ActAsController::class, 'index'])->name('act-as.index')`; test-accounts store/destroy redirect to it)
- Modify: `app/Http/Controllers/Admin/TestAccountController.php` (redirects → `admin.act-as.index`)
- Modify: `app/Http/Controllers/Admin/RoleController.php`, `resources/js/pages/admin/roles/index.tsx` (remove `test_accounts` and the panel)
- Modify: `app/Http/Middleware/HandleInertiaRequests.php` (`nav.act_as` = actor can `users.switch`)
- Modify: `resources/js/components/app-sidebar.tsx` (Act As item after Roles & Permissions, icon `LogIn`)
- Test: `tests/Feature/ActAsPageTest.php`; move the two panel tests out of `AdminRolesPageTest.php`

**Interfaces:**
- Consumes: `TestRolesPanel` (existing), `TestAccounts::panel()`, `UserSwitch::allows`.
- Produces: page props `roles: {value,label, users:{id,name,email,is_test:bool}[]}[]`, `test_accounts: TestRole[] | null`.

- [ ] **Step 1: Write the failing tests:**
  - `lists switchable accounts by role`: a CMO and a disabled Technocrat → CMO listed under `cmo`; the disabled one and any `users.grant_admin` holder are absent.
  - `is forbidden without users.switch` (403 for an admin.access user without it; 404 for a CMO via admin.console).
  - `sends the Test Roles panel off the live server` / `... none on the live server` (moved).
  - Roles page no longer has `test_accounts`.

- [ ] **Step 2: Run** `php -l`. Expected: clean.

- [ ] **Step 3: Implement.** Accounts filtered with `UserSwitch::allows($actor, $user)` (one query, eager-load roles). Page: title "Act As", one line: "Work as any account below, with everything that account can see and change. Their own profile, password and MFA stay theirs." Test Roles panel first (when present), then a table per role (Name, Email, Test badge, Act As button). Empty role: "No active accounts."
  - Blueprint: setup → rules → creative director + page architect (new page) → component syntax (table, badge, button, card) → inspector.

- [ ] **Step 4: Verify** as Task 2 Step 4, plus `php artisan route:list --name=act-as`. Expected: one route.

- [ ] **Step 5: Commit** (when Kyle asks).
