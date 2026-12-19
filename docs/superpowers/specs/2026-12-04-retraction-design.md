# Retraction: design

Status: ready for Kyle's approval (2026-12-04). Builder check done.

## Intent

The vendor needs to pull back an application that is already moving
through the Ministry, correct it, and send it again, without starting a
new request. Today the only option is Withdraw: it is permanent and is
allowed only before review starts. Retraction can be undone, and it is
allowed at any point until the PS decides.

## What Kyle decided

- A **Retract** button sits next to **+ New Request** on the vendor's
  Requests page.
- It asks for the application's **Reference Number, Drug and DIN**. When
  all three match one of the vendor's own applications, it retracts that
  whole application, wherever it is in the process.
- Retraction is allowed **until the PS decides**: from Submitted up to and
  including With PS. It is not allowed once non-objection is granted or
  refused, the letter is issued, or the case is closed or withdrawn.
- The status becomes **Retracted** and the clock stops.
- The vendor gets **the same form back, editable, with everything they
  submitted already in it**, so they only change what needs changing.
- Resubmitting reopens **the same case with the same reference**.
- Every step is logged, and the people involved are notified.
- **The hardcopy is out of scope**: retraction and resubmission do not
  touch hardcopy received.

## Approaches considered

1. **The same case reopens (chosen).** A new Retracted status on the
   existing case. The vendor edits the same case and resubmits it, keeping
   one reference and one timeline. The cost: review and gate code must
   ignore reviews from before the retraction.
2. **A fresh copy.** Retract closes the old case for good and opens a new
   pre-filled draft with a new reference. The code is simpler, but there
   would be two references and two files for one application. Rejected:
   Kyle wants the same application pulled back and resubmitted.

## Design

### Status and transitions

- New status `RETRACTED`. Staff label "Retracted", vendor label "Retracted".
  It is not terminal, it has no holder (the vendor has the file), and
  staff can see it (unlike a draft).
- New transition **T18 (vendor retracts)**: from SUBMITTED, CMO_INTAKE,
  IN_REVIEW, READY_FOR_FILE, FILE_PREPARED, WITH_LEGAL, WITH_PS or
  RETURNED_TO_CMO to RETRACTED. New permission `case.retract_own`, held by
  vendor_applicant only, for the vendor's own organisation (CasePolicy::act
  as for T15V). A reason is optional.
- New transition **T19 (vendor resubmits)**: from RETRACTED to SUBMITTED,
  with the same readiness guard as T1 (submit). SubmitCase then runs the
  automatic intake (T2) as it does today, so the case lands with the CMO's
  Office.
- T15V (vendor withdraws) also accepts RETRACTED, so a vendor can give up
  on a retracted application for good.
- Every change goes through CaseTransitionService. The permission is
  seeded and given to existing databases by a data migration.

### The Retract dialog (vendor Requests page)

> **Changed by Kyle, 2026-12-04 (after build):** the vendor picks the
> application from a dropdown of their own retractable applications
> ("Reference – Drug", with the DIN when there is one) instead of typing the
> reference, drug and DIN. Every failure gets one message: "That application
> can no longer be retracted." The typed-fields description below is
> superseded. Also on 2026-12-04: the CMO's Office is copied (bell and email)
> on every staff case notification.

- The **Retract** button sits beside **+ New Request** and is shown only
  to holders of `case.retract_own`.
- The dialog has three fields (Reference Number, Drug, DIN) and an
  optional Reason. Drug is matched against the form's item description and
  DIN against the form's DIN. Matching is trimmed and ignores case.
  Reference and Drug are always required. DIN is optional on the form, so
  in the dialog it is required only when the application has one: blank
  matches an application with no DIN. *(Builder check; my call.)*
- The server looks only within the vendor's own organisation. A mismatch,
  another organisation's reference, or a status that cannot be retracted
  all get the same message: "No application of yours matches that
  reference, drug and DIN, or it can no longer be retracted." This way
  nothing about other vendors' references leaks.
- On a match the dialog shows what will happen (the application name and
  its current vendor status) and asks for a final confirmation. After
  confirming, the vendor goes straight to the editable form.

### Editing while retracted

