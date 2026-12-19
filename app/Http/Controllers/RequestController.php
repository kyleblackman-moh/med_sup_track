<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Http\Resources\Requests\AdHocFormConfig;
use App\Http\Resources\Requests\AdHocSections;
use App\Http\Resources\Requests\FormConfig;
use App\Http\Resources\Requests\PrintForm;
use App\Http\Resources\Requests\ReadinessResource;
use App\Http\Resources\Requests\RequestDetailResource;
use App\Http\Resources\Requests\RequestDocuments;
use App\Http\Resources\Requests\RequestFormView;
use App\Http\Resources\Requests\RequestProgress;
use App\Http\Resources\Requests\RequestReceipt;
use App\Http\Resources\Requests\RequestReview;
use App\Http\Resources\Requests\RequestSummary;
use App\Http\Resources\Requests\RequestSummaryResource;
use App\Http\Resources\Requests\VendorHistory;
use App\Http\Support\InertiaTab;
use App\Models\Organisation;
use App\Models\ProcurementCase;
use App\Notifications\Bell;
use App\Policies\CaseAccess;
use App\Queries\QueryView;
use App\Submissions\CaseEraser;
use App\Submissions\ChangeRequestType;
use App\Submissions\CreateDraftCase;
use App\Submissions\Exceptions\DraftAlreadyDeleted;
use App\Submissions\Exceptions\DraftNotEditable;
use App\Submissions\ExpiryRisk;
use App\Submissions\FormWording;
use App\Submissions\PreviousPurchase;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Submissions\RequisitionData;
use App\Submissions\RetractCase;
use App\Submissions\SaveRequisition;
use App\Submissions\SubmissionReadiness;
use App\Support\FuzzyMatch;
use App\Support\RequestGroups;
use App\Support\SqlLike;
use App\Workflow\ActionOwner;
use App\Workflow\Actions\EndCase;
use App\Workflow\TransitionRule;
use App\Workflow\TransitionRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Vendor request pages. Thin: authorisation is the policy's, rules are the
 * 8a actions'. Every page gets resources, never raw models. Hidden cases are
 * 404 through ProcurementCase's global scope on route model binding.
 */
class RequestController extends Controller
{
    private const PERMISSION = Permission::CaseSubmit;

    /** UI-3: the Requests list title. The organisation label is short_name, else name (listTitle). */
    public const LIST_TITLE = '{organisation} - Requests';

    /** UI-3: the longest search the list accepts; longer input is cut to this. */
    public const SEARCH_MAX = 100;

    /** Kyle, 2026-12-09: ten requests a page, then the next page. */
    public const PER_PAGE = 10;

