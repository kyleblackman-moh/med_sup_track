<?php

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TechnicalStatus;
use App\Http\Resources\Requests\CaseHero;
use App\Models\CaseQuotation;
use App\Models\CaseRequisition;
use App\Models\ProcurementCase;
use App\Submissions\CreateDraftCase;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Support\Display;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

// Slice 8b: vendor request pages (server side). DatabaseTransactions; the
// complete payload fixtures come from tests/Support/RequisitionPayloads.php.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    // Slice 8c: required documents count towards readiness; makeDocument() writes to this disk.
    Storage::fake('documents');
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/**
 * A vendor with a draft built from $payload through the 8a actions. Slice F1:
 * AD_HOC by default; inactive old types come from legacyDraft (draftOf).
 */
function vendorDraft(string $code = 'AD_HOC_TENDER_UNABLE', ?array $payload = null): array
{
    [$case, $vendor] = draftOf($code);
    if ($payload !== null) {
        saveDraft($case, $vendor, $payload);
    }

    return [$case, $vendor];
}

function requisitionOf(ProcurementCase $case): CaseRequisition
{
    return CaseRequisition::withoutGlobalScopes()->where('case_id', $case->id)->sole();
}

// 1. Guests ---------------------------------------------------------------------

it('redirects guests to login on every route', function (string $method, string $uri) {
    $this->{$method}(str_replace('{id}', (string) Str::ulid(), $uri))->assertRedirect('/login');
})->with([
    ['get', '/requests'],
    ['post', '/requests'],
    ['get', '/requests/{id}'],
    ['get', '/requests/{id}/edit'],
    ['put', '/requests/{id}'],
]);

// 2. Index ----------------------------------------------------------------------

it('lists only the vendor\'s own organisation\'s requests', function () {
    [$mine, $vendor] = vendorDraft(payload: adHocPayload());
    [$theirs] = vendorDraft(payload: adHocPayload());

    $response = $this->actingAs($vendor)->get('/requests')->assertOk();

    $response->assertInertia(fn (Assert $page) => $page
        ->component('requests/index')
        ->has('requests.data', 1)
        ->has('requests.data.0', fn (Assert $row) => $row
            ->where('id', $mine->id)
            ->where('reference_no', null)
            ->where('status_label', 'Draft')
            ->where('status_group', 'DRAFT')
            ->where('status_tone', 'neutral') // UI-4: decided by the server
            // Slice V2-1: the Ad Hoc types have category AD_HOC and no vendor reference field.
            ->where('procurement_type', ['code' => 'AD_HOC_TENDER_UNABLE', 'name' => 'Ad Hoc - Tender Unable to Supply', 'category' => 'AD_HOC', 'selected' => true])
            ->where('item_description', 'Infant feeding tube, size 6Fr')
            ->where('vendor_reference', null)
            ->where('updated_at', fn ($v) => str_ends_with($v, 'Z'))
            ->where('can', ['edit' => true, 'delete' => true]))
        ->where('can.create', true)
        ->where('can.requests', true));

    expect(json_encode(pageProps($response)))->not->toContain($theirs->id);
    expectVendorSafe(pageProps($response));
});

it('never serves request pages to staff users', function (Role $role) {
    [$case] = vendorDraft(payload: adHocPayload());
    $staff = caseUser($role);

    foreach (['/requests', "/requests/{$case->id}", "/requests/{$case->id}/edit"] as $uri) {
        $response = $this->actingAs($staff)->get($uri);

        expect($response->status())->not->toBe(200)
            ->and($response->getContent())->not->toContain('Infant feeding tube');
    }
})->with([Role::Cmo, Role::Technocrat, Role::SystemAdmin, Role::Auditor]);

// 3. Create / store -------------------------------------------------------------

