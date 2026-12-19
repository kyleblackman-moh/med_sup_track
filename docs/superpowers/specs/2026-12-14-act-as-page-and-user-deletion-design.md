# Act As Page, Create Test Account, Delete User Permanently — Design

Status: draft for Kyle's approval, 2026-12-14. Builds on
2026-12-14-test-accounts-design.md (shipped in 7203b79).

## Intent

The system goes live next week and all data is scrubbed before then. Until
then Kyle (ICT Super Admin) tests every role himself. He wants acting as a
role on its own page, test accounts he makes himself (his own email and
password), and to delete any user for good, history and audit rows included.

## Goals

1. **Act As page** (own sidebar item under Administration): a table, one row
   per role, listing every active account holding it, each with **Act As**.
   Acting gives the full content and editing rights of that account (as Act As
   already does; only the person's own profile, password and MFA stay blocked).
   The Test Roles panel moves here from Roles & Permissions, which goes back to
   only giving roles.
2. **Create Test Account** (Users page header): a pop-up with Email, Password
   (with the live checklist), Confirm Password, Role, and Organisation when the
   role is Vendor. The account is active at once, no activation email, and is
   marked as a test account (new `users.is_test_account` flag; the existing
   `@moh-test-accounts.test` accounts are marked by the migration). Name
   defaults to "Test – {Role}" (editable).
3. **Delete Permanently** (a user's page and the Manage drawer): deletes the
   user and everything they touched. Before confirming, the dialog shows what
   goes: the account, N cases (every case they created, submitted, reviewed,
   were assigned to or wrote on — whole cases, with all their history,
   documents, messages and letters), and their audit log entries. Kyle types
   the user's email to confirm.

## Rules

- **Never in production.** Create Test Account, Delete Permanently and the
  Test Roles controls exist only when `APP_ENV` is not `production` (as the
  test accounts). After go-live, Disable is the only way to remove access.
- Only the ICT Super Admin (users.grant_admin). Never yourself; never the
  last active ICT Super Admin.
- Whole cases go, never part of a case: a case with a deleted user's history
  is deleted entirely, so no case is left half-recorded.
- Deletion uses the same eraser as Delete Test Accounts (one transaction,
  append-only triggers off inside it). Delete Test Accounts keeps working,
  now for every account marked as a test account.
- The deletion itself leaves one audit row (who deleted, counts only).

## Approaches considered

- **A. Delete the user and every case they touched (chosen).** Simple and
  leaves no half-records; before go-live nothing needs keeping.
- B. Delete the user, keep the cases with the name blanked. Rejected: many
  columns require a user, and cases would show history by "nobody".
- C. Delete only unused accounts. Rejected by Kyle: data is scrubbed anyway.

## Left to the builder

Exact routes and names, the eraser refactor (TestAccounts::erase becomes a
general AccountEraser used by both), tests (Pest, DatabaseTransactions),
Blueprint UI steps.
