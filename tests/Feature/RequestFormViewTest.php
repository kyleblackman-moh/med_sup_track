<?php

use App\Http\Resources\Requests\RequestFormView;
use App\Models\ProcurementCase;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Support\Display;
use Carbon\CarbonImmutable;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

// Slice V2-2: the request form's "form" prop (RequestFormView): numbered
// sections with states and field-level required flags, display strings and the
// structured expiry warning. DatabaseTransactions only.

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

/** The "form" prop of the edit page for $case as $vendor. */
function formProp($test, ProcurementCase $case, $vendor): array
{
    return pageProps($test->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk())['form'];
}

function formSections(array $form): array
{
    return collect($form['sections'])->keyBy('key')->all();
}

// 1. Sections: order, numbering, visibility, state ------------------------------------

it('lists every section in form order, numbering only the visible ones', function (string $code, ?bool $answer) {
    [$case, $vendor] = newDraft($code);
    saveDraft($case, $vendor, ['previous_request_in_cycle' => $answer]);
    $form = formProp($this, $case, $vendor);

    // Kyle, 2026-11-30: Subsequently Approved by MoH shows only when the answer is Yes, on every
    // type. Orders Placed with Awarded Suppliers shows for every type.
    $variation = $answer === true;
    $visible = [
        'request_type' => true, 'item_tender' => true, 'variation_details' => $variation, 'awarded_supplier' => true, 'existing_arrangement' => true,
        'stock' => true, 'quotation_comparison' => true,
        // The Tender Variation template's sections, hidden until a variation kind is chosen.
        'variation_requested' => false, 'variation_assessment' => false, 'variation_recommendation' => false, 'approval_sought' => false,
        'additional_notes' => true, 'documents' => true,
    ];
    $labels = RequestSections::LABELS;
    if (in_array($code, ProcurementTypeProfile::WITHOUT_AWARDS, true)) { // Kyle, 2026-12-11: no Awarded Supplier and no orders
        unset($visible['awarded_supplier'], $visible['existing_arrangement'], $labels['awarded_supplier'], $labels['existing_arrangement']);
    }
    $n = 0;
    $numbers = [];
    foreach ($visible as $key => $shown) {
        $numbers[$key] = $shown ? ++$n : null;
    }

    expect(array_column($form['sections'], 'key'))->toBe(array_keys($visible))
        ->and(array_column($form['sections'], 'number', 'key'))->toBe($numbers)
        ->and(array_column($form['sections'], 'visible', 'key'))->toBe($visible)
        ->and(array_column($form['sections'], 'label', 'key'))->toBe($labels)
        ->and($form['sections'][0]['label'])->toBe('Request Type');
})->with(ProcurementTypeProfile::REQUEST_TYPES)->with(['unanswered' => null, 'no' => false, 'yes' => true]);

it('sends the previous-request answer as Yes, No or null in the case detail', function (?bool $answer) {
    [$case, $vendor] = newDraft();
    saveDraft($case, $vendor, ['previous_request_in_cycle' => $answer]);

    $detail = pageProps($this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk())['case'];
    expect($detail)->toHaveKey('previous_request_in_cycle')
        ->and($detail['previous_request_in_cycle'])->toBe($answer);
})->with(['unanswered' => null, 'no' => false, 'yes' => true]);

it('puts the tender cycle and the question in section 1, not in Item Details', function () {
    [$case, $vendor] = newDraft();
    $sections = formSections(formProp($this, $case, $vendor));

    expect($sections['request_type']['required'])->toBe([
        'tender_cycle_start' => true, 'tender_cycle_end' => true, 'previous_request_in_cycle' => true,
        'tender_reference' => true, // Kyle, 2026-12-10
    ])
        ->and($sections['item_tender']['required'])->not->toHaveKey('tender_cycle_start')
        ->and($sections['item_tender']['required'])->not->toHaveKey('tender_cycle_end')
        ->and(RequestSections::SECTION_FIELDS['request_type'])
        ->toBe(['request_type', 'variation_kind', 'tender_cycle_start', 'tender_cycle_end', 'previous_request_in_cycle', 'tender_reference']);
});

