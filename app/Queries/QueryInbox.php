<?php

namespace App\Queries;

use App\Enums\CaseStatus;
use App\Enums\QueryStatus;
use App\Http\Resources\Cases\StaffCaseSummary;
use App\Models\CaseQuery;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Workflow\ActionOwner;
use Carbon\CarbonImmutable;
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

    /** The most open queries looked at in one pass (the work queue's case cap). */
    public const LIMIT = 300;

    /**
     * @return list<array{case: ProcurementCase, query: CaseQuery, step: string, since: CarbonImmutable|null}>
     */
    public static function due(User $user, bool $includeNamed = true): array
    {
        $queries = CaseQuery::withoutGlobalScopes()
            ->whereNotIn('status', QueryStatus::endedValues())
            ->with('messages')
            ->orderBy('created_at')
            ->limit(self::LIMIT)
            ->get();
        $cases = self::casesOf($queries);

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
        $queries = CaseQuery::withoutGlobalScopes()
            ->when($vendor, fn ($q) => $q->whereIn('case_id', ProcurementCase::withoutGlobalScopes()->select('id')->where('org_id', $user->org_id)))
            ->when(! $vendor, fn ($q) => $q->whereNotIn('status', QueryStatus::endedValues()))
            ->with('messages')
            ->orderByDesc('created_at')
            ->limit(self::LIMIT)
            ->get();
        $cases = self::casesOf($queries);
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

    /** @param Collection<int, CaseQuery> $queries */
    private static function casesOf(Collection $queries): Collection
    {
        return ActionOwner::withOpenVendorQuery(ProcurementCase::withoutGlobalScopes())
            ->with(['organisation:id,name,short_name', 'requisition:id,case_id,item_description'])
            ->whereIn('id', $queries->pluck('case_id')->unique()->values()->all())
            ->get()->keyBy('id');
    }

    private static function utc(mixed $at): ?CarbonImmutable
    {
        return $at !== null ? CarbonImmutable::parse($at)->utc() : null;
    }

    /** The sidebar badge: how many queries wait on $user. */
    public static function count(User $user): int
    {
        return count(self::due($user));
    }

    /**
     * The Queries page rows: what waits on the user first, oldest first, then
     * the rest (following), newest first. Vendors get the vendor wording only
     * (QueryView::forVendor): no office names, no organisation, no message text.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(User $user): array
    {
        $vendor = $user->isVendor();
        $today = CarbonImmutable::now(StaffCaseSummary::TIMEZONE)->startOfDay();

        return array_map(function (array $d) use ($user, $vendor, $today) {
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
                'respond' => $vendor ? null : QueryView::inbox($case, $query, $user, $d['step']),
            ];
        }, [...self::oldestFirst(self::due($user)), ...array_reverse(self::oldestFirst(self::following($user)))]);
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