- "Editable by the vendor" becomes DRAFT or RETRACTED (one helper on
  CaseStatus, used everywhere the code now checks for DRAFT before
  allowing an edit, save or review step). The saved data is edited in
  place, since it is already in the requisition tables.
- **No copy of the original submission (Kyle, 2026-12-04).** Editing a
  retracted case works exactly as editing a draft, including removing
  rows. The resubmitted form replaces the earlier one; History records
  only that the application was retracted and resubmitted, and when.
  This is a deliberate exception, for retracted cases only, to "submitted
  cases are never deleted": the case itself, its transitions, its audit
  rows and its documents are kept, but rows the vendor removes from the
  form are gone.
- Not unlocked while Retracted: changing the request type (it is fixed
  once submitted) and deleting the request (submitted cases are never
  deleted). *(Builder check; my call.)*
- Documents: new documents can be uploaded. Documents that were part of
  the submitted application cannot be removed (no deletes; the case was
  submitted).
- The reference number stays as it is.

### Resubmitting

- The form's Submit works as it does for a draft. The confirmation and the
  receipt say "Re-submitted".
- The case keeps its reference. Two new columns on `cases`:
  `resubmitted_at` (last resubmission, UTC) and `retraction_count`
  (smallint, default 0).
- After a resubmission, a **Re-submitted** badge shows next to the status
  for both vendor and staff (whenever `resubmitted_at` is set).
- **A fresh round of review.** Retracting ends the active review
  assignments at once, so the case leaves the units' To Do lists and they
  can no longer record outcomes on it. At resubmission the technical and
  funding tracks go back to pending. *(Builder check; my call: assignments
  end at retraction, not at resubmission.)* The CMO's Office sends the case to the
  units again, and the earlier outcomes stay in History marked as the
  earlier round. The file number is kept and pre-filled when Create File
  Number comes round again. Hardcopy is untouched.

### The clock

- No unit's clock runs while a case is Retracted: Analytics unit dwell
  does not count time in Retracted against any unit.
- The case's age (dashboard, Next Step "waiting since") counts from the
  latest submission, i.e. `resubmitted_at` when set, otherwise
  `submitted_at`.

### Queries

- Retracting closes the case's open query threads automatically, as part
  of the earlier round ("Closed: the application was retracted"). They stay
  readable in the Queries tab. While a case is Retracted, nobody can raise
  a query on it. This keeps old Legal or PS returns from blocking the new
  round (T7 and T9 wait for open queries). *(Builder check; my call:
  replaces "threads resume".)*

### Logging and notifications

- Each retraction and resubmission writes a case_transitions row (with the
  reason, if one was given) and an audit row (`case.retracted`,
  `case.resubmitted`) with ids, the previous status, a has-reason flag and
  the reason's length. The reason's text is never in the audit row.
- **On retract:** the CMO's Office, and every unit that held the file at
  that moment (whoever had an active assignment or held the status:
  Technocrats, CAB, Legal or PS), get a bell notification and an email:
  "Case {ref} ({item}) has been retracted by the vendor and is no longer
  with {unit}." The vendor gets a confirmation that contains no internal
  content.
- **On resubmit:** the CMO's Office and the Registry get the
  case-submitted notification, worded as "re-submitted".

### Spec

- Spec §6.5 and open question Q3 ("no resubmission") are updated. Kyle
  decided this on 2026-12-04 on the client's instruction: a vendor may
  retract and resubmit until the PS decides. *(Builder check.)*

## Goals

- A vendor can correct a submitted application without a second reference
  or file.
- Staff always see why a case left their desk and when it came back.

## Non-goals

- Hardcopy handling.
- Retraction by staff.
- Retraction after the PS decides.
- Email MFA and the Tender Variation PO link (separate pieces of work).

## Anti-goals

- The vendor learns nothing about other organisations' references.
- A review from before the retraction counts toward the gate.
- The case, its transitions, audit rows, query threads or submitted
  documents are deleted. (Form rows the vendor removes while Retracted are
  the one exception, by Kyle's decision above.)

## Left to the builder

- Tone of the Retracted and Re-submitted badges, chosen from the existing
  status palette.
- Exact copy on the receipt and in the emails, following the existing
  wording style.
- How History labels the earlier round.