// Slice V2-1b: there is no create page; New request posts here and lands on the
// new, unselected draft's form (the type is chosen there). Changed on purpose.
it('creates an unselected draft in the user\'s organisation and ignores every input', function () {
    $org = vendorOrg();
    $vendor = vendorUser($org);

    $response = $this->actingAs($vendor)->post(route('requests.store'), [
        'procurement_type_id' => procurementTypeByCode('AD_HOC_TENDER_UNABLE')->id,
        'org_id' => vendorOrg()->id,
        'status' => 'CLOSED',
        'reference_no' => 'NOR-HACK-1',
    ]);

    $case = ProcurementCase::withoutGlobalScopes()->where('created_by', $vendor->id)->sole();
    $response->assertRedirect(route('requests.edit', $case->id));
    expect($case->org_id)->toBe($org->id)
        ->and($case->status)->toBe(CaseStatus::DRAFT)
        ->and($case->reference_no)->toBeNull()
        ->and($case->procurementType->code)->toBe(ProcurementTypeProfile::NOT_SELECTED);
});

it('has no create page: GET /requests/create is 404', function () {
    $this->actingAs(vendorUser(vendorOrg()))->get('/requests/create')->assertNotFound();

    expect(Route::has('requests.create'))->toBeFalse();
});

it('needs case.submit to start a request, and creates nothing without it', function (Role $role) {
    $staff = caseUser($role);

    // IT-ADMIN: accounts with no case work (System Admin, Auditor) get 404 on the whole case area.
    $response = $this->actingAs($staff)->post(route('requests.store'));
    in_array($role, [Role::SystemAdmin, Role::Auditor], true) ? $response->assertNotFound() : $response->assertForbidden();

    expect(ProcurementCase::withoutGlobalScopes()->where('created_by', $staff->id)->count())->toBe(0);
})->with([Role::Cmo, Role::CmoRegistry, Role::SystemAdmin, Role::Auditor]);

// 4. Edit -----------------------------------------------------------------------

it('renders the edit page with case, readiness, config and can', function () {
    // An old-form type (a legacy draft): TENDER_EXCESS uses the request form since slice V2-1.
    [$case, $vendor] = vendorDraft('AD_HOC_PHARM', pharmAllSectionsPayload());
    attachRequiredDocuments($case);

    $response = $this->actingAs($vendor)->get("/requests/{$case->id}/edit")->assertOk();

    $response->assertInertia(fn (Assert $page) => $page
        ->component('requests/edit')
        ->where('case.id', $case->id)
        ->where('case.requisition.din', '02345678')
        ->has('case.quotations', 1)
        ->has('case.tender_awards', 2)
        ->has('case.purchase_orders', 1)
        ->has('case.stock_expiries', 0)
        ->where('readiness.is_ready', true)
        ->where('readiness.pending', []) // slice 8c: documents are now evaluated
        ->where('config.allowed_sections', ['quotations', 'tender_awards', 'purchase_orders', 'stock_expiries'])
        ->where('config.required_sections', ['quotations'])
        ->where('config.is_pharm', true)
        ->where('config.options.need_classification', [
            ['value' => 'VITAL', 'label' => 'Vital'],
            ['value' => 'ESSENTIAL', 'label' => 'Essential'],
            ['value' => 'OTHER', 'label' => 'Other'],
        ])
        ->has('config.options.tender_outcome', 3)
        ->has('config.options.rfq_audience', 2)
        ->has('config.options.previous_price_maintained', 3)
        ->where('can.edit', true)
        ->where('can.requests', true));

    expectVendorSafe(pageProps($response));
});

it('gives each type its own section config', function (string $code, array $allowed, bool $pharm) {
    [$case, $vendor] = vendorDraft($code);

    $this->actingAs($vendor)->get("/requests/{$case->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('config.allowed_sections', $allowed)
        ->where('config.is_pharm', $pharm));
})->with([
    // Old types: drafts made before slice F1 keep their section config and the old page.
    // AD_HOC has its own page since slice F2 (AdHocFormTest).
    ['AD_HOC_NON_PHARM', ['quotations'], false],
    ['AD_HOC_PHARM', ['quotations', 'tender_awards', 'purchase_orders', 'stock_expiries'], true],
]);

it('redirects edit to show once the case is no longer a draft', function (CaseStatus $status) {
    $org = vendorOrg();
    $vendor = vendorUser($org);
    $case = makeCase(['org_id' => $org->id, 'status' => $status]);

    $this->actingAs($vendor)->get("/requests/{$case->id}/edit")->assertRedirect("/requests/{$case->id}");
})->with([CaseStatus::SUBMITTED, CaseStatus::WITHDRAWN]);

