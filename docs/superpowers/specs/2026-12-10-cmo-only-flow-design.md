# Short Process: Vendor, CMO, Vendor

Approved by Kyle in chat, 2026-12-10. In force "until further notice".

## Why

The application stops at the CMO for now. The CMO must read all of the
information before answering the vendor.

## What happens

1. The vendor submits. The case goes straight to CMO_INTAKE, as before.
2. At the top of the case page the CMO sets the Priority (Critical, Essential,
   Vital) and answers "Hardcopy Received?" (Yes or No). Yes records today's
   date and allows the scan to be uploaded.
3. Request Details, then Next. Documents, then Complete (with Back). Complete
   is disabled until Priority and Hardcopy are answered. "No" is an answer.
4. Complete opens a pop-up: Upload Non-Objection Letter, or Query Vendor.
5. Send: in 24 Hours (green) or Immediately (red). A waiting send can be
   cancelled.
6. The vendor is notified and downloads the letter. The case is LETTER_ISSUED.

## Approaches

- **A setting that swaps one transition rule (chosen).** `workflow.cmo_only`
  disables T3 (forward for review) and enables T20 (CMO_INTAKE to
  LETTER_ISSUED). Nothing is deleted; the full process returns by setting
  `WORKFLOW_CMO_ONLY=false`.
- Removing the later stages: simpler code, but the full process is lost.
- Walking the case silently through every stage: records approvals by
  Technocrats, CAB, Legal and the PS that never happened.

## Rules

- T20 needs `letter.issue`, a priority, a hardcopy answer, and a current,
  virus-checked letter with its date.
- Hardcopy "No" has its own columns (`hardcopy_answered_no_at`, `_by`). The
  three received columns stay all set or all null.
- A letter is uploaded INTERNAL and becomes EXTERNAL only when it is sent. A
  replacement supersedes the earlier file, which is kept.
- Waiting sends live in `case_sends`. The queue worker sends them when due.
  A letter sent immediately goes once its virus check passes.
- The send acts as the person who chose it, and their permission is checked
  again when it goes. A refusal is recorded and shown on the page.
- A waiting send is cancelled when the case leaves CMO_INTAKE for any reason,
  so a retracted and re-submitted request never receives an earlier letter.
- Letter and query text never enter the audit log: ids, flags and lengths only.
- Cases already past the CMO finish under the old process.

## Not recorded

PS approval is not recorded in this process. The signed letter is the proof.
