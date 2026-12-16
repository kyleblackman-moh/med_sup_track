<?php

use App\Models\CaseQuotation;
use App\Models\CaseTenderAward;
use App\Submissions\ExcessQuotations;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;

// Kyle, 2026-12-16: a Tender Excess's quotation belongs to its awarded supplier, whatever its position. No DB.

/** "supplier|remarks" of each pair, then the remarks of the quotations left over. */
function pairedRows(array $quotations, array $awards): array
{
    [$pairs, $extra] = ExcessQuotations::pair(
        collect($quotations)->map(fn (array $q) => (new CaseQuotation)->setRawAttributes($q)),
        collect($awards)->map(fn (array $a) => (new CaseTenderAward)->setRawAttributes($a)),
    );

    return [
        array_map(fn (array $p) => $p[1]->supplier_name.'/'.$p[1]->brand.'|'.($p[0]?->remarks ?? 'new'), $pairs),
        array_map(fn (CaseQuotation $q) => $q->remarks, $extra),
    ];
}

it('keeps each quotation with its supplier', function () {
    $a = ['supplier_name' => 'A', 'brand' => 'x'];
    $b = ['supplier_name' => 'B', 'brand' => 'y'];
    $one = [...$a, 'remarks' => 'for A'];
    $two = [...$b, 'remarks' => 'for B'];

    expect(pairedRows([$two, $one], [$a, $b]))->toBe([['B/y|for B', 'A/x|for A'], []]) // swapped in the form
        ->and(pairedRows([$one, $two], [$b]))->toBe([['B/y|for B'], ['for A']]) // award A removed
        ->and(pairedRows([$one, $two], [[...$a, 'supplier_name' => 'A Ltd'], $b]))->toBe([['A Ltd/x|for A', 'B/y|for B'], []]) // renamed
        ->and(pairedRows([$one], [$a, $b]))->toBe([['A/x|for A', 'B/y|new'], []]) // a new award
        // Two awards of one supplier: the other copied details tell them apart.
        ->and(pairedRows([[...$a, 'brand' => 'z', 'remarks' => 'z'], $one], [$a, [...$a, 'brand' => 'z']]))->toBe([['A/z|z', 'A/x|for A'], []]);
});

it('heads the section Excess Quantity Required on a Tender Excess only', function () {
    expect(RequestSections::label(ProcurementTypeProfile::TENDER_EXCESS, 'quotation_comparison'))->toBe('Excess Quantity Required')
        ->and(RequestSections::label(ProcurementTypeProfile::AD_HOC_EMERGENCY, 'quotation_comparison'))->toBe('Quotation Comparison')
        ->and(array_search('quotation_comparison', array_column(RequestSections::visible(ProcurementTypeProfile::TENDER_EXCESS, true, false), 'key'), true))->toBe(5);
});