it('returns the same 404 for another org\'s case and a missing case', function (string $suffix) {
    [$theirs] = vendorDraft(payload: adHocPayload());
    $vendor = vendorUser(vendorOrg());

    $hidden = $this->actingAs($vendor)->get("/requests/{$theirs->id}{$suffix}");
    $missing = $this->actingAs($vendor)->get('/requests/'.Str::lower((string) Str::ulid()).$suffix);

    $hidden->assertNotFound();
    $missing->assertNotFound();
    expect($hidden->getContent())->toBe($missing->getContent())
        ->and($hidden->getContent())->not->toContain('Infant feeding tube');
})->with(['', '/edit']);

// 5. Update ---------------------------------------------------------------------

// Slice F2: an AD_HOC save is an autosave: no banner, the saved row ids instead.
it('saves a valid payload and redirects back with the saved row ids', function () {
    [$case, $vendor] = vendorDraft();

    $this->actingAs($vendor)->from("/requests/{$case->id}/edit")
        ->put("/requests/{$case->id}", [...adHocPayload(), '_token' => 'x', '_method' => 'PUT'])
        ->assertRedirect("/requests/{$case->id}/edit")
        ->assertSessionMissing('success')
        ->assertSessionHas('saved', fn (array $saved) => count((array) $saved['row_ids']->quotations) === 2);

    expect(requisitionOf($case)->item_description)->toBe('Infant feeding tube, size 6Fr')
        ->and(DB::table('case_quotations')->where('case_id', $case->id)->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('case_id', $case->id)->where('action', 'case.draft_saved')->count())->toBe(1);

    // Rows missing from the payload are deleted: a second save with one new quotation leaves one.
    $this->actingAs($vendor)->put("/requests/{$case->id}", ['quotations' => array_slice(adHocPayload()['quotations'], 0, 1)]);
    expect(DB::table('case_quotations')->where('case_id', $case->id)->count())->toBe(1);
});

it('still flashes "Draft saved." for an old-type save', function () {
    [$case, $vendor] = vendorDraft('AD_HOC_PHARM');

    $this->actingAs($vendor)->from("/requests/{$case->id}/edit")
        ->put("/requests/{$case->id}", pharmAllSectionsPayload())
        ->assertSessionHas('success', 'Draft saved.')
        ->assertSessionMissing('saved');
});

it('shares the success flash on the next page', function () {
    [$case, $vendor] = vendorDraft();

    $this->actingAs($vendor)->withSession(['success' => 'Draft saved.'])
        ->get("/requests/{$case->id}/edit")
        ->assertInertia(fn (Assert $page) => $page->where('flash.success', 'Draft saved.')->where('flash.error', null));
});

it('saves the valid fields of an invalid payload and returns each failing field (partial save)', function () {
    [$case, $vendor] = vendorDraft();

    $payload = adHocPayload();
    $payload['quotations'][0]['unit_price'] = '1.59751';
    $payload['requisition']['din'] = str_repeat('9', 33); // over the DIN's 32 characters (2026-11-26: no 8-digit rule)

    // FORM-SAVE-1 (6fda93f): the save succeeds; what failed comes back in the saved flash, not as errors.
    $this->actingAs($vendor)->put("/requests/{$case->id}", $payload)->assertRedirect()->assertSessionHasNoErrors();
    $saved = session('saved');
    $notSaved = collect($saved['not_saved'])->pluck('message', 'key');

    expect($notSaved->keys()->sort()->values()->all())->toBe(['quotations.0.unit_price', 'requisition.din'])
        ->and($notSaved['requisition.din'])->toBe('DIN needs to be 32 characters or fewer.')
        ->and($notSaved['quotations.0.unit_price'])->toStartWith('Quotation Row 1: Unit Price')
        ->and($saved['status'])->toBe('Saved. 2 fields need attention and were not saved yet.');

    // The failing values are never stored; everything else is.
    $requisition = requisitionOf($case);
    expect($requisition->item_description)->toBe('Infant feeding tube, size 6Fr')
        ->and($requisition->din)->toBeNull();
    $quotation = DB::table('case_quotations')->where('case_id', $case->id)->orderBy('id')->first();
    expect($quotation)->not->toBeNull()
        ->and($quotation->unit_price)->toBeNull();
});

