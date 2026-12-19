<?php

namespace App\Http\Controllers;

use App\Documents\DocumentDownloadLinks;
use App\Enums\CaseStatus;
use App\Enums\OrganisationType;
use App\Enums\Permission;
use App\Enums\ScanStatus;
use App\Enums\TrackStatus;
use App\Http\Resources\Cases\StaffCaseDetail;
use App\Http\Resources\Cases\StaffCaseSummary;
use App\Http\Resources\Requests\PrintForm;
use App\Http\Support\InertiaTab;
use App\Models\CaseRetractionSnapshot;
use App\Models\Document;
use App\Models\Organisation;
use App\Models\ProcurementCase;
use App\Models\ProcurementType;
use App\Notifications\Bell;
use App\Submissions\RetractionSnapshot;
use App\Support\SqlLike;
use App\Workflow\ActionOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Read-only staff case pages (slice 9a). Nothing here changes a case.
 *
 * The routes require CasePolicy::viewStaffCases (403 otherwise). Which cases
 * appear is VisibleToUserScope's decision alone: route model binding goes
 * through the global scope, so a hidden or DRAFT case is 404.
 */
class StaffCaseController extends Controller
{
    /** Kyle, 2026-12-09: ten a page, as the vendor's list (RequestController::PER_PAGE). */
    public const PER_PAGE = 10;

    /** 'days' is days since the latest submission: that date in the opposite direction. */
    private const SORTS = ['submitted_at', 'reference_no', 'status', 'days'];

    public function index(Request $request): Response|RedirectResponse
    {
        $statuses = array_values(array_filter(CaseStatus::cases(), fn (CaseStatus $s) => $s !== CaseStatus::DRAFT));

        $validator = Validator::make($request->query(), [
            'status' => ['nullable', 'string', Rule::in(array_map(fn (CaseStatus $s) => $s->value, $statuses))],
            'type' => ['nullable', 'integer', Rule::exists('procurement_types', 'id')],
            'org' => ['nullable', 'string', 'max:26', Rule::exists('organisations', 'id')->where('type', OrganisationType::Vendor->value)],
            // Letters, digits, '-' and '/' only, so the LIKE pattern needs no escaping.
            'ref' => ['nullable', 'string', 'min:3', 'max:30', 'regex:/^[A-Za-z0-9\/-]+$/'],
            // 2026-11-24: one search over reference, item and organisation (wildcards literal, SqlLike).
            'q' => ['nullable', 'string', 'min:2', 'max:100'],
            'sort' => ['nullable', 'string', Rule::in(self::SORTS)],
            'dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            // CAB view: in review with funding not yet confirmed. Kyle, 2026-12-14: 'response', the cases
            // waiting on the applicant's reply (the Pending Response chip).
            'awaiting' => ['nullable', 'string', Rule::in(['funding', 'response'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [
            'ref.min' => 'Enter at least 3 characters of the reference.',
            'ref.regex' => 'The reference can contain only letters, numbers, "-" and "/".',
        ]);

        // A bad filter is reported, never silently ignored. Redirect to the
        // unfiltered list (not back(), which could be the same bad URL).
        if ($validator->fails()) {
            return to_route('cases.index')->withErrors($validator);
        }

        $filters = $validator->validated();
        $sort = $filters['sort'] ?? 'submitted_at';
        $dir = $filters['dir'] ?? 'desc';
        [$column, $columnDir] = $sort === 'days'
            ? ['latest_submission', $dir === 'asc' ? 'desc' : 'asc']
            : [$sort, $dir];

        // Every filter except the status ones (status, awaiting): the page and the status chips' counts share it.
        $base = fn () => ProcurementCase::query()
            ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('cases.procurement_type_id', $v))
            ->when($filters['org'] ?? null, fn ($q, $v) => $q->where('cases.org_id', $v))
            ->when($filters['ref'] ?? null, fn ($q, $v) => $q->where('cases.reference_no', 'like', "%{$v}%"))
            ->when(trim((string) ($filters['q'] ?? '')) !== '' ? trim($filters['q']) : null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->whereRaw(...SqlLike::contains('cases.reference_no', $v))
                ->orWhereHas('requisition', fn ($r) => $r->whereRaw(...SqlLike::contains('case_requisitions.item_description', $v)))
                ->orWhereHas('organisation', fn ($o) => $o->whereRaw(...SqlLike::contains('organisations.name', $v)))));

        // The pill (ActionOwner): the vendor's short name and the open-query flag, without a query per row.
        $page = ActionOwner::withOpenVendorQuery($base())
            ->with(StaffCaseSummary::relations())
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('cases.status', $v))
            ->when(($filters['awaiting'] ?? null) === 'funding', fn ($q) => self::awaitingFunding($q))
            ->when(($filters['awaiting'] ?? null) === 'response', fn ($q) => ActionOwner::whereAwaitingVendor($q))
            // Kyle, 2026-12-04: 'days' follows the latest submission (resubmitted_at, else submitted_at).
            ->when($column === 'latest_submission',
                fn ($q) => $q->orderByRaw('COALESCE(cases.resubmitted_at, cases.submitted_at) '.($columnDir === 'asc' ? 'asc' : 'desc')),
                fn ($q) => $q->orderBy("cases.{$column}", $columnDir))
            ->orderBy('cases.id', $columnDir)
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $today = CarbonImmutable::now(StaffCaseSummary::TIMEZONE)->startOfDay();

        return Inertia::render('cases/index', [
            // Kyle, 2026-12-09: no "Hardcopy arrived?" box here any more (the hardcopy is recorded on the case page).
            'chips' => self::statusChips($base, $filters),
            'cases' => [
                'data' => $page->getCollection()->map(fn (ProcurementCase $c) => StaffCaseSummary::fields($c, $today))->values()->all(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'prev_page_url' => $page->previousPageUrl(),
                'next_page_url' => $page->nextPageUrl(),
            ],
            'filters' => [
                'status' => $filters['status'] ?? '',
                'type' => isset($filters['type']) ? (string) $filters['type'] : '',
                'org' => $filters['org'] ?? '',
                'ref' => $filters['ref'] ?? '',
                'q' => $filters['q'] ?? '',
                'awaiting' => $filters['awaiting'] ?? '',
                'sort' => $sort,
                'dir' => $dir,
            ],
            'options' => [
                'statuses' => array_map(fn (CaseStatus $s) => ['value' => $s->value, 'label' => $s->label()], $statuses),
                'types' => ProcurementType::orderBy('sort_order')->orderBy('name')->get(['id', 'name'])
                    ->map(fn (ProcurementType $t) => ['value' => (string) $t->id, 'label' => $t->name])->all(),
                'organisations' => Organisation::where('type', OrganisationType::Vendor->value)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Organisation $o) => ['value' => $o->id, 'label' => $o->name])->all(),
            ],
            // UI hints only; every endpoint authorises on its own. Not 'can': that
            // name is the shared nav flags (HandleInertiaRequests) and would be overwritten.
            'abilities' => [
                'create' => $request->user()->can(Permission::CaseSubmit->value),
                'see_organisation' => ! $request->user()->isVendor(),
            ],
        ]);
    }

