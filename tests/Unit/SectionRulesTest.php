<?php

use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Submissions\RequisitionRules;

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

it('shows an optional Additional Notes section just before Documents on every type', function () use ($types) {
    foreach ($types() as $code) {
        foreach ([null, false, true] as $answer) {
            $sections = RequestSections::visible($code, true, $answer);
            $keys = array_column($sections, 'key');
            $notes = collect($sections)->firstWhere('key', 'additional_notes');

            expect(array_slice($keys, -2))->toBe(['additional_notes', 'documents'])
                ->and($notes['label'])->toBe('Additional Notes')
                ->and($notes['optional'])->toBeTrue();
        }
    }
    expect(RequestSections::requiredFields(ProcurementTypeProfile::AD_HOC_EMERGENCY)['additional_notes'])->toBe(['additional_notes' => false])
        ->and(RequestSections::sectionOf('requisition.additional_notes'))->toBe('additional_notes');
});

it('limits Additional Notes to 2000 characters', function () {
    expect(RequisitionRules::requisitionFields(ProcurementTypeProfile::AD_HOC_EMERGENCY)['additional_notes'])->toBe(['type' => 'text', 'max' => 2000]);
});
