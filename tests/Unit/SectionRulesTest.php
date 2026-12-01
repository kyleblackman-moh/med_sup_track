<?php

use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;

// Kyle, 2026-11-30: RequestSections rules that need no DB (plain codes and answers).

$types = fn () => [
    ProcurementTypeProfile::AD_HOC_EMERGENCY, ProcurementTypeProfile::AD_HOC_TENDER_UNABLE, ProcurementTypeProfile::AD_HOC_NOT_AWARDED,
    ProcurementTypeProfile::TENDER_EXCESS, ProcurementTypeProfile::TENDER_VARIATION, ProcurementTypeProfile::SPECIAL_REQUEST,
];

it('shows Subsequently Approved only on a Yes, Tender Variation included', function () use ($types) {
    foreach ($types() as $code) {
        expect(RequestSections::isVisible($code, 'variation_details', true))->toBeTrue()
            ->and(RequestSections::isVisible($code, 'variation_details', false))->toBeFalse()
            ->and(RequestSections::isVisible($code, 'variation_details', null))->toBeFalse();
    }
});

it('discards Subsequently Approved rows at submit after a No', function () {
    expect(RequestSections::discardedAtSubmit(ProcurementTypeProfile::TENDER_VARIATION, false))->toContain('variation_details')
        ->and(RequestSections::discardedAtSubmit(ProcurementTypeProfile::TENDER_VARIATION, true))->not->toContain('variation_details');
});