it('never sets a prohibited key, and says so in the save result', function (array $payload, string $key) {
    [$case, $vendor] = vendorDraft();

    $this->actingAs($vendor)->put("/requests/{$case->id}", $payload)->assertRedirect()->assertSessionHasNoErrors();

    expect(collect(session('saved')['not_saved'])->pluck('message', 'key')->all())
        ->toHaveKey($key, 'This field cannot be set from the form.');

    $row = DB::table('cases')->where('id', $case->id)->first();
    expect($row->status)->toBe('DRAFT')
        ->and($row->org_id)->toBe($vendor->org_id)
        ->and($row->reference_no)->toBeNull()
        // A new row keeps its PENDING default; the forged SAMPLE_ACCEPTED (staff only) never lands.
        ->and(DB::table('case_quotations')->where('case_id', $case->id)->where('technical_status', '<>', 'PENDING')->count())->toBe(0)
        ->and(DB::table('case_quotations')->where('case_id', $case->id)->whereNotNull('technical_status_set_by')->count())->toBe(0);
})->with([
    [['status' => 'CLOSED'], 'status'],
    [['org_id' => 'x'], 'org_id'],
    [['case_id' => 'x'], 'case_id'],
    [['reference_no' => 'NOR-1'], 'reference_no'],
    [['requisition' => ['status' => 'CLOSED']], 'requisition.status'],
    [['quotations' => [['supplier_name' => 'S', 'unit_price' => '1', 'quantity_offered' => '1', 'technical_status' => 'SAMPLE_ACCEPTED']]], 'quotations.0.technical_status'],
]);

it('still rejects each prohibited key on the older form (strict save)', function (array $payload, string $key) {
    [$case, $vendor] = draftOf('AD_HOC_PHARM');

    $this->actingAs($vendor)->put("/requests/{$case->id}", $payload)->assertSessionHasErrors($key);

    expect(DB::table('cases')->where('id', $case->id)->value('status'))->toBe('DRAFT');
})->with([
    [['status' => 'CLOSED'], 'status'],
    [['org_id' => 'x'], 'org_id'],
    [['reference_no' => 'NOR-1'], 'reference_no'],
    [['requisition' => ['status' => 'CLOSED']], 'requisition.status'],
]);

it('refuses to update a case that is no longer a draft', function () {
    $org = vendorOrg();
    $vendor = vendorUser($org);
    $case = makeCase(['org_id' => $org->id, 'status' => CaseStatus::SUBMITTED]);
    (new CaseRequisition)->forceFill(['case_id' => $case->id, 'item_description' => 'Original'])->save();

    $this->actingAs($vendor)->put("/requests/{$case->id}", ['requisition' => ['item_description' => 'Changed']])
        ->assertRedirect("/requests/{$case->id}")
        ->assertSessionHas('error');

    expect(requisitionOf($case)->item_description)->toBe('Original');
});

it('returns 404 when updating another org\'s case', function () {
    [$theirs] = vendorDraft(payload: adHocPayload());

    $this->actingAs(vendorUser(vendorOrg()))
        ->put("/requests/{$theirs->id}", ['requisition' => ['item_description' => 'Hijacked']])
        ->assertNotFound();

    expect(requisitionOf($theirs)->item_description)->toBe('Infant feeding tube, size 6Fr');
});

it('does not let staff write', function (Role $role) {
    [$case] = vendorDraft(payload: adHocPayload());

    $response = $this->actingAs(caseUser($role))->put("/requests/{$case->id}", ['requisition' => ['item_description' => 'Staff edit']]);

    expect($response->status())->toBeIn([403, 404])
        ->and(requisitionOf($case)->item_description)->toBe('Infant feeding tube, size 6Fr');
})->with([Role::Cmo, Role::Technocrat]);

