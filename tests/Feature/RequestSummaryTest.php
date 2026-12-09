<?php

use App\Enums\DocumentVisibility;
use App\Enums\Role;
use App\Enums\ScanStatus;
use App\Http\Resources\Requests\RequestSummary;
use App\Models\CaseVariationRow;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Submissions\SubmitCase;
use App\Support\Display;
use Carbon\CarbonImmutable;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

// Slice V2-3: the one read-only request summary (RequestSummary) used by the
// Review step, the vendor's request page and the staff case page.
// DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    Storage::fake('documents');
    Queue::fake();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/** A complete draft of $code (both save steps, the variation for a Tender Variation). */
function summaryDraft(string $code = 'AD_HOC_TENDER_UNABLE'): array
{
    [$case, $vendor] = newDraft($code);
    saveCompleteAdHoc($case, $vendor);

    return [ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor];
}

/** The summary as $viewer gets it (signed in: the models' scopes follow the user, as in a request). */
function summaryOf(ProcurementCase $case, User $viewer, bool $forStaff = false): array
{
    test()->actingAs($viewer);

    return RequestSummary::for(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $viewer, $forStaff);
}

/** The section with $key. */
function summarySection(array $summary, string $key): ?array
{
    return collect($summary['sections'])->firstWhere('key', $key);
}

/** Every label => value pair of a section's field blocks. */
function summaryFields(array $summary, string $key): array
{
    return collect(summarySection($summary, $key)['blocks'])->where('type', 'fields')
        ->flatMap(fn (array $block) => collect($block['items'])->pluck('value', 'label'))->all();
}

/** A section's table block with $caption. */
function summaryTable(array $summary, string $key, string $caption): ?array
{
    return collect(summarySection($summary, $key)['blocks'])->where('type', 'table')->firstWhere('caption', $caption);
}

// 1. Sections, order and numbering -------------------------------------------------------

it('lists the type\'s visible sections in form order, numbered among the visible ones', function (string $code) {
    [$case, $vendor] = summaryDraft($code);
    $summary = summaryOf($case, $vendor);

    // V2-5: a complete Tender Variation answers Yes (saveCompleteAdHoc); the others answer No.
    $visible = RequestSections::visible($code, true, $code === 'TENDER_VARIATION');
    expect(array_column($summary['sections'], 'key'))->toBe(array_column($visible, 'key'))
        ->and(array_column($summary['sections'], 'label'))->toBe(array_column($visible, 'label'))
        ->and(array_column($summary['sections'], 'number'))->toBe(range(1, count($visible)))
        // 2026-11-25: Orders Placed with Awarded Suppliers shows for every type; variation details on a Tender Variation.
        ->and(count($visible))->toBe($code === 'TENDER_VARIATION' ? 9 : 8) // Kyle, 2026-11-30: + Additional Notes
        ->and($summary['sections'][0]['key'])->toBe('request_type')
        ->and($summary['type_label'])->toBe(procurementTypeByCode($code)->name);
})->with(ProcurementTypeProfile::REQUEST_TYPES);

it('shows Subsequently Approved by MoH on a Tender Variation that answers Yes, and not on the other types answering No', function (string $code) {
    [$case, $vendor] = summaryDraft($code);
    $summary = summaryOf($case, $vendor);

    if ($code === 'TENDER_VARIATION') {
        $table = summaryTable($summary, 'variation_details', 'Subsequently Approved by MoH');
        expect(summarySection($summary, 'variation_details')['number'])->toBe(3)
            ->and(array_column($table['rows'], 'label'))->toBe(['Variation Row 1'])
            ->and($table['rows'][0]['cells'])->toBe([
                'supplier_name' => 'Supplier D',
                'correspondence_date' => '15 Oct 2026',
                'variation_type' => 'Change of Manufacturer',
                'existing_detail' => 'Pfizer', // Kyle, 2026-11-30
                'proposed_detail' => 'Sandoz',
                'effective_date' => '1 Jan 2027',
                'applicable_po' => 'PO-2207',
                'remarks' => Display::EMPTY,
            ]);
    } else {
        expect(summarySection($summary, 'variation_details'))->toBeNull();
    }
})->with(ProcurementTypeProfile::REQUEST_TYPES);

// V2-5: section 1 and Subsequently Approved by MoH ----------------------------------------

