<?php

use App\Analytics\UnitDwell;
use App\Enums\CaseStatus as S;
use App\Workflow\FileTracking;
use Carbon\CarbonImmutable;

// Kyle, 2026-12-03 (Group G): Time With Each Unit, the day maths. Plain
// arrays: no database. Port of Spain is UTC-4 all year (no daylight saving).

function utcAt(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'UTC');
}

/** One case for UnitDwell::summarise. */
function dwellCase(string $id, array $moves, array $extra = []): array
{
    return [
        'id' => $id,
        'reference' => 'NR-'.$id,
        'item' => 'Item '.$id,
        'href' => '/cases/'.$id,
        'submitted_at' => $moves[0][1] ?? null,
        'moves' => $moves,
        'assignments' => [],
        'vendor_queries' => [],
        ...$extra,
    ];
}

/** @return array<string, array<string, mixed>> the units keyed by key */
function unitsByKey(array $summary): array
{
    return array_column($summary['units'], null, 'key');
}

// Calendar days ---------------------------------------------------------------------------------

it('counts calendar days at Port of Spain midnights, not UTC ones', function () {
    // 03:30 UTC on 2 Dec is 23:30 on 1 Dec in Port of Spain; 04:30 UTC is 00:30 on 2 Dec.
    expect(UnitDwell::calendarDays(utcAt('2026-12-02 03:30'), utcAt('2026-12-02 04:30')))->toBe(1)
        // Both on 1 Dec locally although the UTC dates differ.
        ->and(UnitDwell::calendarDays(utcAt('2026-12-01 13:00'), utcAt('2026-12-02 03:59')))->toBe(0)
        // Both on 2 Dec in UTC but 1 Dec and 2 Dec locally.
        ->and(UnitDwell::calendarDays(utcAt('2026-12-02 03:59'), utcAt('2026-12-02 04:00')))->toBe(1)
        ->and(UnitDwell::calendarDays(utcAt('2026-11-01 12:00'), utcAt('2026-11-11 02:00')))->toBe(9)
        ->and(UnitDwell::calendarDays(utcAt('2026-11-02 12:00'), utcAt('2026-11-01 12:00')))->toBe(0);
});

// Average and median ----------------------------------------------------------------------------

it('works out the average and the median to one decimal', function () {
    expect(UnitDwell::average([]))->toBeNull()
        ->and(UnitDwell::median([]))->toBeNull()
        ->and(UnitDwell::average([1, 2, 4]))->toBe(2.3)
        ->and(UnitDwell::median([9, 1, 4]))->toBe(4.0)
        ->and(UnitDwell::median([10, 1, 2, 3]))->toBe(2.5)
        ->and(UnitDwell::average([0, 0, 30]))->toBe(10.0)
        ->and(UnitDwell::median([0, 0, 30]))->toBe(0.0);
});

it('joins overlapping and touching spans and drops reversed ones', function () {
    $merged = UnitDwell::merge([
        [utcAt('2026-11-05 12:00'), utcAt('2026-11-07 12:00')],
        [utcAt('2026-11-01 12:00'), utcAt('2026-11-03 12:00')],
        [utcAt('2026-11-03 12:00'), utcAt('2026-11-04 12:00')], // touches the first
        [utcAt('2026-11-06 12:00'), utcAt('2026-11-06 13:00')], // inside the second
        [utcAt('2026-11-09 12:00'), utcAt('2026-11-08 12:00')], // reversed
    ]);

    expect($merged)->toHaveCount(2)
        ->and($merged[0][0]->toDateTimeString())->toBe('2026-11-01 12:00:00')
        ->and($merged[0][1]->toDateTimeString())->toBe('2026-11-04 12:00:00')
        ->and($merged[1][1]->toDateTimeString())->toBe('2026-11-07 12:00:00');
});

it('reads status stays from FileTracking, drafts left out and the last one open', function () {
    $stays = FileTracking::stays([
        [S::DRAFT, utcAt('2026-10-30 12:00')],
        [S::SUBMITTED, utcAt('2026-11-01 12:00')],
        [S::IN_REVIEW, utcAt('2026-11-02 12:00')],
        [S::WITH_LEGAL, utcAt('2026-11-03 12:00')],
    ]);

    expect(array_column($stays, 'unit'))->toBe(['cmo', 'technocrats', 'legal'])
        ->and($stays[0]['left']->toDateTimeString())->toBe('2026-11-02 12:00:00')
        ->and($stays[2]['left'])->toBeNull();
});

