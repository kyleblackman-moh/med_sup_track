<?php

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\VariationRowKind;
use App\Http\Resources\Requests\RequestSummary;
use App\Models\CaseVariationRow;
use App\Models\ProcurementCase;
use App\Submissions\Exceptions\SubmissionNotReady;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Submissions\RequisitionData;
use App\Submissions\RequisitionRules;
use App\Submissions\SubmissionReadiness;
use App\Submissions\SubmitCase;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

// V2-5 step 4: Subsequently Approved by MoH, one row per variation, saved
// like the award rows (upsert on row id, the same route, cap and throttle).
// Kyle, 2026-11-30: shown and required only when the answer is Yes, on every type.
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

function variationRowsOf(ProcurementCase $case): array
{
    return CaseVariationRow::withoutGlobalScopes()->where('case_id', $case->id)->orderBy('sort_order')->orderBy('id')
        ->get()->map(fn ($r) => $r->only(['id', 'sort_order', 'supplier_name', 'variation_type', 'variation_type_other', 'proposed_detail', 'applicable_po', 'remarks']))->all();
}

function variationKeys(ProcurementCase $case): array
{
    $errors = app(SubmissionReadiness::class)->evaluate(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id))->errors;

    return array_values(array_filter(array_column($errors, 'key'), fn ($k) => RequestSections::sectionOf($k) === 'variation_details'));
}

/** A complete, ready draft of $code that answers Yes, with $rows as its variation rows. */
function readyWithAnswer(string $code, bool $answer, array $rows): array
{
    [$case, $vendor] = newDraft($code);
    saveCompleteAdHoc($case, $vendor);
    saveDraft($case, $vendor, ['previous_request_in_cycle' => $answer, 'variation_rows' => $rows]);
    attachRequiredDocuments($case);

    return [ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor];
}

// 1. Add, update, remove ------------------------------------------------------------------

it('adds, updates on the row id and removes variation rows through the autosave route', function () {
    [$case, $vendor] = newDraft();
    $put = fn (array $payload) => $this->actingAs($vendor)->put(route('requests.update', $case->id), $payload)
        ->assertRedirect()->assertSessionHasNoErrors();

    // Add two (the page gives new rows a client key and gets the ids back in the "saved" flash).
    $response = $put(['variation_rows' => [
        ['client_key' => 'k1', ...variationEntry()],
        ['client_key' => 'k2', 'variation_type' => 'BRAND'],
    ]]);
    $saved = $response->getSession()->get('saved');
    [$first, $second] = variationRowsOf($case);
    expect($saved['id_map'])->toEqual((object) ['k1' => $first['id'], 'k2' => $second['id']])
        ->and($saved['row_ids'])->toEqual((object) ['variation_rows' => [$first['id'], $second['id']]])
        ->and($second)->toMatchArray(['sort_order' => 1, 'variation_type' => 'BRAND', 'supplier_name' => null]);

    // Update in place, partly: only the keys sent change; the ids stay.
    $put(['variation_rows' => [['id' => $first['id']], ['id' => $second['id'], 'applicable_po' => 'PO-77']]]);
    [$first2, $second2] = variationRowsOf($case);
    expect($first2)->toBe($first)
        ->and($second2)->toMatchArray(['id' => $second['id'], 'variation_type' => 'BRAND', 'applicable_po' => 'PO-77']);

    // Remove: a row missing from the payload is deleted; the order closes up.
    $put(['variation_rows' => [['id' => $second['id']]]]);
    expect(variationRowsOf($case))->toHaveCount(1)
        ->and(variationRowsOf($case)[0])->toMatchArray(['id' => $second['id'], 'sort_order' => 0]);

    // A blank row is not kept.
    $put(['variation_rows' => [['id' => $second['id'], 'variation_type' => '', 'applicable_po' => null]]]);
    expect(variationRowsOf($case))->toBe([]);
});

