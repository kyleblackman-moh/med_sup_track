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
 * so they always agree. Grouped (Kyle, 2026-12-15), the same thing done to the
 * same application by the same person in one session is one row with a count and
 * its time span: a draft's edits at most SESSION_SECONDS apart, anything else at
 * most REPEAT_SECONDS apart, never across midnight (Port of Spain). Ungrouped,
 * every event shows. Counts are always of events, not of rows.
 */
final class VendorHistory
{
    public const TIMEZONE = 'America/Port_of_Spain';

    public const PER_PAGE = 25;

    /** The most applications the "Filter By Application" list holds (the latest active; search finds the rest). */
    public const RAIL_MAX = 50;

    /** A draft edit this long after the last one like it starts a new session. */
    private const SESSION_SECONDS = 1800;

    /** The same for everything that is not a draft edit: only a double press folds. */
    private const REPEAT_SECONDS = 60;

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

    /** Action => [topic, label, icon key]. A transition takes both from its status pair (TRANSITIONS). */
    private const ACTIONS = [
        AuditAction::CaseCreated->value => ['drafts', 'Draft Created', 'created'],
        AuditAction::CaseDraftSaved->value => ['drafts', 'Draft Saved', 'saved'],
        AuditAction::DraftTypeChanged->value => ['drafts', 'Request Type Changed', 'type'],
        AuditAction::DraftDeleted->value => ['drafts', 'Draft Deleted', 'deleted'],
        AuditAction::DocumentUploadReceived->value => ['documents', 'Document Uploaded', 'uploaded'],
        AuditAction::DocumentWithdrawn->value => ['documents', 'Document Removed', 'deleted'],
        AuditAction::DocumentDownloaded->value => ['documents', 'Document Downloaded', 'downloaded'],
        AuditAction::QueryMessagePosted->value => ['replies', 'Replied To A Query', 'replies'],
        AuditAction::CasePrinted->value => ['printed', 'Application Form Printed', 'printed'],
        AuditAction::CaseLetterExported->value => ['printed', 'Application PDF Downloaded', 'downloaded'],
    ];

