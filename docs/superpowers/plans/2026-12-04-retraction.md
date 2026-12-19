# Retraction Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A vendor can retract its own application at any point before the PS decides, edit the same form in place, and re-submit it under the same reference.

**Architecture:** A new non-terminal `RETRACTED` status with two vendor transitions (T18 retract, T19 resubmit) in `TransitionRules`, driven by a new `App\Submissions\RetractCase` action and the existing `SubmitCase` (extended to accept RETRACTED). "Editable by the vendor" becomes one `CaseStatus` helper. Retracting ends review assignments and closes query threads in the same transaction; notifications hang off the existing `NotificationSubscriber::onTransition`.

**Tech Stack:** Laravel 12, Inertia v2, React 19 (TS), Tailwind 4 + daisyUI 5 (Blueprint MCP), SQL Server, Pest (DatabaseTransactions), Spatie Permission.

**Spec:** `docs/superpowers/specs/2026-12-04-retraction-design.md` (approved by Kyle 2026-12-04). Read it with this plan.

## Global Constraints

- Every status change goes through `CaseTransitionService::transition()`; no code sets `status` directly.
- Server checks permissions (`case.retract_own`), never role names. React only hides/shows from page `can` flags; never add keys to the shared `can`.
- Another organisation's case, or a status that cannot be retracted, gets the same message: "No application of yours matches that reference, drug and DIN, or it can no longer be retracted." Never 403 or a different message that reveals the reference exists.
- User-typed text (the retraction reason) never goes into an audit payload: store `has_reason` and `reason_length` only. The text lives in `case_transitions.reason`.
- `case_transitions` and `audit_logs` are insert-only. The case, its transitions, audit rows, query threads and documents are never deleted. Form rows removed while RETRACTED are the one exception (Kyle).
- Vendors never receive internal content (staff notification text, internal notes).
- No hardcopy changes. Store UTC; display `America/Port_of_Spain`.
- Migrations: additive only; grants to existing DBs by a data migration (pattern: `2026_12_03_000004_*`). Never migrate:fresh/reset/wipe; tests use DatabaseTransactions.
- UI through the daisyui-blueprint MCP (setup → rules → component syntax → quality inspector); `capitalize` on labels/buttons; badge tone from the server.
- Stage by explicit path; commit only when Kyle asks (the commit steps below are the points to commit at once he says so).
- Feature tests need SQL Server: they run on Kyle's machine (`php artisan test --filter=...`). Here run `npx tsc --noEmit`, `npx eslint resources/js`, `npx prettier --check resources/`, `vendor/bin/pint <changed files>`, `./vendor/bin/pest tests/Unit`.

## Review Focus

1. **A retracted case at WITH_LEGAL or WITH_PS with an open Legal/PS return query** — after resubmission T7/T9 must not be blocked by those old threads (they were closed at retraction). Test in Task 3.
2. **Double submit / double retract** (two tabs, double click) — the second retract gets the neutral "no match" message (status is RETRACTED, not retractable); the second resubmit returns `alreadySubmitted`, not a second T19. Tests in Tasks 3 and 5.
3. **Unit officer opening a retracted case from an old link or notification** — can view it (staff may see RETRACTED) but has no act buttons: no review outcome, no query raise. Test in Task 4.
4. **DIN entered with different case/whitespace, or left blank when the application has a DIN** — trimmed, case-insensitive match; blank DIN matches only an application with no DIN. Test in Task 3.
5. **Vendor edits while RETRACTED then resubmits with a now-invalid form** — T19 uses the T1 readiness guard, so the same validation errors as a first submit appear and status stays RETRACTED. Test in Task 5.

---

### Task 1: Status, permission, transitions, columns

