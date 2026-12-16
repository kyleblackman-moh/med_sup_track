<?php

use App\Enums\ScanStatus;
use App\Http\Resources\Requests\RequestFormView;
use App\Models\CaseRequisition;
use App\Submissions\ProcurementTypeProfile as Types;
use App\Submissions\RequestSections;

// Kyle, 2026-12-16: under Ad Hoc, Emergency and/or Tender Unable to Supply are ticked, OR one of Not Awarded,
// Price Variation or Other Variation is chosen. Drafts and applications that mixed the two stay readable. No DB.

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
    // Other Variation is the Change of Manufacturer/Country of Origin form; a variation asks for the previous purchase.
    expect($keys)->toContain('stock', 'quotation_comparison', 'documents')
        ->and(in_array('previous_purchase', $keys, true))->toBe($kind !== null);
    foreach (['variation_requested', 'variation_assessment', 'variation_recommendation', 'approval_sought'] as $section) {
        expect(in_array($section, $keys, true))->toBe($kind === 'MANUFACTURER_ORIGIN');
    }
    expect(RequestSections::showsPreviousOrders($code, true))->toBe($shown);

    // A hidden section is never an error, and the contract reference is asked for where Tender Unable is ticked.
    $none = collect();
    $errors = array_column((new RequestSections)->errors($code, new CaseRequisition(['variation_kind' => $kind]), [
        'quotations' => $none, 'tender_awards' => $none, 'purchase_orders' => $none, 'previous_orders' => $none,
        'stock_expiries' => $none, 'variation_rows' => $none,
    ], false), 'key');
    expect(in_array('tender_awards', $errors, true))->toBe($shown && str_contains($type, 'UNABLE'))
        ->and(in_array('requisition.tender_reference', $errors, true))->toBe(str_contains($type, 'UNABLE'))
        ->and($errors)->not->toContain('requisition.variation_kind')
        // A tick with Not Awarded or a variation is no longer a choice: the draft must choose again.
        ->and(in_array('request_type', $errors, true))->toBe(in_array($type, Types::MIXED_AD_HOC, true) || ($kind !== null && $type !== Types::AD_HOC_VARIATION));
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

it('gives the form its own layout for each Ad Hoc variation, one per kind', function () {
    $codes = RequestFormView::layoutCodes();

    expect(array_keys($codes))->toBe([Types::AD_HOC_EMERGENCY, Types::AD_HOC_TENDER_UNABLE, Types::AD_HOC_EMERGENCY_TENDER_UNABLE, Types::AD_HOC_VARIATION, Types::TENDER_VARIATION]);
    foreach (Types::AD_HOC_PRICE_FORMS as $type => $code) {
        expect($codes[$type])->toBe(['PRICE' => $code, 'MANUFACTURER_ORIGIN' => Types::AD_HOC_OTHER_FORMS[$type]]);
    }
    expect(Types::PREVIOUS_PURCHASE_FORMS)->toBe([Types::AD_HOC_VARIATION, ...array_values(Types::AD_HOC_PRICE_FORMS), ...array_values(Types::AD_HOC_OTHER_FORMS)])
        ->and(array_values(array_intersect(Types::TEMPLATE_VARIATIONS, Types::AD_HOC_OTHER_FORMS)))->toBe(array_values(Types::AD_HOC_OTHER_FORMS));
});

it('asks for quotations on an Ad Hoc Price Variation, and not on Other Variation', function () {
    $none = collect();
    $rows = array_fill_keys(['quotations', 'tender_awards', 'purchase_orders', 'previous_orders', 'stock_expiries', 'variation_rows'], $none);
    $keys = fn (string $kind) => array_column((new RequestSections)->errors(
        RequestSections::formCode(Types::AD_HOC_VARIATION, $kind), new CaseRequisition(['variation_kind' => $kind]), $rows, false), 'key');

    expect($keys('PRICE'))->toContain('quotations')->not->toContain('requested_variations')
        ->and($keys('MANUFACTURER_ORIGIN'))->not->toContain('quotations')
        ->toContain('requested_variations', 'requisition.variation_reason', 'requisition.variation_assessment', 'requisition.variation_recommendation');
});

it('needs a linked application or a checked PDF for the previous purchase', function () {
    $code = Types::AD_HOC_PRICE_FORMS[Types::AD_HOC_EMERGENCY];
    $problem = fn (?string $link, array $uploads, ?string $form = null) => RequestSections::previousPurchaseProblem(
        $form ?? $code, new CaseRequisition(['previous_case_id' => $link]), collect($uploads));

    expect($problem(null, []))->toBe(RequestSections::PREVIOUS_PURCHASE_NEEDED)
        ->and($problem(null, [ScanStatus::INFECTED]))->toBe(RequestSections::PREVIOUS_PURCHASE_NEEDED)
        ->and($problem(null, [ScanStatus::PENDING]))->toBe(RequestSections::PREVIOUS_PURCHASE_SCANNING)
        ->and($problem(null, [ScanStatus::CLEAN]))->toBeNull()
        ->and($problem('01jf0000000000000000000000', []))->toBeNull()
        // Not on this form: never asked for, and the link is cleared at submit.
        ->and($problem(null, [], Types::AD_HOC_EMERGENCY))->toBeNull()
        ->and(RequestSections::hiddenFields(Types::AD_HOC_EMERGENCY))->toContain('previous_case_id')
        ->and(RequestSections::hiddenFields($code))->not->toContain('previous_case_id')
        ->and(RequestSections::sectionOf('requisition.previous_case_id'))->toBe('previous_purchase');
});

it('shows the sections for the variation just chosen, not the one last saved', function () {
    $page = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/requests/ad-hoc/edit.tsx');

    expect($page)->toContain('form.layouts?.[form.layout_codes?.[code]?.[kind] ?? code]')
        ->toContain('layoutFor(shownType, shownKind, state.previousRequest)');
});
