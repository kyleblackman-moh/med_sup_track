<?php

// Kyle, 2026-12-08 ("Calm" spec, step 1): the case page's Request Details (request-details.tsx)
// arranges the server's RequestSummary. File reads only: no DB.

function requestDetailsSource(): string
{
    return file_get_contents(__DIR__.'/../../resources/js/components/requests/request-details.tsx');
}

function requestSummaryServer(): string
{
    return file_get_contents(__DIR__.'/../../app/Http/Resources/Requests/RequestSummary.php');
}

it('is used by the case page only; review and print keep the summary', function () {
    $case = file_get_contents(__DIR__.'/../../resources/js/pages/cases/show.tsx');
    $review = file_get_contents(__DIR__.'/../../resources/js/pages/requests/review.tsx');
    $print = file_get_contents(__DIR__.'/../../resources/js/components/requests/print-form.tsx');

    expect($case)->toContain('<RequestDetails summary={summary} idPrefix="case" />')
        ->and($review)->not->toContain('RequestDetails')
        ->and($print)->not->toContain('RequestDetails');
});

it('reads field labels the server sends', function () {
    foreach (['Contract Reference', 'Clinical Importance (Purpose of Drugs)', 'Purpose of Request', 'Purpose Summary',
        'No. of Suppliers Awarded', 'Total Cost of the Awards', 'Issues Affecting the Tender Qty', 'Outstanding Order Note'] as $label) {
        expect(requestSummaryServer())->toContain("'{$label}'")
            ->and(requestDetailsSource())->toContain("'{$label}'");
    }
});

it('names table captions and column keys the server sends', function () {
    $server = requestSummaryServer();
    preg_match('/const MAIN_COLUMNS[^=]*= \{(.*?)\n\};/s', requestDetailsSource(), $m);

    preg_match_all("/^\s*'?([A-Za-z ]+?)'?: \[(.*?)\],/m", $m[1], $tables, PREG_SET_ORDER);
    expect($tables)->toHaveCount(5);

    foreach ($tables as [, $caption, $keys]) {
        expect($server)->toContain("'{$caption}'");
        preg_match_all("/'([a-z_]+)'/", $keys, $k);
        foreach ($k[1] as $key) {
            expect($server)->toContain("'{$key}' =>");
        }
    }
});

it('opens rows from a stretched arrow button and prints every details row open', function () {
    expect(requestDetailsSource())->toContain('rowLink')
        ->toContain('aria-expanded={isOpen}')
        ->toContain('print:table-row')
        ->not->toContain('even:bg-');
});

it('shows the quotations table only, and no case facts card on the case page', function () {
    $case = file_get_contents(__DIR__.'/../../resources/js/pages/cases/show.tsx');

    expect(requestDetailsSource())->toContain("section.key === 'quotation_comparison' ? orderNotes.rest.filter(isTable)")
        ->and($case)->not->toContain('aria-label="Case summary"');
});

it('shows the Documents tab in the Calm style with download and upload details', function () {
    $case = file_get_contents(__DIR__.'/../../resources/js/pages/cases/show.tsx');
    $docs = file_get_contents(__DIR__.'/../../resources/js/components/cases/case-documents.tsx');

    expect($case)->toContain('<CaseDocuments')
        ->and($docs)->toContain('HEAD_ROW')
        ->toContain('rowLink')
        ->toContain('relative z-10') // Download sits above the row's stretched button
        ->toContain('canDownload && doc.can_download')
        ->toContain('print:table-row');
});