**Files:**
- Modify: `app/Enums/CaseStatus.php` (new case `RETRACTED = 'RETRACTED'`; `label()`/`vendorLabel()` "Retracted"; `tone()`/`vendorTone()` `'warning'`; `vendorGroup()` same group as DRAFT-style "needs you" if one exists, else the in-progress group; `isTerminal()` false; new `isVendorEditable(): bool` = DRAFT or RETRACTED; new `isRetractable(): bool` = in the T18 from-list)
- Modify: `app/Enums/Permission.php` (`CaseRetractOwn = 'case.retract_own'`, label "Retract and re-submit their own request (vendor)", group "Case work")
- Modify: `app/Enums/Role.php` (VendorApplicant gains `P::CaseRetractOwn`)
- Modify: `app/Workflow/TransitionRules.php` (T18, T19; T15V from-list adds `S::RETRACTED`)
- Modify: `app/Workflow/ActionOwner.php:118`, `app/Workflow/CaseHolders.php` NO_HOLDER list (add RETRACTED: owner is the vendor, no staff holder)
- Modify: `app/Models/ProcurementCase.php` (casts `resubmitted_at` datetime, `retraction_count` integer; `latestSubmittedAt(): ?CarbonInterface` = `resubmitted_at ?? submitted_at`)
- Create: `database/migrations/2026_12_04_000001_add_retraction_columns_to_cases.php` (`resubmitted_at` datetime2 nullable, `retraction_count` smallInteger default 0)
- Create: `database/migrations/2026_12_04_000002_grant_case_retract_own_to_vendors.php` (findOrCreate permission, give to `vendor_applicant`, forget cache; down revokes, keeps the row)
- Modify: `database/seeders/RolesAndPermissionsSeeder.php` if it lists permissions explicitly
- Test: `tests/Unit/CaseStatusRetractionTest.php`, `tests/Feature/RolesAndPermissionsTest.php`, `tests/Feature/CaseTransitionServiceTest.php`

**Interfaces:**
- Produces: `CaseStatus::RETRACTED`, `CaseStatus::isVendorEditable(): bool`, `CaseStatus::isRetractable(): bool`, `Permission::CaseRetractOwn`, `ProcurementCase::latestSubmittedAt(): ?CarbonInterface`, columns `cases.resubmitted_at`, `cases.retraction_count`.
- T18: `new TransitionRule('T18', [S::SUBMITTED, S::CMO_INTAKE, S::IN_REVIEW, S::READY_FOR_FILE, S::FILE_PREPARED, S::WITH_LEGAL, S::WITH_PS, S::RETURNED_TO_CMO], S::RETRACTED, P::CaseRetractOwn->value, requiresReason: false, holderRole: null)`
- T19: `new TransitionRule('T19', [S::RETRACTED], S::SUBMITTED, P::CaseRetractOwn->value, holderRole: 'cmo_registry', guard: self::submitGuard(...))` — same guard as T1. Comment both "Kyle, 2026-12-04".

- [ ] **Step 1: Write failing unit test** `CaseStatusRetractionTest`: `RETRACTED->isTerminal()` false; `label()` and `vendorLabel()` both "Retracted"; `isVendorEditable()` true for DRAFT and RETRACTED only (loop all cases); `isRetractable()` true for exactly the eight T18 statuses; `Permission::CaseRetractOwn->label()` non-empty; `Role::VendorApplicant` permissions contain `CaseRetractOwn` and no staff role does.
- [ ] **Step 2: Run** `./vendor/bin/pest tests/Unit/CaseStatusRetractionTest.php` — Expected: FAIL (undefined case RETRACTED).
- [ ] **Step 3: Implement** the enum, permission, role, rules, holders, model and migrations above.
- [ ] **Step 4: Feature tests** in `CaseTransitionServiceTest`: `it('lets the vendor retract from each status before the PS decides')` (dataset of the eight statuses → RETRACTED, a `case_transitions` row with code T18); `it('refuses retraction after the PS decides')` (NON_OBJECTION_GRANTED, REJECTED_FINAL, WITHDRAWN, DRAFT → exception, status unchanged); `it('lets the vendor withdraw a retracted case')` (T15V from RETRACTED). `RolesAndPermissionsTest`: matrix includes `case.retract_own` for vendor_applicant only.
- [ ] **Step 5: Run** `./vendor/bin/pest tests/Unit` (Expected: only the known ExampleTest failure) and `vendor/bin/pint` on changed files; on Kyle's machine `php artisan test --filter="CaseTransitionServiceTest|RolesAndPermissionsTest"` — Expected: PASS.
- [ ] **Step 6: Commit** — `feat(retraction): Retracted status, T18/T19 and case.retract_own`

