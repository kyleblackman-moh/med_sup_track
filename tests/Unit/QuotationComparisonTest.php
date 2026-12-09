<?php

// Kyle, 2026-12-08: the Quotation Comparison on the case page's Request Details reads
// the summary's own labels and column keys (RequestSummary::quotations). File reads only: no DB.

function quotationComparisonSource(): string
{
    return file_get_contents(__DIR__.'/../../resources/js/components/requests/quotation-comparison.tsx');
}

it('shows the decision view on the case page only', function () {
    $case = file_get_contents(__DIR__.'/../../resources/js/pages/cases/show.tsx');
    $review = file_get_contents(__DIR__.'/../../resources/js/pages/requests/review.tsx');
    $print = file_get_contents(__DIR__.'/../../resources/js/components/requests/print-form.tsx');

    expect($case)->toContain('<RequestSummary summary={summary} idPrefix="case" compactQuotations />')
        ->and($review)->not->toContain('compactQuotations')
        ->and($print)->not->toContain('compactQuotations');
});

it('reads the labels and column keys the server sends', function () {
    $server = file_get_contents(__DIR__.'/../../app/Http/Resources/Requests/RequestSummary.php');
    $source = quotationComparisonSource();

    foreach (['RFQ Number', 'RFQ Sent To', 'No. of Quotations', 'Quotations Considered', 'Basis of Recommendation',
        'Recommended Quotation', 'Recommended Unit Price', 'Total Cost (incl. VAT)', 'Tender Price', 'Previous Price',
        'Change Against Tender Price', 'Change Against Previous Price', 'Notes on Bid'] as $label) {
        expect($server)->toContain("'{$label}' =>")
            ->and($source)->toContain("'{$label}'");
    }

    foreach (['supplier_name', 'brand', 'country_of_origin', 'recommended', 'quantity_offered', 'unit_price', 'total_price',
        'lead_time_days', 'subtotal', 'vat_rate', 'vat', 'ex_stock', 'manufacturer', 'country_of_manufacture', 'remarks', 'reason'] as $key) {
        expect($server)->toContain("'{$key}' =>");
    }
});

it('opens the RFQ band and every specs row in print', function () {
    expect(quotationComparisonSource())->toContain('print:grid')
        ->toContain('print:table-row')
        ->toContain('rowLink')
        ->toContain('aria-expanded={rfqOpen}')
        ->toContain('aria-expanded={open}');
});

it('shows VAT % and the reason for justification in the details table', function () {
    expect(quotationComparisonSource())->toContain("['vat_rate', 'VAT %']")
        ->toContain("['reason', 'Reason for Justification']");
});

it('offers Back to Top once the case header scrolls away, not a floating Next Step', function () {
    $page = file_get_contents(__DIR__.'/../../resources/js/pages/cases/show.tsx');

    expect($page)->toContain('Back to Top')
        ->and($page)->toContain('<header ref={anchorRef}')
        ->and($page)->not->toContain("'aura aura-glow text-primary fixed");
});