it('shows the previous-request answer in section 1 as Yes, No or a dash', function (?bool $answer, string $shown) {
    [$case, $vendor] = newDraft('TENDER_EXCESS');
    saveDraft($case, $vendor, [
        'previous_request_in_cycle' => $answer,
        'requisition' => ['tender_cycle_start' => '2026-01-01', 'tender_cycle_end' => '2026-12-31'],
    ]);
    $summary = summaryOf($case, $vendor);

    expect($summary['sections'][0])->toMatchArray(['key' => 'request_type', 'number' => 1, 'label' => 'Request Type'])
        ->and(summaryFields($summary, 'request_type'))->toBe([
            'Request Type' => 'Excess Tender',
            'Tender Cycle Start' => '1 Jan 2026',
            'Tender Cycle End' => '31 Dec 2026',
            RequestSummary::PREVIOUS_REQUEST_LABEL => $shown,
        ]);
})->with(['yes' => [true, 'Yes'], 'no' => [false, 'No'], 'unanswered' => [null, Display::EMPTY]]);

it('shows the variation rows of a Tender Variation as a table, with a dash for an empty value', function () {
    [$case, $vendor] = newDraft('TENDER_VARIATION');
    saveDraft($case, $vendor, ['previous_request_in_cycle' => true, 'variation_rows' => [
        variationEntry(),
        ['variation_type' => 'OTHER', 'variation_type_other' => 'Pack size', 'proposed_detail' => '3,600 units'],
    ]]);
    $table = summaryTable(summaryOf($case, $vendor), 'variation_details', 'Subsequently Approved by MoH');

    // Kyle, 2026-11-30: the template's columns.
    expect(array_column($table['columns'], 'label'))->toBe([
        'Supplier Name', 'Correspondence Date', 'Variation Type', 'Existing Detail', 'Proposed Variation Detail', 'Effective Date', 'Applicable PO/Order', 'Remarks',
    ])
        ->and(array_column($table['rows'], 'label'))->toBe(['Variation Row 1', 'Variation Row 2'])
        ->and($table['rows'][1]['cells'])->toBe([
            'supplier_name' => Display::EMPTY, 'correspondence_date' => Display::EMPTY, 'variation_type' => 'Pack size',
            'existing_detail' => Display::EMPTY, 'proposed_detail' => '3,600 units', 'effective_date' => Display::EMPTY, 'applicable_po' => Display::EMPTY, 'remarks' => Display::EMPTY,
        ])
        ->and($table['empty'])->toBeNull();
});

it('says "None entered" for a Tender Variation with no variation rows', function () {
    [$case, $vendor] = newDraft('TENDER_VARIATION');

    expect(summaryTable(summaryOf($case, $vendor), 'variation_details', 'Subsequently Approved by MoH'))
        ->toMatchArray(['rows' => [], 'empty' => RequestSummary::NONE]);
});

it('shows the Approved Tender Excesses table for a Yes or a Tender Excess, with the new fields (Kyle, 2026-11-27)', function (string $code, ?bool $answer, bool $shown) {
    [$case, $vendor] = newDraft($code);
    saveDraft($case, $vendor, ['previous_request_in_cycle' => $answer, 'requisition' => [
        'outstanding_order_note' => 'no confirmed delivery date', 'purpose_of_request' => 'Interim supply.',
        'rfq_number' => 'RFQ 142/2026', 'basis_of_recommendation' => 'availability and lead time',
    ]]);
    $summary = summaryOf($case, $vendor);

    $table = summaryTable($summary, 'existing_arrangement', 'Approved Tender Excesses');
    expect($table === null)->toBe(! $shown);
    if ($shown) {
        expect($table)->toMatchArray(['rows' => [], 'empty' => RequestSummary::NONE]);
    }
    expect(summaryFields($summary, 'existing_arrangement')['Outstanding Order Note'])->toBe('no confirmed delivery date')
        ->and(summaryFields($summary, 'item_tender')['Purpose of Request'])->toBe('Interim supply.')
        ->and(summaryFields($summary, 'quotation_comparison'))->toMatchArray(['RFQ Number' => 'RFQ 142/2026', 'Basis of Recommendation' => 'availability and lead time']);
})->with([
    'ad hoc, yes' => ['AD_HOC_EMERGENCY', true, true],
    'ad hoc, no' => ['AD_HOC_EMERGENCY', false, false],
    'tender excess, no' => ['TENDER_EXCESS', false, true],
]);

