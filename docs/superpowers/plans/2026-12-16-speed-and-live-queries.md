# Speed And Live Queries Plan

**Goal:** Pages stay fast as the data grows, and a new query message appears on the other person's open page within about 5 seconds, without a reload.

**Status:** Stage 1 is built, and stage 2's code is built; the rest is not. Live queries (stage 6) agreed by Kyle 2026-12-16, after the speed fixes.

**Planning size (assumed until Kyle gives a figure):** 50,000 requests and 200 people at the same time.

**Principle:** a page's work depends on what is on the screen, not on how much is stored.

## Rules That Do Not Change

- Who sees what stays exactly the same. Permissions are still checked on the server; vendors never receive internal content, or a hint that internal content exists.
- No new package. No test database. Tests use DatabaseTransactions.
- UI work goes through the daisyui-blueprint MCP.
- Each stage is its own commit and can go live on its own.

## What Was Found (code reading, 2026-12-16; the live server is not measured yet)

| # | Finding | Where |
|---|---|---|
| 1 | The Queries badge loads up to 300 open queries with all their messages on every full page load, then runs at least one database check per query | `QueryInbox::count()`, shared by `HandleInertiaRequests` |
| 2 | The 300 limit is applied before the "is it yours" check, across all organisations. Past 300 open queries, newer ones are missing from the list and the badge | `QueryInbox::due()`, `following()` |
| 3 | To Do checks each case one by one (`CasePolicy::visible()` is a database query) for up to 300 cases | `WorkQueue::for()` |
| 4 | `route:cache` fails: the app and Fortify both name a route `password.confirm` | `routes/auth.php` |
| 5 | The menu and header are rebuilt on every page change: no page uses an Inertia persistent layout | `resources/js/pages/**` |
| 6 | Refreshes every 5 seconds rebuild the whole page while something is being sent | `PageRefresh` |
| 7 | The bell's check every 60 seconds counts as activity, so the idle sign-out (vendors 20 minutes, staff 30) does not happen while the app is open on screen | `SessionTimeout` |

## Stage 0: Measure

- [ ] Kyle runs the read-only commands on the live server: `php artisan about`, the OPcache check, the database timing.
- [ ] Kyle notes "Waiting for server response" (F12, Network, Timing) for To Do, Application Requests and one case.
- [ ] Record the figures here, and compare again after each stage.

## Stage 1: Queries And To Do

**Files:** `app/Queries/QueryInbox.php`, `app/Queries/QueryAccess.php`, `app/Support/WorkQueue.php`, `app/Policies/CasePolicy.php`, `app/Http/Middleware/HandleInertiaRequests.php`

- [x] Choose the user's queries in SQL first (cases visible through `VisibleToUserScope`, or the officer was named on a forward), then apply any limit.
- [x] Find the visible case ids once per request, and reuse them in place of one check per query or message.
- [x] The badge uses the same rule as the Queries page, so the number always matches the list.
- [x] Queries page: page through the results in place of a fixed 300.
- [x] To Do: load visibility and active assignments for all its cases together.
- [x] Shared props: make costly values closures, so a partial refresh skips them.

**Tests:** old and new results match for each role (`WorkQueueParityTest`, `QueriesPageTest`, `QueryLoopTest` still pass); a vendor's query is listed when more than 300 older ones from other organisations are open; the number of database queries is the same for 5 rows and 50.

## Stage 2: Server Setup

- [x] Give the app's own route a different name (`password.confirm-page`). `route('password.confirm')` already resolves to Fortify's, so `ConfirmRecentPassword` and `EnsureMfaEnrolled` keep working; check both, and allow the new name in `EnsureMfaEnrolled::ALLOWED`.
- [x] Test that no two routes share a name (`tests/Unit/RouteNamesTest.php`).
- [x] Tests never read the live caches (`phpunit.xml`), and unnamed routes stay "unnamed" in the audit log (`RouteName`).
- [x] Add config, route, event and view caching to the live update steps (`docs/live-update.md`). After any `.env` change the config cache must be rebuilt.
- [ ] Run `php artisan optimize` on the live server.
- [ ] Turn on OPcache in the `php.ini` IIS uses, if stage 0 shows it is off.

