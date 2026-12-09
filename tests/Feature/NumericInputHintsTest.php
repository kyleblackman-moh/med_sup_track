<?php

use App\Submissions\RequisitionRules;

// FORM-ERR-1 (E): number-like inputs on the request form carry inputmode
// "decimal" (or "numeric" for whole numbers) as a keyboard hint only. Never
// type="number", and no client-side check stands in for the server, which
// validates and owns the message. Static checks on the source.

const AD_HOC_DIR = 'js/components/requests/ad-hoc/';

it('gives every number-like request field a numeric keyboard hint', function (string $file, string $pattern) {
    expect(file_get_contents(resource_path(AD_HOC_DIR.$file)))->toMatch($pattern);
})->with([
    'Qty Requested' => ['item-tender-section.tsx', "/field\\('quantity_requested'\\)\\}[^>]*inputMode=\"decimal\"/s"],
    'Average Monthly Consumption' => ['stock-section.tsx', "/field\\('average_monthly_consumption'\\)\\}[^>]*inputMode=\"decimal\"/s"],
    // Kyle, 2026-11-25: both prices are lines of the comparison table (priceLine). Kyle, 2026-12-09: a cost
    // is a MoneyInput (inputMode decimal, two decimal places, shown with a "$").
    'Tender Price' => ['price-section.tsx', "/const priceLine = .*?<MoneyInput\\s+id=\\{id\\}.*?priceLine\\('tender_price'/s"],
    'Previous Price' => ['price-section.tsx', "/const priceLine = .*?<MoneyInput\\s+id=\\{id\\}.*?priceLine\\('previous_price'/s"],
    'Quotation Quantity' => ['quotation-section.tsx', '/readOnly\\s+value=\\{requested\\}/'], // Kyle, 2026-12-02: the Qty Requested, read-only
    'Quotation Unit Price' => ['quotation-section.tsx', "/unit_price: \\(\\s*<MoneyInput\\s+id=\\{id\\('unit_price'\\)\\}/"],
    'Quotation Ex Stock' => ['quotation-section.tsx', "/input\\('quantity_available_now', 'decimal'\\)/"],
    'Qty Awarded' => ['awarded-supplier-section.tsx', "/input\\('quantity_awarded', 'decimal'\\)/"],
    'Unit Cost' => ['awarded-supplier-section.tsx', "/input\\('unit_cost', 'money'\\)/"],
    'Qty on Hand' => ['stock-section.tsx', "/field\\('quantity_on_hand'\\)\\}[^>]*inputMode=\"decimal\"/s"],
    '% Awarded' => ['awarded-supplier-section.tsx', "/input\\('percentage_awarded', 'decimal'\\)/"],
]);

it('maps the cell kinds to inputmode, as a hint only', function () {
    $cells = file_get_contents(resource_path(AD_HOC_DIR.'entry-fields.tsx'));

    // Since 7e15679 a date cell is the calendar picker; every other cell is a text input with the hint.
    expect($cells)->toContain("inputMode={kind === 'decimal' ? 'decimal' : kind === 'integer' ? 'numeric' : undefined}")
        ->and($cells)->toContain("kind === 'date' ? (")
        ->and($cells)->toContain('<DatePicker')
        ->and($cells)->toContain('type="text"');
});

it('never uses type="number" or a client-side pattern on the request form', function () {
    foreach (glob(resource_path(AD_HOC_DIR.'*.tsx')) as $path) {
        $source = file_get_contents($path);

        expect($source)->not->toMatch('/type=["\']number["\']/', basename($path))
            ->and($source)->not->toMatch('/\bpattern=/', basename($path));
    }
});

it('rounds a cost to two decimal places and shows it with a dollar sign', function () {
    // Kyle, 2026-12-09: "10" shows as "$10.00"; more than two decimal places round to the nearest cent.
    $money = file_get_contents(resource_path('js/lib/money.ts'));
    $input = file_get_contents(resource_path(AD_HOC_DIR.'money-input.tsx'));
    $cells = file_get_contents(resource_path(AD_HOC_DIR.'entry-fields.tsx'));

    expect($money)->toContain('export function roundMoney(raw: string): string')
        ->and($money)->toContain('export function withDollar(value: string): string')
        ->and($input)->toContain('inputMode="decimal"')
        ->and($input)->toContain('value={editing ? value : withDollar(value)}')
        ->and($input)->toContain('const rounded = roundMoney(value);')
        ->and($cells)->toContain("kind === 'money' ? (");
});

it('takes Qty Ordered and Qty Delivered as free text', function () {
    // Kyle, 2026-12-09: for example "3,000 boxes" or "Pending"; no numeric keyboard and no comparison.
    $orders = file_get_contents(resource_path(AD_HOC_DIR.'existing-arrangement-section.tsx'));

    expect($orders)->toContain("input('quantity_ordered', 'text', ORDER_QTY_MAX)")
        ->and($orders)->toContain("input('quantity_delivered', 'text', ORDER_QTY_MAX)")
        ->and($orders)->not->toContain('OVER_ORDERED')
        ->and($orders)->toContain('const ORDER_QTY_MAX = 64;')
        ->and(RequisitionRules::ORDER_QTY_MAX)->toBe(64);
});