    public function index(Request $request): Response
    {
        $search = mb_substr(trim((string) $request->query('q', '')), 0, self::SEARCH_MAX);
        // UI-4: a count card's filter; anything unknown is ignored.
        $group = (string) $request->query('group', '');
        $group = array_key_exists($group, RequestGroups::CHIPS) ? $group : '';

        // The global scope keeps a vendor to its own organisation, search or not.
        $query = ActionOwner::withOpenVendorQuery(ProcurementCase::query())
            ->with(['procurementType', 'requisition'])
            ->when($group !== '', fn ($query) => RequestGroups::apply($query, $group));
        if ($search !== '') {
            self::matching($query, $search);
        }

        // Kyle, 2026-12-09: submitted requests first, then drafts and retracted ones; newest updated first in each.
        $page = $query
            ->orderByRaw("CASE WHEN cases.status IN ('".CaseStatus::DRAFT->value."','".CaseStatus::RETRACTED->value."') THEN 1 ELSE 0 END")
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('requests/index', [
            'title' => self::listTitle($request->user()->organisation),
            'filters' => ['q' => $search, 'group' => $group],
            // UI-4: the count cards. One grouped query for the user's own organisation;
            // the search and the card filter never change them. Lazy, so a partial
            // reload that does not ask for them (the live search) skips the query.
            'groups' => fn () => array_map(
                fn (string $key) => ['key' => $key, 'label' => RequestGroups::LABELS[$key], 'count' => $this->groupCounts($request)[$key]],
                array_keys(RequestGroups::LABELS),
            ),
            // Kyle, 2026-12-09: the filter chips (All, Under Review, Hardcopy Due, Drafts, Granted) and their counts.
            'chips' => fn () => RequestGroups::chips(
                $this->groupCounts($request),
                ProcurementCase::query()->where('cases.org_id', $request->user()->org_id)->count(),
            ),
            'requests' => [
                'data' => RequestSummaryResource::collection($page->getCollection())->resolve($request),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'prev_page_url' => $page->previousPageUrl(),
                'next_page_url' => $page->nextPageUrl(),
                // Kyle, 2026-12-09: numbered pages. The first row's number, and every page's link (20 a page).
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'pages' => array_map(
                    fn (int $n, string $url) => ['page' => $n, 'url' => $url],
                    array_keys($urls = $page->getUrlRange(1, $page->lastPage())),
                    $urls,
                ),
            ],
            // Kyle, 2026-12-04: the Retract button (a page-level flag; the shared `can` never gains keys).
            'can' => $this->can($request, [
                'create' => $request->user()->can(self::PERMISSION->value),
                'retract' => $request->user()->can(Permission::CaseRetractOwn->value),
                // Kyle, 2026-12-16: Withdraw Request beside Retract (T15V, once the non-objection is granted).
                'withdraw' => $request->user()->can(Permission::CaseWithdrawOwn->value),
            ]),
            // The Retract dialog's dropdown; only for a user who may retract. Lazy, like `groups`: a partial reload that does not ask for it skips the query.
            'retractable' => fn () => $request->user()->can(Permission::CaseRetractOwn->value) ? $this->retractable($request) : [],
            // Kyle, 2026-12-16: the Withdraw dialog's dropdown, the same way.
            'withdrawable' => fn () => $request->user()->can(Permission::CaseWithdrawOwn->value) ? $this->withdrawable($request) : [],
        ]);
    }

    /** @var array<string, int>|null The count cards' counts, once per request (cards and chips share them). */
    private ?array $groupCounts = null;

    /** @return array<string, int> */
    private function groupCounts(Request $request): array
    {
        return $this->groupCounts ??= RequestGroups::counts(ProcurementCase::query()->where('cases.org_id', $request->user()->org_id));
    }

    /** "{organisation label} - requests": the organisation's short name if set, otherwise its name. */
    public static function listTitle(?Organisation $organisation): string
    {
        return str_replace('{organisation}', self::organisationLabel($organisation), self::LIST_TITLE);
    }

    /** The organisation's short name if set, otherwise its name. */
    public static function organisationLabel(?Organisation $organisation): string
    {
        return trim((string) ($organisation?->short_name ?? '')) !== '' ? $organisation->short_name : ($organisation?->name ?? 'Your organisation');
    }

    /** Kyle, 2026-12-07: the most recent requests the typo search reads (it runs only when the word search finds nothing). */
    public const TYPO_SEARCH_LIMIT = 2000;

    /** The most typo matches kept: their ids are query parameters, and SQL Server allows about 2,100. */
    public const TYPO_MATCH_LIMIT = 1000;

