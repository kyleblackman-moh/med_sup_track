# Test Accounts For Acting As A Role — Design

Status: draft for Kyle's approval, 2026-12-14 (revised: Act As buttons per role; Delete Test Accounts).

## Intent

Kyle (ICT Super Admin) is testing the system before real staff are added. He is
the only staff account, so no role (CMO, Technocrat, Legal…) has anyone to act
as. He wants to "be" each role to test the workflow end to end. Testing, not
day-to-day support of real staff.

## Goals

- One click gives a test account for every role, so each role can be tried.
- Testing a role is: Roles & Permissions → Test Roles → Act As beside that role.
- Everything done while acting stays audited as done by Kyle acting as that account.
- When testing is done, one click deletes the test accounts and everything they made, so the system is clean before it goes live.

## Non-goals / anti-goals

- No "role without a person" mode: no new rules for which cases a role sees.
- Never on the live server. Test accounts must never appear in production.
- No real person is ever emailed by a test account.
- No second authenticator account: the Super Admin's own sign-in (password +
  authenticator app) is unchanged, and no test account is a Super Admin.
- Real accounts and their records are never deleted. Only test accounts and test data are.

## Approaches considered

- **A. Button on Roles & Permissions (chosen by Kyle).** One click, non-live only.
- B. Artisan command (`php artisan app:test-accounts`). Same result, from PowerShell.
- C. Database seeder. Rejected: seeders can be run on the live server.

## Design

**Create Test Accounts button** (Roles & Permissions header).
- Shown only when the server says test accounts are allowed; the POST endpoint
  checks the same rule itself and returns 404 when not allowed.
- Allowed when `APP_ENV` is not `production` and the viewer holds
  `users.grant_admin` (ICT Super Admin). *(My call: "not production" so a
  staging server also works; existing dev commands use "local only".)*
- Creates, only where missing (running it again adds nothing twice):
  - one staff account per staff role except ICT Super Admin: CMO Registry,
    CMO, Technocrat, Cost And Budgeting, Legal Unit, PS Office, Auditor;
  - one vendor user (Vendor Applicant) in an organisation "Test Vendor (Test Accounts)" (not "Test Vendor", which DevUsersSeeder uses)
    (type VENDOR), created if missing.
- Each account: name "Test – {Role}", email `{role}@moh-test-accounts.test`
  (`.test` cannot receive mail), status active, no usable password (random,
  never shown; no activation email), so nobody can sign in to it directly.
- Audited as one entry (actor Kyle, how many accounts were created). Confirm
  dialog first ("Create test accounts for every role?"); no reason needed.
- Flash: "Created N test accounts. Use Act As beside a role to test it."

**Test Roles panel** (Roles & Permissions, above the role grid; same visibility rule as the button).
One line per role, in workflow order, each with an **Act As** button (no radio buttons or tick boxes):

```
Test Roles                                [Create Test Accounts]
CMO Registry   Test – CMO Registry         [Act As]
CMO            Test – CMO                  [Act As]
Technocrat     Test – Technocrat           [Act As]
Cost And Budgeting  Test – Cost And Budgeting [Act As]
Legal Unit     Test – Legal Unit           [Act As]
PS Office      Test – PS Office            [Act As]
Auditor        Test – Auditor              [Act As]
Vendor         Test – Vendor (Test Vendor) [Act As]
                                          [Delete Test Accounts]
```

Act As posts to the existing switch route (`UserSwitch`, banner, way back,
audit unchanged). A role whose test account is missing shows "Not created"
instead of the button. The role grid with tick boxes for giving roles stays.

**Delete Test Accounts** (Kyle, 2026-12-14: "Its just for Test Purposes so yes
its safe to delete for now until its live").
- **Deliberate exception** to the project's no-hard-delete, insert-only audit
  and "submitted cases are never deleted" rules, limited to: non-live servers
  only (same rule and server check as the button; 404 on production), and only
  records that belong to test accounts. Real accounts and their records are
  never touched.
- Deletes, in one database transaction: every case of the Test Vendor
  organisation with all its rows (transitions, assignments, documents and their
  stored files, queries and messages, letters, quotations, track events,
  retraction snapshots); then the rows that point to a test account (audit log
  rows where it is the actor or the subject, login codes, invitations,
  delegations, notifications); then the test accounts and the Test Vendor
  organisation.
- Refuses, deleting nothing, if a test staff account has records on a case
  that is not the Test Vendor's (it would mean touching real data), and says
  which case.
- Refuses while Kyle is acting as a test account (go back first).
- Confirm dialog naming what will be deleted and that it cannot be undone.
  One audit row records the clean-up itself (actor Kyle, counts only), which
  is kept.
- Afterwards Create Test Accounts can be run again for a fresh round.

## Left to the builder

Exact audit action names, the full list of tables pointing at users or cases (check every migration), where the helper class lives (`app/Accounts/`),
component placement within Blueprint's rules, tests (Pest, DatabaseTransactions).
