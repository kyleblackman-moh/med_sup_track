<?php

use App\Enums\VariationChange;
use App\Enums\VariationRowKind;

// Kyle, 2026-11-30: the Variation Type list and the two kinds of variation rows. No DB.

it('lists the variation types in the agreed order', function () {
    expect(array_map(fn (VariationChange $c) => $c->label(), VariationChange::cases()))
        ->toBe(['Change of Manufacturer', 'Change of Country of Origin', 'Change of Brand', 'Other']);
});

it('keeps Subsequently Approved and Details of Variation Requested rows apart by kind', function () {
    expect(VariationRowKind::forSection('variation_rows'))->toBe(VariationRowKind::APPROVED)
        ->and(VariationRowKind::forSection('requested_variations'))->toBe(VariationRowKind::REQUESTED)
        ->and(VariationRowKind::forSection('purchase_orders'))->toBeNull()
        ->and(VariationRowKind::APPROVED->section())->toBe('variation_rows');
});