it('refuses a row id that is not a variation row of this case', function () {
    [$case, $vendor] = newDraft();
    [$other, $otherVendor] = newDraft();
    saveDraft($other, $otherVendor, ['variation_rows' => [variationEntry()]]);
    $foreignId = variationRowsOf($other)[0]['id'];

    expect(fn () => saveDraft($case, $vendor, ['variation_rows' => [['id' => $foreignId, 'variation_type' => 'BRAND']]]))
        ->toThrow(ValidationException::class);
    expect(variationRowsOf($other)[0]['variation_type'])->toBe('MANUFACTURER');
});

it('audits a save of the variation rows by count only, never their text', function () {
    [$case, $vendor] = newDraft();
    saveDraft($case, $vendor, ['variation_rows' => [variationEntry()]]);

    $audit = DB::table('audit_logs')->where('case_id', $case->id)->where('action', AuditAction::CaseDraftSaved->value)->latest('id')->first();
    expect(json_decode($audit->metadata, true))->toBe(['sections' => ['variation_rows'], 'counts' => ['variation_rows' => 1]])
        ->and($audit->metadata)->not->toContain('Sandoz')->not->toContain('Supplier D')->not->toContain('PO-2207');
});

// 2. Rules: cap, lengths, old types ---------------------------------------------------------

it('caps the variation rows at the award rows\' cap', function () {
    [$case, $vendor] = newDraft();
    $cap = RequisitionRules::ROW_CAPS['variation_rows'];

    expect($cap)->toBe(RequisitionRules::ROW_CAPS['tender_awards'])->toBe(20);
    saveDraft($case, $vendor, ['variation_rows' => array_fill(0, $cap, variationEntry())]);
    expect(variationRowsOf($case))->toHaveCount($cap);

    expect(fn () => saveDraft($case, $vendor, ['variation_rows' => array_fill(0, $cap + 1, variationEntry())]))
        ->toThrow(ValidationException::class);
    expect(variationRowsOf($case))->toHaveCount($cap);
});

it('validates the columns and refuses the rows for the old types', function (string $code, array $payload, string $key) {
    [$case] = draftOf($code);

    try {
        RequisitionData::validate($payload, $case->procurementType()->firstOrFail());
        $this->fail('accepted');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($key);
    }
})->with([
    // Kyle, 2026-11-30: the type is one of the list; the old free-text columns are no longer accepted.
    ['TENDER_VARIATION', ['variation_rows' => [['variation_type' => 'BRAND']]], 'variation_rows.0.variation_type'],
    ['TENDER_VARIATION', ['variation_rows' => [['supplier_name' => str_repeat('x', 201)]]], 'variation_rows.0.supplier_name'],
    ['TENDER_VARIATION', ['variation_rows' => [['proposed_detail' => str_repeat('x', 501)]]], 'variation_rows.0.proposed_detail'],
    ['TENDER_VARIATION', ['variation_rows' => [['applicable_po' => str_repeat('x', 101)]]], 'variation_rows.0.applicable_po'],
    ['TENDER_VARIATION', ['variation_rows' => [['remarks' => str_repeat('x', 256)]]], 'variation_rows.0.remarks'],
    ['TENDER_VARIATION', ['variation_rows' => [['correspondence_date' => 'soon']]], 'variation_rows.0.correspondence_date'],
    ['TENDER_VARIATION', ['variation_rows' => [['existing_detail' => str_repeat('x', 501)]]], 'variation_rows.0.existing_detail'],
    ['TENDER_VARIATION', ['variation_rows' => [['effective_detail' => 'Old']]], 'variation_rows.0.effective_detail'],
    ['TENDER_VARIATION', ['variation_rows' => [['case_id' => 'x']]], 'variation_rows.0.case_id'],
    ['TENDER_VARIATION', ['variation_rows' => [['sort_order' => 3]]], 'variation_rows.0.sort_order'],
    ['TENDER_VARIATION', ['variation_rows' => 'text'], 'variation_rows'],
    ['AD_HOC_EMERGENCY', ['variation' => variationEntry()], 'variation'], // the old single entry is gone
    ['AD_HOC_PHARM', ['variation_rows' => [variationEntry()]], 'variation_rows'],
]);