    /**
     * Backlog, 2026-11-25: the status chips over the case list, in place of the
     * old sidebar shortcuts (To Review, CAB, PS File, Drafts). Each is a real
     * link: the current search and filters with that status (page 1). Counts
     * use the same filters, scoped to the cases the user can see.
     *
     * @param  callable(): Builder<ProcurementCase>  $base
     * @param  array<string, mixed>  $filters
     * @return list<array{key: string, label: string, count: int, href: string, active: bool}>
     */
    private static function statusChips(callable $base, array $filters): array
    {
        $keep = array_filter(
            array_intersect_key($filters, array_flip(['type', 'org', 'ref', 'q', 'sort', 'dir'])),
            fn ($v) => $v !== null && $v !== '',
        );
        $status = $filters['status'] ?? null;
        $awaiting = $filters['awaiting'] ?? null;

        $chips = [
            ['key' => 'all', 'label' => 'All', 'query' => [], 'active' => $status === null && $awaiting === null, 'count' => fn ($q) => $q],
            ['key' => 'in_review', 'label' => 'In Review', 'query' => ['status' => CaseStatus::IN_REVIEW->value],
                'active' => $status === CaseStatus::IN_REVIEW->value && $awaiting === null, 'count' => fn ($q) => $q->where('cases.status', CaseStatus::IN_REVIEW->value)],
            ['key' => 'awaiting_funding', 'label' => 'Awaiting CAB Funding', 'query' => ['awaiting' => 'funding'],
                'active' => $awaiting === 'funding', 'count' => fn ($q) => self::awaitingFunding($q)],
            // Kyle, 2026-12-14: the cases waiting on the applicant's reply (the pill reads "Pending Response {applicant}").
            ['key' => 'pending_response', 'label' => ActionOwner::PENDING_RESPONSE, 'query' => ['awaiting' => 'response'],
                'active' => $awaiting === 'response', 'count' => fn ($q) => ActionOwner::whereAwaitingVendor($q)],
            ['key' => 'with_ps', 'label' => 'With PS', 'query' => ['status' => CaseStatus::WITH_PS->value],
                'active' => $status === CaseStatus::WITH_PS->value && $awaiting === null, 'count' => fn ($q) => $q->where('cases.status', CaseStatus::WITH_PS->value)],
            ['key' => 'awaiting_letter', 'label' => 'Awaiting Letter', 'query' => ['status' => CaseStatus::NON_OBJECTION_GRANTED->value],
                'active' => $status === CaseStatus::NON_OBJECTION_GRANTED->value && $awaiting === null, 'count' => fn ($q) => $q->where('cases.status', CaseStatus::NON_OBJECTION_GRANTED->value)],
        ];

        return array_map(fn (array $chip) => [
            'key' => $chip['key'],
            'label' => $chip['label'],
            'count' => ($chip['count'])($base())->count(),
            'href' => route('cases.index', [...$keep, ...$chip['query']], false),
            'active' => $chip['active'],
        ], $chips);
    }