// Summary ---------------------------------------------------------------------------------------

it('averages per-case totals per unit, longest first, with the median beside it', function () {
    $now = utcAt('2026-12-03 16:00');
    $a = dwellCase('A', [
        [S::SUBMITTED, utcAt('2026-11-01 14:00')],
        [S::CMO_INTAKE, utcAt('2026-11-02 14:00')],   // CMO: 1 Nov to 4 Nov = 3 days (one joined stay)
        [S::IN_REVIEW, utcAt('2026-11-04 14:00')],
        [S::READY_FOR_FILE, utcAt('2026-11-10 14:00')], // CMO again: 10 to 11 Nov = 1 day
        [S::FILE_PREPARED, utcAt('2026-11-11 13:00')],
        [S::WITH_LEGAL, utcAt('2026-11-11 14:00')],   // Legal: 11 to 21 Nov = 10 days
        [S::WITH_PS, utcAt('2026-11-21 14:00')],      // PS: 21 to 23 Nov = 2 days
        [S::NON_OBJECTION_GRANTED, utcAt('2026-11-23 14:00')],
        [S::LETTER_ISSUED, utcAt('2026-11-23 15:00')],
        [S::CLOSED, utcAt('2026-11-23 16:00')],
    ], [
        'assignments' => [
            // Two technocrats side by side: joined, 4 to 9 Nov = 5 days.
            ['purpose' => 'technical', 'assigned_at' => utcAt('2026-11-04 14:00'), 'completed_at' => utcAt('2026-11-08 14:00'), 'cancelled_at' => null],
            ['purpose' => 'technical', 'assigned_at' => utcAt('2026-11-05 14:00'), 'completed_at' => utcAt('2026-11-09 14:00'), 'cancelled_at' => null],
            // A whole-unit CAB row: 4 to 6 Nov = 2 days.
            ['purpose' => 'funding', 'assigned_at' => utcAt('2026-11-04 14:00'), 'completed_at' => utcAt('2026-11-06 14:00'), 'cancelled_at' => null],
            // Not a review unit.
            ['purpose' => 'intake', 'assigned_at' => utcAt('2026-11-01 14:00'), 'completed_at' => null, 'cancelled_at' => null],
        ],
        'vendor_queries' => [
            ['start' => utcAt('2026-11-05 14:00'), 'end' => utcAt('2026-11-07 14:00')], // 2 days
        ],
    ]);
    $b = dwellCase('B', [
        [S::SUBMITTED, utcAt('2026-11-20 14:00')],
        [S::CMO_INTAKE, utcAt('2026-11-20 15:00')],
        [S::WITH_LEGAL, utcAt('2026-11-21 14:00')],  // CMO 20 to 21 = 1 day; Legal 21 Nov to now (3 Dec) = 12 days
    ]);

    $summary = UnitDwell::summarise([$a, $b], $now);
    $units = unitsByKey($summary);

    expect($summary['cases'])->toBe(2)
        ->and(array_column($summary['units'], 'key'))->toBe(['legal', 'technocrats', 'cmo', 'cab', 'ps', 'vendor'])
        ->and($units['legal'])->toMatchArray(['average' => 11.0, 'median' => 11.0, 'cases' => 2])
        ->and($units['technocrats'])->toMatchArray(['average' => 5.0, 'cases' => 1])
        ->and($units['cmo'])->toMatchArray(['average' => 2.5, 'median' => 2.5, 'cases' => 2]) // A: 3 + 1 + 0 (granted, letter: same day)
        ->and($units['cab'])->toMatchArray(['average' => 2.0, 'cases' => 1])
        ->and($units['ps'])->toMatchArray(['average' => 2.0, 'cases' => 1])
        ->and($units['vendor'])->toMatchArray(['average' => 2.0, 'cases' => 1])
        ->and($summary['slowest'])->toMatchArray(['key' => 'legal', 'label' => 'Legal Unit', 'average' => 11.0])
        // Only A reached a decision: submitted 1 Nov, granted 23 Nov.
        ->and($summary['decision'])->toBe(['average' => 22.0, 'median' => 22.0, 'cases' => 1]);
});