    /**
     * Kyle, 2026-12-07: the server's fuzzy search, in two steps.
     *
     * 1. Words, in the database: the search is split on spaces and every word
     *    must be found (partial, case-insensitive: the collation is CI) in the
     *    reference, item description, strength, DIN or type label, in any
     *    order. LIKE wildcards are literal: %, _ and [ are escaped with \.
     * 2. Typos, only when step 1 finds nothing: the most recent
     *    TYPO_SEARCH_LIMIT requests of the same list are scored by FuzzyMatch
     *    (a typo or two, letters in order) and the list keeps those that match.
     */
    private static function matching(Builder $query, string $search): void
    {
        $words = FuzzyMatch::words($search);
        $allWords = function (Builder $all) use ($words) {
            foreach ($words as $word) {
                $all->where(fn (Builder $any) => self::wordMatch($any, $word));
            }
        };

        if ((clone $query)->where($allWords)->exists()) {
            $query->where($allWords);

            return;
        }

        $ids = (clone $query)
            ->with(['requisition:id,case_id,item_description,strength,din', 'procurementType:id,name'])
            ->orderByDesc('updated_at')
            ->limit(self::TYPO_SEARCH_LIMIT)
            ->get()
            ->filter(fn (ProcurementCase $case) => FuzzyMatch::score($words, [
                $case->reference_no,
                $case->requisition?->item_description,
                $case->requisition?->strength,
                $case->requisition?->din,
                $case->procurementType?->name,
            ]) !== null)
            ->take(self::TYPO_MATCH_LIMIT)
            ->modelKeys();

        $ids === [] ? $query->whereRaw('1 = 0') : $query->whereKey($ids);
    }

