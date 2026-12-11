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

// Kyle, 2026-12-09: Awarded Suppliers, the orders, Stock Items and the Quotations show every column in the
// row (compact cells, wrapping headers); the Details drop-down is gone.
it('shows every table column in the row, with no Details drop-down', function () {
    $source = requestDetailsSource();

    expect($source)->toContain('{table.columns.map((column) => (')
        ->toContain('<table className="table-sm table">')
        ->toContain('leading-tight')
        ->not->toContain('MAIN_COLUMNS')
        ->not->toContain('DetailsTable')
        ->not->toContain('Show details')
        ->not->toContain('aria-expanded={isOpen}')
        ->not->toContain('even:bg-');
});

it('shows the item facts and the quotations table, and no case facts card on the case page', function () {
    $case = file_get_contents(__DIR__.'/../../resources/js/pages/cases/show.tsx');

    expect(requestDetailsSource())->toContain('isQuotations ? orderNotes.rest.filter((block) => isTable(block) || isItemFacts(block))')
        ->and($case)->not->toContain('aria-label="Case summary"');
});

it('shows the Documents tab as one plain table with every column in the row', function () {
    $case = file_get_contents(__DIR__.'/../../resources/js/pages/cases/show.tsx');
    $docs = file_get_contents(__DIR__.'/../../resources/js/components/cases/case-documents.tsx');

    expect($case)->toContain('<CaseDocuments')
        ->and($docs)->toContain('HEAD_ROW')
        ->not->toContain('CARD')
        ->not->toContain('aria-expanded')
        ->toContain('canDownload && doc.can_download');

    foreach (['Row', 'Document', 'Type', 'Version', 'Uploaded', 'Uploaded By', 'Visibility', 'Action'] as $column) {
        expect($docs)->toMatch('/<th[^>]*>\s*'.$column.'\s*</');
    }
});

it('raises a query in a pop-up from the header and the Queries tab', function () {
    $case = file_get_contents(__DIR__.'/../../resources/js/pages/cases/show.tsx');
    $panel = file_get_contents(__DIR__.'/../../resources/js/components/cases/queries-panel.tsx');

    expect($case)->toContain('onClick={() => setRaiseOpen(true)}')
        ->toContain('<RaiseQueryDialog')
        ->toContain('Query sent to ${routeLabel}')
        ->and($panel)->toContain('export function RaiseQueryDialog')
        ->toContain('Send Query To')
        ->toContain('New Query')
        ->not->toContain('Raise a Query');
});