## Stage 3: Keep It Fast

- [x] A test with a limit on database queries for To Do, Queries, Application Requests, the case page, Requests, the request page and History (`PageQueryLimitTest`).
- [x] Found by that test and fixed: the case page, the request page and the Requests list asked the same access check again for every message, file and withdrawable case. With 20 queries and 20 files: case page 419 to 67 (CMO) and 484 to 44 (Technocrat), request page 312 to 33.
- [x] Record slow pages and slow database queries (route name and times only, never typed text), and show a count on IT Health.
- [ ] Target: the server answers most clicks in under 300 ms. To be read on the live server once this is there.

## Stage 4: Inertia

- [x] The menu, header and banner stay in place on the 25 pages that use `AppLayout` (`Page.layout = withAppShell`). Each page draws its own first row (breadcrumbs and bell).
- [x] The code of the other pages in the user's menu is fetched in the background once a page is open (`lib/preload-pages.ts`).
- [x] Analytics shows first; its charts and Time With Each Unit come just after, with placeholders. Measured: the other pages' parts are quick since stage 3, so filling them in later would only add a request.
- [x] Analytics no longer works out the gate tracker (not shown since 2026-11-26): 51 of its 64 database queries.
- [x] `PageRefresh` asks only for what changes while something is sent or checked, and the server works out only that. The whole page is asked for once when it has finished.

## Stage 5: Idle Sign-Out And Background Checks

Must be done before stage 6: a check every 5 seconds would otherwise keep an open page signed in until the 12-hour limit.

- [ ] Background checks (the bell, live queries, `PageRefresh`) still enforce the idle and 12-hour limits, but do not update the last activity time.
- [ ] Separate, named routes for the checks, so the server decides what counts. Never trust a header from the browser to say so.
- [ ] Clicking, saving and autosave still count as activity.

**Tests:** a user with only background checks is signed out after the idle limit; one who saves a draft is not.

**Effect to expect:** people who leave the app open and idle will start being signed out, as the setting always intended.

## Stage 6: Live Queries

**How it works**

1. The case page, the vendor's request page and the Queries page ask "has anything changed?" every 5 seconds.
2. The server answers with a short marker made only from the queries and messages **this user may see**. An internal message never changes a vendor's marker.
3. When the marker changes, the page refreshes only the conversation and the badge.
4. A short "New Message" notice appears. Scroll position, the open tab and anything being typed stay as they are.

- [ ] Marker endpoints with the same access rules as each page (out of scope is 404), and a rate limit that allows one check every 5 seconds in several tabs.
- [ ] The query props become closures, so refreshing them does not build the whole case page.
- [ ] One hook, `use-live-queries.ts`: runs only while the tab is visible, checks at once when the tab gets focus, slows down after errors, and stops for good when the session ends (as `use-unread-count.ts` does).
- [ ] No refresh while the user is sending a message.
- [ ] The notice is announced to screen readers.

**Tests:** a new visible message changes the marker; an internal or held message does not change the vendor's; another organisation's case is 404; the check uses a small, fixed number of database queries. By hand: two browsers, CMO and vendor, with the vendor part-way through typing a reply.

**Depends on:** the queue worker running on the live server. A query from the CMO to a vendor is delivered by a background job, even with "send now"; "24 hours" still waits 24 hours.

**Not now:** WebSockets (Laravel Reverb). It needs a new package, a service that is always running and IIS set up for it. The marker and the partial refresh can be reused if it is wanted later.

## Stage 7: Growth

- [ ] Store each draft's number once, in place of working it out from the audit log on each History load. Needs a migration, and existing numbers must not change.
- [ ] Indexes for queries that stage 3 shows to be slow.
- [ ] Faster text search, if stage 3 shows it is slow.

## For Kyle To Decide

1. Requests a year, and people at the same time.
2. How long audit records stay in the main log (with the Ministry).
3. Later, if the figures call for it: Redis for sessions and cache (a new install).
