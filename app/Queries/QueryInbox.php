<?php

namespace App\Queries;

use App\Enums\CaseStatus;
use App\Enums\QueryStatus;
use App\Http\Resources\Cases\StaffCaseSummary;
use App\Models\CaseQuery;
use App\Models\ProcurementCase;
use App\Models\QueryMessage;
use App\Models\User;
use App\Policies\CaseAccess;
use App\Submissions\ExpiryRisk;
use App\Workflow\ActionOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * QUERIES-1: the queries waiting on a user, by the predicates the Queries tab,
 * the Next Step card and the work queue use (QueryAccess::forwardable,
 * needsAnswer). One place for "waiting on you": the work queue groups these
 * rows per case; the Queries page and the sidebar count list them per query.
 *
 * - Forward: a held message the CMO's desk may forward now.
 * - Answer: an open query on the user's side as recipient, delivered to them.
 *
 * Kyle, 2026-12-11: the page also lists the queries this user takes part in
 * that wait on someone else ("Awaiting Response") or have their reply
 * ("Responded"); a vendor keeps its ended ones too. Those never count in the
 * badge or reach the work queue.
 *
 * Named officers (WORKFLOW-2) reach a query without seeing its case; the page
 * includes them, the work queue keeps its case-visibility rule.
 */
final class QueryInbox
{
    public const FORWARD = 'query_forward';

    public const ANSWER = 'query_answer';

    /** Sent or forwarded, and waiting on the other side. */
    public const AWAITING = 'query_awaiting';

    /** Replied to, or (a vendor's) ended. */
    public const RESPONDED = 'query_responded';

    /**
     * The most of the user's own queries one list reads (each has well under SQL
     * Server's 2,100 parameters). Kyle, 2026-12-16: was 300 of everyone's open
     * queries, taken before the rows were matched to the user, so newer ones
     * could go missing.
     */
    public const LIMIT = 1000;

    /** The badge shows "99+" from 100: no need to read more than this for it. */
    public const BADGE_LIMIT = 150;

    /** Rows on one page of the Queries page. */
    public const PER_PAGE = 25;

    /** A message without its text: all the rules below need. */
    private const MESSAGE_COLUMNS = ['id', 'query_id', 'author_id', 'author_role', 'recipient_role', 'visibility',
        'requires_forward', 'forwarded_at', 'forwarded_to_user_id', 'created_at'];

    /**
     * Oldest first. The database picks the queries that can wait on $user; the
     * rules (QueryAccess) then decide, as they do on the case page.
     *
     * @return list<array{case: ProcurementCase, query: CaseQuery, step: string, since: CarbonImmutable|null}>
     */
    public static function due(User $user, bool $includeNamed = true, int $limit = self::LIMIT): array
    {
        $queries = self::dueQuery($user, $includeNamed)->orderBy('created_at')->limit($limit)->get();
        $cases = self::casesOf($queries, $user);

        $due = [];
        foreach ($queries as $query) {
            $case = $cases->get($query->case_id);
            if ($case === null || ! self::reaches($user, $case, $query, $includeNamed)) {
                continue;
            }

            $found = self::waitingStep($user, $case, $query);
            if ($found === null) {
                continue;
            }

            [$step, $since] = $found;
            $due[] = ['case' => $case, 'query' => $query, 'step' => $step, 'since' => self::utc($since)];
        }

        return $due;
    }

    /**
     * The queries that can wait on $user: on an open case they reach, and either
     * held for their desk to forward, or open with their side as the recipient.
     * Never narrower than waitingStep(), which has the last word.
     *
     * @return Builder<CaseQuery>
     */
    private static function dueQuery(User $user, bool $includeNamed): Builder
    {
        $roles = $user->getRoleNames()->all();
        $openCases = ProcurementCase::withoutGlobalScopes()->select('cases.id')->whereIn('cases.status', QueryAccess::openStatuses());

        return self::reachable($user, $includeNamed)
            ->whereNotIn('status', QueryStatus::endedValues())
            ->whereIn('case_id', $openCases)
            ->where(function (Builder $w) use ($user, $roles) {
                $w->where(fn (Builder $answer) => $answer
                    ->where('status', QueryStatus::OPEN->value)
                    ->where('raised_by_user_id', '<>', $user->getKey())
                    ->whereNotIn('raised_by_role', $roles)
                    ->where(fn (Builder $side) => $side
                        ->whereIn('raised_to_role', $roles)
                        ->orWhereIn('id', self::namedOn($user))));
                if (QueryAccess::isCmoDesk($user)) {
                    $w->orWhereIn('id', QueryMessage::query()->select('query_id')
                        ->where('requires_forward', true)->whereNull('forwarded_at'));
                }
            });
    }