it('accepts the applicable PO or order as free text up to 100 characters', function () {
    [$case, $vendor] = newDraft();
    saveDraft($case, $vendor, ['variation_rows' => [variationEntry(['applicable_po' => str_repeat('P', 100)])]]);

    expect(variationRowsOf($case)[0]['applicable_po'])->toBe(str_repeat('P', 100));
});

// Kyle, 2026-11-30: Other needs its description; the description goes when another type is chosen.
it('needs a description when the variation type is Other', function () {
    [$case] = readyWithAnswer('AD_HOC_EMERGENCY', true, [variationEntry(['variation_type' => 'OTHER'])]);

    expect(variationKeys($case))->toBe(['variation_rows.0.variation_type_other']);
});

it('clears the Other description when another type is chosen', function () {
    [$case, $vendor] = newDraft();
    saveDraft($case, $vendor, ['variation_rows' => [variationEntry(['variation_type' => 'OTHER', 'variation_type_other' => 'Pack size'])]]);
    $id = variationRowsOf($case)[0]['id'];
    expect(variationRowsOf($case)[0]['variation_type_other'])->toBe('Pack size');

    saveDraft($case, $vendor, ['variation_rows' => [['id' => $id, 'variation_type' => 'BRAND']]]);
    expect(variationRowsOf($case)[0]['variation_type_other'])->toBeNull();
});

it('rejects a correspondence date after today', function () {
    [$case] = readyWithAnswer('AD_HOC_EMERGENCY', true, [variationEntry(['correspondence_date' => now('America/Port_of_Spain')->addDay()->toDateString()])]);

    expect(variationKeys($case))->toBe(['variation_rows.0.correspondence_date']);
});

// 3. Access: own organisation, DRAFT only ----------------------------------------------------

it('returns 404 to another organisation and to staff, and saves nothing', function () {
    [$case] = newDraft();

    foreach ([vendorUser(vendorOrg()), caseUser(Role::Cmo)] as $outsider) {
        $this->actingAs($outsider)->put(route('requests.update', $case->id), ['variation_rows' => [variationEntry()]])->assertNotFound();
    }
    expect(variationRowsOf($case))->toBe([]);
});

it('edits the rows of a DRAFT only', function () {
    [$case, $vendor] = readyWithAnswer('TENDER_VARIATION', true, [variationEntry()]);
    app(SubmitCase::class)->handle($case, $vendor);
    $before = variationRowsOf($case);

    $this->actingAs($vendor)->put(route('requests.update', $case->id), ['variation_rows' => []])
        ->assertRedirect(route('requests.show', $case->id));
    expect(variationRowsOf($case))->toBe($before)
        ->and(DB::table('cases')->where('id', $case->id)->value('status'))->toBe(CaseStatus::CMO_INTAKE->value);
});

it('saves the rows through the same route and throttle as the award rows', function () {
    $route = app('router')->getRoutes()->getByName('requests.update');

    expect($route->gatherMiddleware())->toContain('throttle:30,1');
});

// 4. Kyle, 2026-11-30: shown on a Yes only, on every type ---------------------------------------

it('shows the section only when the answer is Yes', function (string $code, ?bool $answer) {
    [$case, $vendor] = newDraft($code);
    saveDraft($case, $vendor, ['previous_request_in_cycle' => $answer, 'variation_rows' => [variationEntry()]]);

    $props = pageProps($this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk());
    $section = collect($props['form']['sections'])->firstWhere('key', 'variation_details');
    $shown = $answer === true; // Kyle, 2026-11-30

    expect($section['visible'])->toBe($shown)
        ->and($section['number'])->toBe($shown ? 3 : null)
        ->and($section['label'])->toBe('Subsequently Approved by MoH')
        ->and(collect($props['request_sections'])->pluck('key')->contains('variation_details'))->toBe($shown)
        // The rows are kept in the draft while hidden.
        ->and($props['case']['variation_rows'])->toHaveCount(1);
})->with(ProcurementTypeProfile::REQUEST_TYPES)->with(['unanswered' => null, 'no' => false, 'yes' => true]);

