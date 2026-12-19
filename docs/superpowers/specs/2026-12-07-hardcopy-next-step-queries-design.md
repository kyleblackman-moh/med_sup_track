# Hardcopy, Next Step, Queries table and Audit: design (short)

Status: approved by Kyle, 2026-12-07.

## Intent

Kyle found the CMO's Office seeing the same new application twice on the
dashboard (Record Hardcopy and Forward for Review), and the hardcopy holding the
case up. He wants one entry per case, the hardcopy recorded in Next Step only
(back-dated if needed), Next Step reduced to its buttons, the file number to lead
straight to Send to Legal, the Queries tab as a table, and the audit log for ICT
only.

## Decided (Kyle)

- The dashboard has no Hardcopy Pending queue or filter. A new case shows once,
  under To Forward for Review. The Hardcopy Pending tag stays on the row as
  information.
- The application moves forward whether or not the hardcopy arrived: T4 (Create
  File Number) needs technical favourable and funding confirmed only. Recording
  the hardcopy no longer sends Ready to Prepare File.
- The hardcopy is recorded in the Next Step panel only, with any past date,
  including before the online submission. Never a future date.
- Next Step shows no explaining sentence; just the buttons (and the checklist
  and the hardcopy date form). The confirmation dialogs still explain each step.
- After Create File Number, the Next Step panel stays open and shows Send to
  Legal Unit at once.
- The Queries tab is a table: Query, From → To, With, Status, Raised, Messages.
  The title opens a row underneath with the messages, the reply box and the
  buttons. Raise a Query sits above the table.
- The audit log is for ICT (system_admin) only. audit.view is taken from the CMO
  and Legal roles, in App\Enums\Role and by a data migration.

## My calls

- With the hardcopy no longer a gate, it can be recorded or corrected at any
  status from Submitted to Letter Issued (not Retracted, not once closed).
- On small screens the Queries table scrolls sideways rather than hiding columns.

## Approaches

One sensible way for each item (small changes to the existing code), so no
alternatives were weighed.
