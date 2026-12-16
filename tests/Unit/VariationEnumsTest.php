<?php

use App\Enums\VariationChange;
use App\Enums\VariationKind;
use App\Enums\VariationRowKind;
use App\Models\CaseVariationRow;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequisitionRules;

// Kyle, 2026-11-30: the Variation Type list and the two kinds of variation rows. No DB.

it('lists the variation types in the agreed order', function () {
    expect(array_map(fn (VariationChange $c) => $c->label(), VariationChange::cases()))
        ->toBe(['Change of Manufacturer', 'Change of Country of Origin', 'Change of Country of Manufacture', 'Change of Brand', 'Price Increase', 'Price Decrease', 'Other']);
});

// Kyle, 2026-12-14: the Variation of Tender buttons read Price Variation and Change of Manufacturer/Country of Manufacture.
// Kyle, 2026-12-16: the second now reads Other Variation.
it('labels the Variation of Tender buttons', function () {
    expect(array_map(fn (VariationKind $k) => $k->label(), VariationKind::cases()))
        ->toBe(['Price Variation', 'Other Variation']);
});

it('keeps Subsequently Approved and Details of Variation Requested rows apart by kind', function () {
    expect(VariationRowKind::forSection('variation_rows'))->toBe(VariationRowKind::APPROVED)
        ->and(VariationRowKind::forSection('requested_variations'))->toBe(VariationRowKind::REQUESTED)
        ->and(VariationRowKind::forSection('purchase_orders'))->toBeNull()
        ->and(VariationRowKind::APPROVED->section())->toBe('variation_rows');
});

it('names a variation row\'s type by its label, Other by its description, and old free text as typed', function () {
    $row = fn (array $v) => new CaseVariationRow($v);

    expect($row(['variation_type' => 'MANUFACTURER'])->typeLabel())->toBe('Change of Manufacturer')
        ->and($row(['variation_type' => 'OTHER', 'variation_type_other' => 'Pack size'])->typeLabel())->toBe('Pack size')
        ->and($row(['variation_type' => 'OTHER'])->typeLabel())->toBe('Other')
        ->and($row(['variation_type' => 'Price'])->typeLabel())->toBe('Price') // saved before 2026-11-30
        ->and($row([])->typeLabel())->toBeNull();
});

it('accepts the template columns and the existing detail on a variation row, and no longer the old effective detail', function () {
    $fields = RequisitionRules::rowFields('variation_rows', ProcurementTypeProfile::TENDER_VARIATION);

    expect(array_keys($fields))->toBe([
        'client_key', 'id', 'supplier_name', 'correspondence_date', 'variation_type', 'variation_type_other',
        'existing_detail', 'proposed_detail', 'effective_date', 'applicable_po', 'remarks', // Kyle, 2026-11-30: existing_detail back
    ])->and($fields['variation_type'])->toBe(['type' => 'enum', 'enum' => VariationChange::class])
        ->and(RequisitionRules::rowFields('requested_variations', ProcurementTypeProfile::TENDER_VARIATION))->toBe($fields);
});
