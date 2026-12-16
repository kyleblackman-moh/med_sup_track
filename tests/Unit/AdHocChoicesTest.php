<?php

use App\Http\Resources\Requests\RequestFormView;
use App\Models\CaseRequisition;
use App\Submissions\ProcurementTypeProfile as Types;
use App\Submissions\RequestSections;

// Kyle, 2026-12-16: under Ad Hoc, Emergency and Tender Unable to Supply are ticked, and one of Not Awarded,
// Price Variation or Other Variation may be chosen beside them. No DB.

it('has one type for every combination of the ticks and Not Awarded', function () {
    expect(array_values(Types::COMBINED))->toBe([
        [Types::AD_HOC_EMERGENCY, Types::AD_HOC_TENDER_UNABLE],
        [Types::AD_HOC_EMERGENCY, Types::AD_HOC_NOT_AWARDED],
        [Types::AD_HOC_TENDER_UNABLE, Types::AD_HOC_NOT_AWARDED],
        [Types::AD_HOC_EMERGENCY, Types::AD_HOC_TENDER_UNABLE, Types::AD_HOC_NOT_AWARDED],
    ]);
    foreach (Types::REQUEST_TYPES as $code) {
        // procurement_types.code is 40 characters.
        expect(strlen($code))->toBeLessThanOrEqual(40)
            ->and(Types::for($code)->isAdHocForm())->toBeTrue();
    }
});

it('reads every combination with Emergency ticked as an emergency', function () {
    foreach (Types::COMBINED as $code => $reasons) {
        expect(Types::isEmergency($code))->toBe(in_array(Types::AD_HOC_EMERGENCY, $reasons, true));
    }
    expect(Types::isEmergency(Types::AD_HOC_VARIATION))->toBeFalse();
});

it('leaves out Awarded Supplier and the orders for Not Awarded and for an Ad Hoc variation', function (string $type, ?string $kind, bool $shown) {
    $code = RequestSections::formCode($type, $kind);
    $keys = array_column(RequestSections::visible($code, true, true), 'key');
    $discarded = RequestSections::discardedAtSubmit($code, true);

    foreach (['awarded_supplier', 'existing_arrangement'] as $section) {
        expect(in_array($section, $keys, true))->toBe($shown)
            ->and(in_array($section, $discarded, true))->toBe(! $shown)
            // A submitted case keeps what it has on record.
            ->and(RequestSections::shownOnRecord($code, $section, true, draft: false, hasRows: true))->toBeTrue();
    }
    expect($keys)->toContain('stock', 'quotation_comparison', 'documents')
        ->not->toContain('variation_requested', 'variation_assessment')
        ->and(RequestSections::showsPreviousOrders($code, true))->toBe($shown);

    // A hidden section is never an error, and the contract reference is asked for where Tender Unable is ticked.
    $none = collect();
    $errors = array_column((new RequestSections)->errors($code, new CaseRequisition(['variation_kind' => $kind]), [
        'quotations' => $none, 'tender_awards' => $none, 'purchase_orders' => $none, 'previous_orders' => $none,
        'stock_expiries' => $none, 'variation_rows' => $none,
    ], false), 'key');
    expect(in_array('tender_awards', $errors, true))->toBe($shown && str_contains($type, 'UNABLE'))
        ->and(in_array('requisition.tender_reference', $errors, true))->toBe(str_contains($type, 'UNABLE'))
        ->and($errors)->not->toContain('requisition.variation_kind')
        ->and($errors)->not->toContain('request_type');
})->with([
    [Types::AD_HOC_EMERGENCY, null, true],
    [Types::AD_HOC_TENDER_UNABLE, null, true],
    [Types::AD_HOC_EMERGENCY_TENDER_UNABLE, null, true],
    [Types::AD_HOC_EMERGENCY, 'PRICE', false],
    [Types::AD_HOC_TENDER_UNABLE, 'MANUFACTURER_ORIGIN', false],
    [Types::AD_HOC_EMERGENCY_TENDER_UNABLE, 'PRICE', false],
    [Types::AD_HOC_VARIATION, 'PRICE', false],
    [Types::AD_HOC_VARIATION, 'MANUFACTURER_ORIGIN', false],
    [Types::AD_HOC_NOT_AWARDED, null, false],
    [Types::AD_HOC_EMERGENCY_NOT_AWARDED, null, false],
    [Types::AD_HOC_UNABLE_NOT_AWARDED, null, false],
    [Types::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED, null, false],
]);

it('keeps Not Awarded and a variation kind one choice, and needs the kind when nothing is ticked', function () {
    foreach (array_diff(Types::WITHOUT_AWARDS, [Types::AD_HOC_VARIATION]) as $code) {
        expect(RequestSections::hiddenFields($code))->toContain('variation_kind');
    }
    expect(RequestSections::requiredFields(Types::AD_HOC_VARIATION)['request_type']['variation_kind'])->toBeTrue();
});

it('leaves the other cards as they were', function () {
    expect(RequestSections::formCode(Types::TENDER_VARIATION, 'PRICE'))->toBe(Types::TENDER_VARIATION_PRICE)
        ->and(RequestSections::formCode(Types::TENDER_EXCESS, 'PRICE'))->toBe(Types::TENDER_EXCESS)
        ->and(RequestSections::formCode(Types::SPECIAL_REQUEST, 'PRICE'))->toBe(Types::SPECIAL_REQUEST)
        ->and(array_column(RequestSections::visible(Types::TENDER_VARIATION_PRICE), 'key'))->toContain('awarded_supplier', 'existing_arrangement');
});

it('gives the form its own layout for each ticked reason with a variation, whichever kind', function () {
    $codes = RequestFormView::layoutCodes();

    expect(array_keys($codes))->toBe([Types::AD_HOC_EMERGENCY, Types::AD_HOC_TENDER_UNABLE, Types::AD_HOC_EMERGENCY_TENDER_UNABLE, Types::TENDER_VARIATION]);
    foreach (Types::AD_HOC_VARIATION_FORMS as $type => $code) {
        expect($codes[$type])->toBe(['PRICE' => $code, 'MANUFACTURER_ORIGIN' => $code])
            ->and(array_column(RequestSections::visible($code), 'key'))->not->toContain('awarded_supplier', 'existing_arrangement');
    }
});

it('shows the sections for the variation just chosen, not the one last saved', function () {
    $page = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/requests/ad-hoc/edit.tsx');

    expect($page)->toContain('form.layouts?.[form.layout_codes?.[code]?.[kind] ?? code]')
        ->toContain('layoutFor(shownType, shownKind, state.previousRequest)');
});
