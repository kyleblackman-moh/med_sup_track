<?php

use App\Models\CaseQuotation;
use App\Models\CaseRequisition;
use App\Models\CaseTenderAward;
use App\Models\CaseVariationRow;
use App\Submissions\FormWording;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Submissions\RequisitionRules;

// Kyle, 2026-11-30: RequestSections rules that need no DB (plain codes and answers).

$types = fn () => [
    ProcurementTypeProfile::AD_HOC_EMERGENCY, ProcurementTypeProfile::AD_HOC_TENDER_UNABLE, ProcurementTypeProfile::AD_HOC_EMERGENCY_TENDER_UNABLE,
    ...ProcurementTypeProfile::WITHOUT_AWARDS, ProcurementTypeProfile::TENDER_EXCESS, ProcurementTypeProfile::TENDER_VARIATION, ProcurementTypeProfile::SPECIAL_REQUEST,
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

// Kyle, 2026-11-30: Tender Variation with Change of Manufacturer/Country of Origin follows the template.

it('lays out Change of Manufacturer in the template order', function () {
    $code = RequestSections::formCode(ProcurementTypeProfile::TENDER_VARIATION, 'MANUFACTURER_ORIGIN');
    $head = ['request_type', 'item_tender', 'awarded_supplier', 'existing_arrangement', 'stock', 'quotation_comparison']; // Kyle, 2026-12-10
    $tail = ['variation_requested', 'variation_assessment', 'variation_recommendation', 'approval_sought', 'additional_notes', 'documents'];

    // Kyle, 2026-12-01: Subsequently Approved by MoH sits just before Details of Variation Requested.
    expect($code)->toBe(ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER)
        ->and(array_column(RequestSections::visible($code, true, null), 'key'))->toBe([...$head, ...$tail])
        ->and(array_column(RequestSections::visible($code, true, true), 'key'))->toBe([...$head, 'variation_details', ...$tail]);
});

it('labels the award and orders sections as every other form does on Change of Manufacturer', function () {
    $labels = collect(RequestSections::visible(ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER))->pluck('label', 'key');

    // Kyle, 2026-11-30 (the PDF letter): the orders table is back, under its own name.
    expect($labels['awarded_supplier'])->toBe('Awarded Supplier')
        ->and($labels['existing_arrangement'])->toBe('Orders Placed with Awarded Suppliers')
        ->and($labels['variation_requested'])->toBe('Details of Variation Requested')
        ->and($labels['variation_assessment'])->toBe('Assessment of the Proposed Variation')
        ->and($labels['variation_recommendation'])->toBe('Technical Evaluation and Recommendation')
        ->and($labels['approval_sought'])->toBe('Approval Sought')
        ->and(collect(RequestSections::visible(ProcurementTypeProfile::TENDER_VARIATION))->pluck('label', 'key')['awarded_supplier'])->toBe('Awarded Supplier');
});

it('hides the fields the template leaves out', function () {
    $code = ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER;
    $required = RequestSections::requiredFields($code);

    expect(RequestSections::hiddenFields($code))->toContain(
        'quantity_requested', 'purpose_of_request', 'purpose_summary',
        'tender_issue_explanation', 'outstanding_order_note',
    )
        // Kyle, 2026-12-09: the stock items table is shown, as on the other request types.
        ->and(RequestSections::hiddenFields($code))->not->toContain('stock_expiries', 'no_stock_on_hand')
        ->and($required['stock'])->toHaveKeys(['stock_expiries.item_name', 'stock_expiries.batch_number', 'stock_expiries.expiry_date', 'stock_expiries.quantity'])
        // Kyle, 2026-11-30 (the PDF letter): shown again, optional.
        ->and(RequestSections::hiddenFields($code))->not->toContain('clinical_note', 'tender_awards.country_of_origin')
        ->and($required['item_tender']['clinical_note'])->toBeFalse()
        ->and($required['awarded_supplier']['tender_awards.country_of_origin'])->toBeFalse()
        ->and($required['existing_arrangement'])->toHaveKey('purchase_orders.po_number')
        ->and($required['existing_arrangement'])->not->toHaveKey('tender_issue_explanation')
        ->and(RequestSections::hiddenFields($code))->not->toContain('variation_kind')
        ->and($required['item_tender'])->not->toHaveKey('quantity_requested')
        ->and($required['request_type']['tender_reference'])->toBeTrue()
        ->and($required['stock']['quantity_on_hand'])->toBeTrue()
        ->and($required['stock']['average_monthly_consumption'])->toBeTrue()
        ->and($required['stock']['stock_location'])->toBeFalse()
        // Today's Tender Variation is unchanged.
        ->and(RequestSections::requiredFields(ProcurementTypeProfile::TENDER_VARIATION)['item_tender'])->toHaveKey('quantity_requested');
});

it('gives Change of Price the template form and keeps today\'s form with no kind', function () {
    // Kyle, 2026-11-30: Change of Price follows the Tender Variation template, as Change of Manufacturer.
    expect(RequestSections::formCode(ProcurementTypeProfile::TENDER_VARIATION, 'PRICE'))->toBe(ProcurementTypeProfile::TENDER_VARIATION_PRICE)
        ->and(RequestSections::orderFor(ProcurementTypeProfile::TENDER_VARIATION_PRICE))->toBe(RequestSections::orderFor(ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER))
        ->and(RequestSections::requiredFields(ProcurementTypeProfile::TENDER_VARIATION_PRICE)['stock']['quantity_on_hand'])->toBeTrue()
        ->and(RequestSections::formCode(ProcurementTypeProfile::TENDER_VARIATION, null))->toBe(ProcurementTypeProfile::TENDER_VARIATION)
        ->and(RequestSections::formCode(ProcurementTypeProfile::TENDER_EXCESS, 'MANUFACTURER_ORIGIN'))->toBe(ProcurementTypeProfile::TENDER_EXCESS);
});

it('discards the Change of Manufacturer sections when the kind changes to Price', function () {
    expect(RequestSections::discardedAtSubmit(ProcurementTypeProfile::TENDER_VARIATION, null))
        ->toContain('variation_requested', 'variation_assessment', 'variation_recommendation')
        ->and(RequestSections::discardedAtSubmit(ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER, null))
        // Kyle, 2026-12-10: its quotations are kept.
        ->not->toContain('quotation_comparison')
        ->not->toContain('variation_requested')
        ->not->toContain('existing_arrangement');
});

// Kyle, 2026-12-10.
it('shows an optional Quotation Comparison on both Tender Variation templates, with a typed Qty', function (string $code) {
    $section = collect(RequestSections::visible($code))->firstWhere('key', 'quotation_comparison');
    $quote = new CaseQuotation(['supplier_name' => 'Supplier A', 'unit_price' => '2', 'quantity_offered' => '40']);
    $rows = array_fill_keys(['tender_awards', 'purchase_orders', 'previous_orders', 'stock_expiries', 'variation_rows', 'requested_variations'], collect());
    $errors = fn (string $form) => array_column((new RequestSections)->errors($form, new CaseRequisition(['quantity_requested' => '100']), [...$rows, 'quotations' => collect([$quote])], false), 'key');

    expect($section['optional'])->toBeTrue()
        ->and(RequestSections::hiddenFields($code))->not->toContain('rfq_audience')->not->toContain('price_note')
        ->and(RequestSections::requiredFields($code)['quotation_comparison'])->toHaveKeys(['quotations.supplier_name', 'quotations.quantity_offered', 'price_note'])
        // A Qty Requested left over from another kind is not compared with the typed Qty.
        ->and($errors($code))->not->toContain('quotations.0.quantity_offered')
        ->and($errors(ProcurementTypeProfile::TENDER_EXCESS))->toContain('quotations.0.quantity_offered')
        ->and(sectionErrors($code))->not->toHaveKey('quotations');
})->with(ProcurementTypeProfile::TEMPLATE_VARIATIONS);

it('swaps Contract Reference and Is the drug registered?, and names the section Item Details', function () {
    $js = __DIR__.'/../../resources/js/components/requests/ad-hoc/';
    $type = file_get_contents($js.'request-type-section.tsx');
    $item = file_get_contents($js.'item-tender-section.tsx');

    expect(RequestSections::LABELS['item_tender'])->toBe('Item Details')
        ->and(RequestSections::sectionOf('requisition.tender_reference'))->toBe('request_type')
        ->and(RequestSections::sectionOf('requisition.drug_registered'))->toBe('item_tender')
        ->and($type)->toContain("field('tender_reference')")->not->toContain('drug_registered')
        ->and($item)->toContain("setField('drug_registered'")->not->toContain("field('tender_reference')")
        ->and(sectionErrors(ProcurementTypeProfile::TENDER_EXCESS))->toHaveKey('requisition.tender_reference');
});

it('shows the stock alerts in red with no No Stock on Hand, and the information notes in blue', function () {
    $js = __DIR__.'/../../resources/js/components/';
    $stock = file_get_contents($js.'requests/ad-hoc/stock-section.tsx');

    expect($stock)->not->toContain('label="No Stock on Hand"')->not->toContain('alert-warning')->not->toContain('badge-warning')
        ->and(substr_count($stock, 'alert-error'))->toBe(2)
        ->and(file_get_contents($js.'requests/request-summary.tsx'))->not->toContain('alert-warning')
        ->and(file_get_contents($js.'requests/request-details.tsx'))->not->toContain('alert-warning')
        ->and(file_get_contents(__DIR__.'/../../app/Http/Resources/Requests/RequestSummary.php'))->not->toContain("'No Stock on Hand'")
        ->and(file_get_contents($js.'ui/info-popover.tsx'))->toContain('btn-info')->toContain('bg-info text-info-content');
});

/** Errors of an empty draft of $code, keyed by key (no DB: empty row lists). */
function sectionErrors(string $code, array $fields = []): array
{
    $rows = array_fill_keys(['quotations', 'tender_awards', 'purchase_orders', 'previous_orders', 'stock_expiries', 'variation_rows', 'requested_variations'], collect());

    return collect((new RequestSections)->errors($code, new CaseRequisition($fields), $rows, false))->pluck('message', 'key')->all();
}

it('needs a requested variation and the supplier\'s reason on Change of Manufacturer', function () {
    $errors = sectionErrors(ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER);

    expect($errors['requested_variations'] ?? null)->toBe(RequestSections::REQUESTED_VARIATION_NEEDED)
        ->and($errors['requisition.variation_reason'] ?? null)->toBe('Enter the reason provided by the supplier.')
        ->and(RequestSections::sectionOf('requested_variations.0.supplier_name'))->toBe('variation_requested')
        ->and(RequestSections::sectionOf('requisition.variation_reason'))->toBe('variation_requested')
        ->and(RequestSections::requiredFields(ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER)['variation_requested'])->toMatchArray([
            'requested_variations.supplier_name' => true, 'requested_variations.remarks' => false, 'variation_reason' => true,
        ])
        // Change of Price never asks for them.
        ->and(sectionErrors(ProcurementTypeProfile::TENDER_VARIATION))->not->toHaveKeys(['requested_variations', 'requisition.variation_reason']);
});

it('accepts the requested variation rows and a 2000-character reason on the request form', function () {
    expect(RequisitionRules::FORM_SECTIONS)->toContain('requested_variations')
        ->and(RequisitionRules::ROW_CAPS['requested_variations'])->toBe(20)
        ->and(RequisitionRules::requisitionFields(ProcurementTypeProfile::AD_HOC_EMERGENCY)['variation_reason'])->toBe(['type' => 'text', 'max' => 2000]);
});

it('requires the assessment and the recommendation but not the conditions', function () {
    $code = ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER;
    $required = RequestSections::requiredFields($code);
    $errors = sectionErrors($code);

    expect($required['variation_assessment'])->toBe(['variation_assessment' => true])
        ->and($required['variation_recommendation'])->toBe(['variation_recommendation' => true, 'variation_conditions' => false])
        ->and($errors['requisition.variation_assessment'] ?? null)->toBe('Enter the assessment of the proposed variation.')
        ->and($errors['requisition.variation_recommendation'] ?? null)->toBe("Enter NIPDEC's recommendation.")
        ->and($errors)->not->toHaveKey('requisition.variation_conditions')
        ->and(RequestSections::sectionOf('requisition.variation_conditions'))->toBe('variation_recommendation')
        ->and(sectionErrors($code, ['variation_assessment' => 'Checked.', 'variation_recommendation' => 'Recommended.']))
        ->not->toHaveKeys(['requisition.variation_assessment', 'requisition.variation_recommendation'])
        ->and(sectionErrors(ProcurementTypeProfile::TENDER_VARIATION))->not->toHaveKeys(['requisition.variation_assessment', 'requisition.variation_recommendation']);

    foreach (['variation_assessment', 'variation_recommendation', 'variation_conditions'] as $field) {
        expect(RequisitionRules::requisitionFields(ProcurementTypeProfile::AD_HOC_EMERGENCY)[$field])->toBe(['type' => 'text', 'max' => 2000]);
    }
});

it('puts the template\'s seven considerations and the recommendation bubble on the form', function () {
    $assessment = file_get_contents(__DIR__.'/../../resources/js/components/requests/ad-hoc/variation-assessment-section.tsx');
    $recommendation = file_get_contents(__DIR__.'/../../resources/js/components/requests/ad-hoc/variation-recommendation-section.tsx');

    // Kyle, 2026-12-08: the same seven points, shortened.
    expect($assessment)->toContain('Describe the assessment, covering what applies:')
        ->and(preg_match('/const CONSIDERATIONS = \[(.*?)\];/s', $assessment, $list))->toBe(1)
        ->and(substr_count($list[1], "',"))->toBe(7)
        ->and($recommendation)->toContain('State whether the requested variation is recommended, not recommended, or recommended subject to conditions. Provide reasons.')
        ->and($recommendation)->toContain('Conditions, implementation date, document requirements, monitoring or limitations.')
        // The note is read with its text box.
        ->and($assessment)->toContain('describedById={infoId}')->toContain('<InfoPopover id={infoId}')
        ->and($recommendation)->toContain('describedById={infoId}')->toContain('<InfoPopover id={infoId}');
});

it('keeps a submitted case\'s Subsequently Approved rows on record whatever the answer', function () {
    $tv = ProcurementTypeProfile::TENDER_VARIATION;

    // A draft follows the form: a Yes only.
    expect(RequestSections::shownOnRecord($tv, 'variation_details', false, true, true))->toBeFalse()
        ->and(RequestSections::shownOnRecord($tv, 'variation_details', true, true, false))->toBeTrue()
        // Submitted before 2026-11-30 (shown on every Tender Variation then): rows saved stay visible.
        ->and(RequestSections::shownOnRecord($tv, 'variation_details', false, false, true))->toBeTrue()
        ->and(RequestSections::shownOnRecord($tv, 'variation_details', null, false, true))->toBeTrue()
        ->and(RequestSections::shownOnRecord($tv, 'variation_details', false, false, false))->toBeFalse()
        // Other sections are as the form shows them.
        ->and(RequestSections::shownOnRecord($tv, 'quotation_comparison', false, false, true))->toBeTrue();
});

it('lists what was not saved in the order of the form code', function () {
    $dropped = ['requisition.din' => 'DIN is too long.', 'variation_rows.0.supplier_name' => 'Supplier is too long.'];

    expect(array_column(FormWording::notSaved($dropped), 'section'))->toBe(['item_tender', 'variation_details'])
        ->and(array_column(FormWording::notSaved($dropped, ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER), 'section'))->toBe(['item_tender', 'variation_details'])
        ->and(FormWording::notSaved($dropped, ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER)[1]['section_label'])->toBe('Subsequently Approved by MoH');
});

// Kyle, 2026-11-30: a requested variation's Existing Detail is what the award says.

it('takes the existing detail from the award of the same supplier, else the only award', function () {
    $award = fn (array $a) => new CaseTenderAward($a);
    $one = collect([$award(['supplier_name' => 'Aventa Health Ltd', 'manufacturer' => 'Allergan Inc.', 'country_of_origin' => 'United States', 'brand' => 'Lumigan'])]);
    $two = $one->push($award(['supplier_name' => 'Smith Robertson', 'manufacturer' => 'Bausch', 'country_of_origin' => 'Canada', 'country_of_manufacture' => 'Mexico']));

    expect(RequestSections::awardDetail('MANUFACTURER', 'anyone', collect([$one->first()])))->toBe('Allergan Inc.')
        ->and(RequestSections::awardDetail('COUNTRY_OF_ORIGIN', ' smith robertson ', $two))->toBe('Canada')
        ->and(RequestSections::awardDetail('COUNTRY_OF_MANUFACTURE', 'Smith Robertson', $two))->toBe('Mexico') // Kyle, 2026-12-16
        ->and(RequestSections::awardDetail('BRAND', 'Aventa Health Ltd', $two))->toBe('Lumigan')
        ->and(RequestSections::awardDetail('MANUFACTURER', 'Nobody', $two))->toBeNull() // two awards, no match
        ->and(RequestSections::awardDetail('BRAND', 'Smith Robertson', $two))->toBeNull() // blank on the award
        ->and(RequestSections::awardDetail('OTHER', 'Aventa Health Ltd', $two))->toBeNull();
});

it('requires the existing detail and checks it against the award', function () {
    $code = ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER;
    $awards = collect([new CaseTenderAward(['supplier_name' => 'Aventa', 'manufacturer' => 'Allergan Inc.'])]);
    $errors = fn (array $row) => collect((new RequestSections)->errors($code, new CaseRequisition(['variation_kind' => 'MANUFACTURER_ORIGIN']), [
        ...array_fill_keys(['quotations', 'purchase_orders', 'previous_orders', 'stock_expiries', 'variation_rows'], collect()),
        'tender_awards' => $awards,
        'requested_variations' => collect([(new CaseVariationRow)->setRawAttributes(['supplier_name' => 'Aventa', 'variation_type' => 'MANUFACTURER', ...$row])]),
    ], false))->pluck('message', 'key');

    expect(RequestSections::requiredFields($code)['variation_requested'])->toHaveKey('requested_variations.existing_detail')
        ->and($errors([])->keys())->toContain('requested_variations.0.existing_detail')
        ->and($errors(['existing_detail' => 'Pfizer'])['requested_variations.0.existing_detail'])
        ->toBe('Requested Variation Row 1: Existing Detail must match the award (Allergan Inc.).')
        ->and($errors(['existing_detail' => 'allergan inc.'])->keys())->not->toContain('requested_variations.0.existing_detail')
        // Kyle, 2026-12-16: blank on the award: filled in there, never typed here; Other is typed.
        ->and($errors(['variation_type' => 'BRAND', 'existing_detail' => 'Typed'])['requested_variations.0.existing_detail'])
        ->toBe("Requested Variation Row 1: Existing Detail comes from Awarded Supplier. Enter the supplier's Brand there.")
        ->and($errors(['variation_type' => 'OTHER', 'variation_type_other' => 'Pack size', 'existing_detail' => 'Box of 10'])->keys())->not->toContain('requested_variations.0.existing_detail');
});

it('starts a price change from the awarded unit cost and keeps types to their kind', function () {
    $awards = collect([new CaseTenderAward(['supplier_name' => 'Bryden Pi Ltd', 'unit_cost' => '80'])]);

    expect(RequestSections::awardDetail('PRICE_INCREASE', 'Bryden Pi Ltd', $awards))->toBe('$80.00')
        ->and(RequestSections::awardDetail('PRICE_DECREASE', 'bryden pi ltd ', $awards))->toBe('$80.00');

    $row = fn (string $type, string $existing = '') => new CaseVariationRow([
        'supplier_name' => 'Bryden Pi Ltd', 'variation_type' => $type, 'existing_detail' => $existing, 'proposed_detail' => '$83.00',
    ]);
    $errors = fn (string $code, CaseVariationRow $r) => collect((new RequestSections)->errors($code, new CaseRequisition(['variation_reason' => 'Freight.']), [
        ...array_fill_keys(['quotations', 'purchase_orders', 'previous_orders', 'stock_expiries', 'variation_rows'], collect()),
        'tender_awards' => $awards, 'requested_variations' => collect([$r]),
    ], false))->pluck('message', 'key')->all();

    // "$80" matches "$80.00": prices compare as amounts.
    expect($errors(ProcurementTypeProfile::TENDER_VARIATION_PRICE, $row('PRICE_INCREASE', '$80')))->not->toHaveKey('requested_variations.0.existing_detail')
        ->and($errors(ProcurementTypeProfile::TENDER_VARIATION_PRICE, $row('PRICE_INCREASE', '$79.00')))->toHaveKey('requested_variations.0.existing_detail')
        ->and($errors(ProcurementTypeProfile::TENDER_VARIATION_PRICE, $row('MANUFACTURER'))['requested_variations.0.variation_type'] ?? null)
        ->toBe('Requested Variation Row 1: Variation Type must be a price change.')
        ->and($errors(ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER, $row('PRICE_INCREASE')))->toHaveKey('requested_variations.0.variation_type')
        // Kyle, 2026-12-16: Other is back on the manufacturer/origin form (with its description), not on Price Variation.
        ->and($errors(ProcurementTypeProfile::TENDER_VARIATION_PRICE, $row('OTHER'))['requested_variations.0.variation_type'] ?? null)
        ->toBe('Requested Variation Row 1: Variation Type must be a price change.')
        ->and($errors(ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER, $row('OTHER', 'Box of 10')))->not->toHaveKey('requested_variations.0.variation_type')
        ->toHaveKey('requested_variations.0.variation_type_other');
});

it('takes the existing detail from the latest approved change of the same kind, else the award', function () {
    // Kyle, 2026-12-01: India (award) → China → USA (approved); the new request starts from USA.
    $awards = collect([new CaseTenderAward(['supplier_name' => 'Bryden Pi Ltd', 'country_of_origin' => 'India', 'unit_cost' => '80'])]);
    $approved = fn (string $type, string $from, string $to, ?string $date) => (new CaseVariationRow)->setRawAttributes([
        'supplier_name' => 'Bryden Pi Ltd', 'variation_type' => $type, 'existing_detail' => $from, 'proposed_detail' => $to, 'effective_date' => $date,
    ]);
    // Out of table order on purpose: the dates decide.
    $history = collect([
        $approved('COUNTRY_OF_ORIGIN', 'China', 'USA', '2025-08-05'),
        $approved('COUNTRY_OF_ORIGIN', 'India', 'China', '2025-03-10'),
        $approved('MANUFACTURER', 'Baxter', 'Fresenius', '2025-09-01'),
        $approved('PRICE_INCREASE', '$80.00', '83', '2025-04-01'),
    ]);

    expect(RequestSections::approvedDetail('COUNTRY_OF_ORIGIN', ' bryden pi ltd', $history))->toBe('USA')
        ->and(RequestSections::approvedDetail('PRICE_DECREASE', 'Bryden Pi Ltd', $history))->toBe('$83.00') // one price history
        ->and(RequestSections::approvedDetail('BRAND', 'Bryden Pi Ltd', $history))->toBeNull()
        ->and(RequestSections::approvedDetail('COUNTRY_OF_ORIGIN', 'Someone Else', $history))->toBeNull();

    $errors = fn (string $existing, bool $yes) => collect((new RequestSections)->errors(ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER, new CaseRequisition(['variation_kind' => 'MANUFACTURER_ORIGIN']), [
        ...array_fill_keys(['quotations', 'purchase_orders', 'previous_orders', 'stock_expiries'], collect()),
        'variation_rows' => $history, 'tender_awards' => $awards,
        'requested_variations' => collect([new CaseVariationRow(['supplier_name' => 'Bryden Pi Ltd', 'variation_type' => 'COUNTRY_OF_ORIGIN', 'existing_detail' => $existing, 'proposed_detail' => 'Mexico'])]),
    ], $yes))->pluck('message', 'key')->all();

    expect($errors('USA', true))->not->toHaveKey('requested_variations.0.existing_detail')
        ->and($errors('India', true)['requested_variations.0.existing_detail'] ?? null)
        ->toBe('Requested Variation Row 1: Existing Detail must match the latest approved change (USA).')
        // Answered No: the approved table is hidden, so the award stands.
        ->and($errors('India', false))->not->toHaveKey('requested_variations.0.existing_detail');
});
