<?php

use App\Http\Resources\Cases\StaffCaseDetail;
use App\Letters\RequestLetter;
use App\Models\CaseQuotation;
use App\Models\CaseRequisition;
use App\Models\ProcurementCase;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use Tests\TestCase;

uses(TestCase::class);

// Kyle, 2026-12-15: more than one quotation may be recommended, each with its Qty Recommended.

function caseWithQuotes(array ...$rows): ProcurementCase
{
    $case = new ProcurementCase;
    $case->setRelation('quotations', $case->newCollection(array_map(fn (array $row) => new CaseQuotation($row), $rows)));

    return $case;
}

it('costs each recommended quotation at its Qty Recommended, else its whole bid', function () {
    $case = caseWithQuotes(
        ['supplier_name' => 'A', 'unit_price' => '2', 'quantity_offered' => '1000', 'recommended_quantity' => '400', 'is_recommended' => true, 'vat_rate' => '12.5'],
        ['supplier_name' => 'B', 'unit_price' => '3', 'quantity_offered' => '100', 'is_recommended' => true],
        ['supplier_name' => 'C', 'unit_price' => '1', 'quantity_offered' => '50', 'recommended_quantity' => '50'],
    );

    // 400 x 2 + 12.5% = 900; 100 x 3 = 300; C is not recommended.
    expect($case->totalCost())->toBe('1200.00')
        ->and($case->recommendedQuotations()->pluck('supplier_name')->all())->toBe(['A', 'B'])
        ->and($case->recommendedQuotation())->toBeNull()
        // The bid's own total is unchanged.
        ->and($case->quotations[0]->totalPrice())->toBe('2250.00');
});

it('offers the variation choice on every Ad Hoc type without requiring it', function (string $code) {
    expect(RequestSections::hiddenFields($code))->not->toContain('variation_kind')
        ->and(RequestSections::requiredFields($code)['request_type']['variation_kind'])->toBeFalse();
})->with([
    ProcurementTypeProfile::AD_HOC_EMERGENCY, ProcurementTypeProfile::AD_HOC_TENDER_UNABLE,
    ProcurementTypeProfile::AD_HOC_EMERGENCY_TENDER_UNABLE, ProcurementTypeProfile::AD_HOC_NOT_AWARDED,
]);

it('keeps the variation choice required on a Tender Variation and hidden on a Tender Excess', function () {
    expect(RequestSections::requiredFields(ProcurementTypeProfile::TENDER_VARIATION)['request_type']['variation_kind'])->toBeTrue()
        ->and(RequestSections::hiddenFields(ProcurementTypeProfile::TENDER_EXCESS))->toContain('variation_kind');
});

it('gives CAB the funding figures of every recommended quotation', function () {
    $a = ['supplier_name' => 'A', 'unit_price' => '2', 'quantity_offered' => '1000', 'recommended_quantity' => '400', 'is_recommended' => true];
    $b = ['supplier_name' => 'B', 'unit_price' => '3', 'quantity_offered' => '100', 'is_recommended' => true];
    $summary = function (array ...$rows) {
        $case = caseWithQuotes(...$rows);
        $case->setRelation('requisition', new CaseRequisition(['item_description' => 'Panadol']));

        return (new ReflectionMethod(StaffCaseDetail::class, 'fundingSummary'))->invoke(null, $case);
    };
    $one = collect($summary($a)['fields'])->pluck('value', 'label');
    $two = $summary($a, $b);
    $fields = collect($two['fields'])->pluck('value', 'label');

    expect($summary())->toBeNull()
        ->and($one['Recommended Supplier'])->toBe('A')
        ->and($one['Quantity'])->toBe('400')
        ->and($fields['Recommended Supplier 2'])->toBe('B')
        ->and($fields['Subtotal 2'])->toBe('$300.00')
        ->and($two['total']['value'])->toBe('$1,100.00');
});

it('names every recommended supplier in the letter and adds up what is being bought', function () {
    $case = caseWithQuotes(
        ['supplier_name' => 'A', 'unit_price' => '2', 'quantity_offered' => '1000', 'recommended_quantity' => '400', 'is_recommended' => true],
        ['supplier_name' => 'B', 'unit_price' => '3', 'quantity_offered' => '100', 'is_recommended' => true],
    );
    $case->setRelation('requisition', new CaseRequisition(['item_description' => 'Panadol', 'quantity_requested' => '900']));
    $letter = (new ReflectionClass(RequestLetter::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(RequestLetter::class, 'case'))->setValue($letter, $case);
    $rows = collect((new ReflectionMethod(RequestLetter::class, 'purchaseDetailRows'))->invoke($letter))->pluck(1, 0);

    expect($rows['Recommended Suppliers'])->toBe('A and B')
        ->and($rows['Quantity'])->toBe('500')
        ->and($rows['Total Cost'])->toBe('$1,100.00');
});
