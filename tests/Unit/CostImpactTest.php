<?php

use App\Http\Resources\Requests\RequestSummary;
use App\Letters\RequestLetter;
use App\Models\CasePurchaseOrder;
use App\Models\CaseRequisition;
use App\Models\CaseTenderAward;
use App\Models\CaseVariationRow;
use App\Models\ProcurementCase;
use App\Support\CostImpact;

// Kyle, 2026-12-10: the Cost Impact Summary of a Change of Price. No DB.

/** increase, has award, Qty Awarded, existing, proposed, orders [row, quantity, assigned]. */
function costImpactCases(): array
{
    $order = fn (int $row, string $quantity, bool $assigned = true) => compact('row', 'quantity', 'assigned');

    return [
        'the template' => [true, true, '10.00', '$2.00', '$3.00 per unit', [$order(1, '4 vials')]],
        'several orders' => [true, true, '60000.00', '$80.00', '83', [$order(1, '7,000'), $order(3, '10000')]],
        'nothing purchased' => [true, true, '10.00', '$2.00', '$3.00', []],
        'all purchased' => [true, true, '10.00', '$2.00', '$3.00', [$order(1, '10')]],
        'a decrease' => [false, true, '10.00', '$3.00', '$2.00', [$order(1, '4')]],
        'four decimals, half cents' => [true, true, '2800.75', '0.2205', '0.2315', [$order(1, '12.5')]],
        'words only' => [true, true, '10.00', 'as agreed', 'TBC', [$order(2, 'pending')]],
        'two numbers' => [true, true, '10.00', '$2.00', 'from $2 to $3', [$order(1, '2 boxes of 10')]],
        'no award' => [true, false, null, '$2.00', '$3.00', []],
        'order with no supplier' => [true, true, '10.00', '$2.00', '$3.00', [$order(2, '4', false)]],
        'more than awarded' => [true, true, '1000.00', '$2.00', '$3.00', [$order(1, '1,200.5')]],
        'wrong direction' => [true, true, '10.00', '$3.00', '$2.00', []],
        'no change' => [false, true, '10.00', '$3.00', '$3.00', []],
        'too small' => [true, true, '1.00', '0.0001', '0.0002', []],
    ];
}

const COST_IMPACT_NUMBERS = [
    ['$3.00 per unit', '3.00'], ['4 vials', '4'], ['3,000', '3000'], ['1,234,567.89', '1234567.89'], ['.5', '0.5'], ['TT$ 12.5', '12.5'], ['3.', '3'],
    ['', null], [null, null], ['as agreed', null], ['from $2 to $3', null], ['2 boxes of 10', null], ['3,00', null], ['-4', null], ['- $4', null],
    ['5%', null], ['5 per cent', null], ['50 cents', null], ['10k', null], ['1.5 million', null], ['4 dozen', null], ['2.50.1', null], ['1.23456', null],
];

it('works out the figures of the template Kyle gave', function () {
    expect(CostImpact::compute(...array_values(costImpactCases()['the template'])))->toBe(['problems' => [], 'figures' => [
        'direction' => 'increase',
        'quantity' => '10', 'purchased' => '4', 'remaining' => '6',
        'existing_price' => '2', 'new_price' => '3',
        'original_cost' => '20.00', 'purchased_cost' => '8.00', 'remaining_cost' => '18.00', 'revised_cost' => '26.00',
        'difference' => '6.00', 'percent' => '30',
    ]]);
});

it('reads a free text only when it holds one number', function () {
    foreach (COST_IMPACT_NUMBERS as [$text, $number]) {
        expect(CostImpact::number($text))->toBe($number, (string) $text);
    }
});

it('gives a saving for a decrease and no change once everything is purchased', function () {
    $decrease = CostImpact::compute(...costImpactCases()['a decrease'])['figures'];
    $done = CostImpact::compute(...costImpactCases()['all purchased'])['figures'];

    expect($decrease)->toMatchArray(['direction' => 'decrease', 'revised_cost' => '24.00', 'difference' => '6.00', 'percent' => '20'])
        ->and($done)->toMatchArray(['remaining' => '0', 'revised_cost' => '20.00', 'difference' => '0.00', 'percent' => '0']);
});

it('names what it cannot read and gives no figures', function () {
    $of = fn (string $case) => CostImpact::compute(...costImpactCases()[$case]);

    expect($of('two numbers'))->toBe(['problems' => [
        'Proposed Variation Detail needs a single price, such as $3.00.',
        'Order Row 1: Qty Ordered needs a single number, such as 3,000.',
    ], 'figures' => null])
        ->and($of('order with no supplier')['problems'])->toBe(['Order Row 2: choose the Supplier.'])
        ->and($of('more than awarded')['problems'])->toBe(['The Qty Ordered so far (1,200.5) is more than the Qty Awarded (1,000).'])
        ->and($of('no award')['problems'])->toBe(['The Supplier Name must match an awarded supplier.'])
        ->and($of('wrong direction')['problems'])->toBe(['The new price must be higher than the existing price for a Price Increase.'])
        ->and($of('no change')['problems'])->toBe(['The new price must be lower than the existing price for a Price Decrease.'])
        ->and($of('too small')['figures'])->toBeNull();
});

