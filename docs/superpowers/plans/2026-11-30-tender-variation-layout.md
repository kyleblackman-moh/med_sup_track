# Tender Variation Layout and Form Wording Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Part 1 fixes wording and layout on every request type and adds Additional Notes; Part 2 gives a Tender Variation with "Change of Manufacturer/Country of Origin" the template's nine-section layout.

**Architecture:** All section rules stay in `app/Submissions/RequestSections.php` (visible, optional, required, hidden fields), read by the form (`RequestFormView`), the review/print/staff view (`RequestSummary`) and the save/submit checks. Part 2 adds a "form code": `RequestSections::formCode($code, $variationKind)` returns `TENDER_VARIATION:MANUFACTURER_ORIGIN` for that combination and the plain type code otherwise; every RequestSections table gains entries for that code, so no signature changes besides the extra argument. Both variation tables are rows of `case_variation_rows`, told apart by a `kind` column.

**Tech Stack:** Laravel 12, Inertia v2, React 19 TS, Tailwind 4, daisyUI 5 (Blueprint MCP), SQL Server, Pest.

**Spec:** `docs/superpowers/specs/2026-11-30-tender-variation-layout-design.md`

## Global Constraints

- CLAUDE.md hard rules apply: Pest with DatabaseTransactions only; never migrate:fresh/reset/db:wipe/RefreshDatabase; migrations additive (no drops, no cascades, no restrictOnDelete, `noActionOnDelete()` on FKs); user text never in audit payloads; stage commits by explicit path.
- Exact copy: question "Was a request previously made in this current tender cycle?"; section label "Orders Placed with Awarded Suppliers"; "Additional Notes"; "Details of Variation Requested"; "Reason Provided by Supplier"; "Assessment of the Proposed Variation"; "Technical Evaluation and Recommendation"; "NIPDEC's Recommendation"; "Proposed Conditions / Controls"; "Approval Sought"; "Subsequently Approved by MoH".
- Variation Type options, in order: Change of Manufacturer, Change of Country of Origin, Change of Brand, Other.
- UI goes through Blueprint (workflowId `tv-layout-1796300000000`): setup → rules → syntax → quality inspector `fix_changes` with line ranges and `renderedReview: {status:'unavailable', reportedBy:'environment', reason:'needs Kyle's SQL Server'}`.
- Checks before each commit: `npx tsc --noEmit`, `npx eslint resources/js`, `npx prettier --check resources/`, `vendor/bin/pint <changed php files>`, static tests `DB_CONNECTION=sqlite DB_DATABASE=":memory:" php artisan test 2>&1 | grep -E "FAILED|Tests:" | grep -vE "QueryException|MissingAppKeyException"` (only the 3 ProcurementSchemaTest failures are expected). DB-backed tests cannot run here; Kyle runs them.
- Push: `git stash -q && git pull -q --rebase && git stash pop -q && git push -q`. Trailer: `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Kyle changes the variation kind (Manufacturer → Price) or the type after filling sections 4–6: the sections hide, the draft keeps the data, submit discards it (`discardedAtSubmit`) and nothing hidden blocks submit. Test in Task 8.
2. The previous-request answer goes Yes → No with Subsequently Approved rows entered: the section hides, its rows are not required and are discarded at submit. Test in Task 3.
3. Cases submitted before this change have `existing_detail` / `effective_detail` filled: the staff and print views still show those two columns. Test in Task 7.
4. The non-objection letter must keep reading only the Subsequently Approved rows (kind APPROVED), never the new requested rows. Test in Task 6.
5. Variation Type "Other" with an empty description gives a clear message; switching away from Other clears the description at save. Test in Task 7.

---

## Part 1

### Task 1: Previous-request question wording

**Files:**
- Modify: `app/Submissions/RequestSections.php:176` (`PREVIOUS_REQUEST_NEEDED`), `app/Submissions/RequisitionMessages.php:124`, `resources/js/components/requests/ad-hoc/request-type-section.tsx:11`, `resources/js/types/ad-hoc.ts:32`
- Test: `tests/Feature/RequestTypeBlockTest.php`, `tests/Feature/RequisitionMessagesTest.php`

- [ ] **Step 1:** Update the tests that quote the old text to expect: `PREVIOUS_REQUEST_NEEDED === 'Answer whether a request was previously made in this tender cycle.'`, the boolean message `'Answer Yes or No: was a request previously made in this current tender cycle?'`, and `PREVIOUS_REQUEST_QUESTION === 'Was a request previously made in this current tender cycle?'` wherever a test reads the summary label.
- [ ] **Step 2:** Run `php artisan test --filter="RequestTypeBlock|RequisitionMessages"` (static subset): FAIL on the old strings.
- [ ] **Step 3:** Change the four strings ("for this drug " removed). `grep -rn "for this drug" app resources tests` returns nothing.
- [ ] **Step 4:** Run the checks: PASS.
- [ ] **Step 5:** Commit.

### Task 2: Rename to "Orders Placed with Awarded Suppliers"

**Files:**
- Modify: `app/Submissions/RequestSections.php:53` (`LABELS['existing_arrangement']`) and its comments, `app/Enums/OrderKind.php:7`, `app/Http/Resources/Requests/RequestFormView.php:62`, `resources/js/components/requests/ad-hoc/existing-arrangement-section.tsx:13`, `docs/spec.md:621`
- Test: `tests/Feature/RequestSectionsTest.php`, `tests/Feature/FormRulesTest.php:310`, test comments listed by `grep -rn "Existing Approved Arrangement" tests`

- [ ] **Step 1:** Add to RequestSectionsTest: `it('names the orders section Orders Placed with Awarded Suppliers')` → `expect(RequestSections::LABELS['existing_arrangement'])->toBe('Orders Placed with Awarded Suppliers')`. Rename the FormRulesTest case title.
- [ ] **Step 2:** Run it: FAIL.
- [ ] **Step 3:** Change the label and every comment/doc mention. The key `existing_arrangement` stays (no data change). `grep -rni "existing approved arrangement" app resources tests docs/spec.md` returns nothing.
- [ ] **Step 4:** Checks PASS.
- [ ] **Step 5:** Commit.

### Task 3: Subsequently Approved by MoH only on a Yes

**Files:**
- Modify: `app/Submissions/RequestSections.php` (`SECTIONS_FOR_TYPES['variation_details']`, `isVisible`, `discardedAtSubmit`, and the TV requirement of variation rows in `REQUIRES`/`errors` if present)
- Test: `tests/Feature/RequestSectionsTest.php`, `tests/Feature/VariationRowsTest.php`, `tests/Feature/RequestSummaryTest.php:84`

- [ ] **Step 1:** Tests:
  - `it('shows Subsequently Approved only on a Yes, Tender Variation included')`: for every type code, `isVisible($code,'variation_details',true)` is true; with `false` and `null` it is false (TENDER_VARIATION included).
  - `it('discards Subsequently Approved rows at submit after a No')`: `discardedAtSubmit(TENDER_VARIATION, false)` contains `variation_details`.
  - `it('does not require variation rows on a Tender Variation answered No')`: `errors()` for a TV draft with `previous_request_in_cycle=false` and no rows has no `variation_rows` key.
- [ ] **Step 2:** Run: FAIL.
- [ ] **Step 3:** `isVisible` returns `$previousRequest === true` for `variation_details`; delete that `SECTIONS_FOR_TYPES` entry and its comment (replace with a dated note "Kyle, 2026-11-30: Yes only, every type"). Fix tests that assumed always-on TV.
- [ ] **Step 4:** Checks PASS.
- [ ] **Step 5:** Commit.

### Task 4: Average Monthly Consumption on one line

**Files:** Modify `resources/js/components/requests/ad-hoc/stock-section.tsx:63-68`

- [ ] **Step 1:** Change the field's `width="xs"` to the next step on the `FIELD_WIDTH` scale (`'sm'`). Days on Hand and Qty on Hand stay `xs`.
- [ ] **Step 2:** tsc/eslint/prettier PASS; Blueprint QI on the changed lines.
- [ ] **Step 3:** Commit (may be combined with Task 5's commit only if Task 5 is committed the same day; otherwise alone).

### Task 5: Additional Notes on every request type

**Files:**
- Create: `database/migrations/2026_11_30_000001_add_additional_notes_to_case_requisitions.php` (`$table->string('additional_notes', 2000)->nullable();`, `down()` drops only that column)
- Create: `resources/js/components/requests/ad-hoc/additional-notes-section.tsx`
- Modify: `app/Models/CaseRequisition.php` (fillable), `app/Submissions/RequisitionRules.php` (`'additional_notes' => self::str(2000)`), `app/Submissions/RequisitionMessages.php` (label `'Additional Notes'`), `app/Submissions/RequestSections.php` (`ORDER` gains `'additional_notes'` before `'documents'`; `LABELS['additional_notes'] = 'Additional Notes'`; `SECTION_FIELDS['additional_notes'] = ['additional_notes']`; optional for every type; `hasData`), `app/Http/Resources/Requests/AdHocSections.php` (`SCREEN_FIELDS['documents']` and `SCREEN_TO_REQUEST_SECTIONS['documents']` gain it), `app/Http/Resources/Requests/RequestSummary.php` (`'additional_notes' => self::fields(['Additional Notes' => Display::text($r?->additional_notes)])`), `app/Http/Resources/Requests/RequestFormView.php` (send the value and max length), `resources/js/types/ad-hoc.ts` (section key union, requisition field), `resources/js/pages/requests/ad-hoc/edit.tsx:307` (map the key)
- Test: `tests/Feature/RequestSectionsTest.php`, `tests/Feature/RequestSummaryTest.php`, `tests/Support/RequisitionPayloads.php`

- [ ] **Step 1:** Tests:
  - `it('shows an optional Additional Notes section before Documents on every type')`: for each type, `visible($code)` keys end with `['additional_notes','documents']` and `additional_notes.optional` is true.
  - `it('rejects Additional Notes over 2000 characters')`: RequisitionRules validation on `str_repeat('a',2001)` fails with the field label "Additional Notes".
  - `it('shows Additional Notes in the summary')` (DB-backed, for Kyle).
- [ ] **Step 2:** Run: FAIL.
- [ ] **Step 3:** Implement as listed. `AdditionalNotesSection({ api }: { api: FormApi })` renders one `TextAreaField` (`width="full"`, `rows={4}`, `id={fieldId.requisition('additional_notes')}`, `label="Additional Notes"`, `hint="Anything else the reviewers should know. Up to 2000 characters."`, optional from `api.optional('additional_notes','additional_notes')`), saved by the autosave like other requisition text. The letter is not changed.
- [ ] **Step 4:** Checks PASS; Blueprint QI on the new component.
- [ ] **Step 5:** Commit and push Part 1. Tell Kyle: `php artisan migrate`, `npm run build`.

---

## Part 2

### Task 6: Variation rows kind and new columns

**Files:**
- Create: `database/migrations/2026_11_30_000002_add_variation_request_columns.php`:
  - `case_variation_rows`: `kind` string(20) default `'APPROVED'` not null; `supplier_name` string(200); `correspondence_date` date; `variation_type_other` string(200); `effective_date` date; `applicable_po` string(100); `remarks` string(255) (all nullable except kind). Existing rows get APPROVED by the default.
  - `case_requisitions`: `variation_reason`, `variation_assessment`, `variation_recommendation`, `variation_conditions`, string(2000) nullable.
  - `down()` drops only these columns.
- Create: `app/Enums/VariationRowKind.php` (`APPROVED`, `REQUESTED`), `app/Enums/VariationChange.php` (`MANUFACTURER` 'Change of Manufacturer', `COUNTRY_OF_ORIGIN` 'Change of Country of Origin', `BRAND` 'Change of Brand', `OTHER` 'Other'; `label(): string`)
- Modify: `app/Models/CaseVariationRow.php` (fillable, casts: `kind` → VariationRowKind, dates), `app/Models/CaseRequisition.php` (fillable), `app/Models/ProcurementCase.php` (`variationRows()` filters `kind = APPROVED`; new `requestedVariations(): HasMany` filters `kind = REQUESTED`, both ordered by `sort_order`), `app/Submissions/CaseEraser.php` (erases both via the base relation)
- Test: `tests/Feature/VariationRowsTest.php`, `tests/Feature/RequestLetterTest.php`

- [ ] **Step 1:** Tests: `it('keeps requested variation rows out of the letter')` (DB-backed: a TV case with one APPROVED and one REQUESTED row; the letter's variation table has one row). Static: `VariationChange::cases()` labels in the order above.
- [ ] **Step 2:** Run: FAIL. **Step 3:** Implement. **Step 4:** Checks PASS. **Step 5:** Commit.

### Task 7: Subsequently Approved table on the new columns

**Interfaces:** Produces `VariationTable({ api, rowsKey, sectionKey, caption, addLabel })` in `resources/js/components/requests/ad-hoc/variation-section.tsx` (rowsKey `'variation_rows' | 'requested_variations'`), reused by Task 9.

**Files:**
- Modify: `app/Submissions/RequisitionRules.php` (variation row rules: `supplier_name` str(200), `correspondence_date` date ≤ today, `variation_type` in VariationChange values, `variation_type_other` str(200) required when OTHER, `proposed_detail` str(500), `effective_date` date, `applicable_po` str(100), `remarks` str(255)), `app/Submissions/RequestSections.php` (`ROW_FIELDS['variation_rows']` required columns: supplier_name, correspondence_date, variation_type, proposed_detail, effective_date, applicable_po; messages "enter the supplier", "enter the correspondence date", "choose the variation type", "enter the proposed variation detail", "enter the effective date", "enter the applicable PO/order"), `app/Submissions/SaveRequisition.php` (save the new columns; clear `variation_type_other` unless OTHER; never write `existing_detail`/`effective_detail`), `app/Submissions/RequisitionMessages.php`, `app/Http/Resources/Requests/RequestFormView.php` (variation type options), `app/Http/Resources/Requests/RequestSummary.php::variation()` (new columns; adds "Existing Approved Detail" and "Effective Date / Application P.O." only when a row has them), `resources/js/components/requests/ad-hoc/variation-section.tsx`, `resources/js/components/requests/ad-hoc/form-state.ts`, `resources/js/types/ad-hoc.ts`, `tests/Support/RequisitionPayloads.php`
- Test: `tests/Feature/VariationRowsTest.php`, `tests/Feature/RequestSummaryTest.php`

- [ ] **Step 1:** Tests:
  - `it('needs a description when the variation type is Other')`: row with `variation_type='OTHER'`, empty other → error on `variation_rows.0.variation_type_other`.
  - `it('clears the Other description when another type is chosen')` (DB-backed).
  - `it('shows the old columns for rows saved before 2026-11-30')` (DB-backed: a row with `existing_detail` filled → summary table has the "Existing Approved Detail" column; a case without → it doesn't).
  - `it('rejects a correspondence date after today')`.
- [ ] **Step 2:** Run: FAIL. **Step 3:** Implement; the Variation Type cell is a select, and Other turns it into a text box with an X back to the list (the Delivery Status pattern in `existing-arrangement-section.tsx`). Columns: Supplier Name, Correspondence Date (`date`), Variation Type, Proposed Variation Detail (`lg`, 2-row textarea), Effective Date (`date`), Applicable PO/Order (`sm`), Remarks. **Step 4:** Checks PASS, Blueprint QI. **Step 5:** Commit.

### Task 8: The Change of Manufacturer layout switch

**Interfaces:** Produces `RequestSections::formCode(string $code, ?string $variationKind): string` and `ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER = 'TENDER_VARIATION:MANUFACTURER_ORIGIN'`. `visible()`, `isVisible()`, `requiredFields()`, `hiddenFields()`, `discardedAtSubmit()`, `errors()` take the form code. Callers (`RequestSummary`, `AdHocSections`, `RequestFormView`, `SubmitCase`, `SubmissionReadiness`, `RequestLetter::849`) pass `formCode($code, $requisition?->variation_kind)`; `ProcurementTypeProfile::for()` keeps the plain code.

**Files:** Modify `app/Submissions/RequestSections.php`, `app/Submissions/ProcurementTypeProfile.php`, the callers above; `resources/js/pages/requests/ad-hoc/edit.tsx` (a section reloads when the variation kind changes, as when the type changes).
Test: `tests/Feature/RequestSectionsTest.php`

- [ ] **Step 1:** Tests:
  - `it('lays out Change of Manufacturer in the template order')`: `array_column(visible(TV_M, true, null),'key')` = `['request_type','item_tender','awarded_supplier','stock','variation_requested','variation_assessment','variation_recommendation','approval_sought','additional_notes','documents']`; with `true` → `'variation_details'` second.
  - `it('labels the award table Orders Placed with Awarded Suppliers on Change of Manufacturer')`.
  - `it('hides the fields the template leaves out')`: `hiddenFields(TV_M)` ⊇ `['quantity_requested','clinical_note','purpose_of_request','purpose_summary','tender_awards.country_of_origin','stock_expiries','no_stock_on_hand']`.
  - `it('keeps today\'s Tender Variation form for Change of Price and no kind')`: `formCode(TV,'PRICE')` and `formCode(TV,null)` = `TENDER_VARIATION`.
  - `it('discards the Change of Manufacturer sections when the kind changes to Price')`: `discardedAtSubmit(TENDER_VARIATION, null)` contains the four new section keys.
- [ ] **Step 2:** Run: FAIL.
- [ ] **Step 3:** Implement: an `ORDER_FOR` map (form code → order) falling back to `ORDER`; `LABELS_FOR` override (`awarded_supplier` → 'Orders Placed with Awarded Suppliers' for TV_M); the four new section keys and `approval_sought` shown only for TV_M; `stock` required for TV_M (Location optional, Qty on Hand and Average Monthly Consumption required). Section labels: `variation_requested` 'Details of Variation Requested', `variation_assessment` 'Assessment of the Proposed Variation', `variation_recommendation` 'Technical Evaluation and Recommendation', `approval_sought` 'Approval Sought'.
- [ ] **Step 4:** Checks PASS. **Step 5:** Commit.

### Task 9: Details of Variation Requested

**Files:** `app/Submissions/RequestSections.php` (`SECTION_FIELDS['variation_requested'] = ['requested_variations','variation_reason']`; `ROW_FIELDS['requested_variations']` as Task 7; at least one row: `REQUESTED_VARIATION_NEEDED = 'Add at least one requested variation.'`; `variation_reason` required), `RequisitionRules.php`, `SaveRequisition.php` (row key `requested_variations` saves with kind REQUESTED), `RequestFormView.php`, `RequestSummary.php` (table + "Reason Provided by Supplier" field), `form-state.ts`, `types/ad-hoc.ts`, `edit.tsx`, new `resources/js/components/requests/ad-hoc/variation-requested-section.tsx` (VariationTable from Task 7 with caption "Details of Variation Requested", add label "Add Another Variation", then a TextAreaField "Reason Provided by Supplier", hint "The supplier's explanation and the circumstances behind the request.", 2000).
Test: `tests/Feature/VariationRowsTest.php`

- [ ] **Step 1:** Tests: `it('needs a requested variation and the supplier\'s reason on Change of Manufacturer')` (errors contain `requested_variations` with REQUESTED_VARIATION_NEEDED and `variation_reason`); `it('saves requested rows apart from approved rows')` (DB-backed).
- [ ] **Steps 2–5:** fail, implement, checks + Blueprint QI, commit.

### Task 10: Assessment and Recommendation with information pop-ups

**Files:** `RequestSections.php` (`variation_assessment` → `['variation_assessment']` required; `variation_recommendation` → `['variation_recommendation' required, 'variation_conditions' optional]`), `RequisitionRules.php`, `RequisitionMessages.php`, `RequestSummary.php`, `edit.tsx`, `types/ad-hoc.ts`, new `resources/js/components/requests/ad-hoc/variation-assessment-section.tsx` and `variation-recommendation-section.tsx`, new `resources/js/components/ui/info-popover.tsx` (`InfoPopover({ label, children })`: an (i) icon button with aria-label "About {label}" opening a daisyUI popover/dropdown; component from Blueprint).
Test: `tests/Feature/RequestSectionsTest.php`

- [ ] **Step 1:** Test `it('requires the assessment and the recommendation but not the conditions')`.
- [ ] **Step 3:** Pop-up copy, exact: the template's seven considerations under "Describe the assessment undertaken and address the relevant considerations below, as applicable:"; the recommendation bubble: "State whether the requested variation is recommended, not recommended, or recommended subject to conditions. Provide reasons." Conditions hint: "Conditions, implementation date, document requirements, monitoring or limitations." All three text boxes 2000, 4 rows.
- [ ] **Steps 2, 4, 5:** fail, checks + Blueprint QI, commit.

### Task 11: Approval Sought

**Interfaces:** Produces `RequestSummary::approvalSought(ProcurementCase): array` (server) and `approvalRows(state): ApprovalRow[]` in `resources/js/components/requests/ad-hoc/approval-sought-section.tsx` (live from form state).

**Files:** the two above, `RequestSummary.php` match arm, `edit.tsx`.
Test: `tests/Feature/RequestSummaryTest.php`

- [ ] **Step 1:** Test (DB-backed) `it('builds Approval Sought from the item and the requested variations')`: two requested rows → table "Approval Sought" with columns Item Name, DIN, Supplier, Variation Approved, Applicable Quantity / PO(s), Effective Period / Date; row 1 values = item_description, din, row supplier_name, "{type label}: {proposed_detail}" (Other uses its description), applicable_po, effective date formatted like other dates. No rows → the empty note "Add a requested variation to see it here."
- [ ] **Step 3:** Read-only on the form (no inputs, never saved, no section errors). Same columns in React, recomputed on every render.
- [ ] **Steps 2, 4, 5:** fail, checks + Blueprint QI, commit and push Part 2. Tell Kyle: `php artisan migrate`, `npm run build`, run the DB-backed tests with `php artisan test`.