it('gives an empty draft incomplete required sections and optional ones per type', function () {
    [$case, $vendor] = newDraft('TENDER_VARIATION');
    $sections = formSections(formProp($this, $case, $vendor));

    expect(collect($sections)->map(fn ($s) => $s['state'])->all())->toBe([
        'request_type' => 'incomplete', // no cycle dates, the question not answered
        'item_tender' => 'incomplete',
        'awarded_supplier' => 'incomplete',
        'existing_arrangement' => 'optional',
        'stock' => 'optional',
        'quotation_comparison' => 'optional',
        'additional_notes' => 'optional', // Kyle, 2026-11-30
        'documents' => 'optional', // a Tender Variation requires no file, and none is attached
    ])->and(collect($sections)->pluck('note')->filter()->all())->toBe([]);
});

it('marks the complete sections complete', function () {
    [$case, $vendor] = v2DraftForForm('AD_HOC_TENDER_UNABLE');
    $sections = formSections(formProp($this, $case, $vendor));

    expect(collect($sections)->where('visible', true)->map(fn ($s) => $s['state'])->all())->toBe([
        'request_type' => 'complete',
        'item_tender' => 'complete',
        'awarded_supplier' => 'complete',
        'existing_arrangement' => 'complete', // 2026-11-25: every type; the draft has an order
        'stock' => 'complete',
        'quotation_comparison' => 'complete',
        'documents' => 'complete',
    ]);
});

it('blocks the type-dependent sections of a draft with no type chosen', function () {
    $vendor = vendorUser(vendorOrg());
    $this->actingAs($vendor)->post(route('requests.store'))->assertRedirect();
    $case = ProcurementCase::withoutGlobalScopes()->where('created_by', $vendor->id)->latest('created_at')->firstOrFail();

    $sections = formSections(formProp($this, $case, $vendor));

    foreach (RequestSections::TYPE_DEPENDENT as $key) {
        if ($sections[$key]['visible']) {
            expect($sections[$key]['state'])->toBe('blocked', $key)
                ->and($sections[$key]['note'])->toBe(RequestSections::REQUEST_TYPE_NEEDED);
        }
    }
    expect($sections['item_tender']['state'])->toBe('incomplete')
        ->and($sections['item_tender']['note'])->toBeNull()
        // Nothing type-dependent is optional until the type is chosen.
        ->and($sections['request_type']['required']['tender_reference'])->toBeTrue()
        ->and($sections['stock']['required']['average_monthly_consumption'])->toBeTrue()
        ->and($sections['quotation_comparison']['required'])->not->toHaveKey('quantity_to_purchase');
});

// 2. Required flags ---------------------------------------------------------------------

it('sends the field-level required flags of each type from the section rules', function (string $code) {
    [$case, $vendor] = newDraft($code);
    $sections = formSections(formProp($this, $case, $vendor));
    $r = V2_FORM_REQUIRES[$code];

    $item = $sections['item_tender']['required'];
    expect($item)->toBe([
        'item_description' => true, 'strength' => false, 'dosage_form' => false, 'din' => false,
        'quantity_requested' => true, 'unit_of_measure' => true, 'drug_registered' => false,
        'clinical_note' => false,
        'purpose_of_request' => false, 'purpose_summary' => false, // Kyle, 2026-11-27: optional
    ])
        ->and($sections['request_type']['required']['tender_reference'])->toBe($r['contract']) // Kyle, 2026-12-10
        // V2-5: required whenever it is shown (Kyle, 2026-11-30: on a Yes).
        ->and($sections['existing_arrangement']['required'])->toMatchArray([
            'previous_orders.award_id' => true, 'previous_orders.delivery_state' => true, 'outstanding_order_note' => false,
        ])
        ->and($sections['quotation_comparison']['required'])->toMatchArray(['basis_of_recommendation' => false, 'rfq_number' => false])
        ->and(array_values(array_unique($sections['variation_details']['required'])))->toBe([true])
        ->and($sections['stock']['required']['average_monthly_consumption'])->toBe($r['stock'])
        ->and($sections['stock']['required']['stock_location'])->toBeFalse()
        ->and($sections['stock']['required']['quantity_on_order'])->toBeFalse()
        // Kyle, 2026-11-26: a stock item needs its drug name and expiry date.
        ->and($sections['stock']['required'])->toMatchArray(['stock_expiries.item_name' => true, 'stock_expiries.expiry_date' => true])
        ->and($sections['quotation_comparison']['required']['quotations.reason_accepted_excluded'])->toBeTrue()
        ->and($sections['quotation_comparison']['required'])->not->toHaveKey('quantity_to_purchase')
        ->and($sections['quotation_comparison']['required']['rfq_audience'])->toBeFalse()
        // A row that is entered must be complete, whatever the type.
        ->and($sections['awarded_supplier']['required'])->toBe([
            'tender_awards.supplier_name' => true, 'tender_awards.manufacturer' => false, 'tender_awards.brand' => false,
            'tender_awards.country_of_origin' => false, 'tender_awards.quantity_awarded' => true,
            'tender_awards.unit_cost' => true,
            'tender_awards.percentage_awarded' => false, // 2026-11-24: typed, optional
        ])
        ->and($sections['existing_arrangement']['required']['purchase_orders.award_id'])->toBeTrue()
        ->and($sections['existing_arrangement']['required']['purchase_orders.ordered_on'])->toBeFalse()
        ->and($sections['existing_arrangement']['required']['tender_issue_explanation'])->toBeFalse()
        ->and($sections['quotation_comparison']['required']['quotations.unit_price'])->toBeTrue()
        ->and($sections['quotation_comparison']['required']['quotations.remarks'])->toBeFalse();
})->with(array_values(array_diff(ProcurementTypeProfile::REQUEST_TYPES, ProcurementTypeProfile::WITHOUT_AWARDS))); // Kyle, 2026-12-11: no awards or orders there

