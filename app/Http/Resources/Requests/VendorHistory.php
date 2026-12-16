<?php

namespace App\Http\Resources\Requests;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Models\ProcurementCase;
use App\Models\ProcurementTypeDocument;
use App\Models\User;
use App\Support\SqlLike;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-16: the vendor's History page (sidebar). One list, newest
 * first, from three places that already record it:
 *
 * - action: what the vendor's own organisation did on its applications
 *   (audit_logs, actors of that organisation only);
 * - notification: the signed-in user's own bell rows;
 * - completed: the organisation's applications whose process ended with the
 *   letter issued or not approved (case_transitions).
 *
 * The Ministry's actions never appear as such, and no Ministry person is
 * named. Every label is fixed text: audit metadata is read for system values
 * only (the status pair of a transition, a document's purpose), and none is sent.
 *
 * Grouping, search, filters, counts and pages all read the same query (rows()),
 * so they always agree. Grouped, the same thing done to the same application by
 * the same person within one minute is one row with a count; draft saves, which
 * the form makes by itself, are one row a day. Ungrouped, every event shows.
 */
final class VendorHistory
{
    public const TIMEZONE = 'America/Port_of_Spain';

    public const PER_PAGE = 25;

    /** The most applications the "Filter By Application" list holds (the latest active; search finds the rest). */
    public const RAIL_MAX = 50;

    public const ACTION = 'action';

    public const NOTIFICATION = 'notification';

    public const COMPLETED = 'completed';

    /** ?show= by where the row comes from => its chip, in page order. */
    public const KINDS = [
        'all' => 'All',
        self::ACTION => 'Actions',
        self::NOTIFICATION => 'Notifications',
        self::COMPLETED => 'Completed',
    ];

    /** ?show= by what it was about => its chip, in page order. */
    public const TOPICS = [
        'submitted' => 'Applications Submitted',
        'queries' => 'Queries Received',
        'replies' => 'Replies Sent',
        'documents' => 'Documents',
        'drafts' => 'Draft Changes',
        'withdrawn' => 'Retracted Or Withdrawn',
        'printed' => 'Printed Or Downloaded',
    ];

    /** Action => [topic, label]. A transition takes both from its status pair (TRANSITIONS). */
    private const ACTIONS = [
        AuditAction::CaseCreated->value => ['drafts', 'Draft Created'],
        AuditAction::CaseDraftSaved->value => ['drafts', 'Draft Saved'],
        AuditAction::DraftTypeChanged->value => ['drafts', 'Request Type Changed'],
        AuditAction::DraftDeleted->value => ['drafts', 'Draft Deleted'],
        AuditAction::DocumentUploadReceived->value => ['documents', 'Document Uploaded'],
        AuditAction::DocumentWithdrawn->value => ['documents', 'Document Removed'],
        AuditAction::DocumentDownloaded->value => ['documents', 'Document Downloaded'],
        AuditAction::QueryMessagePosted->value => ['replies', 'Replied To A Query'],
        AuditAction::CasePrinted->value => ['printed', 'Application Form Printed'],
        AuditAction::CaseLetterExported->value => ['printed', 'Application PDF Downloaded'],
    ];

    /** The vendor's own status changes: where it led => [topic, label]. */
    private const TRANSITIONS = [
        CaseStatus::SUBMITTED->value => ['submitted', 'Request Submitted'],
        CaseStatus::RETRACTED->value => ['withdrawn', 'Request Retracted'],
        CaseStatus::WITHDRAWN->value => ['withdrawn', 'Request Withdrawn'],
    ];

    /** Actions shown with the document's kind after the label. */
    private const WITH_DOCUMENT = [
        AuditAction::DocumentUploadReceived->value,
        AuditAction::DocumentWithdrawn->value,
    ];

    /** The statuses that complete an application => what the vendor is told. */
    private const COMPLETIONS = [
        CaseStatus::LETTER_ISSUED->value => 'Non-Objection Granted',
        CaseStatus::REJECTED_FINAL->value => 'Not Approved',
    ];

    private const QUERY_RECEIVED = 'vendor_query_received';

    public function __construct(
        private readonly User $vendor,
        private readonly string $show = 'all',
        private readonly ?string $caseId = null,
        private readonly string $search = '',
        private readonly bool $grouped = true,
    ) {}

    /** @return array<string, int> rows per filter, for the chosen application and search */
    public function counts(): array
    {
        $counts = array_fill_keys([...array_keys(self::KINDS), ...array_keys(self::TOPICS)], 0);

        $rows = $this->forCase($this->rows())->groupBy('kind', 'topic')->selectRaw('kind, topic, count(*) as total')->get();
        foreach ($rows as $row) {
            $counts['all'] += (int) $row->total;
            $counts[$row->kind] += (int) $row->total;
            if (isset(self::TOPICS[$row->topic])) {
                $counts[$row->topic] += (int) $row->total;
            }
        }

        return $counts;
    }

    public function page(int $total): LengthAwarePaginator
    {
        return $this->forShow($this->forCase($this->rows()))
            ->orderByDesc('happened_at')
            ->orderByDesc('kind')
            ->orderByDesc('num')
            ->orderByDesc('uid')
            ->paginate(self::PER_PAGE, ['*'], 'page', null, $total)
            ->withQueryString();
    }

    /**
     * The applications with rows under the chosen filter and search, latest active
     * first. The chosen one is always listed, even when the filter leaves it none.
     *
     * @return list<array{id: string, number: string, item: ?string, status_label: string, count: int}>
     */
    public function applications(): array
    {
        $rows = $this->forShow($this->rows())->whereNotNull('case_id')
            ->groupBy('case_id')
            ->selectRaw('case_id, count(*) as total, max(happened_at) as latest')
            ->orderByDesc('latest')
            ->limit(self::RAIL_MAX)
            ->get()
            ->mapWithKeys(fn (object $r) => [strtolower($r->case_id) => (int) $r->total]);

        if ($this->caseId !== null && ! $rows->has($this->caseId)) {
            $rows->put($this->caseId, (int) $this->forShow($this->forCase($this->rows()))->count());
        }

        $cases = self::cases($rows->keys()->all());
        $drafts = $this->draftNumbers($rows->keys()->all());

        return $rows->map(fn (int $total, string $id) => [
            'id' => $id,
            'number' => $cases->get($id)?->reference_no ?? $drafts->get($id) ?? 'Draft',
            'item' => $cases->get($id)?->requisition?->item_description,
            'status_label' => $cases->get($id)?->status->vendorLabel() ?? 'Deleted',
            'count' => $total,
        ])->values()->all();
    }

    /** Is this an application of the vendor's organisation, deleted drafts included? */
    public function knowsCase(string $caseId): bool
    {
        return self::cases([$caseId])->isNotEmpty() || $this->draftNumbers([$caseId])->isNotEmpty();
    }

    /**
     * The page's rows grouped by day (Port of Spain).
     *
     * @param  Collection<int, object>  $rows  from page()
     * @return list<array{key: string, label: string, entries: list<array<string, mixed>>}>
     */
    public static function days(Collection $rows): array
    {
        // Through the global scope: another organisation's case is never linked.
        $cases = self::cases($rows->pluck('case_id')->filter()->unique()->values()->all());
        $documents = ProcurementTypeDocument::query()
            ->whereIn('procurement_type_id', $cases->pluck('procurement_type_id')->unique()->all())
            ->get(['procurement_type_id', 'purpose', 'label'])
            ->mapWithKeys(fn (ProcurementTypeDocument $d) => [$d->procurement_type_id.'|'.$d->purpose->value => $d->label]);

        $days = [];

        foreach ($rows as $row) {
            $case = $row->case_id === null ? null : $cases->get(strtolower($row->case_id));
            $at = CarbonImmutable::parse($row->happened_at, 'UTC');
            $local = $at->setTimezone(self::TIMEZONE);
            $key = $local->format('Y-m-d');

            $days[$key] ??= ['key' => $key, 'label' => self::dayLabel($local), 'entries' => []];
            $days[$key]['entries'][] = [
                'id' => $row->kind.'-'.($row->uid !== '' ? strtolower($row->uid) : $row->num),
                'kind' => $row->kind,
                'label' => $row->label ?? 'Notification',
                'detail' => match ($row->kind) {
                    self::COMPLETED => $row->detail,
                    self::ACTION => $case === null ? null : $documents->get($case->procurement_type_id.'|'.$row->detail),
                    default => null,
                },
                'actor' => $row->kind === self::ACTION ? ($row->actor_name ?? 'A Colleague') : null,
                'count' => (int) $row->times,
                'number' => $row->reference_no ?? $row->draft_no ?? ($row->case_id === null ? null : 'Draft'),
                'item' => $row->item_description,
                // A draft or retracted request opens its form, as on the Requests list.
                'url' => $case === null ? null
                    : route($case->status->isVendorEditable() ? 'requests.edit' : 'requests.show', $case->caseUrlKey(), false),
                'url_label' => $case?->status === CaseStatus::DRAFT ? 'Open Draft' : 'Open Request',
                'at' => $at->toIso8601ZuluString(),
                'time_label' => $local->format('g:i a'),
            ];
        }

        return array_values($days);
    }

    /** @return Collection<string, ProcurementCase> by lower-case id, through the global scope */
    private static function cases(array $ids): Collection
    {
        return ProcurementCase::query()->with('requisition')->whereKey($ids)->get()
            ->keyBy(fn (ProcurementCase $c) => strtolower((string) $c->getKey()));
    }

    /** Kyle, 2026-12-15: one application's draft number, for the submit pop-up. */
    public static function draftNumber(User $vendor, string $caseId): ?string
    {
        return (new self($vendor))->draftNumbers([$caseId])->first();
    }

    /** @return Collection<string, string> lower-case case id => draft number */
    private function draftNumbers(array $caseIds): Collection
    {
        return DB::query()->fromSub($this->drafts(), 'd')->whereIn('case_id', $caseIds)->get()
            ->mapWithKeys(fn (object $d) => [strtolower($d->case_id) => $d->draft_no]);
    }

    /**
     * Draft numbers (DRF-2026-019): the organisation's drafts of a year (Port of
     * Spain) counted in the order they were created. Read from the append-only
     * log, so deleting a draft never renumbers the others. Not stored anywhere.
     */
    private function drafts(): Builder
    {
        $year = 'year('.self::local('n.occurred_at').')';

        return DB::table('audit_logs as n')
            ->selectRaw("n.case_id, concat('DRF-', {$year}, '-', format(row_number() over (partition by {$year} order by n.id), '000')) as draft_no")
            ->where('n.action', AuditAction::CaseCreated->value)
            ->where('n.actor_org_id', $this->vendor->org_id)
            ->whereNotNull('n.case_id');
    }

    private function forCase(Builder $rows): Builder
    {
        return $rows->when($this->caseId !== null, fn (Builder $q) => $q->where('case_id', $this->caseId));
    }

    private function forShow(Builder $rows): Builder
    {
        return match (true) {
            $this->show === 'all' => $rows,
            isset(self::TOPICS[$this->show]) => $rows->where('topic', $this->show),
            default => $rows->where('kind', $this->show),
        };
    }

    /** Every row of the list with its application and person, narrowed by the search (each word must match somewhere). */
    private function rows(): Builder
    {
        $events = $this->actions()->unionAll($this->notifications())->unionAll($this->completions());

        $grouped = DB::query()->fromSub($events, 'e')
            ->selectRaw('kind, topic, label, detail, actor_id, case_id, max(num) as num, max(uid) as uid, max(happened_at) as happened_at, count(*) as times')
            ->groupBy('kind', 'topic', 'label', 'detail', 'actor_id', 'case_id', 'bucket');

        $rows = DB::query()->fromSub($grouped, 'g')
            // Another organisation's case is never named.
            ->leftJoin('cases as c', fn ($join) => $join->on('c.id', '=', 'g.case_id')->where('c.org_id', $this->vendor->org_id))
            ->leftJoin('case_requisitions as r', 'r.case_id', '=', 'c.id')
            ->leftJoin('users as u', 'u.id', '=', 'g.actor_id')
            ->leftJoinSub($this->drafts(), 'd', 'd.case_id', '=', 'g.case_id')
            ->selectRaw('g.*, c.reference_no, r.item_description, u.name as actor_name, d.draft_no');

        $query = DB::query()->fromSub($rows, 'history');

        foreach (preg_split('/\s+/', $this->search, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $query->where(function (Builder $q) use ($word) {
                foreach (['label', 'detail', 'reference_no', 'draft_no', 'item_description', 'actor_name'] as $column) {
                    $q->orWhereRaw(...SqlLike::contains($column, $word));
                }
            });
        }

        return $query;
    }

    private function actions(): Builder
    {
        $to = "json_value(a.metadata, '$.to')";
        $transition = AuditAction::CaseTransitioned->value;
        // The fixed texts above, written into the query: none is user input, and SQL Server cannot group by parameters.
        $pick = fn (int $i) => 'case '
            .collect(self::ACTIONS)->map(fn (array $v, string $action) => "when a.action = '{$action}' then '{$v[$i]}'")->implode(' ')
            .($i === 1 ? " when {$to} = '".CaseStatus::SUBMITTED->value."' and json_value(a.metadata, '$.from') = '".CaseStatus::RETRACTED->value."' then 'Request Re-submitted'" : '')
            .' '.collect(self::TRANSITIONS)->map(fn (array $v, string $status) => "when {$to} = '{$status}' then '{$v[$i]}'")->implode(' ')
            .' end';
        $withDocument = "'".implode("', '", self::WITH_DOCUMENT)."'";
        $save = AuditAction::CaseDraftSaved->value;
        $bucket = $this->grouped
            ? "case when a.action = '{$save}' then convert(varchar(10), ".self::local('a.occurred_at').', 120) else convert(varchar(16), a.occurred_at, 120) end'
            : 'cast(a.id as varchar(36))';

        return DB::table('audit_logs as a')
            ->selectRaw("'action' as kind, {$pick(0)} as topic, {$pick(1)} as label, "
                ."case when a.action in ({$withDocument}) then json_value(a.metadata, '$.purpose') end as detail, "
                ."a.actor_user_id as actor_id, a.case_id, a.id as num, '' as uid, a.occurred_at as happened_at, {$bucket} as bucket")
            ->where('a.actor_type', 'user')
            ->where('a.actor_org_id', $this->vendor->org_id)
            // The same people by id: actor_user_id is indexed, actor_org_id is not.
            ->whereIn('a.actor_user_id', DB::table('users')->select('users.id')->where('users.org_id', $this->vendor->org_id))
            ->where(fn (Builder $q) => $q
                ->whereIn('a.action', array_keys(self::ACTIONS))
                ->orWhere(fn (Builder $q) => $q->where('a.action', $transition)->whereIn('a.metadata->to', array_keys(self::TRANSITIONS))));
    }

    private function notifications(): Builder
    {
        return DB::table('notifications as n')
            ->selectRaw("'notification' as kind, case when json_value(n.data, '$.event') = '".self::QUERY_RECEIVED."' then 'queries' else 'notice' end as topic, "
                ."json_value(n.data, '$.title') as label, null as detail, cast(null as bigint) as actor_id, n.case_id, cast(0 as bigint) as num, "
                .'cast(n.id as varchar(36)) as uid, n.created_at as happened_at, cast(n.id as varchar(36)) as bucket')
            ->where('n.notifiable_type', $this->vendor->getMorphClass())
            ->where('n.notifiable_id', $this->vendor->getKey());
    }

    private function completions(): Builder
    {
        $detail = 'case '.collect(self::COMPLETIONS)->map(fn (string $text, string $status) => "when t.to_status = '{$status}' then '{$text}'")->implode(' ').' end';

        return DB::table('case_transitions as t')
            ->join('cases as tc', 'tc.id', '=', 't.case_id')
            ->selectRaw("'completed' as kind, 'completed' as topic, 'Application Completed' as label, {$detail} as detail, cast(null as bigint) as actor_id, "
                ."t.case_id, t.id as num, '' as uid, t.created_at as happened_at, cast(t.id as varchar(36)) as bucket")
            ->where('tc.org_id', $this->vendor->org_id)
            ->whereIn('t.to_status', array_keys(self::COMPLETIONS));
    }

    /** A UTC column in Port of Spain time (UTC-4 all year). */
    private static function local(string $column): string
    {
        return "dateadd(hour, -4, {$column})";
    }

    private static function dayLabel(CarbonImmutable $local): string
    {
        $today = CarbonImmutable::now(self::TIMEZONE);

        return match ($local->format('Y-m-d')) {
            $today->format('Y-m-d') => 'Today',
            $today->subDay()->format('Y-m-d') => 'Yesterday',
            default => $local->format('l, j M Y'),
        };
    }
}