it('sends the column requirements of an entered row', function () {
    [$case, $vendor] = newDraft();
    $section = collect(pageProps($this->actingAs($vendor)->get(route('requests.edit', $case->id)))['form']['sections'])->firstWhere('key', 'variation_details');

    // Kyle, 2026-11-30: the template's columns; Remarks optional, Other's description conditional.
    expect($section['required'])->toBe([
        'variation_rows.supplier_name' => true, 'variation_rows.correspondence_date' => true,
        'variation_rows.variation_type' => true, 'variation_rows.variation_type_other' => false,
        'variation_rows.proposed_detail' => true, 'variation_rows.effective_date' => true,
        'variation_rows.applicable_po' => true, 'variation_rows.remarks' => false,
    ]);
});

// 5. Readiness and submit -----------------------------------------------------------------------

it('needs at least one complete row when the answer is Yes', function (array $rows, array $keys) {
    [$case, $vendor] = newDraft();
    saveDraft($case, $vendor, ['previous_request_in_cycle' => true, 'variation_rows' => $rows]);

    expect(variationKeys($case))->toBe($keys);
})->with([
    'no rows' => [[], ['variation_rows']],
    'a partial row' => [[['variation_type' => 'BRAND', 'proposed_detail' => 'More']],
        ['variation_rows.0.supplier_name', 'variation_rows.0.correspondence_date', 'variation_rows.0.effective_date', 'variation_rows.0.applicable_po']],
    'a complete row' => [[variationEntry()], []],
    'a complete row and a partial one' => [[variationEntry(), ['variation_type' => 'BRAND']],
        ['variation_rows.1.supplier_name', 'variation_rows.1.correspondence_date', 'variation_rows.1.proposed_detail', 'variation_rows.1.effective_date', 'variation_rows.1.applicable_po']],
]);

it('ignores the rows, complete or not, on another type when the answer is No or unanswered', function (?bool $answer) {
    [$case, $vendor] = newDraft();
    saveDraft($case, $vendor, ['previous_request_in_cycle' => $answer, 'variation_rows' => [['variation_type' => 'BRAND']]]);

    expect(variationKeys($case))->toBe([]);
})->with(['no' => false, 'unanswered' => null]);

it('words a partial row\'s issues with its row number and one full stop', function () {
    [$case, $vendor] = newDraft('TENDER_VARIATION');
    saveDraft($case, $vendor, ['previous_request_in_cycle' => true, 'variation_rows' => [variationEntry(), ['variation_type' => 'Price']]]);

    $errors = collect(app(SubmissionReadiness::class)->evaluate(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id))->errors);
    expect($errors->firstWhere('key', 'variation_rows.1.supplier_name')['message'])->toBe('Variation Row 2: Supplier Name is required.')
        ->and($errors->firstWhere('key', 'variation_rows.1.applicable_po')['message'])->toBe('Variation Row 2: Applicable PO/Order is required.');
});

it('blocks the submit when the answer is Yes and no row is complete', function () {
    [$case, $vendor] = readyWithAnswer('AD_HOC_EMERGENCY', true, [['variation_type' => 'BRAND']]);

    expect(fn () => app(SubmitCase::class)->handle($case, $vendor))->toThrow(SubmissionNotReady::class);
    expect(DB::table('cases')->where('id', $case->id)->value('status'))->toBe('DRAFT')
        ->and(variationRowsOf($case))->toHaveCount(1); // kept: the refused submit rolled back
});

it('submits a Yes with a complete row and keeps the rows', function () {
    [$case, $vendor] = readyWithAnswer('TENDER_VARIATION', true, [variationEntry(), variationEntry(['variation_type' => 'BRAND'])]);

    app(SubmitCase::class)->handle($case, $vendor);

    expect(DB::table('cases')->where('id', $case->id)->value('status'))->toBe('CMO_INTAKE')
        ->and(variationRowsOf($case))->toHaveCount(2)
        ->and(DB::table('audit_logs')->where('case_id', $case->id)->where('action', AuditAction::CaseDraftRowsDiscarded->value)->exists())->toBeFalse();
});