// 3. Display strings ---------------------------------------------------------------------

it('formats the computed values on the server', function () {
    [$case, $vendor] = v2DraftForForm('AD_HOC_TENDER_UNABLE');
    $display = formProp($this, $case, $vendor)['display'];

    $case->load(['tenderAwards', 'purchaseOrders', 'stockExpiries']);
    $awards = $case->tenderAwards->values();

    expect($display['stock_total'])->toBe('200.5')
        ->and($display['days_on_hand'])->toBe('12.03') // (200.5 / 500) x 30, 2 dp (Kyle, 2026-11-26)
        ->and($display['awards_total'])->toBe('$3,535.00')
        ->and($display['total_cost'])->toBe('$5,032.13') // 2800 x 1.5975 = 4,473.00, plus 12.5% VAT 559.13
        // V2-3: the "%" is added by the server: (1.5975 - 1.25) / 1.25 and (1.5975 - 1.50) / 1.50.
        ->and($display['price_change_vs_tender'])->toBe('27.80%')
        ->and($display['price_change_vs_previous'])->toBe('6.50%')
        ->and($display['rows']['tender_awards'])->toBe([
            ['id' => $awards[0]->id, 'percentage' => '75.00%', 'line_cost' => '$2,625.00'],
            ['id' => $awards[1]->id, 'percentage' => '25.00%', 'line_cost' => '$910.00'],
        ])
        ->and($display['rows']['purchase_orders'])->toBe([['id' => $case->purchaseOrders->first()->id, 'quantity_outstanding' => '1,800']])
        ->and(array_column($display['rows']['stock_expiries'], 'expiry_date'))
        ->toBe($case->stockExpiries->map(fn ($b) => $b->expiry_date->format('j M Y'))->values()->all());
});

it('shows a dash for values that cannot be worked out yet', function () {
    [$case, $vendor] = newDraft('AD_HOC_EMERGENCY');
    $display = formProp($this, $case, $vendor)['display'];

    expect($display['stock_total'])->toBe(Display::EMPTY)
        ->and($display['days_on_hand'])->toBe(Display::EMPTY)
        ->and($display['awards_total'])->toBe(Display::EMPTY)
        ->and($display['total_cost'])->toBe(Display::EMPTY)
        ->and($display['rows'])->toBe(['tender_awards' => [], 'purchase_orders' => [], 'previous_orders' => [], 'quotations' => [], 'stock_expiries' => []]);
});

it('formats quantities, money, percentages and dates as text', function () {
    expect(Display::quantity('1234567.50'))->toBe('1,234,567.5')
        ->and(Display::quantity('2800.00'))->toBe('2,800')
        ->and(Display::quantity('0.00'))->toBe('0')
        ->and(Display::quantity(null))->toBe(Display::EMPTY)
        ->and(Display::money('1234.5'))->toBe('$1,234.50')
        ->and(Display::money('999999999999.994'))->toBe('$999,999,999,999.99')
        ->and(Display::money('-5'))->toBe('-$5.00')
        ->and(Display::price('1.5975'))->toBe('$1.5975')
        ->and(Display::price('1200'))->toBe('$1,200.00')
        ->and(Display::money(null))->toBe(Display::EMPTY)
        ->and(Display::percent('62.5'))->toBe('62.50%')
        ->and(Display::wholeDays('12.50'))->toBe('13')
        ->and(Display::wholeDays('12.49'))->toBe('12')
        ->and(Display::date(CarbonImmutable::parse('2027-03-31')))->toBe('31 Mar 2027');
});

