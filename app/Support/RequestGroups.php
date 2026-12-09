<?php

namespace App\Support;

use App\Enums\CaseStatus as S;
use Illuminate\Database\Eloquent\Builder;

/**
 * UI-4: the vendor Requests page's four count cards. Every request is in at
 * most one group (WITHDRAWN and REJECTED_FINAL are in none):
 *
 * - Drafts: DRAFT and RETRACTED (waiting on the vendor; Kyle, 2026-12-04).
 * - Hardcopy due: submitted and still open, the hardcopy not received yet
 *   (hardcopy_received_on IS NULL). No claim about any deadline.
 * - In progress: submitted and still open, the hardcopy received. This
 *   includes NON_OBJECTION_GRANTED: the vendor sees "Under review" until the
 *   letter is issued.
 * - Granted: LETTER_ISSUED and CLOSED (the vendor label "Non-objection granted").
 *
 * The mapping lives here only: the cards, their filter and their counts.
 */
final class RequestGroups
{
    public const DRAFTS = 'drafts';

    public const IN_PROGRESS = 'in_progress';

    public const HARDCOPY_DUE = 'hardcopy_due';

    public const GRANTED = 'granted';

    /** Kyle, 2026-12-09: a filter chip only, not a card: every open request (In Progress and Hardcopy Due). */
    public const UNDER_REVIEW = 'under_review';

    /**
     * Kyle, 2026-12-09: the filter chips, in order ('' is All). Under Review is
     * In Progress plus Hardcopy Due.
     */
    public const CHIPS = [
        '' => 'All',
        self::UNDER_REVIEW => 'Under Review',
        self::HARDCOPY_DUE => 'Hardcopy Due',
        self::DRAFTS => 'Drafts',
        self::GRANTED => 'Granted',
    ];

    /** Card order and labels. */
    public const LABELS = [
        self::DRAFTS => 'Drafts',
        self::IN_PROGRESS => 'In Progress',
        self::HARDCOPY_DUE => 'Hardcopy Due',
        self::GRANTED => 'Granted',
    ];

    /** Submitted and not yet granted or ended. */
    public const OPEN = [
        S::SUBMITTED, S::CMO_INTAKE, S::IN_REVIEW, S::READY_FOR_FILE, S::FILE_PREPARED,
        S::WITH_LEGAL, S::WITH_PS, S::RETURNED_TO_CMO, S::NON_OBJECTION_GRANTED,
    ];

    public const GRANTED_STATUSES = [S::LETTER_ISSUED, S::CLOSED];

    /** The group of one request; null for WITHDRAWN and REJECTED_FINAL. */
    public static function of(S $status, bool $hardcopyReceived): ?string
    {
        return match (true) {
            $status === S::DRAFT || $status === S::RETRACTED => self::DRAFTS,
            in_array($status, self::GRANTED_STATUSES, true) => self::GRANTED,
            in_array($status, self::OPEN, true) => $hardcopyReceived ? self::IN_PROGRESS : self::HARDCOPY_DUE,
            default => null,
        };
    }

    /** Limits $query (cases) to one group. */
    public static function apply(Builder $query, string $group): Builder
    {
        return match ($group) {
            self::DRAFTS => $query->whereIn('cases.status', [S::DRAFT->value, S::RETRACTED->value]),
            self::GRANTED => $query->whereIn('cases.status', self::values(self::GRANTED_STATUSES)),
            self::HARDCOPY_DUE => $query->whereIn('cases.status', self::values(self::OPEN))->whereNull('cases.hardcopy_received_on'),
            self::IN_PROGRESS => $query->whereIn('cases.status', self::values(self::OPEN))->whereNotNull('cases.hardcopy_received_on'),
            self::UNDER_REVIEW => $query->whereIn('cases.status', self::values(self::OPEN)),
        };
    }

    /**
     * Every group's count in ONE grouped query over $query (the caller scopes
     * it to the organisation). Groups with no requests count 0.
     *
     * @return array<string, int>
     */
    public static function counts(Builder $query): array
    {
        // The status values are the enum's own constants, never input, so they are
        // inlined: SQL Server needs the GROUP BY expression to match the SELECT exactly.
        $in = fn (array $statuses) => "cases.status IN ('".implode("','", self::values($statuses))."')";
        $group = 'CASE'
            ." WHEN cases.status IN ('".S::DRAFT->value."','".S::RETRACTED->value."') THEN '".self::DRAFTS."'"
            .' WHEN '.$in(self::GRANTED_STATUSES)." THEN '".self::GRANTED."'"
            .' WHEN '.$in(self::OPEN)." AND cases.hardcopy_received_on IS NULL THEN '".self::HARDCOPY_DUE."'"
            .' WHEN '.$in(self::OPEN)." THEN '".self::IN_PROGRESS."'"
            .' END';

        $rows = $query->toBase()
            ->selectRaw("{$group} AS request_group, COUNT(*) AS request_count")
            ->groupByRaw($group)
            ->pluck('request_count', 'request_group');

        $counts = [];
        foreach (array_keys(self::LABELS) as $key) {
            $counts[$key] = (int) ($rows[$key] ?? 0);
        }

        return $counts;
    }

    /**
     * Kyle, 2026-12-09: the chips' counts from the cards' counts and the
     * organisation's total (All includes withdrawn and finally rejected requests).
     *
     * @param  array<string, int>  $counts
     * @return list<array{key: string, label: string, count: int}>
     */
    public static function chips(array $counts, int $all): array
    {
        $count = fn (string $key) => match ($key) {
            '' => $all,
            self::UNDER_REVIEW => $counts[self::IN_PROGRESS] + $counts[self::HARDCOPY_DUE],
            default => $counts[$key],
        };

        return array_map(fn (string $key) => ['key' => $key, 'label' => self::CHIPS[$key], 'count' => $count($key)], array_keys(self::CHIPS));
    }

    /** True when the request waits on its hardcopy (the Hardcopy Due group). */
    public static function hardcopyDue(S $status, bool $hardcopyReceived): bool
    {
        return self::of($status, $hardcopyReceived) === self::HARDCOPY_DUE;
    }

    /** @param  list<S>  $statuses */
    private static function values(array $statuses): array
    {
        return array_map(fn (S $s) => $s->value, $statuses);
    }
}
