<?php

use App\Submissions\RequestSections;

// Kyle, 2026-11-30: wording on every request type. Reads constants and sources: no DB.

it('asks whether a request was previously made in this current tender cycle', function () {
    expect(RequestSections::PREVIOUS_REQUEST_NEEDED)->toBe('Answer whether a request was previously made in this tender cycle.')
        ->and(file_get_contents(__DIR__.'/../../app/Submissions/RequisitionMessages.php'))
        ->toContain("'Answer Yes or No: was a request previously made in this current tender cycle?'")
        ->not->toContain('for this drug')
        ->and(file_get_contents(__DIR__.'/../../resources/js/components/requests/ad-hoc/request-type-section.tsx'))
        ->toContain("'Was a request previously made in this current tender cycle?'");
});

it('names the orders section Orders Placed with Awarded Suppliers', function () {
    expect(RequestSections::LABELS['existing_arrangement'])->toBe('Orders Placed with Awarded Suppliers');
});

it('gives Average Monthly Consumption room for its label on one line', function () {
    // Kyle, 2026-11-30: at xs "Consumption" wrapped under "Monthly" at 100% zoom.
    expect(file_get_contents(__DIR__.'/../../resources/js/components/requests/ad-hoc/stock-section.tsx'))
        ->toMatch("/field\\('average_monthly_consumption'\\)\\}\\s+width=\"sm\"/");
});