// 4. Expiry warning ----------------------------------------------------------------------

it('sends the at-risk and expired batches as structured items', function () {
    [$case, $vendor] = newDraft('AD_HOC_EMERGENCY');
    $today = CarbonImmutable::now('America/Port_of_Spain')->startOfDay();
    saveDraft($case, $vendor, [
        // 2026-11-24: the quantity on hand is typed; a batch is its expiry date.
        'requisition' => ['average_monthly_consumption' => '30', 'quantity_on_hand' => '115'],
        'stock_expiries' => [
            ['expiry_date' => $today->addDays(10)->toDateString()],  // earliest unexpired: 115 days on hand, expires in 10: at risk
            ['expiry_date' => $today->subDay()->toDateString()],     // expired
            ['expiry_date' => $today->addYears(2)->toDateString()],  // fine
        ],
    ]);

    $expiry = formProp($this, $case, $vendor)['expiry'];

    expect($expiry)->toBe([
        'days_on_hand' => '115.00', // 115 x 30 / 30, 2 dp
        'at_risk' => [[
            'batch' => 'Item 2', // 2026-11-26: "Item"; items are listed earliest expiry first, as on the form
            'expiry_date' => $today->addDays(10)->format('j M Y'),
            'cover_days' => '115', // days on hand (all stock), Kyle 2026-11-23
            'days_to_expiry' => '10',
        ]],
        'expired' => [[
            'batch' => 'Item 1',
            'expiry_date' => $today->subDay()->format('j M Y'),
        ]],
    ]);
});

it('sends no expiry items when nothing is at risk', function () {
    [$case, $vendor] = v2DraftForForm('AD_HOC_EMERGENCY');

    expect(formProp($this, $case, $vendor)['expiry'])->toBe(['days_on_hand' => '12.03', 'at_risk' => [], 'expired' => []]);
});

it('is built from the same report as request_sections', function () {
    [$case, $vendor] = newDraft('TENDER_EXCESS');
    $props = pageProps($this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk());

    $visible = collect($props['form']['sections'])->where('visible', true)->values();
    expect($visible->pluck('key')->all())->toBe(array_column($props['request_sections'], 'key'))
        ->and(RequestFormView::INCOMPLETE)->toBe('incomplete');
});

/** Per type: what the V2-1 rules require (contract reference, stock, quotations, variation). */
const V2_FORM_REQUIRES = [
    'AD_HOC_EMERGENCY' => ['contract' => false, 'stock' => true, 'quotes' => true],
    'AD_HOC_TENDER_UNABLE' => ['contract' => true, 'stock' => true, 'quotes' => true],
    'AD_HOC_NOT_AWARDED' => ['contract' => false, 'stock' => true, 'quotes' => true],
    'TENDER_EXCESS' => ['contract' => true, 'stock' => true, 'quotes' => true],
    'TENDER_VARIATION' => ['contract' => true, 'stock' => false, 'quotes' => false],
];

/** A complete draft of $code with its required files (as RequestSectionsTest's v2Draft). */
function v2DraftForForm(string $code): array
{
    [$case, $vendor] = newDraft($code);
    saveCompleteAdHoc($case, $vendor);
    attachRequiredDocuments($case);

    return [ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor];
}

// 5. The edit page (V2-2 part 6) ---------------------------------------------------------

it('renders the request form with the form prop for every type', function (string $code) {
    [$case, $vendor] = newDraft($code);

    $this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk()
        ->assertInertia(fn ($page) => $page->component('requests/ad-hoc/edit')
            // Kyle, 2026-12-11: Not Awarded has no Awarded Supplier and no orders.
            ->has('form.sections', count(RequestSections::ORDER) - (in_array($code, ProcurementTypeProfile::WITHOUT_AWARDS, true) ? 2 : 0))
            ->has('form.display.rows')
            ->has('form.expiry.at_risk')
            ->where('case.request_type', $code)
            ->has('request_sections'));
})->with(ProcurementTypeProfile::REQUEST_TYPES);