it('keeps the latest of two quick saves', function () {
    [$case, $vendor] = vendorDraft();

    $this->actingAs($vendor)->put("/requests/{$case->id}", ['requisition' => ['strength' => 'FIRST']]);
    $this->actingAs($vendor)->put("/requests/{$case->id}", ['requisition' => ['strength' => 'SECOND']]);

    expect(requisitionOf($case)->strength)->toBe('SECOND')
        ->and(DB::table('audit_logs')->where('case_id', $case->id)->where('action', 'case.draft_saved')->count())->toBe(2);
});

// 6. Privacy --------------------------------------------------------------------

it('never sends staff-set technical fields to the vendor', function () {
    [$case, $vendor] = vendorDraft(payload: adHocPayload());
    CaseQuotation::withoutGlobalScopes()->where('case_id', $case->id)->firstOrFail()->forceFill([
        'technical_status' => TechnicalStatus::TECHNICALLY_REJECTED,
        'technical_status_set_by' => caseUser(Role::Technocrat)->id,
        'technical_status_set_at' => now(),
    ])->save();

    foreach (["/requests/{$case->id}/edit", "/requests/{$case->id}"] as $uri) {
        expectVendorSafe(pageProps($this->actingAs($vendor)->get($uri)->assertOk()));
    }
});

// 7. Derived values -------------------------------------------------------------

// Old type (AD_HOC_PHARM, a legacy draft): its figures are unchanged. AD_HOC figures: AdHocFiguresTest.
it('shows exact server-computed values', function () {
    $payload = pharmPayload();
    $payload['quotations'][2]['vat_rate'] = '12.5';
    $payload['requisition']['rha_stock'] = '1500';
    $payload['stock_expiries'] = [['quantity' => '1500', 'expiry_date' => '2027-06-30']];
    $payload['tender_awards'] = pharmAllSectionsPayload()['tender_awards'];
    $payload['purchase_orders'] = pharmAllSectionsPayload()['purchase_orders'];
    [$case, $vendor] = vendorDraft('AD_HOC_PHARM', $payload);

    $this->actingAs($vendor)->get("/requests/{$case->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('requests/show')
        ->where('case.quotations.2.unit_price', '1.5975')
        ->where('case.quotations.2.derived.offered_total', '4473.00') // 2800 offered x 1.5975
        ->where('case.quotations.2.derived.recommended_total', '4473.00')
        ->where('case.quotations.2.derived.recommended_vat_amount', '559.13')
        ->where('case.quotations.2.derived.recommended_total_including_vat', '5032.13')
        ->where('case.quotations.0.derived.recommended_total', null)
        // Kyle, 2026-11-24: % awarded is typed, never calculated; the old form has no such field.
        ->where('case.tender_awards.0.derived.percentage', null)
        ->where('case.tender_awards.1.derived.percentage', null)
        ->where('case.tender_awards.0.derived.total', '3500.00')
        ->where('case.purchase_orders.0.derived.quantity_outstanding', '1800.00')
        ->where('case.requisition.derived.stock_on_hand', '1500.00')
        ->where('case.requisition.derived.coverage_months', '3.00')
        ->where('case.totals.quotations.recommended_total', '4473.00')
        ->where('case.totals.quotations.recommended_total_including_vat', '5032.13')
        ->where('case.totals.tender_awards.quantity_awarded', '4000.00')
        ->where('case.totals.purchase_orders.quantity_outstanding', '1800.00'));
});

// 8. Readiness ------------------------------------------------------------------

// Slice F2: the AD_HOC edit page carries "sections"; the show page keeps "readiness".
it('shows readiness errors for an empty draft and none for a complete one', function () {
    [$empty, $vendor] = vendorDraft();

    $this->actingAs($vendor)->get("/requests/{$empty->id}")->assertInertia(fn (Assert $page) => $page
        ->where('readiness.is_ready', false)
        ->where('readiness.pending', []) // slice 8c: documents are now evaluated
        ->where('readiness.errors', fn ($errors) => collect([
            'requisition.item_description', 'requisition.quantity_requested',
            'previous_request_in_cycle', 'requisition.tender_cycle_start', 'quotations', 'quotations.recommended', 'documents.bids',
        ])->diff(collect($errors)->pluck('key'))->isEmpty()));

    [$complete, $owner] = vendorDraft();
    saveCompleteAdHoc($complete, $owner);
    attachRequiredDocuments($complete);
    $this->actingAs($owner)->get("/requests/{$complete->id}")->assertInertia(fn (Assert $page) => $page
        ->where('readiness.is_ready', true)
        ->where('readiness.errors', []));
});

