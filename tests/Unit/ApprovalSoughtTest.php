<?php

use App\Http\Resources\Requests\RequestSummary;
use App\Models\CaseRequisition;
use App\Models\CaseVariationRow;
use App\Models\ProcurementCase;

// Kyle, 2026-11-30: Approval Sought is built from the item and the requested variations, never stored.

function approvalCase(array $rows): ProcurementCase
{
    $case = new ProcurementCase;
    $case->setRelation('requisition', new CaseRequisition(['item_description' => 'Bimatoprost 0.03% eye drops', 'din' => '02245860']));
    $case->setRelation('requestedVariations', collect(array_map(fn (array $r) => (new CaseVariationRow)->setRawAttributes($r), $rows))); // raw: no DB to format dates

    return $case;
}

it('builds Approval Sought from the item and the requested variations', function () {
    $block = RequestSummary::approvalSought(approvalCase([
        ['supplier_name' => 'Supplier D', 'variation_type' => 'MANUFACTURER', 'proposed_detail' => 'Pfizer to Sandoz.', 'applicable_po' => 'PO-2207', 'effective_date' => '2027-01-01'],
        ['supplier_name' => 'Supplier E', 'variation_type' => 'OTHER', 'variation_type_other' => 'Change of pack size', 'proposed_detail' => '5 ml to 3 ml.', 'applicable_po' => null, 'effective_date' => null],
    ]));

    expect($block['type'])->toBe('table')
        ->and($block['caption'])->toBe('Approval Sought')
        ->and(array_column($block['columns'], 'label'))->toBe(['Item Name', 'DIN', 'Supplier', 'Variation Approved', 'Applicable Quantity / PO(s)', 'Effective Period / Date'])
        ->and($block['rows'][0]['cells'])->toBe([
            'item_name' => 'Bimatoprost 0.03% eye drops',
            'din' => '02245860',
            'supplier_name' => 'Supplier D',
            'variation' => 'Change of Manufacturer: Pfizer to Sandoz.',
            'applicable_po' => 'PO-2207',
            'effective_date' => '1 Jan 2027',
        ])
        ->and($block['rows'][1]['cells']['variation'])->toBe('Change of pack size: 5 ml to 3 ml.')
        ->and($block['rows'][1]['cells']['effective_date'])->toBe('—')
        ->and($block['empty'])->toBeNull();
});

it('says how to fill Approval Sought when there is no requested variation', function () {
    expect(RequestSummary::approvalSought(approvalCase([]))['empty'])->toBe('Add a requested variation to see it here.');
});

it('leaves out a row with no supplier and no variation, as the form does', function () {
    $block = RequestSummary::approvalSought(approvalCase([
        ['supplier_name' => '  ', 'variation_type' => null, 'proposed_detail' => null, 'applicable_po' => 'PO-1', 'effective_date' => null],
        ['supplier_name' => 'Supplier D', 'variation_type' => null, 'proposed_detail' => null, 'applicable_po' => null, 'effective_date' => null],
    ]));

    expect($block['rows'])->toHaveCount(1)
        ->and($block['rows'][0]['cells']['supplier_name'])->toBe('Supplier D');

    expect(RequestSummary::approvalSought(approvalCase([
        ['supplier_name' => null, 'variation_type' => null, 'proposed_detail' => ' ', 'applicable_po' => null, 'effective_date' => null],
    ]))['empty'])->toBe('Add a requested variation to see it here.');
});
