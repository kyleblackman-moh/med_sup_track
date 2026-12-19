# NIPDEC Non-Objection Request System: Technical Specification

| | |
|---|---|
| **Document status** | Draft v0.1 for stakeholder review |
| **Date** | 2026-11-11 |
| **Owner** | Kyle, IT Analyst/Programmer, Ministry of Health (MOH), Trinidad and Tobago |
| **Audience** | Developers, CMO's Office, Technocrats, CAB, Legal Unit, PS Office, MOH ICT management |
| **Basis** | Current-state process diagram dated 4/11/2026 ("NIPDEC Non-Objection Request: Procurement of Medical Supplies, Pharm and non-Pharm"), plus design decisions agreed during planning |

> **How to read this document.** Statements marked **[Decided]** were agreed during planning. Statements marked **[Assumption]** are working assumptions that must be confirmed with the CMO's Office before the transitions table is frozen. Section 18 lists every open question in one place.

---

## Table of contents

1. [Purpose and scope](#1-purpose-and-scope)
2. [Background: the current process](#2-background-the-current-process)
3. [Goals, non-goals and constraints](#3-goals-non-goals-and-constraints)
4. [Actors and roles](#4-actors-and-roles)
5. [Functional requirements](#5-functional-requirements)
6. [Workflow and state machine](#6-workflow-and-state-machine)
7. [Query management and routing](#7-query-management-and-routing)
8. [Authentication and authorisation](#8-authentication-and-authorisation)
9. [Data model](#9-data-model)
10. [Document management](#10-document-management)
11. [Notifications](#11-notifications)
12. [CMO dashboard and role dashboards](#12-cmo-dashboard-and-role-dashboards)
13. [Security architecture](#13-security-architecture)
14. [System architecture and technology stack](#14-system-architecture-and-technology-stack)
15. [Non-functional requirements](#15-non-functional-requirements)
16. [Testing strategy](#16-testing-strategy)
17. [Delivery plan](#17-delivery-plan)
18. [Open questions and risks](#18-open-questions-and-risks)
19. [Glossary](#19-glossary)

---

## 1. Purpose and scope

### 1.1 Purpose

This document specifies a web application for the **Ministry of Health (MOH)** that digitises the procurement of medication (drugs), through the **NIPDEC Non-Objection Request** process. NIPDEC is an external **vendor**. It submits a request to the Ministry for a non-objection. The request passes through the Chief Medical Officer's (CMO) Office, technical reviewers, cost and budgeting, the Legal Unit and the Permanent Secretary (PS) before a non-objection letter is issued to the vendor.

The application is owned and operated by the Ministry. Vendors are outside parties with limited, case-scoped access.

**Vendors are data.** Each vendor is a row in `organisations` with type `VENDOR` (the Ministry is the single row of type `MOH`). NIPDEC is the vendor that uses this process today, but no vendor name, id or prefix is hard-coded anywhere in the application.

Today the process runs on email and hardcopy. This gives no real-time visibility of where a file is, no measurement of how long each stage takes, and no central audit trail.

### 1.2 In scope

- Submission of non-objection requests by a vendor, with supporting documents.
- Routing of each request through the six-party approval chain.
- Parallel technical and funding review, and enforcement of the pre-file gate.
- Query handling between parties (technical, legal, PS-technical, PS-legal) under defined routing rules.
- Tracking of the physical hardcopy that must accompany each digital submission.
- File-number generation, non-objection letter generation, and letter verification.
- Notifications, audit logging, reporting, and role-specific dashboards.
- Authentication for MOH staff and for external vendor users.

### 1.3 Out of scope (initial release)

- General-purpose chat or messaging outside a case.
- Digital signatures that replace the signed hardcopy letter (see 13.6).
- Federation with a vendor identity provider.
- Integration with procurement, finance or tendering systems.
- Onboarding additional vendors at launch. Because vendors are data (`organisations.type = VENDOR`), adding one later is configuration, not a code change.

---

## 2. Background: the current process

The process diagram has one main process and three query sub-processes, all in swim lanes: NIPDEC, Office of the CMO, Technocrats (DID/CFDD), Cost and Budgeting (CAB), Legal Unit, and the Permanent Secretary.

### 2.1 Main process (current state)

1. **NIPDEC** submits the application by email and hardcopy (hardcopy within 24 hours).
2. **CMO** receives the application and forwards it to the Technocrats for technical review and to CAB for funding availability.
3. **Technocrats** review the application and decide whether a favourable consideration can be communicated.
   - If **no**, a query is sent to the CMO by email, the CMO forwards it to NIPDEC, and NIPDEC's response returns to the CMO and then the Technocrats.
   - If **yes**, the Technocrats give favourable consideration to the CMO by email.
4. **CAB** advises on funding availability, and the CMO receives confirmation by email.
5. **Gate.** The CMO may prepare the file (reference HE:8/2/50) for the PS and Legal only when all three conditions are met:
   - Funding availability confirmed.
   - Technocrats' favourable consideration given.
   - NIPDEC's hardcopy application received.
6. **Legal** receives the file and decides on contractual confirmation.
   - If **no**, a Legal query is raised (sub-process "Legal queries").
   - If **yes**, Legal prepares and submits its response on the file to the PS.
7. **PS** receives the file and decides whether non-objection is granted.
   - If **no**, a PS query is raised, either legal-related or technical (sub-processes).
   - If **yes**, the PS gives non-objection and forwards the file to the CMO.
8. **CMO** receives the non-objection, prepares the non-objection letter for NIPDEC, and sends it by email and hardcopy.

### 2.2 Problems this system addresses

| Problem | Effect today | System response |
|---|---|---|
| No single record of a case | Staff search email chains | One case record with a full movement history |
| No visibility of the current holder | Applicants and managers call to ask | Current stage and holder shown on every case |
| No stage timing | Delays cannot be located or evidenced | Timestamp on every transition; metrics derived from them |
| Hardcopy and digital copies can diverge | Mismatch and rework | Cover sheet with QR code links the hardcopy to the digital case |
| Queries get lost in email | Stalled files | Queries are first-class records with owner, age and status |
| No audit trail | Weak accountability | Append-only audit log |

---

## 3. Goals, non-goals and constraints

### 3.1 Goals

1. Give every party real-time visibility of every case they are entitled to see.
2. Enforce the process rules (gate, routing, role separation) in software.
3. Create a complete, tamper-evident audit trail.
4. Capture the data needed to set evidence-based service levels later.
5. Be safe to expose to the public internet.

### 3.2 Non-goals

- Re-engineering the approval chain. The first release digitises the **current** process. Process improvements are decided separately with the CMO's Office.
- Replacing the physical hardcopy requirement.

### 3.3 Constraints

| Constraint | Source | Implication |
|---|---|---|
| Hardcopy is mandatory | **[Changed by Kyle, 2026-12-07]** The hardcopy is still recorded, but the application moves forward whether or not it has arrived | Hardcopy receipt is information on the checklist, not a gate |
| Public-facing deployment | **[Decided]** | Hardening is part of Phase 1 |
| MOH staff have existing accounts | **[Decided]** | Staff use SSO; no local staff passwords |
| Vendor identity setup unknown | **[Decided]** | Local, invite-only accounts; no federation yet |
| No existing SLAs | **[Decided]** | Collect timestamps; set SLAs after 4-6 weeks of data |
| Team stack | Existing MOH practice | Laravel, Inertia.js, React |

---

## 4. Actors and roles

### 4.1 Actors

| Actor | Organisation | Responsibility in the system |
|---|---|---|
| **Vendor Applicant** (`vendor_applicant`) | Vendor organisation (external) | Submit requests, upload documents, answer queries, track status, download the final letter |
| **Vendor Admin** (Phase 4) | Vendor organisation (external) | Manage their own organisation's users |
| **CMO Registry Clerk** | MOH | Log intake, confirm hardcopy receipt, route cases |
| **CMO** | MOH | Central coordinator: forwards cases and queries, assembles the file, issues the letter |
| **Technocrat** (DID/CFDD) | MOH | Technical review, queries to the vendor, favourable consideration |
| **CAB Officer** | MOH | Confirm funding availability |
| **Legal Officer** | MOH | Review file, contractual confirmation, legal queries |
| **PS / PS Office** | MOH | Grant or withhold non-objection, raise queries |
| **System Admin** | MOH ICT | Users, roles, configuration, templates |
| **Auditor** | MOH | Read-only access to cases and audit logs |

### 4.2 Role principles

**Units, not officers [Decided 2026-12-03, Kyle].** A case is sent to a **unit** (Legal, Technocrats, CMO's Office, PS Office, CAB, Vendor), never to a named officer; there is no officer picker. Sending creates an assignment row for every active member of the unit (eligible by permission) at that moment, so each sees the case in To Do and is notified. Any member may act; the latest outcome recorded counts (Legal: the first decision is final). The history records who acted. Current Holder shows unit names ("Technocrats, CAB"). DID and CFDD are one Technocrats unit (Q7 still open). Known limit: an officer given the role after a case was sent sees only cases sent afterwards.

**Role views [Decided 2026-12-03, Kyle].** Technocrats, CAB and Legal see no Where Is The File, no History and no "where the file is": the server does not send that data (permissions `tracking.view` and `case.history.view`; the CMO's Office and the PS Office keep both). They keep the request details, documents, Next Step and their queries. CAB raises no queries and none are sent to it, so it has no Queries tab.

- Roles describe **functions**, not people. A person may hold several roles.
- Permissions are granted to roles. Code checks **permissions**, never role names.
- **No role explosion.** Cover absences with delegation (8.5), not "Acting X" roles.
- Separation of duties:
  - The CMO prepares the file but cannot grant non-objection.
  - The PS cannot confirm funding.
  - The System Admin manages users and configuration but cannot act on cases.
  - The Auditor is read-only.

---

## 5. Functional requirements

Priority: **M** = must (Phase 1-2), **S** = should (Phase 3), **C** = could (Phase 4 or later).

### 5.1 Case management

| ID | Requirement | Priority |
|---|---|---|
| FR-01 | A Vendor Applicant can create a draft request, attach documents, and submit it | M |
| FR-02 | The system assigns a unique case reference on submission | M |
| FR-03 | ~~The system generates a submission cover sheet (PDF) with the case reference and a QR code~~ Removed 2026-12-03 (see 10.1) | — |
| FR-04 | Registry or CMO can mark the hardcopy as received, by QR scan or manual entry, recording who and when | M |
| FR-05 | The CMO can forward a case to the Technocrats and CAB in parallel | M |
| FR-06 | The system blocks "Prepare file" until the gate conditions are met (6.4) | M |
| FR-07 | The system generates the file number (HE:8/2/50-style) when the file is prepared | M |
| FR-08 | Every status change is recorded with actor, time, from-state, to-state and reason where required | M |
| FR-09 | A case can be withdrawn, returned, or finally rejected through defined paths (6.5) | M |
| FR-10 | Cases can be searched and filtered by reference, file number, date, status, category (Pharm / non-Pharm), holder | M |

**Request form rules [Decided 2026-12-03].** The item field is labelled "Item Description" everywhere (form, review, staff views, letter, errors). Each Quotation Comparison row's Qty is the Qty Requested: filled in and read-only, copied by the server on every save and at submit, and readiness requires the two to be equal (replaces the 2026-11-23 "not above the quantity requested" rule for quotations; award rows keep it). The RFQ audience reads "All Registered Suppliers" (the "(i.e. with NIPDEC and OPR)" text is removed). **Kyle, 2026-12-10:** Quotation Comparison shows on every request type, including both Tender Variation templates, where it is optional and the Qty is typed on each quotation (those forms have no Qty Requested). It opens with the DIN, Dosage Form, Strength, Unit of Measure and Clinical Importance from Item Details (read-only). Contract Reference sits in Request Type and "Is the drug registered?" in Item Details.

### 5.2 File tracking

| ID | Requirement | Priority |
|---|---|---|
| FR-11 | Every case shows its current stage and current holder | M |
| FR-12 | Staff see the full movement timeline; vendor users see a simplified status | M |
| FR-13 | Each user has an inbox of cases awaiting their action | M |

### 5.3 Queries and messaging

| ID | Requirement | Priority |
|---|---|---|
| FR-14 | Queries are records with type, raiser, recipient, routing mode, due date and status | M |
| FR-15 | Routing follows the configurable routing table (7.2) | M |
| FR-16 | Where a route requires the CMO, the CMO must forward the message before the recipient sees it | M |
| FR-17 | Query threads are scoped to a case; there is no free-form chat | M |
| FR-18 | Each message and document is flagged internal or external; vendor users never see internal items | M |
| FR-19 | The CMO is notified of direct Technocrat–vendor queries and can read them | M |

### 5.4 Notifications

| ID | Requirement | Priority |
|---|---|---|
| FR-20 | In-app notifications and email on assignment, query raised, query answered, forward required, decision issued | M |
| FR-21 | In-app notification centre with read/unread state | M |
| FR-22 | Per-user notification preferences | C |

### 5.5 Letters

| ID | Requirement | Priority |
|---|---|---|
| FR-23 | The CMO can generate the non-objection letter (PDF) from a template once non-objection is granted | S |
| FR-24 | Each letter carries a verification token or QR code resolving to a public verification page | S |
| FR-25 | The CMO records that the hardcopy letter was dispatched | S |

### 5.6 Delegation, reporting and administration

| ID | Requirement | Priority |
|---|---|---|
| FR-26 | An officer or admin can delegate a role to an acting officer for a date range; every delegated action is logged as "acted as X on behalf of Y" | S |
| FR-27 | Role dashboards (section 12) | M/S |
| FR-28 | Reports exportable to Excel/PDF | S |
| FR-29 | Admin can manage users, roles, routing table, templates and SLA settings | M |
| FR-30 | SLA timers, warnings and escalations | S (after baseline data) |

---

## 6. Workflow and state machine

### 6.1 Design approach **[Decided]**

- One **main status** per case, plus **three parallel tracks** that feed the gate.
- An explicit status enum and a transitions table. No external workflow engine (for example Camunda): six actors and a few loops do not justify one.
- Open queries are an **overlay**, not a status. A case with open queries shows as "blocked by query" but keeps its main status.

### 6.2 Main statuses

| Status | Meaning | Holder |
|---|---|---|
| `DRAFT` | The vendor is preparing the request | Vendor |
| `SUBMITTED` | Submitted digitally; awaiting CMO intake | CMO Registry |
| `CMO_INTAKE` | CMO has the case and is preparing to forward | CMO |
| `IN_REVIEW` | Technical review, funding check and hardcopy receipt in progress | Technocrat / CAB / Registry |
| `READY_FOR_FILE` | Gate passed; CMO may prepare the file | CMO |
| `FILE_PREPARED` | File number issued; file assembled | CMO |
| `WITH_LEGAL` | Legal reviewing; contractual confirmation pending | Legal |
| `WITH_PS` | PS deciding on non-objection | PS |
| `NON_OBJECTION_GRANTED` | PS granted; file returned to CMO | CMO |
| `LETTER_ISSUED` | Letter sent to the vendor | CMO |
| `CLOSED` | Complete | none |
| `RETURNED_TO_CMO` | Rejected or raised by Legal/PS; awaiting CMO routing | CMO |
| `WITHDRAWN` | Withdrawn (terminal) | none |
| `REJECTED_FINAL` | Finally rejected (terminal; see open question Q3) | none |
| `RETRACTED` | Retracted by the vendor; being edited for re-submission (not terminal; staff can view, not act) | none (the vendor) |

**Status pill: who acts next [Decided 2026-11-26, Kyle].** Every status pill (case lists, case header, dashboard queue and board, File Tracking, the printed form) names the party who has to act, not the stage. `App\Workflow\ActionOwner` decides the label and tone; the stage label (`CaseStatus::label`) stays for history, filters and notification text.

| Case | Staff pill | Vendor pill |
|---|---|---|
| A query to the vendor is open (`queries.status = OPEN`, raised to a vendor role) | "Pending Response" (Kyle, 2026-12-11) | "Vendor to view" |
| `SUBMITTED`, `CMO_INTAKE`, `READY_FOR_FILE`, `FILE_PREPARED`, `RETURNED_TO_CMO`, `NON_OBJECTION_GRANTED` | "CMO to Action" | "Under review" |
| `IN_REVIEW`, a desk without an outcome | "Technocrats to Action", "CAB to Action", or "Technocrats and CAB to Action" | "Under review" |
| `IN_REVIEW`, both desks recorded (the gate, or a negative outcome) | "CMO to Action" | "Under review" |
| `WITH_LEGAL` | "Legal to Action" | "Under review" |
| `WITH_PS` | "PS to Action / Non-Objection" | "Under review" |
| `DRAFT`, `LETTER_ISSUED`, `CLOSED`, `WITHDRAWN`, `REJECTED_FINAL` | the stage label | the vendor label, as before |

### 6.3 State diagram

```mermaid
stateDiagram-v2
    [*] --> DRAFT
    DRAFT --> SUBMITTED: Vendor submits
    SUBMITTED --> CMO_INTAKE: Registry/CMO logs intake
    CMO_INTAKE --> IN_REVIEW: CMO forwards to Technocrats and CAB
    IN_REVIEW --> READY_FOR_FILE: Gate passed (3 conditions)
    READY_FOR_FILE --> FILE_PREPARED: CMO prepares file, file no. issued
    FILE_PREPARED --> WITH_LEGAL: CMO sends to Legal
    WITH_LEGAL --> WITH_PS: Legal confirms contract
    WITH_LEGAL --> RETURNED_TO_CMO: Legal raises issue
    WITH_PS --> NON_OBJECTION_GRANTED: PS grants
    WITH_PS --> RETURNED_TO_CMO: PS rejects / raises query
    RETURNED_TO_CMO --> IN_REVIEW: CMO routes to Technocrats
    RETURNED_TO_CMO --> WITH_LEGAL: CMO routes back to Legal after fix
    NON_OBJECTION_GRANTED --> LETTER_ISSUED: CMO issues letter
    LETTER_ISSUED --> CLOSED: Hardcopy dispatch confirmed
    SUBMITTED --> WITHDRAWN: CMO (T15)
    IN_REVIEW --> WITHDRAWN: CMO (T15)
    SUBMITTED --> WITHDRAWN: Vendor, from any submitted step (T15V)
    NON_OBJECTION_GRANTED --> WITHDRAWN: Vendor (T15V)
    LETTER_ISSUED --> WITHDRAWN: Vendor (T15V)
    WITH_PS --> REJECTED_FINAL: Final rejection (rule TBC)
    CLOSED --> [*]
    WITHDRAWN --> [*]
    REJECTED_FINAL --> [*]
```

### 6.4 Parallel tracks and the gate **[Decided]**

**Funding ticks [Decided 2026-12-03, Kyle; the confirm rule is an assumption].** CAB records "Record Funding Confirmation" with three tick boxes in any combination: Availability of Funds, Verified by Accounts, Virement Required. A reason is required when Virement Required is ticked. Funding is **confirmed only when Availability of Funds AND Verified by Accounts are ticked AND Virement Required is not** (`App\Workflow\FundingTicks`). Otherwise the track stays open (one box alone: Pending; any virement: Not Confirmed) and the CMO gets a bell notification. Every save is audit-logged with the old and new ticks (flags only, never the reason text).

**Create File Number [Decided 2026-12-03, Kyle].** Mark Ready for File and Prepare File are one step: once the gate passes the CMO clicks **Create File Number** (pre-filled with the next running number, `HE:8/2/50/0001` style, editable). T4 and T5 run together and the case moves to `FILE_PREPARED`; the next step is **Send to Legal Unit**.

Inside `IN_REVIEW`, the CMO forwards to Technocrats and CAB at the same time. Three conditions are tracked independently:

| Track | Owner | Complete when | Stored as |
|---|---|---|---|
| Technical | Technocrat | Favourable consideration given | `cases.technical_track` |
| Funding | CAB | Funding availability confirmed | `cases.funding_track` |
| Hardcopy | CMO Registry | Hardcopy physically received and logged | `cases.hardcopy_received_on` (the date received), plus `hardcopy_received_by` and `hardcopy_received_at` (who recorded it, and when) |

**Gate rule.** `IN_REVIEW → READY_FOR_FILE` is allowed only when `technical_track = favourable` AND `funding_track = confirmed`. The transition guard enforces this server-side. **Kyle, 2026-12-07:** the hardcopy is no longer part of the gate; its tick still shows as information. It can be recorded (or corrected) in the Next Step panel at any status from Submitted until the case closes (not while Retracted), with any past date (never a future one), including a date before the online submission.

**Hardcopy single source (slice 10c).** "Hardcopy received" means `hardcopy_received_on IS NOT NULL`, and nothing else. The gate, the staff case page and the vendor page all read it through `ProcurementCase::hardcopyReceived()`. The CHECK constraint `ck_cases_hardcopy_all_or_none` keeps the three hardcopy columns either all set or all null.

**Track values:** `pending`, `favourable` / `confirmed`, `not_favourable` / `not_confirmed`, and `query_open` (where a query blocks that track).

- `not_favourable` (technical) and `not_confirmed` (funding) were added in slice 10b: a reviewer may record a negative outcome, with a reason of 10 to 500 characters. **[Decided]**
- Each track is derived from the latest outcome of every actively assigned reviewer for that desk: any negative gives the negative value; all positive gives the positive value; otherwise `pending`.
- A negative track keeps the gate closed. It is not a final rejection.

### 6.5 Transitions table (draft for sign-off)

| # | From | To | Allowed roles | Guard / conditions | Audit reason required |
|---|---|---|---|---|---|
| T1 | `DRAFT` | `SUBMITTED` | Vendor Applicant (own org) | Required documents present and scanned clean | No |
| T2 | `SUBMITTED` | `CMO_INTAKE` | System, on submit (2026-12-03; was CMO Registry, CMO `case.intake`) | Intake logged (actor: system) | No |
| T3 | `CMO_INTAKE` | `IN_REVIEW` | CMO (`case.route_to_review`) | Creates Technocrat and CAB assignments; tracks set to `pending` | No |
| T4 | `IN_REVIEW` | `READY_FOR_FILE` | System (automatic) or CMO | **Gate: technical favourable and funding confirmed** (hardcopy not required, Kyle 2026-12-07) | No |
| T5 | `READY_FOR_FILE` | `FILE_PREPARED` | CMO | File number generated | No |
| T6 | `FILE_PREPARED` | `WITH_LEGAL` | CMO | File assembled | No |
| T7 | `WITH_LEGAL` | `WITH_PS` | Legal Officer | Contractual confirmation = yes; no open Legal queries | No |
| T8 | `WITH_LEGAL` | `RETURNED_TO_CMO` | Legal Officer | Contractual confirmation = no; creates a Legal query | **Yes** |
| T9 | `WITH_PS` | `NON_OBJECTION_GRANTED` | PS / PS Office | No open PS queries | No |
| T10 | `WITH_PS` | `RETURNED_TO_CMO` | PS / PS Office | Creates a PS query (legal-related or technical) | **Yes** |
| T11 | `RETURNED_TO_CMO` | `IN_REVIEW` | CMO | Routes to Technocrats; affected track reset to `pending` **[Assumption]** | **Yes** |
| T12 | `RETURNED_TO_CMO` | `WITH_LEGAL` | CMO | Technocrat answer received and forwarded to Legal | No |
| T13 | `NON_OBJECTION_GRANTED` | `LETTER_ISSUED` | CMO | Letter generated | No |
| T14 | `LETTER_ISSUED` | `CLOSED` | CMO | Hardcopy dispatch confirmed | No |
| T15V | `SUBMITTED`, `CMO_INTAKE`, `IN_REVIEW`, `READY_FOR_FILE`, `FILE_PREPARED`, `WITH_LEGAL`, `WITH_PS`, `RETURNED_TO_CMO`, `NON_OBJECTION_GRANTED`, `LETTER_ISSUED` | `WITHDRAWN` | Vendor Applicant, own organisation (`case.withdraw_own`) | None. **Kyle, 2026-12-19:** a vendor may withdraw any submitted application, even after the non-objection or the letter (replaces 2026-12-14, only once complete); the CMO is told by bell and email. To edit and re-submit, the vendor retracts (T18). A draft is deleted instead. `CLOSED` stays terminal. | **Yes** |
| T15 | `SUBMITTED`, `CMO_INTAKE`, `IN_REVIEW` | `WITHDRAWN` | CMO (`case.withdraw`) | None **[Assumption: CMO_INTAKE added]** | **Yes** |
| T16 | `WITH_PS`, `RETURNED_TO_CMO` | `REJECTED_FINAL` | CMO (`case.reject_final`), on PS instruction | "Rejected on the instruction of the Permanent Secretary" must be ticked; behind `workflow.final_reject_enabled` (default on) **[Assumption pending Q3]** | **Yes** |
| T18 | `SUBMITTED`, `CMO_INTAKE`, `IN_REVIEW`, `READY_FOR_FILE`, `FILE_PREPARED`, `WITH_LEGAL`, `WITH_PS`, `RETURNED_TO_CMO` | `RETRACTED` | Vendor Applicant, own organisation (`case.retract_own`) | Chosen from the vendor's own retractable applications (own organisation); not allowed once the PS has decided | **Yes** (Kyle, 2026-12-10; was optional) |
| T19 | `RETRACTED` | `SUBMITTED` | Vendor Applicant, own organisation (`case.retract_own`) | Same readiness guard as T1; the automatic intake (T2) follows | No |
| T20 | `CMO_INTAKE` | `LETTER_ISSUED` | CMO (`letter.issue`) | Short process only (`workflow.cmo_only`): priority set, "Hardcopy Received?" answered, signed letter uploaded and virus-checked | No |

> **Short process (T20; Kyle, 2026-12-10, "until further notice").** Vendor, CMO, Vendor. While `workflow.cmo_only` is on (the default), T3 is off and the CMO answers the vendor from the case page: the signed non-objection letter, or a query, sent immediately or in 24 hours (and cancellable until it goes). **Applications in Queue** (Kyle, 2026-12-11; `/queue`, `letter.issue`) lists everything still waiting to be sent, the next one first, with a live countdown on the server's clock and Cancel, which puts the case back in the CMO's To Do. No Technocrat, CAB, Legal or PS step is recorded; the signed letter is the proof. Cases already past the CMO finish under the full process, and `WORKFLOW_CMO_ONLY=false` brings it back. **Once sent** (Kyle, 2026-12-11) the letter is view only: it cannot be cancelled, replaced or retracted. A letter still waiting out its 24 hours can be cancelled. **Pending Response** (Kyle, 2026-12-11): when the CMO queries the vendor, the case reads "Pending Response" and leaves the CMO's To Do; it comes back when the vendor replies. Design: `docs/superpowers/specs/2026-12-10-cmo-only-flow-design.md`.

> **TERMINAL-1 (T15, T15V, T16).** The reason is internal (`case_transitions.reason`). An optional *message to the vendor* is stored on the same row (`external_message`); it is the only text the vendor sees, and "No further details provided." when empty. T16 also stores `on_ps_instruction`. `WITHDRAWN` and `REJECTED_FINAL` are terminal: `CaseTransitionService` refuses any transition out of a terminal status, whatever the rules list. On entry, in the same transaction, every query that has not ended becomes `CANCELLED` (`cancel_reason` "Case withdrawn" / "Case rejected") and every active assignment is cancelled, each audit-logged. **[Assumption pending Q3]** No resubmission after a withdrawal or a final rejection: such a case is never reopened (a vendor who wants to change an application the PS has not yet decided uses retraction, T18). The audit row carries flags and lengths only.

> **Retraction (T18, T19; Kyle, 2026-12-04).** A vendor may retract an application and re-submit it any time until the PS decides. It is the same case with the same reference number; its status is `Retracted` (not terminal, no holder, visible to staff, who can view but not act). The vendor gets the same form back, editable, with everything already in it, and the case page shows a *Re-submitted* badge once it has been re-submitted. The reason (required since 2026-12-10) is stored on the transition (`case_transitions.reason`); the audit row carries `has_reason` and `reason_length` only. Reviews, assignments and open queries from before the retraction are closed or ignored by the gate; the clock (age, SLA) stops while retracted and restarts from the re-submission. Hardcopy is out of scope: retraction and re-submission never change it. Staff and the vendor are notified of both steps. A retracted application is re-submitted, not withdrawn (Kyle, 2026-12-14).

> **Assumption A1.** After a PS query is answered, the case returns to `WITH_PS`. This path needs a transition (T17: `RETURNED_TO_CMO → WITH_PS`, CMO) that the current diagram implies but does not show. Confirm in Q2/Q3.

### 6.6 Transition enforcement pattern

Every transition runs through one service so workflow rules and access control stay in one place:

```php
final class CaseTransitionService
{
    public function transition(CaseFile $case, CaseStatus $to, User $actor, ?string $reason = null): void
    {
        $rule = TransitionRule::find($case->status, $to)
            ?? throw new InvalidTransition($case->status, $to);

        Gate::forUser($actor)->authorize($rule->permission, $case);   // role + stage + assignment
        $rule->guard($case);                                          // e.g. the gate check
        throw_if($rule->requiresReason && blank($reason), ReasonRequired::class);

        DB::transaction(function () use ($case, $to, $actor, $reason) {
            $from = $case->status;
            $case->update(['status' => $to, 'current_holder_role' => $rule->nextHolder]);
            CaseTransition::create([
                'case_id' => $case->id, 'from_status' => $from, 'to_status' => $to,
                'actor_id' => $actor->id, 'acting_for_id' => $actor->actingFor?->id,
                'reason' => $reason,
            ])
            event(new CaseTransitioned($case, $from, $to, $actor));
        });
    }
}
```

All status changes in the application must call this service. No controller updates `status` directly.

---

## 7. Query management and routing

**All queries go via the CMO [Decided 2026-12-03, Kyle].** Every `query_routes` row has `via_cmo = true` (migration `2026_12_03_000001`); there is no direct Technocrat-vendor messaging. The CMO may raise a query to the vendor (route `cmo` → `vendor_applicant`, Queries tab and Next Step "Query the Vendor"). A message the CMO's desk writes, or one addressed to it, is delivered at once (the CMO does not forward to itself).

### 7.1 Query types

| Type | Raised by | Concerns |
|---|---|---|
| `TECHNICAL` | Technocrat | Technical aspects of the vendor's application |
| `LEGAL` | Legal Officer | Contractual issue found in review |
| `PS_TECHNICAL` | PS | Technical issue behind a PS decision |
| `PS_LEGAL` | PS | Legal-related issue behind a PS decision |

### 7.2 Routing rules as data **[Decided]**

Routing is stored in a `query_routes` table and read by code, so the business can change it without a rewrite.

| Raised by | Goes to | Mode | CMO's role |
|---|---|---|---|
| Technocrat | Vendor | **Direct** | Notified; read-only watcher |
| Vendor (reply) | Technocrat | **Direct** | Notified |
| Legal | Technocrat | **Via CMO** | Must forward |
| Technocrat (reply to Legal) | Legal | **Via CMO** | Must forward **[Assumption]** |
| PS (legal-related) | Legal | **Via CMO** | Must forward |
| PS (technical) | Technocrat | **Via CMO** | Must forward |
| Any rejection | CMO, then Technocrats | **Via CMO** | Must forward |

### 7.3 Via-CMO behaviour

1. The raiser posts a message. It is visible to the raiser and the CMO only.
2. The CMO receives an **action item** ("Forward query").
3. The CMO forwards. The message becomes visible to the recipient, and `forwarded_by_cmo_id` is stamped.
4. The reply follows the reverse route in the table.

### 7.4 Direct behaviour

The message goes straight to the recipient. The CMO is notified and has read access but no required action. Direct queries appear in the CMO's **watchlist** so nothing goes dark.

### 7.5 Query lifecycle

`OPEN → ANSWERED → RESOLVED` (or `CANCELLED`). An open query sets the relevant track or case to "blocked by query". A case cannot pass a stage gate while a query for that stage is open (for example T7 requires no open Legal queries).

### 7.6 Visibility

Every query message and attachment has `visibility = internal | external`. Vendor users only ever receive `external` items. Messages from Legal, PS and the CMO are `internal` by default; only messages the CMO or Technocrat explicitly address to the vendor are `external`. This is the most common leak in systems like this, so it has dedicated tests (section 16).

### 7.7 Queries page **[Decided 2026-12-11, Kyle]**

`/queries` (staff and vendor) lists every query the user takes part in, not only those waiting on them. The staff filters are All, To Answer, To Forward, Awaiting Response and Response Received. Sent and answered queries stay on the page; only those waiting on the user count in the sidebar badge. The list shows 25 at a time (Kyle, 2026-12-16), and the user's own queries are chosen before any limit applies, so another organisation's queries never push one off it. Staff reply in the row itself. A vendor's Reply opens the application with "Queries From the Ministry" moved to the top, tinted and open for typing, and Progress below it.

---

## 8. Authentication and authorisation

### 8.1 Two identity paths in one application **[Decided]**

| | MOH staff | Vendor users |
|---|---|---|
| Account source | Existing MOH directory (SAML2 or LDAP) | Local accounts in the application |
| Creation | Provisioned on first SSO login, role assigned by Admin | **Invite-only**, created by Admin or CMO; no self-registration |
| Password | None stored locally | Strong policy, hashed (Argon2id or bcrypt) |
| MFA | Required; at minimum when outside the Ministry network | **Mandatory**: a 6-digit code emailed at each sign-in; the ICT Super Admin uses TOTP plus recovery codes (Kyle, 2026-12-14) |
| Guard | `staff` | `external` |
| Organisation | MOH | Tied to one `organisations` row of type `VENDOR` |

The staff authentication driver hides the protocol (SAML2 or LDAP) behind one interface, so the application does not care which the Ministry's directory uses (Q1).

### 8.2 Account lifecycle (vendor users)

1. Admin or CMO creates the invite (email, organisation, role).
2. The user receives a single-use, time-limited link.
3. The user sets a password and enrols TOTP before first access.
4. Lockout after repeated failures; rate limiting on login routes.
5. Admin can disable an account immediately; sessions are revoked.

> **MFA-1 (built; method changed 2026-12-14, see below).** TOTP is mandatory for every account, staff and vendor, while local accounts are in use (`mfa.enforce`, default on; it may be off only when `APP_ENV=local`, and the app refuses to boot otherwise). `EnsureMfaEnrolled` sends a signed-in user without a confirmed authenticator to `/security/mfa/setup` (QR, secret key, 6-digit confirm). Recovery codes are shown once after confirmation, with a `.txt` download, and the user cannot continue until they tick "I have saved these codes". At login, the password step runs once (`AuthenticateOrChallenge`), then Fortify's challenge takes a code or a recovery code (each recovery code works once). The challenge is limited to 5 attempts a minute per login id and per session, and the session is regenerated after enrolment and after the challenge. Users cannot disable MFA: Fortify's management endpoints are refused, and Security settings only regenerate recovery codes (behind password confirm). `users.mfa.reset` (the ICT Super Admin only since 2026-12-03; see below) clears the authenticator, ends the user's sessions and forces re-enrolment. Audit events: `mfa.enrolled`, `mfa.recovery_regenerated`, `mfa.challenge_failed`, `mfa.recovery_code_used`, `mfa.reset_by_admin`. Security emails go out on enrolment, recovery-code use and admin reset.

> **[Decided 2026-12-14, Kyle] Email sign-in codes; the authenticator app is for the ICT Super Admin only.** A new permission `mfa.authenticator` (ICT Super Admin only; data migration `2026_12_14_000001`) decides the factor. Holders keep TOTP exactly as above (setup, recovery codes, Reset MFA). A holder without a confirmed app (newly granted, or after Reset MFA) gets an emailed code first, then setup: never the password alone. Everyone else, staff and vendor users (this replaces the 2026-12-09 rule that vendors sign in with a password alone), types a 6-digit code emailed after the password (`App\Accounts\LoginCodes`, table `login_codes`, sha256 of the code only). A code works once, expires after `mfa.email_code_minutes` (10), ends after 5 wrong tries, and a new code ends every earlier one. Send A New Code: once a minute, 5 per 15 minutes per account. The email ("Your Sign-In Code") is sent at once, not queued; if it fails the page says so (`mail.send_failed` audited). `/login/verify` shows the email-code page for these sign-ins (POST `/login/verify/email`, `/login/verify/email/resend`); such a sign-in cannot finish on the authenticator form. With `mfa.enforce` off (local only) no code is asked. Audit: `mfa.code_sent`, `mfa.code_verified`, `mfa.code_failed`, `mfa.code_expired_attempts` (counts only, never the code). Admin: the Users MFA column shows Email code, Authenticator or Not set up; the MFA filter and "Authenticator Not Set Up" counts cover authenticator holders only; Reset MFA is offered only for them. IT Health adds an Email code failures card. Real mail needs the Ministry's SMTP in `.env` (see `.env.example`).

> **IT-ADMIN (built, server side).** Accounts made in the UI start as `invited` (pending activation) and get a single-use, signed activation link (`user_invitations`, sha256 of the token only) that expires after `admin.activation.expire_hours` (48); a resend revokes the earlier link. Activation sets the password (app policy, plus a breached-password check behind `admin.passwords.check_breached`, default on, failing open on a server without internet); MFA enrolment is then forced at first sign-in. Staff accounts need `users.create`; vendor users `users.invite_vendor` (System Admin and the CMO) and an active vendor organisation. `system_admin` is never granted in the UI: `php artisan app:user-grant-admin` only, audited. The console (`/admin`) is 404 without `admin.access`; role change, disable and re-enable need a reason (stored in `admin_action_reasons`; audit rows carry `reason_id` and `reason_length`), and every admin action needs the password confirmed in the last 15 minutes. (Kyle, 2026-12-13: switched off for now, `admin.confirm_password` / `ADMIN_CONFIRM_PASSWORD`, default false; turn it on before go-live. The tests run with it on.) Role change and disable end the user's sessions; a role change emails them. Nobody changes their own role, disables themselves or resets their own MFA, and the last active `admin.access` holder cannot be disabled or demoted. Accounts with no case-work permission (System Admin, Auditor) get 404 on every case, document and query route. Audit rows carry a `request_id` (also sent as `X-Request-Id`); 403s and console or case-area 404s are audited as `access.denied`.

> **[Decided 2026-12-03] ICT Super Admin, MFA reset and Roles & Permissions.** The `system_admin` role is shown as **ICT Super Admin**. A lost phone goes to ICT: `users.mfa.reset` is held by the ICT Super Admin only and also needs `admin.access` (the CMO no longer resets vendor users' MFA; data migration `2026_12_03_000004`). A new permission, `users.grant_admin` (ICT Super Admin only), lets ICT give the ICT Super Admin role to a staff account, or take it away, in Admin > Users (create or Change Role), with the same reason, password confirmation, audit, session end and last-holder guard as any role change; `app:user-grant-admin` stays for the first one on a new server. This replaces "never granted in the UI" above. Admin > Roles & Permissions (`/admin/roles`, same access as Users) is a read-only matrix of what each role may do, with each role's account count linking to Users filtered by role; the matrix itself stays in `App\Enums\Role`, so it is changed by a release, not edited on screen. The sign-in code step moved from `/two-factor-challenge` to `/login/verify` (`fortify.paths`; route names unchanged).

> **[Decided 2026-12-13, Kyle] Super Admin acts as any user; staff may hold several roles.** The ICT Super Admin (`system_admin`) now also holds `case.view_all`, `cases.list` and `analytics.view` (reads every submitted case, the case list and Analytics; never drafts) and the new `users.switch`. It still does no case work on its own account: `CasePolicy::act` needs the action's permission. To do another role's work it uses **Act As This User** on a user's detail page (`POST /admin/users/{user}/switch`, password confirmed, `UserSwitch`): the session becomes that user's, a banner shows "Acting As …" with **Return To Super Admin** (`DELETE /switch`). It cannot act as itself, another holder of `users.switch` or `users.grant_admin`, or an inactive account, and switches do not nest. While switched, the acted-as user's profile, password and MFA routes are refused, and MFA enrolment and forced password change are skipped. Audit: `user.switch_started` and `user.switch_ended` (actor: the Super Admin); every row written while switched keeps the acted-as user as actor and adds `switched_by_user_id`, shown in the audit viewer as "Admin, acting as User". Accounts still land on IT Health. Change Role is now a set of checkboxes: a staff account may hold any number of staff roles (at least one); a vendor account holds only the Vendor role; only a Super Admin may tick ICT Super Admin. `user.role_changed` metadata: `old_role_ids`, `old_roles`, `new_role_ids`, `new_roles`, `sessions_ended`, reason. Data migration `2026_12_13_000001`. The "Accounts with no case-work permission (System Admin, Auditor) get 404" rule above now applies to the Auditor only.
>
> **[Decided 2026-12-16, Kyle] What the audit log is for.** Access, sign-ins, submissions, decisions, refusals and application failures. Draft bookkeeping is no longer written (`case.draft_saved`, `draft.type_changed`); `case.created` is still written once per draft because draft numbers (DRF-2026-019) are counted from it. The viewer hides all three unless the action itself is chosen (the log is insert-only, so old rows remain); `draft.deleted` and the rows or fields discarded at submission are kept. New: `app.error` (an unexpected error on a page or action: exception class, route name and method, never the message, the URL or typed text; at most 10 a minute for the same error on the same route) and `job.failed` (a background job that failed for good; failed emails stay `mail.send_failed`). Outcomes are Allowed, Denied and Failed. The ICT Super Admin's sidebar shows Administration only: no To Do, Application Requests, Queries or Analytics (display only; permissions are unchanged, and a second role with case work brings them back). While acting as someone, the banner, the account card and the message read "Name - Role": the Super Admin's own name and the role they act as ("Kyle Blackman - CMO"); the banner also says whose account it is.

> **[Decided 2026-12-16, Kyle] Slow pages are recorded.** A page over `ADMIN_SLOW_PAGE_MS` (1000) or with one database query over `ADMIN_SLOW_QUERY_MS` (500) writes one `app.slow` audit row after the answer is sent: route name, method, times and query count only, never an address, SQL or typed text. At most one per route every `ADMIN_SLOW_EVERY_SECONDS` (300); 0 switches a limit off. IT Health counts them over 7 days; the audit log lists them only when that action is chosen. Pages that show one case ask its access check once for that page (`CaseMemo`); every action still checks afresh.

> **[Decided 2026-12-16, Kyle] The menu stays in place between pages.** A page that uses `AppLayout` sets `Page.layout = withAppShell` (a unit test checks it). Page code is fetched ahead only for pages in the user's own menu; it carries no data. Analytics' charts are Inertia deferred props. While a letter is sent or a file checked, the case page asks for `flow` (and `documents`) alone (`StaffCaseDetail::REFRESHED`), after the same access check as the page.

> **[Decided 2026-12-13, Kyle] Admin screen redesign (design.md 6a).** Users: header counts (`summary.accounts`, `summary.mfa_missing`), Manage opens a drawer (`?manage={id}`, prop `managed`) with Change Role; saving from the drawer (`return=list`) redirects back to the list. New User: 8+4 layout with What Happens Next and a Role Access Preview; the invite expiry comes from `admin.activation.expire_hours`, the MFA badge from `mfa.enforce`, each role's permission labels from `Role::permissions()`. Audit log: `total` (events matching the filters), actor as `actor_name` / `actor_email` / `acting_by`. Roles & Permissions: client-side search, Show Role and Category filters. IT Health (Failures & Users): `tracking` (MFA gap, active users 7d of active, failures 24h), `failed_logins_by_day[].success` (successful sign-ins, `auth.login.success`) for the 7d/14d Sign-Ins & Failures chart, User Tracking doughnut (active vs quiet), and `watchlist` (queue jobs, email delivery, upload checks, lockouts and access denied). The detailed Security, Users and Operations card groups were replaced; anything they flag still appears in the Items Need A Look line.

### 8.3 Five-layer access model **[Decided]**

| Layer | Question answered | Implemented by |
|---|---|---|
| 1. Identity | Who are you, which organisation? | `users.user_type`, `org_id`, auth guard |
| 2. Role | What job do you do? | `spatie/laravel-permission` roles |
| 3. Permission | What actions can that job perform? | Permissions such as `query.forward`, `letter.generate` |
| 4. Policy | Can you do this **on this case, now**? | Laravel `CasePolicy`: permission + status + assignment/org |
| 5. Visibility | Which parts can you see? | `visibility` flag; simplified timeline for vendor users |

Layers 1-3 are static and seeded. Layers 4-5 are where most access bugs appear and carry the most tests.

### 8.4 Draft permission matrix

✔ = allowed (still subject to stage and assignment policy). **own** = only for their own organisation or assigned cases.

| Permission | Vendor | CMO Registry | CMO | Technocrat | CAB | Legal | PS Office | Admin | Auditor |
|---|---|---|---|---|---|---|---|---|---|
| Submit / resubmit request | own | | | | | | | | |
| Upload documents | own | ✔ | ✔ | ✔ | | ✔ | | | |
| Confirm hardcopy received | | ✔ | ✔ | | | | | | |
| Log intake (`case.intake`) | | ✔ | ✔ | | | | | | |
| Route to review (`case.route_to_review`) | | | ✔ | | | | | | |
| Give technical consideration | | | | ✔ | | | | | |
| Confirm funding | | | | | ✔ | | | | |
| Raise query to vendor | | | | ✔ | | | | | |
| Forward queries (via CMO) | | | ✔ | | | | | | |
| Prepare file (HE:8/2/50) | | | ✔ | | | | | | |
| Contractual confirmation | | | | | | ✔ | | | |
| Grant non-objection | | | | | | | ✔ | | |
| Generate and issue letter | | | ✔ | | | | | | |
| View case timeline | own (simplified) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | | ✔ |
| View audit log (`audit.view`) **[Changed by Kyle, 2026-12-07: ICT only]** | | | | | | | | ✔ | |
| Manage users and roles | | | | | | | | ✔ | |
| Configure routes and templates | | | | | | | | ✔ | |
| Reassign (`assignment.reassign`) / delegate **[Decided 2026-11-23: not the System Admin]** | | | ✔ | | | | | | |

This is a starting draft; the CMO's Office will change cells.

### 8.5 Delegation **[Decided]**

- A `delegations` record grants a **time-boxed, role-scoped, logged** copy of permissions to an acting officer. It expires automatically.
- Every delegated action records "acted as X on behalf of Y" in the audit log and the case transition.
- No "Acting CMO" role is ever created.
- The acting officer inherits the delegator's queue, and the handover is logged.

### 8.6 Authorisation rules

- **Check permissions, never role names**, in server code: `$user->can('query.forward', $case)`.
- Policies check **permission + case status + current holder or assignment**. Example: Legal can act only when the status is `WITH_LEGAL`.
- **Scope by assignment:** a role grants the *ability*, `case_assignments` grants *access to that case*. The CMO sees every case. (Whether all Technocrats see all cases, or only their unit's, is open: Q7.)
- **External isolation:** vendor users get a global scope on `org_id`, and cases use ULIDs, so cross-organisation access is impossible by construction and by ID guessing.
- Front-end permission flags (shared through Inertia props) only show or hide UI. **Every endpoint authorises independently.**

```php
// CasePolicy (excerpt)
public function forwardQuery(User $user, CaseFile $case, Query $query): bool
{
    return $user->can('query.forward')
        && $query->via_cmo
        && $query->status === QueryStatus::Open
        && ! $query->isForwarded();
}

public function grantNonObjection(User $user, CaseFile $case): bool
{
    return $user->can('case.grant_non_objection')
        && $case->status === CaseStatus::WithPs
        && ! $case->hasOpenQueriesFor('PS');
}
```

---

## 9. Data model

### 9.1 Entity overview

```mermaid
erDiagram
    ORGANISATIONS ||--o{ USERS : has
    ORGANISATIONS ||--o{ CASES : submits
    USERS ||--o{ DELEGATIONS : "from/to"
    CASES ||--o{ CASE_TRANSITIONS : records
    CASES ||--o{ CASE_ASSIGNMENTS : assigns
    CASES ||--o{ DOCUMENTS : holds
    CASES ||--o{ QUERIES : raises
    QUERIES ||--o{ QUERY_MESSAGES : contains
    CASES ||--o{ LETTERS : produces
    USERS ||--o{ NOTIFICATIONS : receives
```

### 9.2 Tables

| Table | Key columns | Notes |
|---|---|---|
| `organisations` | `id`, `name`, `type` (`MOH` / `VENDOR`) | Vendors are data: each vendor is a row of type `VENDOR`; no vendor is hard-coded |
| `users` | `id`, `org_id`, `user_type`, `auth_source` (`sso` / `local`), `mfa_enabled`, `status` | Spatie roles attach here |
| `delegations` | `id`, `from_user_id`, `to_user_id`, `role`, `starts_at`, `ends_at`, `created_by` | Acting officers |
| `cases` | `id` (ULID), `reference_no`, `file_no`, `org_id`, `category` (`pharm` / `non_pharm`), `status`, `current_holder_role`, `technical_track`, `funding_track`, `hardcopy_received_at`, `hardcopy_received_by`, timestamps | Core entity |
| `case_transitions` | `id`, `case_id`, `from_status`, `to_status`, `actor_id`, `acting_for_id`, `reason`, `created_at` | File tracking and timeline come from this table |
| `case_assignments` | `id`, `case_id`, `role`, `user_id`, `assigned_at`, `completed_at` | Powers "waiting on me" inboxes |
| `documents` | `id`, `case_id`, `version`, `type`, `path`, `sha256`, `scan_status`, `visibility`, `uploaded_by` | Versioned; private storage |
| `queries` | `id`, `case_id`, `type`, `raised_by_role`, `raised_to_role`, `via_cmo`, `status`, `due_at`, `resolved_at` | First-class entity |
| `query_messages` | `id`, `query_id`, `author_id`, `body`, `visibility`, `forwarded_by_cmo_id`, `forwarded_at`, `created_at` | Case-scoped "messaging" |
| `query_routes` | `from_role`, `to_role`, `via_cmo`, `active` | Routing rules as data |
| `notifications` | `id`, `user_id`, `case_id`, `type`, `channel`, `read_at`, `created_at` | In-app and email |
| `sla_policies` | `stage`, `role`, `warn_after_hours`, `escalate_after_hours` | Nullable at launch |
| `letters` | `id`, `case_id`, `template_id`, `verification_token`, `issued_at`, `issued_by`, `hardcopy_dispatched_at` | QR / URL verification |
| `audit_logs` | `id`, `actor_id`, `acting_for_id`, `action`, `subject_type`, `subject_id`, `ip`, `user_agent`, `created_at` | Append-only (see 13.4) |

### 9.3 Conventions

- Primary keys on externally visible entities are **ULIDs**, never sequential integers.
- All timestamps are stored in UTC and displayed in `America/Port_of_Spain`.
- Status columns are backed by PHP enums.
- `case_transitions` and `audit_logs` are insert-only.
- Soft-deleting cases is not allowed; use `WITHDRAWN` or retention rules (13.7). Submitted cases are never deleted. A vendor's own DRAFT can be deleted, and only through CaseEraser. dev:clear-cases (local and testing only) uses the same class.

### 9.4 Reference numbers

- `reference_no`: system-generated at submission (for example `NOR-2026-0142`: configurable prefix, year, running sequence; the prefix is never derived from a vendor name). The exact format is for the CMO's Office to confirm.
- `file_no`: the HE:8/2/50-style reference generated when the file is prepared. Whether this is a fixed series with a running number or entered manually today is open (Q5). Generate it in a transaction with a locked counter to avoid duplicates.

---

## 10. Document management

| Rule | Detail |
|---|---|
| Storage | Private disk, never publicly web-accessible |
| Access | Short-lived **signed URLs**, issued only after a policy check |
| Types and size | Allow-listed file types and size limits, enforced server-side |
| Scanning | Every upload scanned (ClamAV) by a queued job; file invisible to everyone but the uploader until `scan_status = clean` |
| Versioning | New upload of the same document type creates a new `version`; old versions stay |
| Integrity | `sha256` recorded on upload |
| Required documents | Per-category checklist (Pharm vs non-Pharm); submission blocked until complete |
| Visibility | Each document `internal` or `external` |

The list of required documents per category is a business input not yet supplied (Q9).

### 10.1 Hardcopy cover sheet

**Removed 2026-12-03 (Kyle).** There is no cover sheet (buttons, routes, page and tests are gone). The vendor's confirmation page (the submission receipt) keeps the large reference number and the instruction to write it on the hardcopy; Registry records the hardcopy against that reference.

### 10.2 Request letter

The vendor's request letter is generated as a PDF from the saved application (`App\Letters\RequestLetter`, Blade `letters/request`, dompdf). It follows the layout and wording of NIPDEC's paper letters. It is the request's print and export output.

- **Routes.** `GET /requests/{case}/letter.pdf` (vendor: own organisation, any status) and `GET /cases/{case}/letter.pdf` (staff: anyone who can view the case). Another organisation's case, a DRAFT for staff, and a type with no letter (old Pharm / Non-Pharm, no type chosen) return 404. Downloaded as `{reference} – {item}.pdf` (`Draft – {item}.pdf` before submission).
- **Audit.** Each export writes `case.letter_exported` with the audience, the draft flag, the letter kind and the count of appended documents. No letter text.
- **Appended documents [Decided 2026-11-25].** The vendor's current, external, clean documents (uploads are PDF only) follow the letter as its pages, in upload order, after the annex. qpdf does the merge (`App\Support\Qpdf`; path in `config/procurement.php` `letter.qpdf`, env `QPDF_PATH`). A draft's appended pages carry the watermark. A document qpdf cannot open (damaged, password-protected), or every document while qpdf is not installed, is listed under "/Attach (not appended)" instead. Nothing is stored: the merged file is built per download.
- **Drafts.** Dated today and watermarked "DRAFT – NOT SUBMITTED". A submitted letter is dated with the submission date (Port of Spain).
- **Vendor-safe.** The request as filled, the external clean documents and the vendor's own sign-off. No internal notes, review outcomes, CAB reasons, query messages or staff names, for any audience.
- **Section order [Decided 2026-12-03, replaces 2026-12-02].** 1. Purpose of Request · 2. Request for Quotations and Evaluation (a Tender Variation: Variation Requested) · 3. Procurement Background (3.1, 3.2, 3.3) · 4. Current Stock Position · 5. Clinical Importance · 6. Recommendation and Approval Requested. A section with nothing to show is left out and the numbers close up.
- **Nothing typed into the letter.** A value that was not entered leaves its sentence or table out; there are no placeholders. Sections and fields the type hides (§ RequestSections) are left out as the form leaves them out.
- **Letter kinds.** Tender Excess, Tender Variation, and Ad Hoc (`AD_HOC_EMERGENCY`, `AD_HOC_TENDER_UNABLE`, `AD_HOC_EMERGENCY_TENDER_UNABLE`, `AD_HOC_NOT_AWARDED`, `AD_HOC_EMERGENCY_NOT_AWARDED`, `AD_HOC_UNABLE_NOT_AWARDED`, `AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED`, `AD_HOC_VARIATION`, and the old single `AD_HOC`).
- **Emergency and Tender Unable to Supply together** (Kyle, 2026-12-14). The two Ad Hoc reasons are checkboxes; ticking both saves the type `AD_HOC_EMERGENCY_TENDER_UNABLE`, "Ad Hoc - Emergency/Tender Unable to Supply". It has the same documents, asks for what Tender Unable to Supply asks for, and reads as an emergency.
- **Ad Hoc choices [Decided 2026-12-16, Kyle; replaces the version of earlier that day].** One of four under the Ad Hoc card: Emergency and/or Tender Unable to Supply (checkboxes, one form), or Not Awarded, or Price Variation, or Other Variation (radio buttons). A tick clears the radio and a radio clears the ticks. Price or Other Variation is saved as `variation_kind` on `AD_HOC_VARIATION` ("Ad Hoc - Variation"). The types that joined a tick with Not Awarded stay for the applications that have them, but a draft cannot change to one; a draft that still mixes the two must choose again before it can be submitted. All use the same documents.
- **Ad Hoc, Not Awarded [Decided 2026-12-11, Kyle]; Price Variation and Other Variation under Ad Hoc too [Decided 2026-12-16, Kyle].** The form, review and letter have no Awarded Supplier or Orders section; Quotation Comparison stays. Anything entered there before the type was changed is discarded on submission.
- **Previous Ad Hoc Purchase [Decided 2026-12-16, Kyle].** On an Ad Hoc Price or Other Variation this section replaces Awarded Supplier and Orders. The vendor links one of their own organisation's Ad Hoc applications already sent to the Ministry (`case_requisitions.previous_case_id`; any other id is refused with one neutral message), uploads an earlier application as a PDF (purpose `previous_application`), or both; at least one is required [Assumption]. The linked application is never changed and nothing is copied from it. The letter names its reference; an uploaded one is appended like the other documents.
- **Other Variation under Ad Hoc [Decided 2026-12-16, Kyle]** uses the Change of Manufacturer/Country of Origin form without the awards and the orders: Details of Variation Requested (the supplier and the existing detail are typed), Assessment, Technical Evaluation and Recommendation, and Approval Sought. As on that form, Qty Requested is not asked for and quotations are optional. Its letter is the plain one, "Request for Variation of an Ad Hoc Purchase". Price Variation keeps the Ad Hoc form and letter.
- **Details of Variation Requested, Variation Type [Decided 2026-12-16, Kyle].** The manufacturer/origin form offers Change of Manufacturer, Country of Origin, Country of Manufacture and Brand, and Other (the vendor types what it is). Existing Detail is filled from the same column of the supplier's Awarded Supplier row (or the latest approved change); it is never typed for these four, and where the award has no value the form asks for it there. For Other the vendor types it. Price Variation offers the price types only.
- **Excess Quantity Required [Decided 2026-12-16, Kyle]** is the Tender Excess heading of the Quotation Comparison section. One quotation per awarded supplier, with no add or remove; Supplier is a list of the awarded suppliers, and choosing another swaps the two. The letter's annex keeps its title.
- **Special Purchase [Decided 2026-12-11, Kyle]** is the new name of "Special Request".

**Fixed parts.** Recipient block and salutation: `config/procurement.php` `letter.recipient` and `letter.salutation`. Letterhead: the organisation's `short_name` (large) and `name`; the logo slot (`organisations.logo_path`) is empty for now. Left band colour: `letter.band_colour`. Paper size: `letter.paper` (default Letter).

**Field mapping.** `{item}` = item description + strength + dosage form (a part the description already contains is not repeated). `{unit}` = unit of measure, lowercase in sentences. Quantities in sentences are written "words (figures)", e.g. "twenty-nine thousand nine hundred eighty-eight (29,988) each"; a quantity with a fraction is written in figures only.

| Letter part | Source on the form | Kinds |
|---|---|---|
| Date | `cases.submitted_at` (draft: today) | All |
| Subject | Type; item; DIN; Variation: the variation types of Details of Variation Requested | All (wording per kind) |
| Opening sentence | Quantity requested, unit, item, DIN; Variation: variation types | All (wording per kind) |
| Award sentence | Tender cycle start and end years; number of distinct awarded suppliers | All, when there are award rows |
| Award table | Awarded Supplier rows: supplier, manufacturer (country of origin in brackets), brand, quantity awarded + pack size (the unit of measure when the row has none), % awarded (whole number), unit cost, total (quantity × unit cost) | All, when there are award rows |
| Orders sentence and table | Orders Placed with Awarded Suppliers rows: supplier (from the award row), PO number, quantity ordered (+ pack size), date ordered, quantity delivered, outstanding (ordered − delivered), Delivery Date cell = the delivery note when entered, else "Delivered" + delivery date when fully delivered, else the status label | All, when there are orders |
| Order remarks [Decided 2026-12-11, Kyle] | The optional remarks line of an order row (`case_purchase_orders.remarks`, up to 255 characters) | All, when entered |
| Issues paragraph | Issues affecting the tender quantity | All, when entered |
| Clinical note | Clinical note | All |
| Variation choice on Ad Hoc [Decided 2026-12-16, Kyle] | Price Variation or Other Variation, one choice with Not Awarded; recorded on the request; Previous Ad Hoc Purchase replaces Awarded Supplier and the orders, and Other Variation adds the variation template's sections | Other Variation: the subject and the change sought |
| Variation table | Details of Variation Requested: type, existing detail, proposed detail, effective date / application P.O. | Tender Variation (always shown and required on the form, whatever the previous-request answer) |
| Cost Impact Summary [Decided 2026-12-10, Kyle] | Change of Price only, after the change sought: a table and the paragraph of Kyle's template, one per price change. Worked out, never stored (`App\Support\CostImpact`; the form shows the same live, the review and case pages the table). Original cost = Qty Awarded × Existing Detail; purchased to date = the supplier's Qty Ordered on the original tender orders (not tender excesses) × Existing Detail; remaining = the rest × Proposed Variation Detail. The prices and Qty Ordered stay free text and are read only when they hold exactly one number; otherwise the form and the review say what is missing, the vendor can still submit, and the letter leaves the part out. The difference reads "Additional Expenditure Variance" and the section can be collapsed on the form (Kyle, 2026-12-11) | Tender Variation (Change of Price) |
| Stock paragraph | Quantity on hand (or "no stock on hand"), stock location, average monthly consumption | Ad Hoc, Tender Excess |
| Expiry table | Stock batches: expiry date (and quantity, where an old batch has one) | Ad Hoc, Tender Excess |
| RFQ paragraph | RFQ sent to; number of quotations with a supplier | Ad Hoc, Tender Excess |
| Not-considered reasons | Each quotation not considered, with its reason | Ad Hoc, Tender Excess |
| Recommendation [Decided 2026-12-15, Kyle: any number of quotations may be recommended] | Each recommended quotation's supplier; the Qty Recommended (else the Qty (Bid)) added up; the Total Price at that quantity (subtotal + VAT) added up | Ad Hoc, Tender Excess (wording per kind) |
| Price comparison | Tender price, previous price | Tender Excess only |
| Lead time | The recommended quotation's lead time | Ad Hoc, Tender Excess |
| Sign-off | Organisation name (capitals); the submitter's name, job title (`users.job_title`) and division (`users.division`) | All |
| /Attach (not appended) | Only a current external, clean document that could not be appended as pages: file name and category | All |
| Appended pages | Every other current external, clean document, in upload order, after the annex | All |
| Quotation Comparison Sheet (annex page) | Every quotation with a supplier: quantity, unit price, subtotal, VAT, total price, ex stock (the quantity available from stock), lead time, brand, manufacturer, country of origin, remarks, status (Recommended / Considered / Not considered) | Ad Hoc, Tender Excess |
| Running header (pages 2+) | "Page n – {item} – DIN {din}" | All |
| Footer | Organisation name, the submitter's division ("Pharmaceutical Division" while none is stored), organisation address / phone / email | All |

---

## 11. Notifications

**Unit emails [Decided 2026-12-03, Kyle].** When a case moves to a staff unit, every active member of that unit is emailed: "Case {ref} ({item}) is now with {unit} and needs your action.", with a link to the case. These are the existing stage emails (case submitted, review requested, sent to Legal, sent to the PS Office, returned to the CMO, non-objection granted) with that sentence first. Vendor alerts are unchanged. Development: `MAIL_MAILER=log` (in `.env.example`) writes mail to the log; Mailpit (http://localhost:8025, SMTP on port 1025) is optional for seeing them as emails.

**CMO's Office copied on everything [Decided 2026-12-04, Kyle].** The CMO's Office is copied on every staff case notification (bell and email), so nothing moves without them knowing. `NotificationSubscriber::send()` adds the copy: the same notification, marked `cmoCopy`, to every CMO user not already a recipient (a CMO who is the direct recipient gets it once, as the recipient). The copy always goes by bell and email, even where the notice is Info for its own recipients (Info notices the CMO receives directly keep their own channels). A line addressed to the recipient is reworded for the copy ("is now with {unit}.", "A query on this case has reached a desk"). A review-unit assignment copies the CMO once per round, not once per member. Not copied: vendor notifications, account and security notices, infected-upload notices. The CMO's own retraction line stands in for the copy on a retraction. The person who acted on a query message is never copied on it.

### 11.1 Channels

- **In-app:** notification bell and inbox. Polling is acceptable for the MVP; websockets (Laravel Reverb) can follow.
- **Email:** queued, template-based.

### 11.2 Events **[Decided 2026-11-21]**

Two kinds. **Action**: in-app and email. **Info**: in-app only. A notification is a pointer: the "Needs my action" queue is still derived from case state and assignments, never from notifications. Recipients are resolved by assignment or permission (the active assignee holding the stage permission, else every active holder), never by role name; query recipients come from the query's route (`query_routes`).

| Event | Recipient | Kind |
|---|---|---|
| Case submitted | Intake (`case.intake`), CMO. Never the PS Office | Action |
| Hardcopy received | CMO | Info |
| Technical review outcome recorded | CMO | Info |
| Funding confirmed / not confirmed | CMO | Info |
| Both gates met (technical favourable, funding confirmed; the hardcopy is not a gate since 2026-12-07) | CMO | Action ("Ready to prepare file") |
| Query held on a via-CMO route (**forward required**) | CMO's desk (`query.forward`) | Action |
| Answer to a via-CMO query held (forward response) | CMO's desk | Action |
| Direct Technocrat–vendor query opened or answered | CMO's desk (watchlist) | Info |
| Returned to CMO (names Legal or the PS Office) | CMO | Action |
| Legal confirmed (file now with the PS) | CMO | Info |
| Non-objection granted | CMO | Action ("Issue letter") |
| Vendor withdrew a submitted case | CMO | Info |
| Assigned for technical review / funding confirmation requested | The named assignee | Action |
| Query reached your desk (direct, or forwarded by the CMO) | That desk's officers on the case, plus the officer the CMO named | Action |
| Your query was answered (direct, or forwarded back by the CMO) | The raiser | Action |
| File received (`WITH_LEGAL`, `WITH_PS`) | The assigned officer, else every holder of `legal.confirm` / `nonobjection.grant` | Action |
| Case aging past threshold (Phase 3) | Holder, CMO | Not built |

Every staff row above is also copied to the CMO's Office (Kyle, 2026-12-04, above).

**Vendors receive only these notifications**, in-app and email, each one fixed sentence, sent to the user who submitted the case only:

| Event | Wording |
|---|---|
| The application was submitted or re-submitted (Kyle, 2026-12-16) | "Your application {ref} was received by the Ministry." |
| An external query is made visible to the vendor (direct, or after the CMO forwards) | "You have a new query on {ref}. Log in to respond." |
| The vendor's own response was submitted | "Your response on {ref} was sent to the Ministry." |
| Case enters `NON_OBJECTION_GRANTED` | "Non-objection has been granted for {ref}." |
| Case enters `REJECTED_FINAL` | "Your application {ref} was not approved. Log in for details." |

Vendors get nothing for any other event (no hardcopy-received or letter-issued notice). Security emails (password reset or change, account activation) are separate.

> **[Decided 2026-12-16, Kyle] New-device sign-in email.** Anyone who signs in on a browser their account has not used before gets an email with the time and the kind of browser. The browser remembers the accounts in an encrypted cookie (`known_device`, 400 days, renewed at each sign-in); clearing cookies or a private window counts as a new device. Act As is not a sign-in and sends nothing.

> **[Decided 2026-12-17, Kyle] Branded account emails.** The activation and sign-in code emails share one frame (`resources/views/emails/layout.blade.php`): the Ministry's navy header, a teal line and a pill, and a tinted footer. Each also has a plain text copy. The sign-in code email has no link.

> **[Decided 2026-12-17, Kyle] Sign-in page redesign.** A split screen (`resources/js/layouts/auth/sign-in-shell.tsx`), shared by the forgot, reset and confirm password, verify email and sign-in code pages. The status pill is checked by the server (`SystemHealth::operational`: database, queue, upload scanner; yes or no only). One login form for everyone, staff and vendors, with no account type switcher (Kyle, 2026-12-19). No "Remember me" (FIX-1 stands). The photo behind the card is `public/brand/sign-in.webp` when it exists.

### 11.3 Rules

- Notifications to vendor users contain **no internal content**. They state that something needs attention and link to the portal; they never quote internal messages.
- The in-app row holds only the case id, reference, event code, kind, title and link: never message bodies, query text, reasons or document names. Opening the link re-runs the normal access checks. Opening a case marks the user's notifications for that case read.
- Notifications are dispatched only after the action's transaction commits; a rolled-back action sends nothing.
- Email sends are queued and retried; failures are logged and visible to Admin.
- Per-user preferences are a later enhancement.

---

## 12. CMO dashboard and role dashboards

### 12.1 Principle **[Decided]**

The CMO is the router and gatekeeper, so the dashboard is an **action-first inbox with a pipeline view**, not a chart page. The first question is "what is waiting on me, and what is stuck with someone else?"

### 12.2 Components

| ID | Component | Content | Phase |
|---|---|---|---|
| A | **Needs my action** queue (core) | Rows by type: new submission, query to forward (no hardcopy-pending rows since Kyle, 2026-12-07; the hardcopy is recorded in Next Step only), returned to CMO, gate passed, non-objection granted; case ref, category, age in stage, one primary button; oldest first | 1-2 |
| B | Pipeline by stage | Counts per status; click for filtered list | 1-2 |
| C | Gate tracker | Per In Review case: ticks for Technical, Funding, Hardcopy, plus owner of the blocker | 1-2 |
| KPI | KPI strip | Awaiting me, aging, open queries, letters pending, average turnaround | 1-2 |
| D | Query monitor | Open queries by type and holder, age, last activity; read-only watchlist of direct Technocrat–vendor queries | 2 |
| E | Stuck and aging cases | Grouped by current holder; configurable thresholds; **Nudge** button (logged) | 2-3 |
| F | Workload by officer | Open cases per officer; link to reassign/delegate | 3 |
| G | Outbound letters | Awaiting generation, issued, hardcopy dispatched | 3 |
| H | Metrics tab | Average days per stage, throughput, query rate, return rate, Pharm vs non-Pharm | 3 |

**To Do [Decided 2026-12-11, Kyle].** The To Do list has a Priority column ("Not Set" until the CMO sets one) and two orders: Most Recent First (default) and Longest Waiting First. Answering "Hardcopy Received?", uploading the hardcopy and setting the priority save in place, without reloading the page.

**Non Objection Granted Letter [Decided 2026-12-11, Kyle].** Vendor sidebar page (`/letters`, `letters.index`, `case.submit`): the organisation's own applications with a granted non-objection, latest letter first, with View and Download Letter. They also stay in Requests.

**History [Decided 2026-12-16, Kyle].** Vendor sidebar page (`/history`, `history.index`, `case.submit`): one list, newest first and grouped by day, of what the vendor's own organisation did on its applications (`audit_logs`, fixed labels), the signed-in user's own notifications, and the organisation's applications that completed (letter issued, or not approved). Filters: by kind (All, Actions, Notifications, Completed), by activity (Applications Submitted, Queries Received, Replies Sent, Documents, Drafts Deleted, Retracted Or Withdrawn, Printed Or Downloaded), by application, and a search. The Ministry's actions and people are never shown. Every row is one event; starting, saving and changing the type of a draft are not shown [Changed 2026-12-16, Kyle: no collapsed rows]. Date filter: From Date and To Date (Port of Spain days), applied to the list, the counts and the links. One filter card holds the search, the event types, the dates and the four tabs; Filter By Application lists submitted or named applications first, then the unnamed drafts. A draft shows a number such as DRF-2026-019: the organisation's drafts of that year in the order created, counted from `audit_logs`, not stored.

All metrics derive from `case_transitions` and `queries` timestamps; no extra capture is needed.

### 12.3 Design notes

- Default aging thresholds are configurable (starting point: 5 and 10 business days) and are tuned from real data. Show **age** first; add "overdue" flags only once baselines exist.
- **Nudge** is a templated reminder logged in the audit trail. Agree tone and frequency with stakeholders before enabling it for the PS Office.
- Build B, E and H from database views or cached aggregates refreshed by a queued job every few minutes.
- The dashboard is a **configurable widget layout per role**; the same widgets with different filters serve Technocrat, CAB, Legal and PS home screens.
- Delegation applies: an acting officer inherits the queue.

**Time With Each Unit [Decided 2026-12-03, Kyle, Group G: PS Analytics].** A section of the Analytics page (route `analytics`: CMO and PS Office, `analytics.view`), computed on the server only by `App\Analytics\UnitDwell`. It shows a bar chart of the average days per case with each unit (CMO's Office, Technocrats, CAB, Legal Unit, PS Office, vendor-held queries), longest first, with the median beside it; KPI tiles for the slowest unit, the average days from submission to decision and the cases counted; and the 10 longest single stays (reference, item description, unit, days). Filters are query-string values, validated on the server and applied with an Inertia partial reload: submitted from and to (Port of Spain dates) and request type (procurement type). Days are calendar days in Port of Spain. Where the days come from: the CMO's Office, Legal and the PS Office use status stays from `case_transitions` (`FileTracking::stays`). Technocrats and CAB use their `case_assignments` rows (purpose technical or funding, whatever the user_id, so whole-unit rows count), and overlapping rows are joined. Vendor-held time runs from when a query raised to a vendor reaches the vendor (raised, or forwarded by the CMO) until the vendor's first reply, the close or the cancellation. A decision is the first move to Non-Objection Granted or Rejected (Final). No SLA colours. The Analytics page's charts are drawn with Chart.js (Kyle, 2026-12-11).

---

## 13. Security architecture

The system is public-facing, so these controls are Phase 1 scope.

### 13.1 Perimeter

- TLS only; HSTS and standard security headers.
- Reverse proxy or WAF in front of the application, with rate limiting and bot protection on authentication routes.
- Consider restricting `/admin` routes by IP or VPN.

### 13.2 Authentication and sessions

- Mandatory MFA for vendor users; MFA for staff at least when outside the Ministry network.
- Account lockout, login rate limiting, session timeout, re-verify MFA for sensitive admin actions.
- Separate guards and route groups for staff and external users.

### 13.3 Authorisation and isolation

- Server-side policy checks on every endpoint.
- Global `org_id` scope for vendor users plus ULIDs.
- Policy tests for every role × status × action (section 16).

### 13.4 Audit logging

- **Append-only** `audit_logs`: the application's database user has `INSERT` and `SELECT` only on this table.
- Logged: logins and failures, role and permission changes, delegations, transitions, forwards, document uploads and downloads, letter generation, configuration changes, exports.
- Each entry carries actor, acting-for (if delegated), IP and user agent.

### 13.5 Data protection

- Encrypt storage at rest and database backups.
- Signed, short-lived download URLs.
- Check whether Trinidad and Tobago data protection legislation affects what is stored about suppliers and procurements (Q10).

### 13.6 Letters and signatures

- Letters carry a verification token or QR resolving to a public page that confirms authenticity without exposing case content.
- **Digital signing is not part of launch** **[Decided]**. Confirm the legal position (for example the Electronic Transactions Act and Ministry policy) before replacing the signed hardcopy letter.

### 13.7 Retention and recovery

- Government records have retention rules; confirm periods with Ministry records management (Q11) and implement as configuration.
- Automated backups with **restore tests** on a schedule, plus a minimal disaster-recovery plan.

### 13.8 Assurance

- Dependency scanning in CI.
- Vulnerability scan and penetration test **before go-live** (this system is public-facing).
- Uptime and error alerting from day one.

---

## 14. System architecture and technology stack

### 14.1 Stack **[Decided where stated; otherwise recommended]**

| Concern | Choice |
|---|---|
| Application | Laravel, Inertia.js, React |
| MFA | Laravel Fortify (TOTP and recovery codes) |
| Roles and permissions | `spatie/laravel-permission` |
| Audit | Custom `audit_logs` table (or `spatie/laravel-activitylog` if it meets the append-only requirement) |
| Database | MySQL or PostgreSQL |
| Queues | Redis or database driver (notifications, scanning, PDFs, aggregates) |
| Storage | Private disk with signed URLs |
| Malware scanning | ClamAV via queued job |
| PDF generation | DomPDF or Browsershot (letters, cover sheets) |
| Staff SSO | SAML2 or LDAP driver behind a common interface |
| Real-time (later) | Laravel Reverb |

### 14.2 Logical components

```mermaid
flowchart LR
    VENDOR[Vendor users] --> WAF[Reverse proxy / WAF]
    STAFF[MOH staff] --> WAF
    WAF --> APP[Laravel app: Inertia + React]
    APP --> WF[Case / workflow engine]
    APP --> Q[Query management]
    APP --> DOC[Document service]
    APP --> NOTIF[Notification service]
    APP --> AUDIT[Audit log]
    APP --> LET[Letter generation]
    APP --> DASH[Dashboards / reports]
    APP --> DB[(Database)]
    DOC --> STORE[(Private storage)]
    DOC --> AV[ClamAV]
    NOTIF --> MAIL[Email]
    APP --> SSO[MOH directory: SAML2 / LDAP]
    APP --> QUEUE[(Queue workers)]
```

### 14.3 Module responsibilities

1. **Case / workflow engine:** statuses, transitions table, guards, assignments (6).
2. **Query management:** routing table, forwarding, threads, visibility (7).
3. **Document service:** upload, scan, version, serve (10).
4. **Notification service:** events, channels, templates (11).
5. **Audit log:** append-only record of actions (13.4).
6. **Letter service:** template to PDF, verification token (13.6).
7. **Dashboard and reporting:** widgets, aggregates, exports (12).
8. **Admin module:** users, roles, routing, templates, SLA settings, delegation.

### 14.4 Environments

Development, staging with anonymised data and production. Infrastructure choice (for example MOH-hosted Windows Server/IIS, or a cloud host) is open (Q6 follow-up) and affects queue, scanner and backup setup.

---

## 15. Non-functional requirements

Targets below are **proposed starting points**, not agreed service levels.

| Area | Requirement |
|---|---|
| Availability | Business-hours availability prioritised; maintenance windows outside working hours |
| Performance | Dashboard and list pages respond in under 2 seconds for the expected case volume; uploads handled asynchronously |
| Scalability | Designed for the volume of vendor requests; volume to be confirmed (Q12) |
| Auditability | 100% of status changes and permission changes logged |
| Accessibility | Keyboard-operable, labelled controls, sufficient contrast (target WCAG 2.1 AA) |
| Browser support | Current versions of Chrome, Edge, Firefox; responsive down to phone width |
| Time zone | Stored UTC, displayed `America/Port_of_Spain` |
| Backups | Daily at minimum; restore tested on a schedule |
| Observability | Error tracking, uptime monitoring, queue failure alerts |
| Maintainability | Permission matrix and routing table versioned in the repository (seeders/migrations) |

---

## 16. Testing strategy

| Layer | What is tested | Approach |
|---|---|---|
| Policy tests | Role × status × action → allow/deny | Table-driven (Pest/PHPUnit data providers); highest priority |
| Transition tests | Every row of the transitions table, and every illegal transition | Feature tests on `CaseTransitionService` |
| Gate tests | Each missing-condition combination blocks T4 | Exhaustive 2³ combinations |
| Routing tests | Each row of `query_routes`; via-CMO message invisible until forwarded | Feature tests |
| Visibility tests | Vendor users never receive `internal` messages, documents, or notification content | Feature tests on every read path |
| Isolation tests | A vendor user in org A cannot read org B's case by ID, list, search or download | Feature tests |
| Auth tests | MFA required, lockout, invite expiry, disabled-account session revocation | Feature tests |
| Upload tests | Type/size limits, unscanned files hidden, infected files rejected | Feature tests with the EICAR test file |
| Delegation tests | Expiry, scope, audit attribution | Feature tests with time travel |
| Audit tests | Append-only enforced at database permission level | Integration test against DB user |
| End-to-end | Happy path and each query loop | Browser tests |
| Security | Dependency scan in CI; pre-go-live pen test | CI plus external test |
| UAT | Walkthrough with CMO's Office using real scenarios | Scripted sessions |

---

## 17. Delivery plan

### 17.1 Phases

| Phase | Scope | Outcome |
|---|---|---|
| **1: Core and hardening (MVP)** | Auth and MFA, orgs/users/roles, case submission, documents with scanning, state machine skeleton with audit log, case timeline, email notifications, WAF/rate limiting/hardening basics, CMO action queue, pipeline, gate tracker, KPI strip | Replaces email for the happy path, safe to expose |
| **2: Queries and gates** | Query loops (Technical, Legal, PS), routing table, via-CMO forwarding, gate validation, in-app notifications, hardcopy QR cover sheet and receipt, query monitor | Covers all four diagram tabs |
| **3: Control** | SLA timers and escalation (from collected baselines), delegation, role dashboards, stuck cases and Nudge, workload, letter generation with verification, reports and export | Management visibility |
| **4: Production hardening** | Penetration test fixes, retention policy, backup and restore drills, vendor org admin | Production-ready |

> Security hardening is in Phase 1, not Phase 4, because the system is public-facing. Phase 4 covers verification and operational maturity.

### 17.2 Before building

1. Confirm open questions Q2-Q5 with the CMO's Office, since they affect the transitions table.
2. Review the **transitions table** (6.5) and **permission matrix** (8.4) with stakeholders. Get written sign-off.
3. Run one session with the CMO's Office on the future-state process before freezing the state machine. The diagram is labelled "current state"; digitising an inefficient process locks it in.

### 17.3 Phase 1 starter task breakdown

1. Scaffold the Laravel + Inertia + React project; CI with tests and dependency scanning.
2. Staff SSO driver and local external auth with Fortify MFA.
3. Organisations, users, roles and permissions; seeders from the matrix.
4. Case model, statuses enum, `case_transitions`, transition service skeleton.
5. Submission flow: draft, documents, required-document checklist, submit.
6. Document upload with private storage, signed URLs, ClamAV job.
7. Audit log with restricted database privileges.
8. Case timeline view (staff full, vendor simplified).
9. Email notifications via queue.
10. CMO dashboard: action queue, pipeline, gate tracker, KPIs.
11. WAF, rate limiting, security headers, session policy.
12. Policy and isolation test suite.

### 17.4 SLAs

No SLAs exist. After 4-6 weeks of live timestamps, review per-stage durations and set SLA values in `sla_policies`. Enable warnings first, escalations later.

---

## 18. Open questions and risks

### 18.1 Open questions

| # | Question | Owner | Impact |
|---|---|---|---|
| Q1 | Is the staff directory AD/Entra (SAML2/OIDC possible) or LDAP only? | MOH ICT | Choice of auth driver only |
| Q2 | When Technocrats answer a Legal or PS query, does the answer return via CMO? (Assumed yes.) | CMO's Office | Routes and transitions T11/T12/T17 |
| Q3 | Can a PS rejection end the case (`REJECTED_FINAL`), or does it always loop to the CMO team? Is the vendor notified of a final rejection, and can it resubmit? **Answered in part (Kyle, 2026-12-04):** a vendor may retract and re-submit until the PS decides (same case, same reference, status `Retracted`; T18/T19, 6.5). Still open: whether a final rejection can be re-submitted. | CMO's Office, PS | T16, resubmission path |
| Q4 | Who can mark hardcopy received: Registry only, or any CMO staff? | CMO's Office | Permission `hardcopy.confirm` |
| Q5 | Is the HE:8/2/50 file number a fixed series with running number, or entered manually? | CMO's Office | Number generator |
| Q6 | How many NIPDEC users, and does NIPDEC have an IT team or identity provider? | NIPDEC | Account model, future federation |
| Q7 | Are DID and CFDD separate Technocrat queues or one pool? | CMO's Office | Assignment scoping |
| Q8 | Can the PS delegate non-objection to a deputy, or only file preparation? | PS Office | Delegation rules |
| Q9 | What is the required-document list for Pharm and non-Pharm requests? | CMO's Office | Submission validation |
| Q10 | Does T&T data protection legislation constrain stored supplier or procurement data? | MOH Legal | Data handling |
| Q11 | What retention periods apply to these records? | Records management | Retention configuration |
| Q12 | Expected volume of cases per month? | CMO's Office | Capacity, aggregate design |
| Q13 | Can Technocrats see CAB funding details or only confirmed/not confirmed? Does Legal see the whole case or only the prepared file? | CMO's Office | Visibility rules |
| Q14 | Is there an urgent or emergency procurement path that should jump the queue? Are cases prioritised by value? | CMO's Office | Priority field |
| Q15 | Who may reassign a case when an officer is away: CMO only, or unit heads too? | CMO's Office | Permission `assignment.reassign` |
| Q16 | Does the CMO personally work the queue, or does a registry clerk or deputy? | CMO's Office | Default dashboard view |
| Q17 | Hosting: MOH-hosted (IIS/Windows Server) or cloud? Is the system reachable from the public internet directly or through a managed gateway? | MOH ICT | Deployment, scanner, queues |
| Q18 | The source diagram says "Pharm and non-Pharm" supplies. Is this system for drugs only, or does it also cover non-pharmaceutical medical supplies? | CMO's Office | Category field, required documents (Q9), reporting |

### 18.2 Risks

| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| Role/permission cells change after build | High | Medium | Matrix as seed data; policy tests; sign-off before coding |
| CMO remains a bottleneck for via-CMO routes | High | High | Routing table lets the business relax routes; dashboard surfaces forwarding backlog; delegation |
| Digitising a poor process locks it in | Medium | High | Future-state session before freezing the state machine |
| Public exposure attracts attacks | Medium | High | Phase 1 hardening, WAF, MFA, pen test before go-live |
| Hardcopy and digital copy mismatch | Medium | Medium | QR cover sheet; hardcopy gate |
| Internal content leaked to a vendor | Low | High | Visibility flag on every item; dedicated tests; sanitised notifications |
| User adoption: staff keep using email | Medium | High | Role dashboards; CMO sponsorship; run parallel with email for a defined period |
| Single developer capacity | Medium | Medium | Small shippable phases; strict scope control |

---

## 19. Glossary

| Term | Meaning |
|---|---|
| **NIPDEC** | The vendor that submits non-objection requests to the Ministry today. In the system it is ordinary data: one `organisations` row of type `VENDOR` |
| **Vendor** | An external organisation (`organisations.type = VENDOR`) whose users submit requests; vendors are data, never hard-coded |
| **Non-objection** | The Ministry's formal clearance for a procurement to proceed |
| **CMO** | Chief Medical Officer; the Office of the CMO is the central coordinator |
| **Technocrats (DID / CFDD)** | MOH technical reviewers |
| **CAB** | Cost and Budgeting; confirms funding availability |
| **Legal Unit** | MOH legal reviewers; confirm contractual aspects |
| **PS** | Permanent Secretary; grants or withholds non-objection |
| **Gate** | The three conditions that must hold before the CMO prepares the file |
| **Hardcopy** | The physical copy of the application that must accompany the digital submission |
| **HE:8/2/50** | Format of the file reference generated when the file is prepared |
| **Case** | One non-objection request and its full history |
| **Query** | A tracked question between parties on a case |
| **Via CMO** | A route where the CMO must forward the message before the recipient sees it |
| **Direct** | A route where the message goes straight to the recipient and the CMO is only notified |
| **Delegation** | A time-boxed, logged grant of a role's permissions to an acting officer |
| **Policy** | A Laravel authorisation class that checks permission, case status and assignment |
| **ULID** | Non-sequential unique identifier used for externally visible records |
| **SLA** | Service-level agreement; none exist yet |

---

*End of document. Version 0.1, to be revised after stakeholder review of sections 6.5, 8.4 and 18.*