// 9. Status labels --------------------------------------------------------------

it('maps every status to a vendor label and group', function (CaseStatus $status, string $label, string $group) {
    expect($status->vendorLabel())->toBe($label)
        ->and($status->vendorGroup())->toBe($group);
})->with([
    [CaseStatus::DRAFT, 'Draft', 'DRAFT'],
    [CaseStatus::SUBMITTED, 'Submitted', 'SUBMITTED'],
    [CaseStatus::CMO_INTAKE, 'Under review', 'UNDER_REVIEW'],
    [CaseStatus::IN_REVIEW, 'Under review', 'UNDER_REVIEW'],
    [CaseStatus::READY_FOR_FILE, 'Under review', 'UNDER_REVIEW'],
    [CaseStatus::FILE_PREPARED, 'Under review', 'UNDER_REVIEW'],
    [CaseStatus::WITH_LEGAL, 'Under review', 'UNDER_REVIEW'],
    [CaseStatus::WITH_PS, 'Under review', 'UNDER_REVIEW'],
    [CaseStatus::RETURNED_TO_CMO, 'Under review', 'UNDER_REVIEW'],
    [CaseStatus::NON_OBJECTION_GRANTED, 'Under review', 'UNDER_REVIEW'],
    // Slice 10f: both show the outcome; the groups stay separate.
    [CaseStatus::LETTER_ISSUED, 'Non-objection granted', 'LETTER_ISSUED'],
    [CaseStatus::CLOSED, 'Non-objection granted', 'CLOSED'],
    [CaseStatus::WITHDRAWN, 'Withdrawn', 'WITHDRAWN'],
    [CaseStatus::REJECTED_FINAL, 'Not approved', 'NOT_APPROVED'],
]);

it('never sends internal status values to the vendor', function () {
    $org = vendorOrg();
    $vendor = vendorUser($org);
    $cases = collect(CaseStatus::cases())->map(fn ($s) => makeCase(['org_id' => $org->id, 'status' => $s]));

    $index = $this->actingAs($vendor)->get('/requests')->assertOk();
    expect(pageProps($index)['requests']['data'])->toHaveCount(15);
    expectVendorSafe(pageProps($index));

    foreach ($cases as $case) {
        expectVendorSafe(pageProps($this->actingAs($vendor)->get("/requests/{$case->id}")->assertOk()));
    }
});

// 10. Static guard --------------------------------------------------------------

it('keeps the request pages free of ad hoc network and storage calls', function () {
    $files = [
        ...glob(resource_path('js/pages/requests/*.tsx')),
        ...glob(resource_path('js/components/requests/*.tsx')),
        // Slice F2: the AD_HOC page and its components.
        ...glob(resource_path('js/pages/requests/ad-hoc/*.tsx')),
        ...glob(resource_path('js/components/requests/ad-hoc/*.{ts,tsx}'), GLOB_BRACE),
    ];

    expect($files)->toContain(resource_path('js/pages/requests/ad-hoc/edit.tsx'));

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $source = file_get_contents($file);

        foreach (['fetch(', 'axios', 'XMLHttpRequest', 'localStorage', 'sessionStorage', 'IndexedDB', 'indexedDB', 'dangerouslySetInnerHTML'] as $banned) {
            expect(str_contains($source, $banned))->toBeFalse(basename($file)." contains {$banned}");
        }
    }
});

// 11. Throttle ------------------------------------------------------------------

it('throttles write requests at 30 a minute', function () {
    [$case, $vendor] = vendorDraft();

    foreach (range(1, 30) as $i) {
        $this->actingAs($vendor)->put("/requests/{$case->id}", ['requisition' => ['strength' => "C{$i}"]])->assertRedirect();
    }

    $this->actingAs($vendor)->put("/requests/{$case->id}", ['requisition' => ['strength' => 'C31']])->assertStatus(429);
    expect(requisitionOf($case)->strength)->toBe('C30');
});