it('lists the longest single stays first, at most ten', function () {
    $now = utcAt('2026-12-03 16:00');
    $cases = [];
    for ($i = 1; $i <= 12; $i++) {
        $cases[] = dwellCase((string) $i, [
            [S::SUBMITTED, utcAt('2026-11-01 14:00')],
            [S::WITH_LEGAL, utcAt('2026-11-01 15:00')],
            [S::WITH_PS, utcAt('2026-11-01 14:00')->addDays($i)],
            [S::NON_OBJECTION_GRANTED, utcAt('2026-11-01 14:00')->addDays($i + 1)],
            [S::CLOSED, utcAt('2026-11-01 14:00')->addDays($i + 1)],
        ]);
    }

    $longest = UnitDwell::summarise($cases, $now)['longest'];

    expect($longest)->toHaveCount(10)
        ->and($longest[0])->toBe([
            'id' => '12', 'reference' => 'NR-12', 'item' => 'Item 12', 'href' => '/cases/12',
            'unit' => 'legal', 'unit_label' => 'Legal Unit', 'days' => 12,
        ])
        ->and(array_column($longest, 'days'))->toBe([12, 11, 10, 9, 8, 7, 6, 5, 4, 3]);
});

it('stops open spans at a closed case and runs them to now on a live one', function () {
    $now = utcAt('2026-12-03 16:00');
    $withdrawn = dwellCase('W', [
        [S::SUBMITTED, utcAt('2026-11-01 14:00')],
        [S::CMO_INTAKE, utcAt('2026-11-01 15:00')],
        [S::IN_REVIEW, utcAt('2026-11-02 14:00')],
        [S::WITHDRAWN, utcAt('2026-11-05 14:00')],
    ], [
        // Never completed or cancelled: ends when the case was withdrawn (2 to 5 Nov = 3 days).
        'assignments' => [['purpose' => 'technical', 'assigned_at' => utcAt('2026-11-02 14:00'), 'completed_at' => null, 'cancelled_at' => null]],
        // Still open with the vendor: also ends at the withdrawal (3 to 5 Nov = 2 days).
        'vendor_queries' => [['start' => utcAt('2026-11-03 14:00'), 'end' => null]],
    ]);
    $live = dwellCase('L', [
        [S::SUBMITTED, utcAt('2026-11-30 14:00')],
    ], [
        // Raised but not yet forwarded via the CMO: no start, so not with the vendor.
        'vendor_queries' => [['start' => null, 'end' => null]],
    ]);

    $units = unitsByKey(UnitDwell::summarise([$withdrawn, $live], $now));

    expect($units['technocrats'])->toMatchArray(['average' => 3.0, 'cases' => 1])
        ->and($units['vendor'])->toMatchArray(['average' => 2.0, 'cases' => 1])
        // W: 1 Nov to 2 Nov = 1; L: 30 Nov to now (3 Dec) = 3.
        ->and($units['cmo'])->toMatchArray(['average' => 2.0, 'median' => 2.0, 'cases' => 2]);
});

it('charges no unit for the time a case spends retracted', function () {
    $now = utcAt('2026-12-10 16:00');
    // In review 1 to 4 Nov (3 days), retracted 4 to 9 Nov (5 days, charged to nobody), back in review from 9 Nov.
    $moves = [
        [S::SUBMITTED, utcAt('2026-11-01 14:00')],
        [S::IN_REVIEW, utcAt('2026-11-01 14:00')],
        [S::RETRACTED, utcAt('2026-11-04 14:00')],
        [S::SUBMITTED, utcAt('2026-11-09 14:00')],
        [S::WITH_LEGAL, utcAt('2026-11-09 15:00')],
        [S::WITHDRAWN, utcAt('2026-11-10 14:00')],
    ];
    $reviewed = dwellCase('A', $moves, [
        // An old-round row never closed (defensive): still stops at the retraction, not the case's end.
        'assignments' => [['purpose' => 'technical', 'assigned_at' => utcAt('2026-11-01 14:00'), 'completed_at' => null, 'cancelled_at' => null]],
        'vendor_queries' => [['start' => utcAt('2026-11-02 14:00'), 'end' => null]],
    ]);

    $summary = UnitDwell::summarise([$reviewed], $now);
    $units = unitsByKey($summary);

    // The open row runs 1 to 4 Nov (3) and 9 to 10 Nov (1); the 5 retracted days are cut. Never 9.
    expect($units['technocrats'])->toMatchArray(['average' => 4.0, 'cases' => 1])
        // The query to the vendor, open from 2 Nov: 2 to 4 Nov (2) and 9 to 10 Nov (1).
        ->and($units['vendor'])->toMatchArray(['average' => 3.0, 'cases' => 1])
        // Status stays: nothing is charged to the CMO's Office for the retracted days; Legal has 9 to 10 Nov.
        ->and($units['cmo']['average'])->toBe(0.0)
        ->and($units['legal']['average'])->toBe(1.0);
});