it('never shows the variation rows when the answer is not Yes, even if hidden rows exist', function (?bool $answer) {
    [$case, $vendor] = newDraft('TENDER_EXCESS');
    saveDraft($case, $vendor, ['previous_request_in_cycle' => $answer, 'variation_rows' => [variationEntry()]]);
    $summary = summaryOf($case, $vendor);

    expect(summarySection($summary, 'variation_details'))->toBeNull()
        ->and(json_encode($summary))->not->toContain('Sandoz')->not->toContain('PO-2207');
})->with(['no' => false, 'unanswered' => null]);

it('is null for a case that is not on the request form', function () {
    [$case, $vendor] = legacyDraft('AD_HOC_PHARM');

    expect(RequestSummary::for($case, $vendor))->toBeNull();
});

// 2. Awards and orders never depend on the tender outcome ---------------------------------

it('shows awards and orders without a tender outcome, and never the outcome', function () {
    [$case, $vendor] = summaryDraft('TENDER_VARIATION');
    expect(DB::table('case_requisitions')->where('case_id', $case->id)->value('tender_outcome'))->toBeNull();

    $summary = summaryOf($case, $vendor);
    $awards = summaryTable($summary, 'awarded_supplier', 'Awarded Suppliers');
    $orders = summaryTable($summary, 'existing_arrangement', 'Purchase Orders Under the Original Tender');

    expect(array_column($awards['rows'], 'label'))->toBe(['Supplier Row 1', 'Supplier Row 2'])
        ->and($awards['empty'])->toBeNull()
        ->and(array_column($orders['rows'], 'label'))->toBe(['Order Row 1'])
        ->and($orders['rows'][0]['cells']['supplier'])->toBe('Supplier A')
        ->and(json_encode($summary))->not->toContain('Outcome');
});

it('says "None entered" for a table with no rows and a dash for empty optional values', function () {
    [$case, $vendor] = newDraft('AD_HOC_EMERGENCY');
    $summary = summaryOf($case, $vendor);

    expect(summaryTable($summary, 'awarded_supplier', 'Awarded Suppliers')['empty'])->toBe(RequestSummary::NONE)
        ->and(summaryTable($summary, 'existing_arrangement', 'Purchase Orders Under the Original Tender')['empty'])->toBe(RequestSummary::NONE) // 2026-11-25: every type
        ->and(summaryTable($summary, 'quotation_comparison', 'Quotations')['rows'])->toBe([])
        ->and(summaryFields($summary, 'item_tender')['Strength'])->toBe(Display::EMPTY)
        ->and(summaryFields($summary, 'stock')['Days on Hand'])->toBe(Display::EMPTY);
});

// 3. Every V2-1 field ----------------------------------------------------------------------

it('includes every V2-1 field', function () {
    [$case, $vendor] = summaryDraft();
    $summary = summaryOf($case, $vendor);
    $item = summaryFields($summary, 'item_tender');
    $awards = summaryTable($summary, 'awarded_supplier', 'Awarded Suppliers');
    $quotes = summaryTable($summary, 'quotation_comparison', 'Quotations');

    // V2-5: the type, the tender cycle and the question are section 1.
    expect(summaryFields($summary, 'request_type'))->toBe([
        'Request Type' => 'Ad Hoc - Tender Unable to Supply',
        'Tender Cycle Start' => '1 Jan 2026',
        'Tender Cycle End' => '31 Oct 2026',
        RequestSummary::PREVIOUS_REQUEST_LABEL => 'No',
    ])
        ->and($item)->toMatchArray([
            'DIN' => '02345678',
            'Contract Reference' => 'TENDER-2026-14 (2026-2027)',
        ])
        ->and($item)->not->toHaveKey('Tender Cycle Start')
        ->and(summaryFields($summary, 'stock')['Qty on Order'])->toBe('1,800 Each')
        ->and($awards['rows'][0]['cells']['country_of_origin'])->toBe('Country A')
        ->and($awards['rows'][1]['cells']['country_of_origin'])->toBe(Display::EMPTY)
        ->and(array_column($quotes['columns'], 'label'))->toContain('Ex Stock', 'Lead Time', 'Remarks', 'Country of Origin')
        ->and($quotes['rows'][1]['cells'])->toMatchArray([
            'ex_stock' => '500 Each', 'lead_time_days' => '30', 'remarks' => 'Two-week delivery.', 'country_of_origin' => 'Country B', 'recommended' => 'Yes',
        ])
        ->and($quotes['rows'][0]['cells'])->toMatchArray(['reason' => Display::EMPTY, 'ex_stock' => Display::EMPTY])
        // Kyle, 2026-11-26: no Considered column; the recommended quotation's Reason for Justification.
        ->and($quotes['rows'][1]['cells']['reason'])->toBe('Stock on hand and the shortest lead time.')
        ->and(array_column($quotes['columns'], 'label'))->not->toContain('Considered')->toContain('Reason for Justification');
});