    /** The vendor's own status changes: where it led => [topic, label]. */
    private const TRANSITIONS = [
        CaseStatus::SUBMITTED->value => ['submitted', 'Application Submitted'],
        CaseStatus::RETRACTED->value => ['withdrawn', 'Application Retracted'],
        CaseStatus::WITHDRAWN->value => ['withdrawn', 'Application Withdrawn'],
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

    /**
     * Per filter, for the chosen application and search: its events, and the rows they make.
     *
     * @return array{events: array<string, int>, rows: array<string, int>}
     */
    public function counts(): array
    {
        $events = $rows = array_fill_keys([...array_keys(self::KINDS), ...array_keys(self::TOPICS)], 0);

        $totals = $this->forCase($this->rows())->groupBy('kind', 'topic')
            ->selectRaw('kind, topic, count(*) as total, sum(times) as events')->get();
        foreach ($totals as $total) {
            foreach (['all', $total->kind, ...(isset(self::TOPICS[$total->topic]) ? [$total->topic] : [])] as $key) {
                $events[$key] += (int) $total->events;
                $rows[$key] += (int) $total->total;
            }
        }

        return ['events' => $events, 'rows' => $rows];
    }

    /** The events of every application together, under the chosen filter and search. */
    public function allApplicationsCount(): int
    {
        return (int) $this->forShow($this->rows())->sum('times');
    }

    /** The kind a filter belongs to: the tab that is lit. */
    public static function kindOf(string $show): string
    {
        return match (true) {
            isset(self::KINDS[$show]) => $show,
            $show === 'queries' => self::NOTIFICATION,
            default => self::ACTION,
        };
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
     * The applications with events under the chosen filter and search: those with a
     * reference or an item first, then the unnamed drafts, each latest active first. The chosen one is always listed, even when the filter leaves it none.
     *
     * @return list<array{id: string, number: string, item: ?string, named: bool, status_label: string, status_tone: string, count: int}>
     */
    public function applications(): array
    {
        $rows = $this->forShow($this->rows())->whereNotNull('case_id')
            ->groupBy('case_id')
            ->selectRaw("case_id, sum(times) as total, max(happened_at) as latest, max(case when reference_no is not null or nullif(item_description, '') is not null then 1 else 0 end) as named")
            ->orderByDesc('named')
            ->orderByDesc('latest')
            ->limit(self::RAIL_MAX)
            ->get()
            ->mapWithKeys(fn (object $r) => [strtolower($r->case_id) => (int) $r->total]);

        if ($this->caseId !== null && ! $rows->has($this->caseId)) {
            $rows->put($this->caseId, (int) $this->forShow($this->forCase($this->rows()))->sum('times'));
        }

        $cases = self::cases($rows->keys()->all());
        $drafts = $this->draftNumbers($rows->keys()->all());

        return $rows->map(function (int $total, string $id) use ($cases, $drafts) {
            $case = $cases->get($id);
            $item = $case?->requisition?->item_description;

            return [
                'id' => $id,
                'number' => $case?->reference_no ?? $drafts->get($id) ?? 'Draft',
                'item' => $item,
                'named' => $case?->reference_no !== null || filled($item),
                'status_label' => $case?->status->vendorLabel() ?? 'Deleted',
                'status_tone' => $case?->status->vendorTone() ?? 'neutral',
                'count' => $total,
            ];
        })->values()->all();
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
                'icon' => self::icon($row),
                'label' => $row->label ?? 'Notification',
                'detail' => match ($row->kind) {
                    self::COMPLETED => $row->detail,
                    self::ACTION => $case === null ? null : $documents->get($case->procurement_type_id.'|'.$row->detail),
                    default => null,
                },
                'actor' => $row->kind === self::ACTION ? ($row->actor_name ?? 'A Colleague') : null,
                'count' => (int) $row->times,
                'number' => $row->reference_no ?? $row->draft_no ?? ($row->case_id === null ? null : 'Draft'),
                // A draft or retracted request opens its form, as on the Requests list.
                'url' => $case === null ? null
                    : route($case->status->isVendorEditable() ? 'requests.edit' : 'requests.show', $case->caseUrlKey(), false),
                'url_label' => match ($case?->status) {
                    CaseStatus::DRAFT => 'Open Draft',
                    CaseStatus::RETRACTED => 'Open Application',
                    default => 'View Application',
                },
                'at' => $at->toIso8601ZuluString(),
                'time_label' => self::timeLabel(CarbonImmutable::parse($row->started_at, 'UTC')->setTimezone(self::TIMEZONE), $local),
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

        // What may fold together; each session in it starts where the gap before an event is too long.
        $same = 'partition by kind, topic, label, detail, actor_id, case_id, '.self::localDay('happened_at').' order by happened_at, num, uid';
        $starts = $this->grouped
            ? "case when kind = '".self::ACTION."' and datediff(second, previous_at, happened_at) <= case when topic = 'drafts' then "
                .self::SESSION_SECONDS.' else '.self::REPEAT_SECONDS.' end then 0 else 1 end'
            : '1';
        $gaps = DB::query()->fromSub($events, 'e')->selectRaw("e.*, lag(happened_at) over ({$same}) as previous_at");
        $sessions = DB::query()->fromSub($gaps, 'p')
            ->selectRaw('p.*, '.self::localDay('happened_at')." as local_day, sum({$starts}) over ({$same} rows unbounded preceding) as session_no");

        $grouped = DB::query()->fromSub($sessions, 's')
            ->selectRaw('kind, topic, label, detail, actor_id, case_id, max(num) as num, max(uid) as uid, '
                .'min(happened_at) as started_at, max(happened_at) as happened_at, count(*) as times')
            ->groupBy('kind', 'topic', 'label', 'detail', 'actor_id', 'case_id', 'local_day', 'session_no');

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
            .($i === 1 ? " when {$to} = '".CaseStatus::SUBMITTED->value."' and json_value(a.metadata, '$.from') = '".CaseStatus::RETRACTED->value."' then 'Application Re-submitted'" : '')
            .' '.collect(self::TRANSITIONS)->map(fn (array $v, string $status) => "when {$to} = '{$status}' then '{$v[$i]}'")->implode(' ')
            .' end';
        $withDocument = "'".implode("', '", self::WITH_DOCUMENT)."'";

        return DB::table('audit_logs as a')
            ->selectRaw("'action' as kind, {$pick(0)} as topic, {$pick(1)} as label, "
                ."case when a.action in ({$withDocument}) then json_value(a.metadata, '$.purpose') end as detail, "
                ."a.actor_user_id as actor_id, a.case_id, a.id as num, '' as uid, a.occurred_at as happened_at")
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
                .'cast(n.id as varchar(36)) as uid, n.created_at as happened_at')
            ->where('n.notifiable_type', $this->vendor->getMorphClass())
            ->where('n.notifiable_id', $this->vendor->getKey());
    }

    private function completions(): Builder
    {
        $detail = 'case '.collect(self::COMPLETIONS)->map(fn (string $text, string $status) => "when t.to_status = '{$status}' then '{$text}'")->implode(' ').' end';

        return DB::table('case_transitions as t')
            ->join('cases as tc', 'tc.id', '=', 't.case_id')
            ->selectRaw("'completed' as kind, 'completed' as topic, 'Application Completed' as label, {$detail} as detail, cast(null as bigint) as actor_id, "
                ."t.case_id, t.id as num, '' as uid, t.created_at as happened_at")
            ->where('tc.org_id', $this->vendor->org_id)
            ->whereIn('t.to_status', array_keys(self::COMPLETIONS));
    }

    /** A UTC column in Port of Spain time (UTC-4 all year). */
    private static function local(string $column): string
    {
        return "dateadd(hour, -4, {$column})";
    }

    private static function localDay(string $column): string
    {
        return 'cast('.self::local($column).' as date)';
    }

    /** The icon's name for the page: the action's own, else what the row was about. */
    private static function icon(object $row): string
    {
        $own = $row->kind === self::ACTION ? collect(self::ACTIONS)->first(fn (array $a) => $a[1] === $row->label) : null;

        return $own[2] ?? $row->topic;
    }

    /** "2:53 pm", or a session's span: "2:32–2:53 pm", "11:50 am–12:10 pm". */
    private static function timeLabel(CarbonImmutable $from, CarbonImmutable $to): string
    {
        $end = $to->format('g:i a');

        return match (true) {
            $from->format('g:i a') === $end => $end,
            $from->format('a') === $to->format('a') => $from->format('g:i').'–'.$end,
            default => $from->format('g:i a').'–'.$end,
        };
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
