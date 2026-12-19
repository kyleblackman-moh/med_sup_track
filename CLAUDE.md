# NIPDEC Non-Objection Request System

MOH (Trinidad and Tobago) web app that digitises the non-objection process for
medical procurement: vendor → CMO → Technocrats + CAB → Legal → PS → letter.
Laravel 12, Inertia, React (TypeScript), Tailwind 4, daisyUI 5, SQL Server, Pest.

Full specification: docs/spec.md (state machine, permission matrix, data model,
open questions). UI rules: the daisyui-blueprint MCP first, then design.md. Read
the relevant section before changing workflow, permissions or screens.

## Hard rules (never break these)
- Tests: Pest with DatabaseTransactions only. There is no test database; do not suggest one. Never run or suggest migrate:fresh, migrate:reset, db:wipe or RefreshDatabase.
- Never run migrate:rollback unless `php artisan migrate:status` shows the target migration as Ran. Prefer `--pretend`.
- SQL Server: no restrictOnDelete() (default NO ACTION is correct); no hard deletes and no cascades.
- Never edit .env, never push with force, never install a package without asking Kyle.
- Out-of-scope case access returns 404, never 403. (A missing permission or a terminal status returns 403.)
- User-typed text (reasons, notes, instructions) never goes into an audit payload. Store flags and lengths; the text lives in its own table.
- SLA UI (targets, timers, "at risk") is built as Blueprint specifies. Targets come from `sla_policies` via the server, never hard-coded; a step with no policy shows age only.
- Stage commits by explicit path. Never git add -A or git add . Leave package-lock.json and design.md unstaged unless Kyle says otherwise.
- PowerShell commands given to Kyle: plain single-line, no angle-bracket placeholders, no "PS C:\>" prefix.
- Shared Inertia props: never add keys under `can`; page props named `can` override shared ones.

## Rules for every change
- Vendors are data (`organisations.type = VENDOR`). Never hard-code a vendor name, id or prefix.
- Every status change goes through `CaseTransitionService`; rules live in
  `app/Workflow/TransitionRules.php`. No controller sets `status` directly.
- Server code checks permissions, never role names. React never checks roles or
  `user_type`; shared `can` flags only show or hide UI. Every endpoint authorises itself.
- Access = permission + case status + assignment (`CasePolicy::act`). Vendor users are
  scoped to their org; staff never see DRAFT cases; external IDs are ULIDs.
- Vendors never receive internal content (messages, documents, notification text).
- `case_transitions` and `audit_logs` are insert-only. Submitted cases are never deleted. A vendor's own DRAFT can be deleted, and only through CaseEraser. dev:clear-cases (local and testing only) uses the same class. No soft deletes. Closed and withdrawn are statuses.
  Exception (Kyle, 2026-12-14, before go-live): a user, every case they touched (whole cases) and
  their audit rows may be deleted, never in production, and only through `App\Accounts\AccountEraser`
  (Delete Permanently, Delete Test Accounts).
- Store UTC; display `America/Port_of_Spain`.
- Hardcopy received means `hardcopy_received_on IS NOT NULL`, read through
  `ProcurementCase::hardcopyReceived()`. The three hardcopy columns are all set or all null.
- Gate (IN_REVIEW → READY_FOR_FILE): technical favourable AND funding confirmed AND hardcopy received.
- Statuses marked [Assumption] or open questions (spec §18) need the CMO's Office: don't decide them in code.

## UI
- All UI work goes through the daisyui-blueprint MCP (.mcp.json): setup expert → rules enforcer → creative director + page architect (new pages) → component syntax expert → quality inspector. If its tools are unavailable, stop and tell Kyle.
- Blueprint dictates the UI: layout, components, styling, copy patterns, states and page architecture. Where design.md or any UI rule here disagrees, Blueprint wins; update design.md to match. The data rules above still decide what each user may see (vendor isolation, permissions) and where values come from (server-sent tones, sla_policies).
- Theme tokens only (daisyUI semantic colours from the "moh" theme): no hex, font or radius values in components.
- Badge tone comes from the server (`status_tone`); React maps tone → classes.
- Page props may be named `can` for page-level action flags (existing convention). Never add keys to the shared `can`; nav-only flags live under `nav`.
- Buttons go at the end: every form and case action panel ends with a footer row holding its buttons (secondary first, primary last). Case actions use `components/cases/action-panel.tsx`. Headers may show status only.
- Every word starts with a capital in headings and short lines (Kyle, 2026-12-07): titles, labels, buttons, tabs, status pills, column headers, stat titles and short count or summary lines ("1 Task To Complete, Most Recent First"). Use the `capitalize` utility (CSS only; server strings stay as they are). Full sentences (help text, errors, paragraphs) and user-entered data (item descriptions, names) stay as written.
- Pages are full width beside the drawer: no centred `max-w-*` page wrappers; page padding `px-4 py-4 lg:px-6`.
- Motion is subtle and `motion-safe:` only, built from Tailwind `transition` and `starting:` utilities (no authored `@keyframes`).

## Design
- Order of authority for UI: the daisyui-blueprint MCP, then design.md, then design-system/medprocurement/MASTER.md (the vendor section's digest of design.md). Where they disagree, Blueprint wins; update design.md and MASTER.md to match.
- Reuse existing components before creating new ones. No duplicate components just to restyle.
- Colours, radii and sizes come from the daisyUI "moh" theme in resources/css/app.css. Never introduce new colours, fonts, spacing or radius values in components; change the theme (and design.md) first.

## Working rules
- Ask Kyle before installing any package.
- Before finishing: `php artisan test` (or the relevant `--filter`), `npx tsc --noEmit`,
  `npx eslint resources/js`, `npx prettier --check resources/`, and run Pint only on
  files you changed: `vendor/bin/pint path/to/file.php`.
- `npm run build` deletes `public/hot`; restart `npm run dev` afterwards.