    /** CAB view: in review with funding not yet confirmed. */
    private static function awaitingFunding($query)
    {
        return $query
            ->where('cases.status', CaseStatus::IN_REVIEW->value)
            ->whereIn('cases.funding_track', [TrackStatus::PENDING->value, TrackStatus::NOT_CONFIRMED->value, TrackStatus::QUERY_OPEN->value]);
    }

    /**
     * WORKFLOW-2 (R3): an officer the CMO named on a forward, but not assigned
     * to the case, opens the same page in query-only mode: the header and the
     * queries they are a party to, nothing else. Anyone else who cannot see
     * the case gets 404 from the {queryCase} binding (QueryAccess::caseForQueryWork),
     * before any middleware, as before.
     *
     * NOTIF-2: opening a case marks the user's unread notifications for it read.
     */
    public function show(Request $request, ProcurementCase $queryCase): Response
    {
        $user = $request->user();
        $case = $queryCase;

        // Kyle, 2026-12-09: the page opens at its drug-name address ("/cases/panadol-<id>") or at a bare
        // id (older links); the page then shows the current address (url_key) in the address bar.

        // Kyle, 2026-12-13: choosing a tab asks the server for the tab alone (InertiaTab).
        if (InertiaTab::isTabVisit($request, 'cases/show')) {
            return InertiaTab::render($request, 'cases/show');
        }

        // Kyle, 2026-12-16 (speed stage 4): while something is sent or checked the page asks every few seconds
        // for these parts alone, so only they are worked out.
        $parts = InertiaTab::partsAsked($request, 'cases/show', StaffCaseDetail::REFRESHED);
        if ($parts !== [] && Gate::forUser($user)->allows('view', $case)) {
            return Inertia::render('cases/show', StaffCaseDetail::parts($case, $user, $parts));
        }

        Bell::markCaseRead($user, (string) $case->getKey());

        StaffCaseDetail::load($case, $user);

        return Inertia::render('cases/show', [
            ...(Gate::forUser($user)->allows('view', $case)
                ? StaffCaseDetail::for($case, $user)
                : StaffCaseDetail::queryOnly($case, $user)),
            InertiaTab::PROP => InertiaTab::requested($request),
        ]);
    }

    /**
     * 2026-11-24: the printable form for anyone who can view the case (hidden
     * and DRAFT cases are 404 through the scope). The request form only: no
     * internal notes, CAB reasons or query messages (PrintForm). The page is
     * cases/print.
     */
    public function print(Request $request, ProcurementCase $procurementCase): Response
    {
        Gate::authorize('view', $procurementCase);

        return Inertia::render('cases/print', ['print' => PrintForm::for($procurementCase, $request->user(), PrintForm::STAFF) ?? abort(404)]);
    }

    /**
     * Kyle, 2026-12-08: the request letter as it was submitted before a
     * retraction (RetractionSnapshot). For anyone who sees the case's History
     * (case.history.view, else 403); another case's copy, or none, is 404.
     */
    public function retractionCopy(Request $request, ProcurementCase $procurementCase, int $snapshot): StreamedResponse
    {
        Gate::authorize('view', $procurementCase);
        abort_unless($request->user()->can(Permission::CaseHistoryView->value), 403);

        $copy = CaseRetractionSnapshot::query()->where('case_id', $procurementCase->getKey())->whereKey($snapshot)->first();
        abort_if($copy === null || $copy->pdf_key === null || ! Storage::disk(RetractionSnapshot::DISK)->exists($copy->pdf_key), 404);

        $name = Str::slug((string) ($copy->reference_no ?? 'request')).'-as-submitted-before-retraction-'.$copy->retraction_number.'.pdf';

        return response()->streamDownload(fn () => print (Storage::disk(RetractionSnapshot::DISK)->get($copy->pdf_key)), $name, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Same flow as the vendor download (slice 8c): audit, then a 60-second link
     * signed for this user. The document is bound through the case, so a
     * document of another case is 404.
     */
    public function download(Request $request, ProcurementCase $procurementCase, Document $document, DocumentDownloadLinks $links): RedirectResponse
    {
        abort_unless($request->user()->can(Permission::DocumentDownload->value), 403);
        abort_unless($document->scan_status === ScanStatus::CLEAN && Gate::allows('download', $document), 404);

        return redirect()->away($links->issue($document, $request->user()));
    }

    /** Kyle, 2026-12-09: the same checks as download; the file opens in the browser to read first. */
    public function view(Request $request, ProcurementCase $procurementCase, Document $document, DocumentDownloadLinks $links): RedirectResponse
    {
        abort_unless($request->user()->can(Permission::DocumentDownload->value), 403);
        abort_unless($document->scan_status === ScanStatus::CLEAN && Gate::allows('download', $document), 404);

        return redirect()->away($links->issue($document, $request->user(), inline: true));
    }
}