### Task 2: Editable while Retracted

**Files:**
- Modify: `app/Http/Controllers/RequestController.php` — the DRAFT edit gates at lines ~158, 213, 236, 268, 302 (edit, review, update and their helpers) use `$case->status->isVendorEditable()`. **Leave** `changeType` (~358) and `destroy` (~383) as DRAFT only.
- Modify: `app/Submissions/SaveRequisition.php:75` — same helper.
- Modify: the document upload/withdraw path behind `requests.documents.store` / `requests.documents.withdraw` — upload allowed when `isVendorEditable()`; withdraw stays allowed only for documents uploaded while the case is in its current editable spell (`documents.created_at >= ` the latest transition into RETRACTED) — documents from the submitted application cannot be withdrawn.
- Test: `tests/Feature/RetractedEditingTest.php`

**Interfaces:**
- Consumes: `CaseStatus::isVendorEditable()` (Task 1).

- [ ] **Step 1: Write failing tests** `RetractedEditingTest` (vendor of the owning org, case forced to RETRACTED via the service): edit page 200 with the saved requisition values present in props; `PUT requests.update` saves a changed field and removes a row; review page 200; `PUT requests.type` → 403; `DELETE requests.destroy` → 403 and the case still exists; upload a document → 201/redirect success; withdraw a document uploaded before retraction → refused; withdraw one uploaded after retraction → allowed; another org's vendor → 404 on edit.
- [ ] **Step 2: Run** `php artisan test --filter=RetractedEditingTest` — Expected: FAIL (edit 403/redirect for non-DRAFT).
- [ ] **Step 3: Implement** the helper swap and document rule.
- [ ] **Step 4: Run** the same filter plus `--filter="RequestControllerTest|SaveRequisition|Document"` — Expected: PASS, existing DRAFT behaviour unchanged.
- [ ] **Step 5: Commit** — `feat(retraction): vendor edits a retracted request in place`

### Task 3: RetractCase action and endpoint

**Files:**
- Create: `app/Submissions/RetractCase.php`
- Create: `app/Submissions/RetractResult.php` (readonly: `?ProcurementCase $case`, `bool $matched`)
- Modify: `app/Queries/QueryService.php` — add `closeForRetraction(ProcurementCase $case, User $actor): int` (closes every open thread with the system line "Closed: the application was retracted", no permission check of its own; caller holds the case lock)
- Modify: `app/Enums/AuditAction.php` — `CaseRetracted = 'case.retracted'`, `CaseResubmitted = 'case.resubmitted'`
- Modify: `app/Http/Controllers/RequestController.php` — `retractLookup(Request)` and `retract(Request)`
- Modify: `routes/web.php` (requests group, before `{procurementCase}` routes): `Route::post('retract/lookup', 'retractLookup')->middleware(['can:case.retract_own','throttle:10,1'])->name('retract.lookup');` and `Route::post('retract', 'retract')->middleware(['can:case.retract_own','throttle:10,1'])->name('retract');`
- Test: `tests/Feature/RetractCaseTest.php`