it('submits a No with no rows, Tender Variation included', function (string $code) {
    [$case, $vendor] = readyWithAnswer($code, false, []);

    // Kyle, 2026-11-30: a No never needs the rows, whatever the type.
    app(SubmitCase::class)->handle($case, $vendor);

    expect(DB::table('cases')->where('id', $case->id)->value('status'))->toBe('CMO_INTAKE');
})->with(ProcurementTypeProfile::REQUEST_TYPES);

it('discards hidden rows at submit when the answer is No, and audits the count only', function () {
    [$case, $vendor] = readyWithAnswer('TENDER_EXCESS', false, [variationEntry(), ['variation_type' => 'OTHER']]);

    app(SubmitCase::class)->handle($case, $vendor);

    $audit = DB::table('audit_logs')->where('case_id', $case->id)->where('action', AuditAction::CaseDraftRowsDiscarded->value)->sole();
    expect(variationRowsOf($case))->toBe([])
        ->and(json_decode($audit->metadata, true))->toBe(['reason' => 'section_hidden', 'counts' => ['variation_details' => 2]])
        ->and(DB::table('case_tender_awards')->where('case_id', $case->id)->count())->toBe(2);
});

it('needs the variation details on any type that answers Yes, and never on a No', function () {
    // Kyle, 2026-11-30: a Tender Variation answering No needs none, like every other type.
    [$variation] = readyWithAnswer('TENDER_VARIATION', false, []);
    [$excessYes] = readyWithAnswer('TENDER_EXCESS', true, []);
    [$excessNo] = readyWithAnswer('TENDER_EXCESS', false, []);

    expect(variationKeys($variation))->toBe([])
        ->and(variationKeys($excessYes))->toBe(['variation_rows'])
        ->and(variationKeys($excessNo))->toBe([]);
});

// 6. The form (static) --------------------------------------------------------------------------

it('renders the variation table like the supplier table', function () {
    $section = file_get_contents(resource_path('js/components/requests/ad-hoc/variation-section.tsx'));

    expect($section)->toContain('<EntryTable')
        ->toContain('breakpoint="72rem"') // FORM-ERR-1 (B): one line once the card fits every column (EntryTableFitTest)
        // Kyle, 2026-11-30: the template's columns, shared by both variation tables.
        ->toContain("label: 'Supplier Name'")->toContain("label: 'Correspondence Date'")
        ->toContain("label: 'Variation Type'")->toContain("label: 'Existing Detail'")->toContain("label: 'Proposed Variation Detail'")
        ->toContain("label: 'Effective Date'")->toContain("label: 'Applicable PO/Order'")->toContain("label: 'Remarks'")
        ->toContain('`${rowWord} ${index + 1}`')
        ->toContain('`Remove ${rowLabel}`')
        ->toContain('label="Add Another Variation"')
        ->toContain('variant="text"')
        ->toContain('api.config.options.variation_type.map')
        ->toContain('placeholder="Other: describe"')
        ->toContain('<EntryTextArea {...cell(\'proposed_detail\')} rows={2} />')
        ->toContain('api.config.row_caps[rowsKey]')
        ->not->toContain('fetch(')->not->toContain('axios');

    // One empty row when there are none (as every entry table).
    expect(file_get_contents(resource_path('js/components/requests/ad-hoc/form-state.ts')))
        ->toContain("'variation_rows'")
        ->toContain('rows[section] = saved.length > 0 ? saved : [newRow(section)];');
});