// 4. Computed values, formatted by the server ----------------------------------------------

it('computes and formats every figure on the server', function () {
    [$case, $vendor] = summaryDraft();
    $summary = summaryOf($case, $vendor);
    $awards = summaryTable($summary, 'awarded_supplier', 'Awarded Suppliers');

    expect(summaryFields($summary, 'awarded_supplier'))->toBe([
        'No. of Suppliers Awarded' => '2',
        'Total Cost of the Awards' => '$3,535.00',
    ])
        ->and(array_map(fn ($row) => [$row['cells']['percentage'], $row['cells']['line_cost'], $row['cells']['unit_cost']], $awards['rows']))
        ->toBe([['75.00%', '$2,625.00', '$1.25'], ['25.00%', '$910.00', '$1.30']])
        ->and(array_column(summaryTable($summary, 'existing_arrangement', 'Purchase Orders Under the Original Tender')['rows'], 'label'))->toBe(['Order Row 1']) // 2026-11-25: every type
        // 2026-11-24: the consumption and the quantity on hand are quantities only (no unit of measure).
        ->and(summaryFields($summary, 'stock'))->toMatchArray([
            'Average Monthly Consumption' => '500', 'Qty on Hand' => '200.5', 'Days on Hand' => '12.03', 'No Stock on Hand' => 'No', // (200.5 / 500) x 30, 2 dp (2026-11-26)
        ])
        ->and(array_column(summaryTable($summary, 'stock', 'Stock Items')['columns'], 'label'))->toBe(['Drug Name', 'Expiry Date'])
        ->and(summaryFields($summary, 'quotation_comparison'))->toMatchArray([
            'RFQ Sent To' => 'All Registered Suppliers',
            'No. of Quotations' => '2',
            'Quotations Considered' => '2',
            'Recommended Quotation' => 'Supplier D',
            'Recommended Unit Price' => '$1.5975',
            'Total Cost (incl. VAT)' => '$5,032.13', // 4,473.00 + 12.5% VAT (2026-11-23)
        ])
        // Kyle, 2026-11-26: the form no longer asks whether the quoted price is acceptable.
        ->and(summaryFields($summary, 'quotation_comparison'))->not->toHaveKey('Quoted Price Is Acceptable')
        // 2026-11-23: the tender and previous price show for Tender Excess only.
        ->and(summaryFields($summary, 'quotation_comparison'))->not->toHaveKeys(['Tender Price', 'Change Against Tender Price', 'Change Against Previous Price']);
});

it('shows the tender and previous price comparison for Tender Excess', function () {
    [$case, $vendor] = summaryDraft('TENDER_EXCESS');

    expect(summaryFields(summaryOf($case, $vendor), 'quotation_comparison'))->toMatchArray([
        'Tender Price' => '$1.25',
        'Previous Price' => '$1.50',
        'Change Against Tender Price' => '27.80%',
        'Change Against Previous Price' => '6.50%',
    ]);
});