**Interfaces:**
- Consumes: Task 1 status/permission, `CasePolicy::act($user, $case, 'case.retract_own')`.
- Produces:
  - `RetractCase::find(User $vendor, string $reference, string $drug, ?string $din): ?ProcurementCase` — within `$vendor->org_id`; reference exact after trim (case-insensitive); drug matches any of the case's `CaseRequisition.item_description` (trim, case-insensitive); DIN: if blank, a requisition with null/blank `din`; else equal trim/case-insensitive on the same requisition row; returns null unless `status->isRetractable()`.
  - `RetractCase::handle(ProcurementCase $case, User $vendor, ?string $reason): RetractResult` — one transaction, case locked: re-check `isRetractable()` (else `matched=false`); set one shared `cancelled_at = now()` on every active `CaseAssignment` (Task 7 finds the units that held the file by that timestamp); `QueryService::closeForRetraction`; `CaseTransitionService::transition($case, RETRACTED, $vendor, $reason)`; `retraction_count++`; audit `CaseRetracted` with `case_id`, `reference`, `from_status`, `has_reason`, `reason_length`.
  - `POST requests.retract.lookup` body `{reference, drug, din?}` → JSON/Inertia prop `{match: {id, reference, item, vendor_status_label}}` or validation error on `reference` with the neutral message.
  - `POST requests.retract` body `{reference, drug, din?, reason?}` (reason max `EndCase::REASON_MAX`) → re-runs `find`, then `handle`; success redirects to `requests.edit` with flash "Application retracted. Make your changes, then re-submit."; no match → back with the neutral error on `reference`.

- [ ] **Step 1: Write failing tests** `RetractCaseTest`:
  - `it('retracts a matching application from IN_REVIEW')` → status RETRACTED, `retraction_count` 1, active assignments now have `cancelled_at`, T18 transition row with the reason, audit row `case.retracted` whose payload has `has_reason=true`, `reason_length=N` and no reason text.
  - `it('matches ignoring case and surrounding spaces')` (`'  abc-123 '`, `'PARACETAMOL'`, DIN `' 02 '` vs stored `02`).
  - `it('requires DIN when the application has one')` and `it('matches a blank DIN only when the application has none')`.
  - `it('gives the same message for another organisation, a wrong drug and a decided case')` — three requests, identical error string, no status change.
  - `it('closes open query threads so the next round is not blocked')` — WITH_PS case with an open PS return query → after retract the query is closed with the system line; after resubmit and replay to WITH_LEGAL, T7 is not blocked.
  - `it('answers a second retract with the neutral message')`.
  - `it('forbids staff')` — CMO posting to `requests.retract` → 403.
- [ ] **Step 2: Run** `php artisan test --filter=RetractCaseTest` — Expected: FAIL (route not defined).
- [ ] **Step 3: Implement** the action, result, query close, audit actions, controller methods and routes.
- [ ] **Step 4: Run** `php artisan test --filter="RetractCaseTest|QueryLoopTest|QueryThreadTest"` — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(retraction): retract by reference, drug and DIN`

### Task 4: Staff side while Retracted

**Files:**
- Modify: `app/Queries/QueryAccess.php:~226` — no raising when status is RETRACTED.
- Modify: `app/Workflow/TrackCalculator.php` — nothing if it already ignores cancelled assignments (confirm with the test); otherwise treat `cancelled_at` as inactive.
- Modify: staff To Do / queue query if it filters by status rather than active assignment — RETRACTED never appears in To Do.
- Test: `tests/Feature/RetractedStaffViewTest.php`

**Interfaces:**
- Consumes: Task 3 `RetractCase::handle`.

- [ ] **Step 1: Write failing tests**: a Technocrat whose assignment was cancelled by retraction can open the case (200) but `TrackCalculator::canRecordReview()` is false and the review POST is 403; raising a query on a RETRACTED case → 403; the case is absent from that officer's To Do; the CMO sees it in All Cases with status "Retracted"; History still lists the earlier round's review outcomes, under a "Retracted" divider at the T18 row (label wording is the builder's call).
- [ ] **Step 2: Run** `php artisan test --filter=RetractedStaffViewTest` — Expected: FAIL on the query-raise case at least.
- [ ] **Step 3: Implement** the guards.
- [ ] **Step 4: Run** the filter plus `--filter="TodoTest|QueryRoutesTest"` — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(retraction): staff can view but not act on a retracted case`

### Task 5: Resubmission