// Kyle, 2026-11-30: one table, two kinds. The letter and Subsequently Approved read APPROVED rows only.
it('keeps requested variation rows out of Subsequently Approved and the letter', function () {
    [$case] = readyWithAnswer('TENDER_VARIATION', true, [variationEntry()]);
    (new CaseVariationRow)->forceFill([
        'case_id' => $case->id, 'kind' => 'REQUESTED', 'sort_order' => 0, 'supplier_name' => 'Requested only',
    ])->save();
    $fresh = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);

    expect($fresh->variationRows)->toHaveCount(1)
        ->and($fresh->variationRows->first()->kind)->toBe(VariationRowKind::APPROVED)
        ->and($fresh->requestedVariations->pluck('supplier_name')->all())->toBe(['Requested only']);
});

// Kyle, 2026-11-30: Change of Manufacturer/Country of Origin follows the Tender Variation template.

it('discards the requested variation rows at submit when the kind changes to Change of Price', function () {
    [$case, $vendor] = readyWithAnswer('TENDER_VARIATION', false, []);
    saveDraft($case, $vendor, ['requisition' => ['variation_kind' => 'PRICE']]);
    (new CaseVariationRow)->forceFill([
        'case_id' => $case->id, 'kind' => 'REQUESTED', 'sort_order' => 0, 'supplier_name' => 'Left over',
    ])->save();

    app(SubmitCase::class)->handle(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor);

    $audit = DB::table('audit_logs')->where('case_id', $case->id)->where('action', AuditAction::CaseDraftRowsDiscarded->value)->sole();
    expect(variationRowsOf($case))->toBe([])
        ->and(json_decode($audit->metadata, true))->toBe(['reason' => 'section_hidden', 'counts' => ['variation_requested' => 1]]);
});

it('checks a Change of Manufacturer draft by the template, not the quantity requested or quotations', function () {
    [$case, $vendor] = readyWithAnswer('TENDER_VARIATION', false, []);
    saveDraft($case, $vendor, ['requisition' => ['variation_kind' => 'MANUFACTURER_ORIGIN', 'quantity_requested' => null, 'quantity_on_hand' => null]]);

    $keys = array_column(app(SubmissionReadiness::class)->evaluate(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id))->errors, 'key');

    expect($keys)->not->toContain('requisition.quantity_requested')
        ->and($keys)->toContain('requisition.quantity_on_hand')
        ->and(collect($keys)->filter(fn ($k) => str_starts_with($k, 'quotations'))->all())->toBe([]);
});

it('saves requested rows apart from approved rows', function () {
    [$case, $vendor] = newDraft('TENDER_VARIATION');
    saveDraft($case, $vendor, [
        'requisition' => ['variation_kind' => 'MANUFACTURER_ORIGIN', 'variation_reason' => 'The plant closed.'],
        'previous_request_in_cycle' => true,
        'variation_rows' => [variationEntry()],
        'requested_variations' => [variationEntry(['supplier_name' => 'Supplier E']), variationEntry(['variation_type' => 'BRAND'])],
    ]);
    $fresh = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);

    expect($fresh->variationRows->pluck('supplier_name')->all())->toBe(['Supplier D'])
        ->and($fresh->requestedVariations->pluck('supplier_name')->all())->toBe(['Supplier E', 'Supplier D'])
        ->and($fresh->requisition->variation_reason)->toBe('The plant closed.');

    // Removing a requested row leaves the approved one alone.
    saveDraft($case, $vendor, ['requested_variations' => []]);
    expect(CaseVariationRow::withoutGlobalScopes()->where('case_id', $case->id)->pluck('kind')->map->value->all())->toBe(['APPROVED']);
});

it('keeps a submitted Tender Variation\'s approved rows on review and print when it was answered No before the change', function () {
    [$case, $vendor] = readyWithAnswer('TENDER_VARIATION', true, [variationEntry()]);
    app(SubmitCase::class)->handle($case, $vendor);
    // Before 2026-11-30 a Tender Variation showed the rows whatever the answer.
    DB::table('cases')->where('id', $case->id)->update(['previous_request_in_cycle' => false]);

    $summary = RequestSummary::for(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor, withDocuments: false);

    expect(array_column($summary['sections'], 'key'))->toContain('variation_details');
});