it('returns the form prop alone on a partial reload', function () {
    [$case, $vendor] = newDraft('AD_HOC_EMERGENCY');
    $version = $this->actingAs($vendor)->get(route('requests.edit', $case->id))->viewData('page')['version'];

    $props = $this->actingAs($vendor)->get(route('requests.edit', $case->id), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'requests/ad-hoc/edit',
        'X-Inertia-Partial-Data' => 'form',
    ])->assertOk()->json('props');

    expect($props)->toHaveKey('form')
        ->and($props)->not->toHaveKey('case')
        ->and($props)->not->toHaveKey('request_sections');
});

it('gives a vendor of another organisation 404 for the form', function () {
    [$case] = newDraft('TENDER_EXCESS');
    $other = vendorUser(vendorOrg());

    $this->actingAs($other)->get(route('requests.edit', $case->id))->assertNotFound();
});

it('has no fetch or axios in the request form code', function () {
    $files = [
        ...glob(resource_path('js/components/requests/ad-hoc/*.ts*')),
        ...glob(resource_path('js/pages/requests/ad-hoc/*.tsx')),
        resource_path('js/components/ui/entry-table.tsx'),
        resource_path('js/components/ui/progress-strip.tsx'),
    ];
    expect(count($files))->toBeGreaterThan(15);

    $hits = collect($files)->filter(fn (string $file) => preg_match('/\bfetch\s*\(|axios|XMLHttpRequest/', file_get_contents($file)) === 1)
        ->map(fn (string $file) => basename($file))->values()->all();

    expect($hits)->toBe([]);
});

// V2-4b: the progress strip shows position, not completion ------------------------

it('sends no current flag: the strip works out the position in the browser', function () {
    [$case, $vendor] = newDraft('TENDER_EXCESS');

    foreach (formProp($this, $case, $vendor)['sections'] as $section) {
        expect($section)->not->toHaveKey('current');
    }
});

it('keeps storage out of the progress strip and takes completion from the server section states', function () {
    $strip = file_get_contents(resource_path('js/components/ui/progress-strip.tsx'));
    $page = file_get_contents(resource_path('js/pages/requests/ad-hoc/edit.tsx'));

    // Kyle, 2026-12-09: a green check on a complete step and one "2 / 6 Done" counter; both from the last save.
    expect($strip)->not->toMatch('/localStorage|sessionStorage|item\\.state/')
        ->and($strip)->toContain("aria-current={isCurrent ? 'step' : undefined}")
        ->and($strip)->toContain('{count.done} / {count.total} Done')
        ->and($page)->toContain("done: section.state === 'complete',")
        ->and($page)->toContain("done: required.filter((section) => section.state === 'complete').length,");
});

it('highlights the step that was clicked, measured from the same line an anchor jump lands on', function () {
    $strip = file_get_contents(resource_path('js/components/ui/progress-strip.tsx'));

    // Kyle, 2026-12-09: clicking 2 left 1 highlighted, because the jump lands a section at the page's
    // scroll-padding-top (13.5rem) while the strip measured from a line much higher up.
    expect($strip)->toContain('getComputedStyle(root).scrollPaddingTop')
        ->and($strip)->toContain('onClick={() => choose(i)}')
        ->and($strip)->toContain('pinned.current = null');
});

// V2-4b: no "(optional)" on labels; required fields carry aria-required ------------