it('shares can.requests only with users who hold the vendor permission', function (Closure $user, bool $expected) {
    $user = $user();
    $this->actingAs($user)->get(homeUrl($user))->assertInertia(fn (Assert $page) => $page->where('can.requests', $expected));
})->with([
    'vendor' => [fn () => vendorUser(vendorOrg()), true],
    'cmo' => [fn () => caseUser(Role::Cmo), false],
]);

// UI-3 -------------------------------------------------------------------------

// V2-3: the one RequestSummary replaces the summary labels (summary_config).
it('gives a request-form request page the request summary, and no other type', function (string $code, bool $summary) {
    [$case, $vendor] = vendorDraft($code);

    $props = pageProps($this->actingAs($vendor)->get(route('requests.show', $case->id))->assertOk());

    expect($props)->not->toHaveKey('summary_config');
    if ($summary) {
        expect(array_keys($props['summary']))->toBe(['type_label', 'sections'])
            // NEXT part 5: every visible section but Documents (the page has its own document list).
            ->and(array_column($props['summary']['sections'], 'key'))
            ->toBe(array_values(array_diff(array_column(RequestSections::visible($code), 'key'), ['documents'])))
            ->and($props['case']['figures'])->not->toBeNull();
    } else {
        expect($props['summary'])->toBeNull();
    }
})->with([
    ['AD_HOC_EMERGENCY', true],
    ['AD_HOC_TENDER_UNABLE', true],
    ['AD_HOC_NOT_AWARDED', true],
    ['TENDER_EXCESS', true],
    ['TENDER_VARIATION', true],
    ['AD_HOC', true],
    ['AD_HOC_PHARM', false],
]);

// OVERNIGHT-3 (A2, A3): the form page no longer carries the summary, not even when asked
// for it; the Review page (requests/review) has it.
it('keeps the summary off the edit page and gives it to the Review page', function () {
    [$case, $vendor] = vendorDraft('TENDER_EXCESS');
    $full = $this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk();
    expect($full->viewData('page')['props'])->not->toHaveKey('summary');

    $props = $this->actingAs($vendor)->get(route('requests.edit', $case->id), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $full->viewData('page')['version'],
        'X-Inertia-Partial-Component' => 'requests/ad-hoc/edit',
        'X-Inertia-Partial-Data' => 'summary',
    ])->assertOk()->json('props');
    expect($props['summary'] ?? null)->toBeNull();

    $review = pageProps($this->actingAs($vendor)->get(route('requests.review', $case->id))->assertOk());
    expect(array_column($review['summary']['sections'], 'key'))->toBe(array_column(RequestSections::visible('TENDER_EXCESS'), 'key'));
});

it('keeps form actions out of the request form headers', function () {
    // CLAUDE.md, UI: form actions go in a footer row, never in the header.
    // V2-4b: the vendor form (ad-hoc/edit.tsx) has no page header at all; its h1 is the case hero's.
    expect(file_get_contents(resource_path('js/pages/requests/ad-hoc/edit.tsx')))->not->toMatch('/<PageHeader\b|<header\b|<h1\b/');

    foreach (['js/pages/requests/edit.tsx'] as $path) {
        $source = file_get_contents(resource_path($path));
        // V2-2c: the vendor form's header is a PageHeader element (its closing "/>" on its own line).
        preg_match('/<header\b.*?<\/header>|<PageHeader\b.*?\n\s*\/>/s', $source, $header);

        expect($header)->not->toBeEmpty("{$path} has no header")
            ->and($header[0])->not->toMatch('/Review and submit|Delete draft|Save draft|Submit request|<Button\b/i', "{$path} has an action in its header");
    }
});

// 11. V2-4 Stage B: the case hero -------------------------------------------------