    /** One word found in any of the searched columns (wildcards literal, SqlLike). */
    private static function wordMatch(Builder $any, string $word): void
    {
        $like = fn (string $column) => SqlLike::contains($column, $word);

        $any->whereRaw(...$like('cases.reference_no'))
            ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('case_requisitions')
                ->whereColumn('case_requisitions.case_id', 'cases.id')
                ->where(fn ($fields) => $fields->whereRaw(...$like('case_requisitions.item_description'))
                    ->orWhereRaw(...$like('case_requisitions.strength'))
                    ->orWhereRaw(...$like('case_requisitions.din'))))
            ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('procurement_types')
                ->whereColumn('procurement_types.id', 'cases.procurement_type_id')
                ->whereRaw(...$like('procurement_types.name')));
    }

    /**
     * POST /requests (requests.store). Slice V2-1b: New request starts a draft
     * at once, with no type chosen yet (NOT_SELECTED); the vendor chooses it in
     * the form. Nothing in the request body is read: the organisation comes
     * from the user. There is no create page any more.
     */
    public function store(Request $request, CreateDraftCase $createDraft): RedirectResponse
    {
        $case = $createDraft->handle($request->user());

        return to_route('requests.edit', $case);
    }

    public function show(Request $request, ProcurementCase $procurementCase, SubmissionReadiness $readiness): Response
    {
        Gate::authorize('view', $procurementCase);

        // Kyle, 2026-12-13: choosing a tab asks the server for the tab alone (InertiaTab).
        if (InertiaTab::isTabVisit($request, 'requests/show')) {
            return InertiaTab::render($request, 'requests/show');
        }

        // NOTIF-2: opening the request marks the user's unread notifications for it read.
        Bell::markCaseRead($request->user(), (string) $procurementCase->getKey());

        // Kyle, 2026-12-16: the access check the page repeats for every message and file, asked once.
        CaseAccess::load($request->user(), [$procurementCase]);

        $isDraft = $procurementCase->status === CaseStatus::DRAFT;
        // A RETRACTED case is submitted again from here too (readiness and the submit flag), like a draft.
        $editable = $procurementCase->status->isVendorEditable();
        $report = $editable ? $readiness->evaluate($procurementCase) : null;

        return Inertia::render('requests/show', [
            InertiaTab::PROP => InertiaTab::requested($request),
            'case' => $this->detail($request, $procurementCase),
            'documents' => RequestDocuments::for($procurementCase, $request->user()),
            // Drafts only: the reasons a submit would be refused right now.
            'readiness' => $report ? (new ReadinessResource($report))->resolve($request) : null,
            // V2-3: a request-form case shows the one RequestSummary (as Review and the staff
            // case page); null for the old Pharm and Non-Pharm types (RequisitionView).
            // NEXT part 5: without Documents; this page has its own document list with actions.
            'summary' => RequestSummary::for($procurementCase, $request->user(), withDocuments: false),
            // OVERNIGHT-2 (B1): dated vendor-facing milestones; empty for a draft.
            'progress' => RequestProgress::for($procurementCase),
            // OVERNIGHT-2 (D3): external, delivered queries addressed to this organisation only.
            'queries' => $isDraft ? [] : QueryView::forVendor($procurementCase, $request->user()),
            // TERMINAL-1: "Withdrawn" or "Not approved" and the message to the vendor; never the internal reason.
            'ended' => EndCase::vendorOutcome($procurementCase),
            'can' => $this->can($request, [
                'submit' => $editable && $report->isReady()
                    && Gate::allows('act', [$procurementCase, $procurementCase->submitPermission()]),
                // TERMINAL-1: the vendor's own withdrawal (T15V). Once the non-objection is granted (Kyle, 2026-12-19).
                'withdraw' => EndCase::canWithdraw($request->user(), $procurementCase),
            ]),
        ]);
    }

    /**
     * TERMINAL-1 (T15V): the vendor withdraws its own request, once the
     * non-objection is granted or its letter issued (Kyle, 2026-12-19). The reason is required and stays internal. Another
     * organisation's case is 404 (route binding); a later status or a missing
     * permission is 403.
     */
    public function withdraw(Request $request, ProcurementCase $procurementCase, EndCase $end): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:'.EndCase::REASON_MAX],
        ], [
            'reason.required' => 'Reason is required.',
            'reason.max' => 'Reason needs to be '.EndCase::REASON_MAX.' characters or fewer.',
        ]);

        $result = $end->withdraw($procurementCase, $request->user(), $validated['reason']);

        if ($result->already) {
            return to_route('requests.show', $procurementCase)->with('info', 'This request was already withdrawn.');
        }

        return to_route('requests.show', $procurementCase)->with('success', 'Request withdrawn.');
    }

    /** Retract the chosen application, then open it for editing. Every failure is the same message on `case`. */
    public function retract(Request $request, RetractCase $retract): RedirectResponse
    {
        $validated = $request->validate([
            'case' => ['required', 'string', 'max:40'],
            // Kyle, 2026-12-10: a reason is needed (it was optional).
            'reason' => ['required', 'string', 'max:'.EndCase::REASON_MAX],
        ], ['reason.required' => 'Enter the reason for retracting.', 'reason.max' => 'Reason needs to be '.EndCase::REASON_MAX.' characters or fewer.']);

        $vendor = $request->user();
        $case = $retract->findForVendor($vendor, $validated['case']);
        $result = $case === null ? null : $retract->handle($case, $vendor, $validated['reason']);

        if ($result === null || ! $result->matched) {
            throw ValidationException::withMessages(['case' => RetractCase::NO_MATCH]);
        }

        return to_route('requests.edit', $result->case)->with('success', 'Application retracted. Make your changes, then re-submit.');
    }

    /**
     * Kyle, 2026-12-04: the Retract dialog's choices. The organisation's cases
     * in a retractable status, only the fields the dialog shows.
     *
     * @return list<array{id: string, reference: ?string, item: ?string, din: ?string, vendor_status_label: string}>
     */
    private function retractable(Request $request): array
    {
        return ProcurementCase::withoutGlobalScopes()
            ->where('org_id', $request->user()->org_id)
            ->whereIn('status', array_map(fn (CaseStatus $status) => $status->value, CaseStatus::retractable()))
            ->with('requisition')
            ->orderBy('reference_no')
            ->get()
            // Backstop: the status list above and isRetractable() are the same list.
            ->filter(fn (ProcurementCase $case) => $case->status instanceof CaseStatus && $case->status->isRetractable())
            ->map(fn (ProcurementCase $case) => [
                'id' => $case->getKey(),
                'reference' => $case->reference_no,
                'item' => $case->requisition?->item_description,
                'din' => ($din = trim((string) $case->requisition?->din)) !== '' ? $din : null,
                'vendor_status_label' => $case->status->vendorLabel(),
            ])
            ->values()
            ->all();
    }

    /**
     * Kyle, 2026-12-16: the Withdraw dialog's choices on the Requests list. The
     * organisation's cases in a status the vendor's withdraw rule (T15V) leaves
     * from, read from TransitionRules, then checked one by one with the same
     * rule the request page uses (EndCase::canWithdraw). Same fields as Retract.
     *
     * @return list<array{id: string, reference: ?string, item: ?string, din: ?string, vendor_status_label: string}>
     */
    private function withdrawable(Request $request): array
    {
        $user = $request->user();
        $statuses = collect(TransitionRules::all())
            ->filter(fn (TransitionRule $rule) => $rule->to === CaseStatus::WITHDRAWN && $rule->permission === Permission::CaseWithdrawOwn->value)
            ->flatMap(fn (TransitionRule $rule) => $rule->from)
            ->map(fn (CaseStatus $status) => $status->value)
            ->unique()->values()->all();

        if ($statuses === []) {
            return [];
        }

        return ProcurementCase::withoutGlobalScopes()
            ->where('org_id', $user->org_id)
            ->whereIn('status', $statuses)
            ->with('requisition')
            ->orderBy('reference_no')
            ->get()
            ->tap(fn ($cases) => CaseAccess::load($user, $cases)) // one check for the list, not one per case
            ->filter(fn (ProcurementCase $case) => EndCase::canWithdraw($user, $case))
            ->map(fn (ProcurementCase $case) => [
                'id' => $case->getKey(),
                'reference' => $case->reference_no,
                'item' => $case->requisition?->item_description,
                'din' => ($din = trim((string) $case->requisition?->din)) !== '' ? $din : null,
                'vendor_status_label' => $case->status->vendorLabel(),
            ])
            ->values()
            ->all();
    }

    /** Printable submission receipt. Drafts have none (404). */
    public function receipt(ProcurementCase $procurementCase): Response
    {
        Gate::authorize('view', $procurementCase);
        abort_if($procurementCase->status === CaseStatus::DRAFT, 404);

        return Inertia::render('requests/receipt', [
            'receipt' => RequestReceipt::for($procurementCase),
        ]);
    }

    /**
     * 2026-11-24: the printable form, any status (a draft too). Another
     * organisation's case is 404 (route model binding scope). The page is
     * requests/print; the payload is PrintForm.
     */
    public function print(Request $request, ProcurementCase $procurementCase): Response
    {
        Gate::authorize('view', $procurementCase);

        return Inertia::render('requests/print', ['print' => PrintForm::for($procurementCase, $request->user(), PrintForm::VENDOR) ?? abort(404)]);
    }

    public function edit(Request $request, ProcurementCase $procurementCase, SubmissionReadiness $readiness): Response|RedirectResponse
    {
        Gate::authorize('view', $procurementCase);

        if (! $procurementCase->status->isVendorEditable()) {
            return to_route('requests.show', $procurementCase);
        }

        Gate::authorize('act', [$procurementCase, $procurementCase->submitPermission()]);

        CaseAccess::load($request->user(), [$procurementCase]); // once, for every file on the form

        // Slice F2: an AD_HOC draft always gets the single-page form, never the old one.
        if (ProcurementTypeProfile::for($procurementCase->procurementType)->isAdHocForm()) {
            return $this->adHocEdit($request, $procurementCase, $readiness);
        }

        // Kyle, 2026-12-13: choosing a tab asks the server for the tab alone (InertiaTab).
        if (InertiaTab::isTabVisit($request, 'requests/edit')) {
            return InertiaTab::render($request, 'requests/edit');
        }

        return Inertia::render('requests/edit', [
            InertiaTab::PROP => InertiaTab::requested($request),
            'case' => $this->detail($request, $procurementCase),
            'readiness' => (new ReadinessResource($readiness->evaluate($procurementCase)))->resolve($request),
            'config' => [...FormConfig::for($procurementCase->procurementType), 'uploads' => RequestDocuments::uploadRules()],
            'documents' => RequestDocuments::for($procurementCase, $request->user()),
            // Delete stays DRAFT only: a retracted request is edited, never deleted.
            'can' => $this->can($request, ['edit' => true, 'delete' => $procurementCase->status === CaseStatus::DRAFT]),
        ]);
    }

    /**
     * OVERNIGHT-3 (A1): GET /requests/{case}/review, the vendor's Review page for
     * their own organisation's DRAFT. Another organisation's case, and any DRAFT
     * for staff, is 404 (the global scope on route model binding). A case that
     * is no longer a DRAFT goes to its request page; a draft of an old type
     * (no request form, so no summary) goes back to its form, which keeps its
     * own submit panel. Submit Request posts to the existing submit route.
     */
    public function review(Request $request, ProcurementCase $procurementCase, SubmissionReadiness $readiness): Response|RedirectResponse
    {
        Gate::authorize('view', $procurementCase);

        if (! $procurementCase->status->isVendorEditable()) {
            return to_route('requests.show', $procurementCase);
        }

        Gate::authorize('act', [$procurementCase, $procurementCase->submitPermission()]);

        if (! ProcurementTypeProfile::for($procurementCase->procurementType)->isAdHocForm()) {
            return to_route('requests.edit', $procurementCase);
        }

        $report = $readiness->evaluate($procurementCase);
        $ready = $report->isReady();
        $procurementCase->load(['procurementType', 'requisition', 'quotations', 'tenderAwards', 'purchaseOrders', 'previousOrders', 'stockExpiries', 'variationRows', 'requestedVariations']);

        return Inertia::render('requests/review', [
            'case' => $this->detail($request, $procurementCase),
            // The same read-only summary the form's review showed (Documents included).
            'summary' => RequestSummary::for($procurementCase, $request->user()),
            // What still blocks a submit, each line linking back to its section on the form.
            'blockers' => $ready ? [] : RequestReview::blockers($procurementCase, $report),
            'issue_heading' => RequestFormView::issueHeading($procurementCase, $report),
            'description' => RequestReview::READY_TEXT,
            'not_ready_reason' => $ready ? null : RequestReview::NOT_READY_REASON,
            'hardcopy_notice' => RequestReceipt::HARDCOPY_NOTICE,
            'can' => $this->can($request, [
                'submit' => $ready && Gate::allows('act', [$procurementCase, $procurementCase->submitPermission()]),
            ]),
        ]);
    }

    public function update(Request $request, ProcurementCase $procurementCase, SaveRequisition $save): RedirectResponse
    {
        Gate::authorize('view', $procurementCase);

        if (! $procurementCase->status->isVendorEditable()) {
            return $this->notEditable($procurementCase);
        }

        Gate::authorize('act', [$procurementCase, $procurementCase->submitPermission()]);

        $payload = $request->except(['_token', '_method']);
        $adHocForm = ProcurementTypeProfile::for($procurementCase->procurementType)->isAdHocForm();

        // FORM-SAVE-1: the request form's draft save (autosave and Save Draft) keeps every
        // valid field and leaves out only what failed (RequisitionData::validateDraft). The
        // older form stays strict: any error rejects the save (errors keyed by dotted path,
        // including any system key such as status, org_id or technical_status).
        [$data, $dropped] = $adHocForm
            ? RequisitionData::validateDraft($payload, $procurementCase->procurementType)
            : [RequisitionData::validate($payload, $procurementCase->procurementType), []];

        try {
            $saved = $save->handle($procurementCase, $request->user(), $data, lenient: $adHocForm);
        } catch (DraftNotEditable) {
            return $this->notEditable($procurementCase);
        }

        if ($adHocForm) {
            // Kyle, 2026-11-30: in the order of the form as saved (the variation kind may just have changed).
            $notSaved = FormWording::notSaved([...$dropped, ...$saved->dropped], RequestSections::caseFormCode($procurementCase->load('requisition')));

            // Autosave: no banner. The page attaches the new row ids by client_key. What was
            // left out comes back here, not as validation errors: the save itself succeeded.
            return back()->with('saved', [
                'id_map' => (object) $saved->idMap,
                'row_ids' => (object) $saved->rowIds,
                'saved_at' => CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                // Slice V2-1 (ExpiryRisk): advisory only.
                'days_on_hand' => $saved->daysOnHand,
                'expiry_warnings' => ExpiryRisk::asList($saved->expiryWarnings),
                // FORM-SAVE-1 (A2): the fields this save left out, and the status line saying so.
                'not_saved' => $notSaved,
                'status' => $notSaved === [] ? null : FormWording::partialSave(count($notSaved)),
                'heading' => $notSaved === [] ? null : FormWording::issueHeading(count($notSaved)),
            ]);
        }

        return back()->with('success', 'Draft saved.');
    }

    /**
     * Slice V2-1: change the user's own DRAFT to another of the five request
     * types (ChangeRequestType), or (an empty type) back to none. Out of scope is 404 (route model binding); a
     * case that is not a DRAFT is 403; an unknown or inactive type is a
     * validation error on "procurement_type".
     */
    public function changeType(Request $request, ProcurementCase $procurementCase, ChangeRequestType $change): RedirectResponse
    {
        Gate::authorize('view', $procurementCase);

        abort_if($procurementCase->status !== CaseStatus::DRAFT, 403);

        Gate::authorize('act', [$procurementCase, self::PERMISSION->value]);

        // Kyle, 2026-12-07: an empty type (the Ad Hoc card, no reason chosen yet) clears it.
        $validated = $request->validate(['procurement_type' => ['present', 'nullable', 'string', 'max:40']]);

        try {
            $validated['procurement_type'] === null
                ? $change->clear($procurementCase, $request->user())
                : $change->handle($procurementCase, $request->user(), $validated['procurement_type']);
        } catch (DraftNotEditable) {
            abort(403); // submitted while this change waited for the lock
        }

        return to_route('requests.edit', $procurementCase);
    }

    /**
     * LIST-1: delete the user's own DRAFT (any procurement type) through
     * CaseEraser. Out of scope is 404 (route model binding); a case that is not
     * a DRAFT is 403. A repeat of a delete that already succeeded is answered
     * by missingDraft() below.
     */
    public function destroy(Request $request, ProcurementCase $procurementCase, CaseEraser $eraser): RedirectResponse
    {
        Gate::authorize('view', $procurementCase);

        abort_if($procurementCase->status !== CaseStatus::DRAFT, 403);

        Gate::authorize('act', [$procurementCase, self::PERMISSION->value]);

        try {
            $eraser->eraseDraft($procurementCase, $request->user());
        } catch (DraftAlreadyDeleted) {
            return to_route('requests.index')->with('success', 'Draft already deleted.');
        } catch (DraftNotEditable) {
            abort(403); // submitted while this delete waited for the lock
        }

        return to_route('requests.index')->with('success', 'Draft deleted.');
    }

    /**
     * Route binding found no case for a DELETE. If this user's organisation
     * deleted that draft (a double submit), say so; anything else stays 404, so
     * nothing is learnt about other organisations' cases.
     */
    public static function missingDraft(Request $request): RedirectResponse
    {
        $orgId = $request->user()?->org_id;
        $caseId = (string) $request->route('procurementCase');

        $deletedByOrg = $orgId !== null && strlen($caseId) === 26 && DB::table('audit_logs')
            ->where('action', AuditAction::DraftDeleted->value)
            ->where('case_id', $caseId)
            ->where('actor_org_id', $orgId)
            ->exists();

        abort_unless($deletedByOrg, 404);

        return to_route('requests.index')->with('success', 'Draft already deleted.');
    }

    /**
     * The AD_HOC single-page form (slice F2). Every prop is a closure, so the
     * page's partial reloads (autosave, Review and submit) compute only what they ask for.
     */
    private function adHocEdit(Request $request, ProcurementCase $case, SubmissionReadiness $readiness): Response
    {
        $report = null;
        $evaluate = function () use (&$report, $readiness, $case) {
            return $report ??= $readiness->evaluate($case);
        };

        return Inertia::render('requests/ad-hoc/edit', [
            'case' => fn () => $this->detail($request, $case),
            'sections' => function () use ($case, $evaluate) {
                $report = $evaluate();
                $case->load(['requisition', 'quotations', 'tenderAwards', 'purchaseOrders', 'previousOrders', 'stockExpiries', 'variationRows', 'requestedVariations']);

                return AdHocSections::for($case, $report);
            },
            // Slice V2-1: the sections this type shows, in order, with their issues (the V2-2 screen).
            'request_sections' => function () use ($case, $evaluate) {
                $report = $evaluate();
                $case->load(['procurementType', 'requisition', 'quotations', 'tenderAwards', 'purchaseOrders', 'previousOrders', 'stockExpiries', 'variationRows', 'requestedVariations']);

                return AdHocSections::requestSections($case, $report);
            },
            // Slice V2-2: numbered sections with states and required flags, display strings, the expiry warning.
            'form' => function () use ($case, $evaluate) {
                $report = $evaluate();
                $case->load(['procurementType', 'requisition', 'quotations', 'tenderAwards', 'purchaseOrders', 'previousOrders', 'stockExpiries', 'variationRows', 'requestedVariations']);

                return RequestFormView::for($case, $report);
            },
            'config' => fn () => [...AdHocFormConfig::for(), 'uploads' => RequestDocuments::uploadRules()],
            'documents' => fn () => RequestDocuments::for($case, $request->user()),
            // Kyle, 2026-12-16: Previous Ad Hoc Purchase: the vendor's own sent Ad Hoc applications, and the upload.
            'previous_purchases' => fn () => PreviousPurchase::options($case->loadMissing('requisition')),
            'previous_upload' => fn () => RequestDocuments::previousUpload($case, $request->user()),
            'saved' => fn () => $request->session()->get('saved'),
            // Kyle, 2026-12-15: named at the top of the submit pop-up until there is a reference number.
            'draft_number' => fn () => $case->reference_no === null ? VendorHistory::draftNumber($request->user(), (string) $case->getKey()) : null,
            'hardcopy_notice' => RequestReceipt::HARDCOPY_NOTICE,
            'can' => fn () => $this->can($request, [
                'edit' => true,
                'delete' => $case->status === CaseStatus::DRAFT,
                'submit' => Gate::allows('act', [$case, $case->submitPermission()]),
            ]),
        ]);
    }

    private function detail(Request $request, ProcurementCase $case): array
    {
        $case->load(['procurementType', 'requisition', 'quotations', 'tenderAwards', 'purchaseOrders', 'previousOrders', 'stockExpiries', 'variationRows', 'requestedVariations']);

        return (new RequestDetailResource($case))->resolve($request);
    }

    private function notEditable(ProcurementCase $case): RedirectResponse
    {
        return to_route('requests.show', $case)->with('error', 'This request has been submitted and can no longer be edited.');
    }

    /**
     * Page-level abilities. A page prop named "can" replaces the shared one, so
     * the shared can.requests flag is repeated here.
     */
    private function can(Request $request, array $abilities): array
    {
        return ['requests' => $request->user()->can(self::PERMISSION->value), ...$abilities];
    }
}