it('renders no "(optional)" label suffix and marks required controls for assistive technology', function () {
    $files = collect(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js'), FilesystemIterator::SKIP_DOTS)))
        ->filter(fn (SplFileInfo $f) => in_array($f->getExtension(), ['ts', 'tsx'], true));

    foreach ($files as $file) {
        // Comments may mention it; rendered strings may not.
        $code = preg_replace('#^\s*(//|\*|/\*).*$#m', '', file_get_contents($file->getPathname()));
        expect($code)->not->toContain('(optional)', $file->getFilename());
    }

    $fields = file_get_contents(resource_path('js/components/requests/ad-hoc/fields.tsx'));
    expect(substr_count($fields, 'aria-required={optional === false ? true : undefined}'))->toBe(2)
        ->and(file_get_contents(resource_path('js/components/requests/ad-hoc/entry-fields.tsx')))->toContain('aria-required={required ? true : undefined}');
});

it('marks the request type cards as a required choice', function () {
    // A type must be chosen before the form goes on (RequestSections::REQUEST_TYPE_NEEDED).
    $cards = file_get_contents(resource_path('js/components/requests/ad-hoc/type-cards.tsx'));

    // RADIO-1: each card is the shared RadioOption, which puts `required` on its native radio.
    expect($cards)->toMatch('/<RadioOption\b[^>]*\brequired\b/s')
        ->and(file_get_contents(resource_path('js/components/ui/radio-group.tsx')))->toMatch('/<input\s+type="radio"[^>]*\brequired=\{required\}/s');
});

// Kyle, 2026-12-09: the form switches sections the moment a type is chosen, from the server's own lists.

it('sends each type its sections exactly as the form shows them once that type is saved', function (string $from, ?bool $answer) {
    [$case, $vendor] = newDraft($from);
    saveDraft($case, $vendor, ['previous_request_in_cycle' => $answer]);
    $layouts = formProp($this, $case, $vendor)['layouts'];

    expect(array_slice(array_keys($layouts), 0, 2 + count(ProcurementTypeProfile::REQUEST_TYPES)))->toBe(['', ProcurementTypeProfile::NOT_SELECTED, ...ProcurementTypeProfile::REQUEST_TYPES])
        ->and($layouts[''])->toBe($layouts[ProcurementTypeProfile::NOT_SELECTED]);

    foreach (ProcurementTypeProfile::REQUEST_TYPES as $to) {
        $this->actingAs($vendor)->put(route('requests.type', $case->id), ['procurement_type' => $to])->assertSessionHasNoErrors();
        $form = formProp($this, $case->fresh(), $vendor);
        $shown = collect($form['sections'])->where('visible', true)->values();
        $promised = collect($layouts[$to][$answer === true ? 'yes' : 'other']['sections']);

        expect($promised->pluck('key')->all())->toBe($shown->pluck('key')->all(), "{$from} to {$to}")
            ->and($promised->pluck('label')->all())->toBe($shown->pluck('label')->all())
            ->and($promised->pluck('note')->all())->toBe($shown->pluck('note')->all())
            ->and($promised->pluck('required', 'key')->all())->toBe($shown->pluck('required', 'key')->all())
            ->and($layouts[$to][$answer === true ? 'yes' : 'other']['shows_previous_orders'])->toBe($form['shows_previous_orders']);
    }
})->with(['TENDER_EXCESS', 'AD_HOC_EMERGENCY', 'TENDER_VARIATION'])->with(['unanswered' => null, 'yes' => true]);

it('changes the type without rebuilding the page, and shows the chosen card at once', function () {
    $page = file_get_contents(resource_path('js/pages/requests/ad-hoc/edit.tsx'));

    expect($page)->toMatch("/route\\('requests\\.type', detail\\.id\\),\\s*\\{ procurement_type: code \\},\\s*\\{\\s*preserveState: true,/")
        ->and($page)->toContain('setPendingType(code);')
        // No page loading bar while the type saves in the background.
        ->and($page)->toMatch('/async: true,\s*showProgress: false,\s*only: FORM_PROPS,/')
        ->and($page)->toContain("const shownType = pendingType ?? detail.request_type ?? '';")
        ->and($page)->toContain('value: shownType,');
});

// Kyle, 2026-12-16: a ticked reason with Price or Other Variation switches the sections at once too.
it('sends the sections of each type with a variation kind exactly as the form shows them once both are saved', function (string $type, string $kind) {
    [$case, $vendor] = newDraft($type);
    $form = formProp($this, $case, $vendor);
    $promised = collect($form['layouts'][$form['layout_codes'][$type][$kind] ?? $type]['other']['sections']);

    saveDraft($case, $vendor, ['requisition' => ['variation_kind' => $kind]]);
    $shown = collect(formProp($this, $case->fresh(), $vendor)['sections'])->where('visible', true);

    expect($promised->pluck('key')->all())->toBe($shown->pluck('key')->all())
        ->and($promised->pluck('required', 'key')->all())->toBe($shown->pluck('required', 'key')->all());
})->with(['AD_HOC_EMERGENCY', 'AD_HOC_TENDER_UNABLE', 'AD_HOC_EMERGENCY_TENDER_UNABLE', 'AD_HOC_VARIATION', 'TENDER_VARIATION', 'TENDER_EXCESS'])
    ->with(['PRICE', 'MANUFACTURER_ORIGIN']);