it('words the expiry warning from the submission date once submitted', function () {
    [$case, $vendor] = readyDraft('AD_HOC_EMERGENCY');
    $submitted = CarbonImmutable::now('America/Port_of_Spain')->startOfDay()->subDays(60);
    $expiry = $submitted->addDays(10); // expired today, 10 days ahead on the submission date
    saveDraft($case, $vendor, [
        'requisition' => ['average_monthly_consumption' => '30', 'quantity_on_hand' => '100'],
        'stock_expiries' => [['item_name' => 'Tube', 'quantity' => '100', 'expiry_date' => $expiry->toDateString()]], // Kyle, 2026-12-02: a quantity is required
    ]);

    // A DRAFT is measured from today: the batch has expired.
    $draftWarning = collect(summarySection(summaryOf($case, $vendor), 'stock')['blocks'])->firstWhere('type', 'warning');
    expect($draftWarning['lines'])->toBe(['Item expiring '.$expiry->format('j M Y').' has expired']);

    // Submitted (the real flow), then dated 60 days ago (test setup: submitted_at only, not the status).
    app(SubmitCase::class)->handle(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor);
    DB::table('cases')->where('id', $case->id)->update(['submitted_at' => $submitted->utc()]);

    $warning = collect(summarySection(summaryOf($case, $vendor), 'stock')['blocks'])->firstWhere('type', 'warning');
    expect($warning['title'])->toBe('Some stock may expire before it is used')
        ->and($warning['lines'])->toBe(['Item expiring '.$expiry->format('j M Y').': about 100 days of stock on hand, and it expires in 10 days (the earliest to expire)']);
});

it('states "No stock on hand" plainly when the batch total is 0, for the vendor and staff', function () {
    [$case, $vendor] = summaryDraft();
    // Test setup: the flag the server sets from a zero batch total.
    DB::table('case_requisitions')->where('case_id', $case->id)->update(['no_stock_on_hand' => true]);

    $block = collect(summarySection(summaryOf($case, $vendor), 'stock')['blocks'])->firstWhere('title', RequestSummary::NO_STOCK_TITLE);
    expect($block)->toBe(['type' => 'warning', 'title' => 'No stock on hand', 'lines' => [RequestSummary::NO_STOCK_LINE]])
        ->and(summaryFields(summaryOf($case, $vendor), 'stock')['No Stock on Hand'])->toBe('Yes');
});

it('shows no "No stock on hand" block while there is stock', function () {
    [$case, $vendor] = summaryDraft();

    expect(collect(summarySection(summaryOf($case, $vendor), 'stock')['blocks'])->firstWhere('title', RequestSummary::NO_STOCK_TITLE))->toBeNull();
});

// 5. Documents and isolation -------------------------------------------------------------------

it('lists the documents with the existing visibility rules', function () {
    [$case, $vendor] = readyDraft('AD_HOC_TENDER_UNABLE');
    makeDocument($case, 'bids', ['original_name' => 'bids.pdf']);
    makeDocument($case, 'bids', ['original_name' => 'scanning.pdf', 'scan_status' => ScanStatus::PENDING, 'released_at' => null]);
    makeDocument($case, 'bids', ['original_name' => 'internal.pdf', 'visibility' => DocumentVisibility::INTERNAL]);

    $names = fn (array $summary) => array_map(fn ($row) => $row['cells']['name'], summaryTable($summary, 'documents', 'Documents')['rows']);

    // Vendor: never internal files; files still being scanned are listed with their status.
    expect($names(summaryOf($case, $vendor)))->toContain('bids.pdf', 'scanning.pdf')->not->toContain('internal.pdf');
    // Staff (who never see a DRAFT): CLEAN files only, as the staff documents list.
    app(SubmitCase::class)->handle(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor);
    expect($names(summaryOf($case, caseUser(Role::Cmo), forStaff: true)))->toContain('bids.pdf')->not->toContain('scanning.pdf');
});

it('never contains values from another case', function () {
    [$mine, $vendor] = summaryDraft('TENDER_VARIATION');
    [$other, $otherVendor] = newDraft('AD_HOC_TENDER_UNABLE');
    saveDraft($other, $otherVendor, [
        'requisition' => ['item_description' => 'Other organisation item', 'din' => '99999999'],
        'tender_awards' => [['supplier_name' => 'Other supplier', 'quantity_awarded' => '5', 'unit_cost' => '9.99']],
        // V2-5: another case's variation rows never show either.
        'previous_request_in_cycle' => true,
        'variation_rows' => [variationEntry(['proposed_detail' => 'Other organisation variation'])],
    ]);
    makeDocument($other, 'bids', ['original_name' => 'other-case.pdf']);

    $json = json_encode(summaryOf($mine, $vendor));

    expect($json)->not->toContain('Other organisation item')
        ->not->toContain('Other organisation variation')
        ->not->toContain('99999999')
        ->not->toContain('Other supplier')
        ->not->toContain('other-case.pdf');
});