it('gives the form the same figures and messages (the TypeScript helper, run with Node)', function () {
    $dir = sys_get_temp_dir();
    $script = tempnam($dir, 'cost').'.mjs';
    $file = json_encode('file://'.(DIRECTORY_SEPARATOR === '\\' ? '/' : '').str_replace(['\\', ' '], ['/', '%20'], dirname(__DIR__, 2).'/resources/js/lib/cost-impact.ts'));
    $cases = json_encode(array_values(costImpactCases()));
    $texts = json_encode(array_column(COST_IMPACT_NUMBERS, 0));
    file_put_contents($script, "import { costImpact, singleNumber } from {$file}; console.log(JSON.stringify([{$cases}.map((c) => costImpact(...c)), {$texts}.map(singleNumber)]));");
    exec('node --version', $version, $missing);
    if ($missing !== 0) {
        $this->markTestSkipped('Node is not available.');
    }
    exec('node --experimental-strip-types --no-warnings '.escapeshellarg($script), $output, $status);
    unlink($script);

    expect($status)->toBe(0);
    [$figures, $numbers] = json_decode(implode('', $output), true);
    expect($figures)->toBe(array_map(fn (array $c) => CostImpact::compute(...$c), array_values(costImpactCases())))
        ->and($numbers)->toBe(array_column(COST_IMPACT_NUMBERS, 1));
});

/** A Change of Price case: two awards, orders of each, one requested price increase. */
function costImpactCase(string $kind = 'PRICE', string $proposed = '$3.00'): ProcurementCase
{
    $raw = fn (string $class, array $values) => (new $class)->setRawAttributes($values);
    $case = new ProcurementCase;
    $case->setRelation('requisition', $raw(CaseRequisition::class, ['variation_kind' => $kind]));
    $case->setRelation('tenderAwards', collect([
        $raw(CaseTenderAward::class, ['id' => 1, 'supplier_name' => 'Aventa', 'quantity_awarded' => '99', 'unit_cost' => '9']),
        $raw(CaseTenderAward::class, ['id' => 2, 'supplier_name' => 'Bryden Pi Ltd', 'quantity_awarded' => '10', 'unit_cost' => '2']),
    ]));
    $case->setRelation('purchaseOrders', collect([
        $raw(CasePurchaseOrder::class, ['award_id' => 1, 'quantity_ordered' => 'not known']), // the other supplier's
        $raw(CasePurchaseOrder::class, ['award_id' => 2, 'quantity_ordered' => '4 units']),
    ]));
    $case->setRelation('requestedVariations', collect([
        $raw(CaseVariationRow::class, ['supplier_name' => 'bryden pi ltd ', 'variation_type' => 'PRICE_INCREASE', 'existing_detail' => '$2.00', 'proposed_detail' => $proposed]),
    ]));

    return $case;
}

it('uses the award and the orders of the supplier whose price changes', function () {
    [$impact] = CostImpact::forCase(costImpactCase());

    expect($impact['problems'])->toBe([])->and($impact['figures']['revised_cost'])->toBe('26.00');
});

it('shows on a Change of Price only, once a new price is entered', function () {
    expect(CostImpact::forCase(costImpactCase('MANUFACTURER_ORIGIN')))->toBe([])
        ->and(CostImpact::forCase(costImpactCase(proposed: ' ')))->toBe([]);
});

/** The letter's blocks for the case, built without the database. */
function costImpactLetter(ProcurementCase $case): array
{
    $class = new ReflectionClass(RequestLetter::class);
    $letter = $class->newInstanceWithoutConstructor();
    $class->getProperty('case')->setValue($letter, $case);

    return $class->getMethod('costImpact')->invoke($letter);
}

it('prints the template paragraph under its table in the letter', function () {
    $case = costImpactCase();
    $case->requisition->setRawAttributes(['variation_kind' => 'PRICE', 'item_description' => 'Panadol', 'strength' => '500mg']);
    [$block] = costImpactLetter($case);
    [$table, $first, $second, $third] = $block['blocks'];

    expect($block['title'])->toBe('Cost Impact Summary')
        ->and($table['rows'])->toBe([
            ['Original Estimated Cost', '10', '$2.00', '$20.00'],
            ['Purchased To Date', '4', '$2.00', '$8.00'],
            ['Remaining At New Price', '6', '$3.00', '$18.00'],
            ['Revised Total Cost', '10', '', '$26.00'],
            ['Additional Expenditure Variance (30% Increase)', '', '', '$6.00'],
        ])
        ->and($first['text'])->toBe('The initial cost of purchasing 10 units of Panadol 500mg at $2.00 per unit was estimated at $20.00. To date, four (4) units have been purchased at the original unit price of $2.00, resulting in an expenditure of $8.00.')
        ->and($second['text'])->toBe('Following the price increase from $2.00 to $3.00 per unit, the remaining six (6) units will cost $18.00. The revised total cost of purchasing all 10 units is therefore $26.00 ($8.00 + $18.00).')
        ->and($third['text'])->toBe('This represents an additional expenditure variance of $6.00 ($26.00 – $20.00) to the Ministry, equivalent to a 30% increase over the original estimated total cost.');
});

it('leaves the letter part out, and says why on the review, when a number cannot be read', function () {
    $case = costImpactCase(proposed: 'to be confirmed');
    $blocks = (new ReflectionMethod(RequestSummary::class, 'costImpact'))->invoke(null, $case);

    expect(costImpactLetter($case))->toBe([])
        ->and($blocks)->toBe([['type' => 'fields', 'items' => [[
            'label' => 'Cost Impact Summary',
            'value' => "Not worked out.\nProposed Variation Detail needs a single price, such as $3.00.",
        ]]]]);
});

it('shows the table on the review and the case page', function () {
    [$table] = (new ReflectionMethod(RequestSummary::class, 'costImpact'))->invoke(null, costImpactCase());

    expect($table['caption'])->toBe('Cost Impact Summary')
        ->and($table['rows'][4]['cells'])->toBe(['description' => 'Additional Expenditure Variance (30% Increase)', 'quantity' => '—', 'unit_price' => '—', 'cost' => '$6.00']);
});