**Files:**
- Modify: `app/Submissions/SubmitCase.php` — accept `isVendorEditable()` instead of DRAFT at line ~54. For RETRACTED: skip reference allocation (keep it); run T19 (`transition($locked, SUBMITTED, $actor)` resolves T19 via the from-status); reset `technical_track` and `funding_track` to `TrackStatus::PENDING`; set `resubmitted_at = now()` (leave `submitted_at`); audit `CaseResubmitted` (`case_id`, `reference`, `retraction_count`); then T2 as today. `discardHiddenSections` runs for both.
- Modify: `app/Submissions/SubmitResult.php` — add `bool $resubmitted`.
- Modify: `app/Http/Controllers/SubmitRequestController.php` — flash "Request re-submitted." when `resubmitted`.
- Modify: receipt (`RequestController::receipt` props + receipt page) — heading "Re-submitted" and the resubmitted date when `resubmitted_at` is set.
- Modify: the file-number step (Create File Number) — pre-fill from the existing file number (nothing to do if it already reads the stored value; confirm by test).
- Test: `tests/Feature/SubmitCaseTest.php`, `tests/Feature/SubmitRequestHttpTest.php`

**Interfaces:**
- Consumes: Task 1 T19, Task 2 editing.
- Produces: `SubmitResult::$resubmitted`; `ProcurementCase::latestSubmittedAt()` now meaningful.

- [ ] **Step 1: Write failing tests**: `it('re-submits a retracted case under the same reference')` → status CMO_INTAKE, reference unchanged, `resubmitted_at` set, `submitted_at` unchanged, both tracks PENDING, transitions T19 then T2, audit `case.resubmitted`; `it('keeps the file number for the next round')`; `it('keeps the case retracted when the edited form is not ready')` (clear a required field → validation errors, status RETRACTED); `it('answers a second re-submit as already submitted')`; HTTP: flash "Request re-submitted." and receipt shows "Re-submitted".
- [ ] **Step 2: Run** `php artisan test --filter="SubmitCaseTest|SubmitRequestHttpTest"` — Expected: new tests FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same filter — Expected: PASS, first-submit tests unchanged.
- [ ] **Step 5: Commit** — `feat(retraction): re-submit a retracted case`

### Task 6: Clock