// 6. The three pages show the same summary ---------------------------------------------------

it('gives the staff case page and the vendor page the same summary of a submitted case', function () {
    [$case, $vendor] = readyDraft('TENDER_VARIATION');
    app(SubmitCase::class)->handle(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor);

    $vendorSummary = pageProps($this->actingAs($vendor)->get(route('requests.show', $case->id))->assertOk())['summary'];
    $staffSummary = pageProps($this->actingAs(caseUser(Role::Cmo))->get(route('cases.show', $case->id))->assertOk())['summary'];

    // NEXT part 5: neither page repeats the documents (each has its own list), so the two are identical.
    expect($staffSummary)->toBe($vendorSummary)
        ->and(summarySection($staffSummary, 'variation_details')['number'])->toBe(3)
        ->and(summaryTable($staffSummary, 'variation_details', 'Subsequently Approved by MoH')['rows'][0]['label'])->toBe('Variation Row 1')
        ->and(summaryFields($staffSummary, 'request_type')[RequestSummary::PREVIOUS_REQUEST_LABEL])->toBe('Yes');
});

it('lists documents only on the Review step, never on the request page or the case page', function (string $code) {
    [$case, $vendor] = readyDraft($code);
    makeDocument($case, 'bids', ['original_name' => 'bids.pdf']);
    $visible = RequestSections::visible($code, true, $code === 'TENDER_VARIATION');
    $numbers = array_combine(array_column($visible, 'key'), range(1, count($visible)));

    // Review and submit: OVERNIGHT-3 (A1) the summary is on the Review page; Documents is the last section.
    $review = pageProps($this->actingAs($vendor)->get(route('requests.review', $case->id))->assertOk())['summary'];

    expect(array_column($review['sections'], 'number', 'key'))->toBe($numbers)
        ->and(summarySection($review, 'documents'))->not->toBeNull();

    // The vendor request page and the staff case page: no Documents section, the other numbers unchanged.
    app(SubmitCase::class)->handle(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor);
    $vendorPage = pageProps($this->actingAs($vendor)->get(route('requests.show', $case->id))->assertOk());
    $staffPage = pageProps($this->actingAs(caseUser(Role::Cmo))->get(route('cases.show', $case->id))->assertOk());

    foreach ([$vendorPage['summary'], $staffPage['summary']] as $summary) {
        expect(summarySection($summary, 'documents'))->toBeNull()
            ->and(array_column($summary['sections'], 'number', 'key'))->toBe(array_diff_key($numbers, ['documents' => true]));
    }
    // Each page still has its own document list.
    expect($vendorPage['documents'])->not->toBeEmpty();
})->with(['AD_HOC_TENDER_UNABLE', 'TENDER_VARIATION']);

it('keeps staff away from drafts on the case page, old types included', function () {
    [$legacy] = legacyDraft('AD_HOC_PHARM');
    // A DRAFT is never shown to staff (404, as today).
    $this->actingAs(caseUser(Role::Cmo))->get(route('cases.show', $legacy->id))->assertNotFound();

    [$case] = summaryDraft('AD_HOC_EMERGENCY');
    $this->actingAs(caseUser(Role::Cmo))->get(route('cases.show', $case->id))->assertNotFound();
});

// 7. Static guards --------------------------------------------------------------------------

it('has no fetch or axios in the summary and the pages that show it', function () {
    $files = [
        resource_path('js/components/requests/request-summary.tsx'),
        resource_path('js/components/requests/ad-hoc/review.tsx'),
        resource_path('js/pages/requests/review.tsx'),
        resource_path('js/pages/requests/show.tsx'),
        resource_path('js/pages/cases/show.tsx'),
    ];

    foreach ($files as $file) {
        expect(preg_match('/\bfetch\s*\(|axios|XMLHttpRequest/', file_get_contents($file)))->toBe(0, basename($file));
    }
});