it('gives a draft a hero with "Last Saved" and no reference', function () {
    [$case, $vendor] = newDraft('TENDER_EXCESS');
    saveDraft($case, $vendor, ['requisition' => ['item_description' => 'Hero item', 'din' => '02345678']]);

    $response = $this->actingAs($vendor)->get(route('requests.edit', $case))->assertOk();
    $hero = pageProps($response)['case']['hero'];

    expect($hero['reference'])->toBeNull()
        ->and($hero['title'])->toBe('Hero item')
        ->and($hero['heading'])->toBe('Hero item · DIN 02345678') // Kyle, 2026-11-24: drug and DIN
        ->and($hero['type']['label'])->toBe(procurementTypeByCode('TENDER_EXCESS')->name)
        ->and($hero['type']['icon'])->toBe('trending-up')
        ->and($hero['status_label'])->toBe('Draft')
        ->and($hero['status_tone'])->toBe('neutral')
        ->and($hero['date']['label'])->toBe(CaseHero::DRAFT_DATE_LABEL)
        ->and($hero['date']['value'])->toBe(Display::date($case->fresh()->updated_at->setTimezone('America/Port_of_Spain')))
        ->and(json_encode($hero))->not->toContain(CaseHero::SUBMITTED_DATE_LABEL);

    // The same hero on the vendor request page.
    expect(pageProps($this->actingAs($vendor)->get(route('requests.show', $case))->assertOk())['case']['hero'])->toBe($hero);
});

it('gives an unselected draft a null type and never names NOT_SELECTED in the hero', function () {
    $vendor = vendorUser(vendorOrg());
    $case = app(CreateDraftCase::class)->handle($vendor);
    expect($case->procurementType->code)->toBe(ProcurementTypeProfile::NOT_SELECTED);

    $hero = pageProps($this->actingAs($vendor)->get(route('requests.edit', $case))->assertOk())['case']['hero'];

    expect($hero['type'])->toBeNull()
        ->and($hero['type_unset_label'])->toBe(CaseHero::TYPE_UNSET)
        ->and($hero['title'])->toBeNull()
        // V2-4b: the h1 falls back to "New Request"; the status pill still says Draft.
        ->and($hero['heading'])->toBe(CaseHero::UNTITLED)
        ->and($hero['status_label'])->toBe('Draft')
        ->and(json_encode($hero))->not->toContain('NOT_SELECTED');
});

it('gives a submitted request a hero with its reference and "Submitted On"', function () {
    $vendor = vendorUser(vendorOrg());
    $submittedAt = now()->setTimezone('UTC')->setTime(2, 30); // 22:30 the day before in Port of Spain
    $case = makeCase([
        'org_id' => $vendor->org_id,
        'status' => CaseStatus::WITH_LEGAL,
        'submitted_at' => $submittedAt,
        'reference_no' => 'NR-HERO-'.Str::upper(Str::random(6)),
    ]);

    $props = pageProps($this->actingAs($vendor)->get(route('requests.show', $case))->assertOk());
    $hero = $props['case']['hero'];

    expect($hero['reference'])->toBe($case->reference_no)
        ->and($hero['date']['label'])->toBe(CaseHero::SUBMITTED_DATE_LABEL)
        ->and($hero['date']['value'])->toBe($submittedAt->copy()->subDay()->format('j M Y'))
        // A vendor sees the vendor label and tone, never the internal stage.
        ->and($hero['status_label'])->toBe('Under review')
        ->and($hero['status_tone'])->toBe('violet')
        ->and($hero['status_tone'])->toBe(CaseStatus::IN_REVIEW->vendorTone())
        ->and(json_encode($hero))->not->toContain(CaseHero::DRAFT_DATE_LABEL);
    expectVendorSafe($props);
});

it('keeps the vendor form actions in the action bar at the end of the content', function () {
    $source = file_get_contents(resource_path('js/pages/requests/ad-hoc/edit.tsx'));
    preg_match('/<StickyActionBar\b.*?\n\s{16}\/>/s', $source, $bar);

    expect($bar)->not->toBeEmpty()
        ->and($bar[0])->toContain('Delete Draft')
        ->and($bar[0])->toContain('Save Draft')
        ->and($bar[0])->toContain('Submit Request')
        ->and($bar[0])->not->toContain('Review and Submit')
        // Inside the page content, so its bottom padding keeps the last field clear.
        ->and(strpos($source, '<StickyActionBar'))->toBeLessThan(strrpos($source, '</PageContent>'));
});