**Files:**
- Modify: `app/Analytics/UnitDwell.php` — a stay in RETRACTED counts against no unit (map RETRACTED to no unit in the status → unit mapping, and end the previous unit's stay at the T18 time).
- Modify: `app/Workflow/NextStep.php:145` and `:228`, dashboard case-age code — use `latestSubmittedAt()`.
- Test: `tests/Feature/AnalyticsUnitDwellTest.php`, `tests/Feature/NextStepTest.php` (or the existing file that covers NextStep)

- [ ] **Step 1: Write failing tests**: a case IN_REVIEW for 3 days, RETRACTED for 5, resubmitted → Technocrats dwell 3 days, no unit charged the 5; NextStep "waiting since" equals `resubmitted_at` after resubmission.
- [ ] **Step 2: Run** `php artisan test --filter="AnalyticsUnitDwellTest|NextStep"` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same filter plus `--filter=AnalyticsTest` — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(retraction): the clock stops while retracted`

### Task 7: Notifications

**Files:**
- Create: `app/Notifications/Cases/CaseRetracted.php` (extends `StaffCaseNotification`, kind INFO, event `case_retracted`, subject "Request {ref} Retracted", line "Case {ref} ({item}) has been retracted by the vendor and is no longer with {unit}." — `{unit}` from the recipient's unit via `unitLine()`/`unit()`; for the CMO's Office the line ends "…has been retracted by the vendor.")
- Create: `app/Notifications/Vendor/VendorApplicationRetracted.php` (subject "Application {ref} retracted", sentence "Your application has been retracted. Make your changes and re-submit it when ready." — no internal content)
- Modify: `app/Notifications/Cases/CaseSubmitted.php` — wording "re-submitted" when `$detail === 'resubmitted'` (or a `resubmitted()` named constructor), subject "Request {ref} Re-submitted".
- Modify: `app/Notifications/NotificationSubscriber.php` — `CaseStatus::RETRACTED => $this->retracted($case, $event)`; `SUBMITTED` passes the resubmitted variant when `$event->from === CaseStatus::RETRACTED`.
- Modify: `app/Notifications/NotificationRecipients.php` — `holdersAtRetraction(ProcurementCase $case): Collection` reading users whose assignment was cancelled in this retraction (same `cancelled_at` as the T18 row) plus `forStage` for the from-status holder (Legal: `LegalConfirm`, PS: `NonObjectionGrant`).
- Test: `tests/Feature/NotificationRoutingTest.php`, `tests/Feature/NotificationsTest.php`

**Interfaces:**
- Consumes: `CaseTransitioned` (`case`, `from`, `to`, `actor`), Task 3 cancelled assignments.

- [ ] **Step 1: Write failing tests**: retract from IN_REVIEW → bell + mail to CMO and to the cancelled Technocrat and CAB officers with the exact line; retract from WITH_PS → PS desk notified; vendor gets `VendorApplicationRetracted` whose mail/bell contains no reason text; resubmit → CMO and Registry get "Re-submitted" subject; nobody else.
- [ ] **Step 2: Run** `php artisan test --filter="NotificationRoutingTest|NotificationsTest"` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same filter plus `--filter=NotificationBellTest` — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(retraction): notify the CMO, the units holding the file and the vendor`

### Task 8: Vendor UI and badges (Blueprint)

**Files:**
- Create: `resources/js/components/requests/retract-request-dialog.tsx` (daisyUI `modal` via `<dialog>`; two steps: form → confirm)
- Modify: `resources/js/pages/requests/index.tsx:118` — `actions={<>{can.retract && <RetractRequestDialog />}{can.create && <NewRequestButton />}</>}` (Retract first, New Request last = primary)
- Modify: the requests index controller props — `can.retract = $user->can('case.retract_own')` (page-level `can`, not shared)
- Modify: status badge rendering (vendor list, vendor show, staff case header and lists) — a "Re-submitted" badge (tone `info`) next to the status when `resubmitted_at` is set; server sends `resubmitted: bool`.
- Modify: edit page banner when RETRACTED: alert "This application is retracted. Edit what needs changing, then re-submit." and the Submit button text "Re-submit Request".
- Modify: `docs/spec.md` §6.5 and Q3 — Kyle, 2026-12-04: a vendor may retract and resubmit until the PS decides; `design.md` if Blueprint changes a pattern.

**Interfaces:**
- Consumes: routes `requests.retract.lookup`, `requests.retract` (Task 3); props `resubmitted`, `status_tone`.

- [ ] **Step 1: Blueprint** — `daisyui_setup_expert` (workflowId `retraction`), `daisyui_rules_enforcer`, `daisyui_component_syntax_expert` for modal, fieldset/input, alert, badge, button.
- [ ] **Step 2: Implement** the dialog: fields Reference Number*, Drug*, DIN (hint "Leave blank if the application has no DIN"), Reason (optional textarea); "Find Application" posts lookup; on match show the application name and vendor status with "This takes the application back from the Ministry. You can edit it and re-submit it." and buttons Cancel / Retract Application (`btn-warning`); errors inline under Reference.
- [ ] **Step 3: Run** `npx tsc --noEmit && npx eslint resources/js && npx prettier --check resources/` — Expected: clean.
- [ ] **Step 4: Quality inspector** `daisyui_quality_inspector` (`fix_changes`, relative paths) and apply fixes.
- [ ] **Step 5: Browser check** on Kyle's dev server: retract a seeded IN_REVIEW case, land on the edit page with data, re-submit, see the Re-submitted badge (vendor and CMO).
- [ ] **Step 6: Commit** — `feat(retraction): Retract button and dialog, Re-submitted badge, spec update`