it('ends the stay before a retraction at the retraction and stops a retracted case there', function () {
    $now = utcAt('2026-12-10 16:00');
    $retracted = dwellCase('R', [
        [S::SUBMITTED, utcAt('2026-11-01 14:00')],
        [S::IN_REVIEW, utcAt('2026-11-02 14:00')],
        [S::RETRACTED, utcAt('2026-11-05 14:00')],
    ], [
        'assignments' => [['purpose' => 'funding', 'assigned_at' => utcAt('2026-11-02 14:00'), 'completed_at' => null, 'cancelled_at' => null]],
    ]);

    $units = unitsByKey(UnitDwell::summarise([$retracted], $now));

    // Still retracted at "now" (10 Dec): the open funding row stops on 5 Nov, 3 days, not 38.
    expect($units['cab'])->toMatchArray(['average' => 3.0, 'cases' => 1])
        ->and($units['cmo']['average'])->toBe(1.0);
});

it('counts a final rejection as the decision, never a withdrawal or a return to the CMO', function () {
    $now = utcAt('2026-12-03 16:00');
    $rejected = dwellCase('R', [
        [S::SUBMITTED, utcAt('2026-11-01 14:00')],
        [S::WITH_PS, utcAt('2026-11-02 14:00')],
        [S::RETURNED_TO_CMO, utcAt('2026-11-03 14:00')],
        [S::REJECTED_FINAL, utcAt('2026-11-07 14:00')],
    ]);
    $withdrawn = dwellCase('W', [
        [S::SUBMITTED, utcAt('2026-11-01 14:00')],
        [S::WITHDRAWN, utcAt('2026-11-20 14:00')],
    ]);

    expect(UnitDwell::summarise([$rejected, $withdrawn], $now)['decision'])->toBe(['average' => 6.0, 'median' => 6.0, 'cases' => 1]);
});

it('words the KPI tiles: slowest unit, submission to decision, cases counted', function () {
    $summary = UnitDwell::summarise([
        dwellCase('A', [[S::SUBMITTED, utcAt('2026-11-01 14:00')], [S::WITH_LEGAL, utcAt('2026-11-02 14:00')], [S::WITH_PS, utcAt('2026-11-12 14:00')], [S::NON_OBJECTION_GRANTED, utcAt('2026-11-13 14:00')], [S::CLOSED, utcAt('2026-11-13 15:00')]]),
        dwellCase('B', [[S::SUBMITTED, utcAt('2026-11-01 14:00')], [S::WITH_LEGAL, utcAt('2026-11-02 14:00')], [S::WITH_PS, utcAt('2026-11-07 14:00')], [S::REJECTED_FINAL, utcAt('2026-11-09 14:00')]]),
    ], utcAt('2026-12-03 16:00'));

    expect(array_column($summary['stats'], 'value', 'key'))->toBe([
        'slowest_unit' => 'Legal Unit',
        'submission_to_decision' => '10 days',
        'cases_counted' => '2',
    ])->and($summary['stats'][0]['description'])->toBe('Average 7.5 days, median 7.5 days.')
        ->and($summary['stats'][1]['description'])->toBe('Average over 2 decided cases, median 10 days.')
        ->and(UnitDwell::days(1.0))->toBe('1 day')
        ->and(UnitDwell::days(0.0))->toBe('0 days')
        ->and(UnitDwell::days(12.0))->toBe('12 days');
});

it('returns an empty summary for no cases', function () {
    $summary = UnitDwell::summarise([], utcAt('2026-12-03 16:00'));

    expect($summary['cases'])->toBe(0)
        ->and($summary['slowest'])->toBeNull()
        ->and($summary['longest'])->toBe([])
        ->and($summary['decision'])->toBe(['average' => null, 'median' => null, 'cases' => 0])
        ->and(array_column($summary['units'], 'key'))->toBe(['cmo', 'technocrats', 'cab', 'legal', 'ps', 'vendor'])
        ->and(array_unique(array_column($summary['units'], 'average')))->toBe([null]);
});
