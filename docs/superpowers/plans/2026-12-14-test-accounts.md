# Test Accounts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** On non-live servers the ICT Super Admin can create a test account per role, act as each with one button, and delete the test accounts with everything they made.

**Architecture:** One class `App\Accounts\TestAccounts` owns the rule (allowed), creation and erasure. A small controller exposes POST/DELETE under `admin/roles/test-accounts`. The Roles & Permissions page gets a Test Roles panel whose Act As buttons post to the existing `admin.users.switch` route.

**Tech Stack:** Laravel 12, Inertia v2, React 19 TS, daisyUI 5 (Blueprint MCP), SQL Server, Pest (DatabaseTransactions).

**Spec:** docs/superpowers/specs/2026-12-14-test-accounts-design.md

## Global Constraints

- Never in production: every entry point checks `TestAccounts::allowed()`; refused requests are 404.
- Allowed = `! app()->isProduction()` AND the actor holds `users.grant_admin` (ICT Super Admin).
- A test account is identified by its email domain only: `TestAccounts::DOMAIN = 'moh-test-accounts.test'`. Names `Test – {Role label}`; emails `{role value}@moh-test-accounts.test` (e.g. `cmo@moh-test-accounts.test`). Vendor org name: `Test Vendor`.
- Test accounts: status active, random unusable password (`Hash::make(Str::random(64))`, never shown), no activation email, `password_change_required` false, never a Super Admin.
- Deletion is the approved exception to no-hard-delete / insert-only (Kyle, 2026-12-14). It touches only test-account and Test Vendor records. Real records are never deleted.
- No cascades; children first; one `DB::transaction`. Uploaded files removed after commit (reuse `CaseEraser`'s approach).
- User-typed text never goes into audit metadata: counts and ids only.
- Copy: headings/buttons capitalised per word; sentences as written.
- Tests: Pest, DatabaseTransactions only. Never migrate:fresh / RefreshDatabase.

## Review Focus

1. A test account touched a real (non-Test-Vendor) case → delete refuses and changes nothing.
2. Delete pressed while acting as a test account → refused ("Go back to your own account first.").
3. Create pressed twice → no duplicates; second run reports 0 created.
4. Production → button and panel absent, POST and DELETE both 404.
5. A future migration adds a new foreign key to users/cases → the coverage test fails until the eraser handles it.

---

### Task 1: Create test accounts

**Files:**
- Create: `app/Accounts/TestAccounts.php`, `app/Http/Controllers/Admin/TestAccountController.php`
- Modify: `app/Enums/AuditAction.php` (add `TestAccountsCreated = 'test_accounts.created'`, `TestAccountsDeleted = 'test_accounts.deleted'`), `routes/web.php` (inside the `admin.` group beside `roles.index`)
- Test: `tests/Feature/TestAccountsTest.php`

**Interfaces:**
- Produces: `TestAccounts::DOMAIN`, `TestAccounts::allowed(User $actor): bool`, `TestAccounts::create(User $actor): int` (accounts created), `TestAccounts::panel(): array` (list of `['role' => string, 'label' => string, 'user_id' => ?int, 'name' => ?string]`, one per staff role except `system_admin`, in `Role::cases()` order, then `vendor_applicant` last), `TestAccounts::isTest(User $u): bool`.
- Routes: `POST admin/roles/test-accounts` → `admin.roles.test-accounts.store`; `DELETE admin/roles/test-accounts` → `admin.roles.test-accounts.destroy`. Both `abort_unless(TestAccounts::allowed($request->user()), 404)` and need confirmed password like other admin writes (use the same middleware as `admin.users.role`).

- [ ] **Step 1: Write the failing tests** in `tests/Feature/TestAccountsTest.php` (seed `RolesAndPermissionsSeeder` as `AdminRolesPageTest` does):
  - `it('creates one test account per role and a Test Vendor user')`: as `caseUser(Role::SystemAdmin)` with `confirmAdminPassword()`, POST store → redirect to `admin.roles.index` with `success`; `User::where('email','like','%@moh-test-accounts.test')->count()` is 8; `cmo@moh-test-accounts.test` has role `cmo`, user_type staff, status active; `vendor_applicant@moh-test-accounts.test` belongs to organisation named `Test Vendor` of type VENDOR; none holds `system_admin`; `AccountActivation` notification not sent (`Notification::fake()`); one `test_accounts.created` audit row with `properties` containing `"created":8`.
  - `it('adds nothing the second time')`: POST twice → still 8 accounts; flash says `Created 0 test accounts`.
  - `it('is 404 in production and for staff without users.grant_admin')`: `app()->detectEnvironment(fn () => 'production')` → POST 404; as `caseUser(Role::Cmo)` → 404.
- [ ] **Step 2:** `php artisan test --filter=TestAccountsTest` → FAIL (route not defined).
- [ ] **Step 3: Implement** `TestAccounts::allowed/create/panel/isTest` and the controller `store`. Build users the way `UserAdministration` builds staff (MOH organisation for staff; check its `createStaff` for the columns) but active, no invitation. Flash: `"Created {n} test accounts. Use Act As beside a role to test it."`. Audit: `Audit::record(AuditAction::TestAccountsCreated, null, null, ['created' => $n], $actor)`.
- [ ] **Step 4:** `php artisan test --filter=TestAccountsTest` → PASS (needs SQL Server; where unavailable run `php -l` + Pint and note it).
- [ ] **Step 5: Commit** (only when Kyle asks): stage the files above by path.

### Task 2: Delete test accounts and their data

**Files:**
- Modify: `app/Accounts/TestAccounts.php`, `app/Http/Controllers/Admin/TestAccountController.php`
- Test: `tests/Feature/TestAccountsTest.php`

**Interfaces:**
- Consumes: Task 1.
- Produces: `TestAccounts::erase(User $actor): array` (counts per table) throwing `Illuminate\Validation\ValidationException` with key `test_accounts` on refusal.

Erase algorithm (one `DB::transaction`):
1. Refuse if `UserSwitch::active($request)` (checked in the controller): "Go back to your own account first."
2. `$users` = ids of users whose email ends `@moh-test-accounts.test`; `$cases` = ids of cases whose `org_id` is the Test Vendor org.
3. Refuse if any test user id appears in a user column of a case-owned table (list below) on a row whose `case_id` is not in `$cases`, or in `cases.*_by` columns of a case not in `$cases`: "A test account worked on case {reference}, which is not a test case. Nothing was deleted."
4. On SQL Server: `ALTER TABLE {t} DISABLE TRIGGER ALL` for `audit_logs`, `case_transitions`, `case_track_events`; re-enable in a `finally` inside the transaction (other drivers: skip; tests run on sqlsrv).
5. Delete case children for `$cases` (CaseEraser::CHILD_TABLES order, then `case_transitions` (null `transition_id` refs first), `case_track_events`, `case_assignments` (null `reassigned_from_id` first), `query_messages` via `queries`, `queries`, `case_sends`, `letters`, `notifications` where `case_id`, `case_retraction_snapshots`), then `cases`.
6. Delete user-owned rows for `$users`: `audit_logs` where `actor_id`/`acting_for_id` in users OR (`subject_type` user and `subject_id` in users) OR `case_id` in cases; `login_codes`, `delegations` (any of the four user columns), `user_invitations` (`user_id`/`accepted_user_id`), `admin_action_reasons` (`target_user_id`), `notifications` where notifiable is a test user, `sessions` where `user_id`, `model_has_roles`/`model_has_permissions` for the users; then `users`; then the Test Vendor organisation.
7. Refuse (step 3 style) if a test user created a `letter_templates` row.
8. Audit after the deletes, inside the transaction: `TestAccountsDeleted` with counts only, actor Kyle.
9. After commit delete document files and `cases/{id}` folders as `CaseEraser::deleteFiles` does (extract a shared private static or copy the 15 lines; builder's choice).

- [ ] **Step 1: Write the failing tests:**
  - `it('deletes test accounts and everything they made')`: create accounts, make a DRAFT and a submitted case for the Test Vendor user (use existing case factories/helpers from other tests, e.g. `vendorCase`/`submittedCase` helpers — grep `tests/Support`), add an audit row as the test CMO; DELETE destroy → no `@moh-test-accounts.test` users, no Test Vendor org, those cases gone, those audit rows gone, one `test_accounts.deleted` row exists, Kyle's own row untouched.
  - `it('refuses when a test account worked on a real case')`: real vendor case + a `case_assignments` row for the test Technocrat → `assertSessionHasErrors('test_accounts')`, everything still there.
  - `it('refuses while acting as a test account')`.
  - `it('covers every foreign key to users and cases')`: for every table from `Schema::getTables()`, every FK from `Schema::getForeignKeys($table)` whose `foreign_table` is `users`, `cases` or `organisations` appears in `TestAccounts::COVERED` (a const map table => columns). Fails when a migration adds one.
  - `it('re-enables the append-only triggers')`: after erase, `DB::table('audit_logs')->where(...)->delete()` still throws.
- [ ] **Step 2:** run → FAIL.
- [ ] **Step 3: Implement** `erase()` + controller `destroy` (flash: `"Test accounts deleted, with {n} test cases."`).
- [ ] **Step 4:** run → PASS.

### Task 3: Test Roles panel

**Files:**
- Modify: `app/Http/Controllers/Admin/RoleController.php` (prop `test_accounts`: `TestAccounts::allowed($actor) ? TestAccounts::panel() : null`), `resources/js/pages/admin/roles/index.tsx`
- Create: `resources/js/components/admin/roles/test-roles-panel.tsx`
- Test: `tests/Feature/AdminRolesPageTest.php`

**Interfaces:**
- Consumes: `TestAccounts::panel()`; routes `admin.roles.test-accounts.store|destroy`, `admin.users.switch`.

- [ ] **Step 1: Tests:** `it('sends the test roles panel off production')` → `test_accounts` has 8 entries, `user_id` null before create, set after; `it('sends no panel in production')` → `test_accounts` is null.
- [ ] **Step 2: UI via Blueprint** (setup → rules → component syntax for card, list, button, modal, badge → build → quality inspector). Panel per spec sketch: title "Test Roles", "Create Test Accounts" button (confirm dialog), one line per role with label, account name or "Not Created", and **Act As** (`router.post(route('admin.users.switch', id))`), footer "Delete Test Accounts" (`btn-error` soft, confirm dialog: "This deletes the test accounts and every case, message and history entry they made. It cannot be undone."). Shown above the role grid only when `test_accounts` is not null.
- [ ] **Step 3:** `npx tsc --noEmit`, `npx eslint resources/js`, `npx prettier --check resources/`, Pint on changed PHP, `npm run build`, `php artisan test --testsuite=Unit`, `git diff --check`.

### Task 4: Docs

- [ ] Update CLAUDE.md "Rules for every change" line about deletes with the exception: test accounts and Test Vendor data may be deleted, non-production only, only through `TestAccounts::erase()`. (Ask Kyle before committing CLAUDE.md.)