    /**
     * Every query on a case $user may see and, for staff, those they were named on.
     *
     * @return Builder<CaseQuery>
     */
    private static function reachable(User $user, bool $includeNamed): Builder
    {
        return CaseQuery::withoutGlobalScopes()
            ->with(['messages' => fn ($q) => $q->select(self::MESSAGE_COLUMNS)])
            ->where(function (Builder $w) use ($user, $includeNamed) {
                $w->whereIn('case_id', CaseAccess::visibleCases($user)->select('cases.id'));
                if ($includeNamed && ! $user->isVendor()) {
                    $w->orWhereIn('id', self::namedOn($user));
                }
            });
    }

    /** WORKFLOW-2: the queries with a message forwarded to $user by name. @return Builder<QueryMessage> */
    private static function namedOn(User $user): Builder
    {
        return QueryMessage::query()->select('query_id')
            ->where('forwarded_to_user_id', $user->getKey())
            ->whereNotNull('forwarded_at');
    }

    /**
     * What $user does next on $query and since when it waits, or null.
     *
     * @return array{0: string, 1: mixed}|null
     */
    private static function waitingStep(User $user, ProcurementCase $case, CaseQuery $query): ?array
    {
        $held = QueryAccess::forwardable($user, $case, $query);

        return match (true) {
            $held !== null => [self::FORWARD, $held->created_at],
            QueryAccess::needsAnswer($user, $case, $query) => [self::ANSWER, ($last = $query->messages->last())?->forwarded_at ?? $last?->created_at],
            default => null,
        };
    }

    /**
     * Kyle, 2026-12-11: the queries $user takes part in that do not wait on
     * them, newest first: sent and awaiting a response, or responded to. The
     * CMO's desk follows every one; a vendor only its own, ended ones included.
     *
     * @return list<array{case: ProcurementCase, query: CaseQuery, step: string, since: CarbonImmutable|null}>
     */
    public static function following(User $user): array
    {
        $vendor = $user->isVendor();
        $roles = $user->getRoleNames()->all();
        $queries = self::reachable($user, true)
            ->when(! $vendor, fn ($q) => $q->whereNotIn('status', QueryStatus::endedValues()))
            // A side of the query (QueryAccess::side); the CMO's desk follows every one.
            ->when(! QueryAccess::isCmoDesk($user), fn ($q) => $q->where(fn (Builder $side) => $side
                ->where('raised_by_user_id', $user->getKey())
                ->orWhereIn('raised_by_role', $roles)
                ->orWhereIn('raised_to_role', $roles)
                ->orWhereIn('id', self::namedOn($user))))
            ->orderByDesc('created_at')
            ->limit(self::LIMIT)
            ->get();
        $cases = self::casesOf($queries, $user);
        $desk = QueryAccess::isCmoDesk($user);

        $following = [];
        foreach ($queries as $query) {
            $case = $cases->get($query->case_id);
            if ($case === null || ! self::reaches($user, $case, $query, true)
                || ! ($desk || QueryAccess::side($user, $query) !== null)
                || self::waitingStep($user, $case, $query) !== null) {
                continue;
            }
            $last = QueryAccess::visibleMessages($user, $case, $query)->last();
            if ($last === null) {
                continue;
            }

            $waits = in_array($query->status, [QueryStatus::OPEN, QueryStatus::AWAITING_FORWARD], true);
            $following[] = [
                'case' => $case,
                'query' => $query,
                // A vendor's side has replied once the query no longer waits on it.
                'step' => $waits && ! $vendor ? self::AWAITING : self::RESPONDED,
                'since' => self::utc($last->forwarded_at ?? $last->created_at),
            ];
        }

        return $following;
    }

    /**
     * The queries' cases by id, with who may see them already loaded (CaseAccess).
     *
     * @param  Collection<int, CaseQuery>  $queries
     * @return Collection<string, ProcurementCase>
     */
    private static function casesOf(Collection $queries, User $user): Collection
    {
        $cases = $queries->isEmpty() ? collect() : ActionOwner::withOpenVendorQuery(ProcurementCase::withoutGlobalScopes())
            ->with([
                'organisation:id,name,short_name',
                // The expiry flag's columns too: the work queue shows it on query rows (ExpiryRisk::flag).
                'requisition:id,case_id,item_description,'.implode(',', ExpiryRisk::REQUISITION_COLUMNS),
                'stockExpiries:'.implode(',', ExpiryRisk::BATCH_COLUMNS),
            ])
            ->whereIn('id', $queries->pluck('case_id')->unique()->values()->all())
            ->get()->keyBy('id');
        CaseAccess::load($user, $cases, assignments: false);

        return $cases;
    }

    private static function utc(mixed $at): ?CarbonImmutable
    {
        return $at !== null ? CarbonImmutable::parse($at)->utc() : null;
    }

