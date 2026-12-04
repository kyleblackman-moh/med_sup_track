<?php

namespace App\Analytics;

use App\Enums\CaseStatus;
use App\Enums\ReviewDesk;
use App\Models\ProcurementCase;
use App\Models\Scopes\VisibleToUserScope;
use App\Models\User;
use App\Queries\QueryAccess;
use App\Workflow\FileTracking;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Kyle, 2026-12-03 (Group G, PS Analytics): "Time With Each Unit" on the
 * Analytics page. How long files spend with each unit, worked out here on the
 * server only. Read-only.
 *
 * Every time is stored UTC; days are CALENDAR days in Port of Spain: a stay's
 * days are the number of local midnights between its start and its end (in at
 * 23:00, out at 01:00 the next day is 1 day; in and out the same day is 0).
 * No SLA targets or colours.
 *
 * Where each unit's stays come from:
 * - CMO's Office, Legal Unit, PS Office: the case's status stays from
 *   case_transitions (FileTracking::stays and its UNIT_OF), back-to-back stays
 *   at one unit joined into one stay.
 * - Technocrats and CAB review side by side during In Review, so their stays
 *   are their case_assignments rows: purpose technical (any technocrat role,
 *   DID and CFDD included) and purpose funding, from assigned_at to
 *   completed_at, else cancelled_at, else the case's end or now. user_id is
 *   not read, so whole-unit pool rows count. Overlapping rows (several
 *   reviewers at once) are joined, so time is never counted twice.
 * - Vendor-held queries: queries raised to a vendor role (QueryAccess, by
 *   permission), from when the vendor received them (created_at, or the
 *   forwarded_at of the CMO's forward when routed via the CMO) until the
 *   vendor's first reply, else resolved_at or cancelled_at, else answered_at,
 *   else the case's end or now. Overlapping queries are joined.
 *
 * A case's end is when it was closed, withdrawn or rejected; stays still open
 * at a live case run to now.
 *
 * Per unit: the average and the median of the per-case totals, over the cases
 * that had at least one stay there; longest average first.
 *
 * Decision (submission to decision): the first transition into
 * NON_OBJECTION_GRANTED (T9, the PS grants) or REJECTED_FINAL (T16, the
 * final refusal on the PS's instruction). WITH_PS → RETURNED_TO_CMO (T10) is a
 * query back to the CMO, not a decision; WITHDRAWN is the vendor's or the
 * CMO's withdrawal, not a decision; LETTER_ISSUED and CLOSED follow a grant
 * already counted.
 */
final class UnitDwell
{
    public const TIMEZONE = FileTracking::TIMEZONE;

    /** The units in route order, keys as in FileTracking::LANES. */
    public const UNITS = [
        'cmo' => "CMO's Office",
        'technocrats' => 'Technocrats',
        'cab' => 'CAB',
        'legal' => 'Legal Unit',
        'ps' => 'PS Office',
        'vendor' => 'Vendor-held queries',
    ];

    /** The units read from status stays; the rest come from assignments and queries. */
    private const STATUS_UNITS = ['cmo', 'legal', 'ps'];

    /** The assignment purpose behind each parallel review unit (ReviewDesk values). */
    private const ASSIGNMENT_UNITS = [
        'technocrats' => ReviewDesk::Technical,
        'cab' => ReviewDesk::Funding,
    ];

    /** The decision statuses (see the class comment). */
    public const DECISIONS = [CaseStatus::NON_OBJECTION_GRANTED, CaseStatus::REJECTED_FINAL];

    /** Rows in the longest single stays table. */
    public const LONGEST = 10;

    // Pure maths (no database) -------------------------------------------------------------------

    /** Calendar days in Port of Spain between two instants: local midnights crossed, never negative. */
    public static function calendarDays(CarbonInterface $from, CarbonInterface $to): int
    {
        $start = CarbonImmutable::instance($from)->setTimezone(self::TIMEZONE)->startOfDay();
        $end = CarbonImmutable::instance($to)->setTimezone(self::TIMEZONE)->startOfDay();

        return max(0, (int) round($start->diffInDays($end, false)));
    }

    /** @param list<int|float> $values  The mean to one decimal; null for none. */
    public static function average(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }

    /** @param list<int|float> $values  The median to one decimal (mean of the middle two when even); null for none. */
    public static function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return round($count % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2, 1);
    }

    /**
     * Joins overlapping or touching spans; empty and reversed spans are dropped.
     *
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $spans
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public static function merge(array $spans): array
    {
        $spans = array_values(array_filter($spans, fn (array $s) => $s[1]->greaterThanOrEqualTo($s[0])));
        usort($spans, fn (array $a, array $b) => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());

        $merged = [];
        foreach ($spans as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start->lessThanOrEqualTo($merged[$last][1])) {
                if ($end->greaterThan($merged[$last][1])) {
                    $merged[$last][1] = $end;
                }

                continue;
            }
            $merged[] = [$start, $end];
        }

        return $merged;
    }

    /**
     * The spans with the cut spans removed (both lists already merged).
     *
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $spans
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $cuts
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public static function subtract(array $spans, array $cuts): array
    {
        foreach ($cuts as [$cutStart, $cutEnd]) {
            $next = [];
            foreach ($spans as [$start, $end]) {
                if ($cutEnd->lessThanOrEqualTo($start) || $cutStart->greaterThanOrEqualTo($end)) {
                    $next[] = [$start, $end];

                    continue;
                }
                if ($start->lessThan($cutStart)) {
                    $next[] = [$start, $cutStart];
                }
                if ($end->greaterThan($cutEnd)) {
                    $next[] = [$cutEnd, $end];
                }
            }
            $spans = $next;
        }

        return $spans;
    }

    /**
     * The summary from plain per-case data (no database), for summarise()'s
     * callers and the unit tests. Each case:
     *
     *   id, reference, item, href: shown in the longest stays table;
     *   submitted_at: CarbonInterface|null;
     *   moves: list<[CaseStatus, CarbonInterface]> oldest first (case_transitions);
     *   assignments: list<{purpose: ?string, assigned_at, completed_at, cancelled_at}>;
     *   vendor_queries: list<{start: ?CarbonInterface, end: ?CarbonInterface}> (end null: still with the vendor).
     *
     * @param  iterable<array<string, mixed>>  $cases
     * @return array{
     *     units: list<array{key: string, label: string, average: float|null, median: float|null, cases: int}>,
     *     slowest: array{key: string, label: string, average: float, median: float}|null,
     *     decision: array{average: float|null, median: float|null, cases: int},
     *     longest: list<array{id: string, reference: string|null, item: string|null, href: string|null, unit: string, unit_label: string, days: int}>,
     *     cases: int,
     * }
     */
    public static function summarise(iterable $cases, CarbonImmutable $now): array
    {
        $totals = array_fill_keys(array_keys(self::UNITS), []);
        $decisions = [];
        $stays = [];
        $count = 0;

        foreach ($cases as $case) {
            $count++;
            $statusStays = FileTracking::stays($case['moves'] ?? []);
            $last = $statusStays === [] ? null : $statusStays[count($statusStays) - 1];
            $end = $last !== null && $last['unit'] === null ? $last['entered'] : $now;

            $spans = array_fill_keys(array_keys(self::UNITS), []);
            foreach ($statusStays as $stay) {
                if (in_array($stay['unit'], self::STATUS_UNITS, true)) {
                    $spans[$stay['unit']][] = [$stay['entered'], $stay['left'] ?? $end];
                }
            }
            foreach ($case['assignments'] ?? [] as $row) {
                $unit = array_search(ReviewDesk::tryFrom((string) ($row['purpose'] ?? '')), self::ASSIGNMENT_UNITS, true);
                $start = self::utc($row['assigned_at'] ?? null);
                if ($unit === false || $start === null) {
                    continue;
                }
                $spans[$unit][] = [$start, self::clip(self::utc($row['completed_at'] ?? null) ?? self::utc($row['cancelled_at'] ?? null), $end)];
            }
            foreach ($case['vendor_queries'] ?? [] as $query) {
                $start = self::utc($query['start'] ?? null);
                if ($start !== null) {
                    $spans['vendor'][] = [$start, self::clip(self::utc($query['end'] ?? null), $end)];
                }
            }

            // Kyle, 2026-12-04: the clock stops while the case is RETRACTED (the vendor has it).
            // RETRACTED maps to no unit, so no status stay is charged; assignment and query
            // spans are cut by it too, in case a row outlived the retraction.
            $retracted = [];
            foreach ($statusStays as $stay) {
                if ($stay['status'] === CaseStatus::RETRACTED) {
                    $retracted[] = [$stay['entered'], $stay['left'] ?? $end];
                }
            }

            foreach ($spans as $unit => $unitSpans) {
                $merged = self::subtract(self::merge($unitSpans), self::merge($retracted));
                if ($merged === []) {
                    continue;
                }
                $days = 0;
                foreach ($merged as [$start, $stop]) {
                    $stayDays = self::calendarDays($start, $stop);
                    $days += $stayDays;
                    $stays[] = [
                        'id' => (string) $case['id'],
                        'reference' => $case['reference'] ?? null,
                        'item' => $case['item'] ?? null,
                        'href' => $case['href'] ?? null,
                        'unit' => $unit,
                        'unit_label' => self::UNITS[$unit],
                        'days' => $stayDays,
                        'seconds' => $stop->getTimestamp() - $start->getTimestamp(),
                    ];
                }
                $totals[$unit][] = $days;
            }

            $submitted = self::utc($case['submitted_at'] ?? null);
            foreach ($case['moves'] ?? [] as [$status, $at]) {
                if (in_array($status, self::DECISIONS, true) && $at !== null) {
                    if ($submitted !== null) {
                        $decisions[] = self::calendarDays($submitted, self::utc($at));
                    }
                    break;
                }
            }
        }

        $units = [];
        foreach (self::UNITS as $key => $label) {
            $units[] = [
                'key' => $key,
                'label' => $label,
                'average' => self::average($totals[$key]),
                'median' => self::median($totals[$key]),
                'cases' => count($totals[$key]),
            ];
        }
        // Longest average first; units with no stays last, in route order (usort is stable).
        usort($units, fn (array $a, array $b) => [$a['average'] === null, -($a['average'] ?? 0)] <=> [$b['average'] === null, -($b['average'] ?? 0)]);

        $slowest = $units[0]['average'] === null ? null : [
            'key' => $units[0]['key'],
            'label' => $units[0]['label'],
            'average' => $units[0]['average'],
            'median' => (float) $units[0]['median'],
        ];

        usort($stays, fn (array $a, array $b) => [$b['days'], $b['seconds'], (string) $a['reference']] <=> [$a['days'], $a['seconds'], (string) $b['reference']]);
        $longest = array_map(function (array $stay) {
            unset($stay['seconds']);

            return $stay;
        }, array_slice($stays, 0, self::LONGEST));

        $summary = [
            'units' => $units,
            'slowest' => $slowest,
            'decision' => [
                'average' => self::average($decisions),
                'median' => self::median($decisions),
                'cases' => count($decisions),
            ],
            'longest' => $longest,
            'cases' => $count,
        ];

        return [...$summary, 'stats' => self::stats($summary)];
    }

    /**
     * The KPI tiles (the page's KpiBand: key, label, value, description,
     * href), worded here. Labels are title words (the page capitalises
     * them); descriptions are sentences.
     *
     * @param  array<string, mixed>  $summary
     * @return list<array{key: string, label: string, value: string, description: string, href: null}>
     */
    public static function stats(array $summary): array
    {
        $slowest = $summary['slowest'];
        $decision = $summary['decision'];

        return [
            [
                'key' => 'slowest_unit',
                'label' => 'Slowest Unit',
                'value' => $slowest['label'] ?? '—',
                'description' => $slowest === null
                    ? 'No time with any unit in this period.'
                    : 'Average '.self::days($slowest['average']).', median '.self::days($slowest['median']).'.',
                'href' => null,
            ],
            [
                'key' => 'submission_to_decision',
                'label' => 'Submission To Decision',
                'value' => $decision['average'] === null ? '—' : self::days($decision['average']),
                'description' => $decision['cases'] === 0
                    ? 'No case in this period has a decision yet.'
                    : 'Average over '.number_format($decision['cases']).' decided '.($decision['cases'] === 1 ? 'case' : 'cases').', median '.self::days($decision['median']).'.',
                'href' => null,
            ],
            [
                'key' => 'cases_counted',
                'label' => 'Cases Counted',
                'value' => number_format($summary['cases']),
                'description' => 'Submitted in the chosen period.',
                'href' => null,
            ],
        ];
    }

    /** "1 day", "2.5 days", "11 days". */
    public static function days(?float $days): string
    {
        if ($days === null) {
            return '—';
        }
        $text = rtrim(rtrim(number_format($days, 1), '0'), '.');

        return $text.($text === '1' ? ' day' : ' days');
    }

    // Database --------------------------------------------------------------------------------

    /**
     * The summary for the cases $user can see (VisibleToUserScope; drafts
     * never), filtered by submission date (local days, both ends included)
     * and request type. The caller validates the filters.
     *
     * @param  array{from?: string|null, to?: string|null, type?: int|string|null}  $filters
     * @return array<string, mixed> summarise()
     */
    public static function for(User $user, array $filters = [], ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $cases = self::cases($user, $filters);

        $rows = $cases->toBase()->orderBy('cases.submitted_at')->orderBy('cases.id')
            ->get(['cases.id', 'cases.reference_no', 'cases.submitted_at']);
        if ($rows->isEmpty()) {
            return self::summarise([], $now);
        }

        $ids = fn () => self::cases($user, $filters)->select('cases.id');

        $items = DB::table('case_requisitions')->whereIn('case_id', $ids())
            ->orderBy('id')->get(['case_id', 'item_description'])
            ->unique('case_id')->pluck('item_description', 'case_id');

        $moves = DB::table('case_transitions')->whereIn('case_id', $ids())
            ->orderBy('created_at')->orderBy('id')->get(['case_id', 'to_status', 'created_at'])
            ->groupBy('case_id');

        $assignments = DB::table('case_assignments')->whereIn('case_id', $ids())
            ->whereIn('purpose', array_map(fn (ReviewDesk $d) => $d->value, self::ASSIGNMENT_UNITS))
            ->get(['case_id', 'purpose', 'assigned_at', 'completed_at', 'cancelled_at'])
            ->groupBy('case_id');

        $vendorQueries = self::vendorQueries($ids())->groupBy('case_id');

        $data = $rows->map(fn (object $row) => [
            'id' => (string) $row->id,
            'reference' => $row->reference_no,
            'item' => ($item = $items->get($row->id)) === null ? null : Str::limit((string) $item, 80),
            'href' => route('cases.show', $row->id, false),
            'submitted_at' => self::utc($row->submitted_at),
            'moves' => $moves->get($row->id, collect())
                ->map(fn (object $t) => [CaseStatus::from((string) $t->to_status), self::utc($t->created_at)])->values()->all(),
            'assignments' => $assignments->get($row->id, collect())->map(fn (object $a) => (array) $a)->values()->all(),
            'vendor_queries' => $vendorQueries->get($row->id, collect())->values()->all(),
        ]);

        return self::summarise($data, $now);
    }

    /** @param array{from?: string|null, to?: string|null, type?: int|string|null} $filters */
    private static function cases(User $user, array $filters): Builder
    {
        $query = ProcurementCase::withoutGlobalScopes();
        (new VisibleToUserScope)->applyFor($query, $user);

        $query->where('cases.status', '<>', CaseStatus::DRAFT->value)->whereNotNull('cases.submitted_at');

        if (filled($filters['from'] ?? null)) {
            $query->where('cases.submitted_at', '>=', CarbonImmutable::parse($filters['from'], self::TIMEZONE)->startOfDay()->utc());
        }
        if (filled($filters['to'] ?? null)) {
            $query->where('cases.submitted_at', '<', CarbonImmutable::parse($filters['to'], self::TIMEZONE)->startOfDay()->addDay()->utc());
        }
        if (filled($filters['type'] ?? null)) {
            $query->where('cases.procurement_type_id', (int) $filters['type']);
        }

        return $query;
    }

    /**
     * The vendor-held span of every query raised to a vendor role on the
     * given cases (see the class comment for the start and end).
     *
     * @return Collection<int, array{case_id: string, start: CarbonImmutable|null, end: CarbonImmutable|null}>
     */
    private static function vendorQueries(Builder $caseIds): Collection
    {
        $queries = DB::table('queries')->whereIn('case_id', $caseIds)
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'case_id', 'raised_to_role', 'via_cmo', 'created_at', 'answered_at', 'resolved_at', 'cancelled_at'])
            ->filter(fn (object $q) => QueryAccess::isVendorRole((string) $q->raised_to_role))
            ->values();
        if ($queries->isEmpty()) {
            return collect();
        }

        $queryIds = $queries->pluck('id')->all();
        $messages = collect();
        foreach (array_chunk($queryIds, 1000) as $chunk) {
            $messages = $messages->concat(
                DB::table('query_messages')->whereIn('query_id', $chunk)
                    ->get(['query_id', 'author_role', 'recipient_role', 'created_at', 'forwarded_at']),
            );
        }
        $messages = $messages->groupBy('query_id');

        return $queries->map(function (object $q) use ($messages) {
            $thread = $messages->get($q->id, collect());
            $toVendor = $thread->filter(fn (object $m) => $m->recipient_role === $q->raised_to_role);
            $fromVendor = $thread->filter(fn (object $m) => $m->author_role === $q->raised_to_role);

            // Via the CMO the vendor has it only once the CMO forwarded the first message.
            $start = (bool) $q->via_cmo
                ? self::earliest($toVendor->pluck('forwarded_at')->all())
                : self::utc($q->created_at);

            $end = self::earliest([
                ...$fromVendor->pluck('created_at')->all(),
                $q->resolved_at,
                $q->cancelled_at,
            ]) ?? self::utc($q->answered_at);

            return ['case_id' => (string) $q->case_id, 'start' => $start, 'end' => $end];
        });
    }

    /** @param list<mixed> $values  The earliest of the non-null times, or null. */
    private static function earliest(array $values): ?CarbonImmutable
    {
        $times = array_values(array_filter(array_map(fn ($v) => self::utc($v), $values)));
        usort($times, fn (CarbonImmutable $a, CarbonImmutable $b) => $a->getTimestamp() <=> $b->getTimestamp());

        return $times[0] ?? null;
    }

    /** An open span ends at the case's end; no span runs past it. */
    private static function clip(?CarbonImmutable $at, CarbonImmutable $end): CarbonImmutable
    {
        return $at === null || $at->greaterThan($end) ? $end : $at;
    }

    private static function utc(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)->utc()
            : CarbonImmutable::parse((string) $value, 'UTC');
    }
}