it('never adds a "%" sign to a value in React', function () {
    // The server formats percentages (Display::percent). Two non-data uses stay: a
    // skeleton's random CSS width (sidebar) and the browser's own upload progress (FORM-COMPACT-1: upload-progress.tsx).
    $allowed = ['sidebar.tsx', 'upload-progress.tsx'];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js'), FilesystemIterator::SKIP_DOTS));

    $hits = [];
    foreach ($files as $file) {
        if (! in_array($file->getExtension(), ['ts', 'tsx'], true) || in_array($file->getFilename(), $allowed, true)) {
            continue;
        }
        foreach (preg_split('/\R/', file_get_contents($file->getPathname())) as $i => $line) {
            $code = trim($line);
            if (str_starts_with($code, '*') || str_starts_with($code, '//') || str_starts_with($code, '/*')) {
                continue; // comments
            }
            if (preg_match('/\}\s*%|[\'"`]%[\'"`]|\+\s*[\'"]%/', $code)) {
                $hits[] = $file->getFilename().':'.($i + 1);
            }
        }
    }

    expect($hits)->toBe([]);
});

// Kyle, 2026-11-30: Additional Notes on every type, saved by the form and shown in the summary.
it('saves Additional Notes and shows them in the summary', function () {
    [$case, $vendor] = summaryDraft('AD_HOC_EMERGENCY');
    saveDraft($case, $vendor, ['requisition' => ['additional_notes' => 'Supplier called on 28 Nov.']]);

    expect(summaryFields(summaryOf($case, $vendor), 'additional_notes'))->toBe(['Additional Notes' => 'Supplier called on 28 Nov.']);
});

// Kyle, 2026-11-30: rows saved before the template's columns keep their two old columns.
it('shows the old columns for rows saved before 2026-11-30', function () {
    [$case, $vendor] = newDraft('TENDER_VARIATION');
    saveDraft($case, $vendor, ['previous_request_in_cycle' => true]);
    (new CaseVariationRow)->forceFill([
        'case_id' => $case->id, 'kind' => 'APPROVED', 'sort_order' => 0, 'variation_type' => 'Price',
        'existing_detail' => 'Unit cost 1.25', 'proposed_detail' => 'Unit cost 1.40', 'effective_detail' => 'From 1 Jan 2027',
    ])->save();
    $table = summaryTable(summaryOf($case, $vendor), 'variation_details', 'Subsequently Approved by MoH');

    expect(array_column($table['columns'], 'key'))->toContain('existing_detail', 'effective_detail')
        ->and($table['rows'][0]['cells'])->toMatchArray([
            'variation_type' => 'Price', 'existing_detail' => 'Unit cost 1.25', 'effective_detail' => 'From 1 Jan 2027',
        ]);
});

// Kyle, 2026-12-08 ("Calm" spec, step 2): the line beside each heading on the case page, and badge tones.
it('sends the awards, orders and stock lines beside their headings, and null for the other sections', function () {
    [$case, $vendor] = summaryDraft();
    $summary = summaryOf($case, $vendor);
    $awards = $case->tenderAwards()->count();
    $orders = $case->purchaseOrders()->count();

    expect(summarySection($summary, 'awarded_supplier')['meta'])->toStartWith($awards.' '.($awards === 1 ? 'Supplier' : 'Suppliers'))
        ->and(summarySection($summary, 'existing_arrangement')['meta'])->toStartWith($orders.' '.($orders === 1 ? 'Order' : 'Orders'))
        ->and(summarySection($summary, 'stock')['meta'])->not->toBeNull()
        ->and(summarySection($summary, 'request_type')['meta'])->toBeNull()
        ->and(summarySection($summary, 'quotation_comparison')['meta'])->toBeNull();
});

it('adds the awards total and the quantity delivered when they are entered', function () {
    [$case, $vendor] = summaryDraft();
    $summary = summaryOf($case, $vendor);

    // adHocPayload: 2,100 x 1.25 + 700 x 1.30 = 3,535.00; adHocOrdersFor: 1,200 delivered.
    expect(summarySection($summary, 'awarded_supplier')['meta'])->toBe('2 Suppliers · Total $3,535.00')
        ->and(summarySection($summary, 'existing_arrangement')['meta'])->toMatch('/ · [\d,.]+ Delivered$/');
});

it('gives the order rows a delivery-status tone only where the status has one', function () {
    [$case, $vendor] = summaryDraft();
    $table = summaryTable(summaryOf($case, $vendor), 'existing_arrangement', 'Purchase Orders Under the Original Tender');

    // adHocOrdersFor: PO-1001 is a Partial Delivery.
    expect($table['rows'][0]['cells']['delivery_status'])->toBe('Partial Delivery')
        ->and($table['rows'][0]['tones'])->toBe(['delivery_status' => 'warning']);
});