    /** The sidebar badge: how many queries wait on $user (it reads "99+" from 100, so counting stops at BADGE_LIMIT). */
    public static function count(User $user): int
    {
        return count(self::due($user, limit: self::BADGE_LIMIT));
    }

    /**
     * The Queries page's list: what waits on the user first, oldest first, then
     * the rest (following), newest first. No row details yet (rows).
     *
     * @return list<array{case: ProcurementCase, query: CaseQuery, step: string, since: CarbonImmutable|null}>
     */
    public static function entries(User $user): array
    {
        return [...self::oldestFirst(self::due($user)), ...array_reverse(self::oldestFirst(self::following($user)))];
    }

    /**
     * The rows of one page of entries(). Vendors get the vendor wording only
     * (QueryView::forVendor): no office names, no organisation, no message text.
     *
     * @param  list<array{case: ProcurementCase, query: CaseQuery, step: string, since: CarbonImmutable|null}>  $entries
     * @return list<array<string, mixed>>
     */
    public static function rows(User $user, array $entries): array
    {
        $vendor = $user->isVendor();
        $today = CarbonImmutable::now(StaffCaseSummary::TIMEZONE)->startOfDay();
        $files = null;
        if (! $vendor && $entries !== []) {
            // The message text, its author and its files, for this page's queries only.
            $queries = (new EloquentCollection(array_column($entries, 'query')))->load('messages.author:id,name');
            $files = QueryView::documentsOf($queries->flatMap(fn (CaseQuery $q) => $q->messages->modelKeys())->all());
        }

        return array_map(function (array $d) use ($user, $vendor, $today, $files) {
            /** @var ProcurementCase $case */
            $case = $d['case'];
            /** @var CaseQuery $query */
            $query = $d['query'];
            $since = $d['since'];

            return [
                'id' => (string) $query->getKey(),
                'case_id' => (string) $case->getKey(),
                'step' => $d['step'],
                'action' => match ($d['step']) {
                    self::ANSWER => $vendor ? 'Reply' : 'Answer Query',
                    self::FORWARD => 'Forward Query',
                    default => 'View',
                },
                'state' => self::state($query, $d['step'], $vendor),
                'title' => $vendor
                    ? 'Query From the '.QueryWording::MINISTRY
                    : $query->type->label().': '.QueryWording::office($query->raised_by_role, $case).' to '.QueryWording::office($query->raised_to_role, $case),
                'reference_no' => $case->reference_no,
                'item_description' => $case->requisition?->item_description !== null ? Str::limit($case->requisition->item_description, 80) : null,
                'organisation' => $vendor ? null : $case->organisation?->name,
                'waiting_since' => $since?->toIso8601ZuluString(),
                'days_waiting' => $since !== null ? (int) $since->setTimezone(StaffCaseSummary::TIMEZONE)->startOfDay()->diffInDays($today) : null,
                'url' => $vendor
                    ? route('requests.show', $case->getKey()).'#vendor-query-'.$query->getKey()
                    : route('cases.show', [$case->getKey(), 'tab' => 'queries']),
                // Kyle, 2026-11-27: staff answer or forward right here. Vendors keep the link (no message text on this page).
                'respond' => $vendor ? null : QueryView::inbox($case, $query, $user, $d['step'], $files),
            ];
        }, $entries);
    }

    /**
     * @param  list<array<string, mixed>>  $found
     * @return list<array<string, mixed>>
     */
    private static function oldestFirst(array $found): array
    {
        usort($found, fn (array $a, array $b) => [$a['since'] === null, $a['since']] <=> [$b['since'] === null, $b['since']]);

        return $found;
    }

    /**
     * The row's badge: what the query waits for, as this reader should see it.
     *
     * @return array{label: string, tone: string}
     */
    private static function state(CaseQuery $query, string $step, bool $vendor): array
    {
        return match (true) {
            $step === self::ANSWER => ['label' => $vendor ? 'Reply Needed' : 'To Answer', 'tone' => 'orange'],
            $step === self::FORWARD => ['label' => 'To Forward', 'tone' => 'orange'],
            $step === self::AWAITING => ['label' => 'Awaiting Response', 'tone' => 'indigo'],
            $query->status->isEnded() => ['label' => $query->status->label(), 'tone' => $query->status->tone()],
            default => ['label' => $vendor ? 'Replied' : 'Response Received', 'tone' => 'teal'],
        };
    }

    /** Can $user reach $query: sees the case, or (staff, $includeNamed) was named on a forward. */
    private static function reaches(User $user, ProcurementCase $case, CaseQuery $query, bool $includeNamed): bool
    {
        if (QueryAccess::canSeeCase($user, $case)) {
            return true;
        }

        return $includeNamed
            && $case->status !== CaseStatus::DRAFT
            && QueryAccess::namedSide($user, $query) !== null;
    }
}
