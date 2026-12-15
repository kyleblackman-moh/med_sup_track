<?php

use App\Http\Resources\Requests\RequestSummary;
use App\Models\CaseRequisition;
use App\Models\ProcurementCase;
use App\Submissions\RequisitionData;
use App\Support\QuantityText;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-15: Qty Requested accepts text ("500 Boxes of 10") on every request type. The
// text is kept as typed and shown; the first number in it is the quantity the form works with.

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

function qtRequisition(ProcurementCase $case): CaseRequisition
{
    return CaseRequisition::withoutGlobalScopes()->where('case_id', $case->id)->sole();
}

function qtErrors(string $value, string $code = 'AD_HOC_TENDER_UNABLE'): array
{
    try {
        RequisitionData::validate(['requisition' => ['quantity_requested' => $value]], procurementTypeByCode($code));
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

it('reads the first number in the text', function (string $text, ?string $number) {
    expect(QuantityText::number($text))->toBe($number);
})->with([
    ['500 Boxes of 10', '500'],
    ['1,200 Tablets', '1200'],
    ['2,800.50 Vials', '2800.50'],
    ['Box of 500', '500'],
    ['2800', '2800'],
    ['Five hundred', null],
]);

it('accepts text with the quantity in digits, and refuses the rest', function (string $value, bool $valid) {
    expect(qtErrors($value) === [])->toBe($valid);
})->with([
    'words and number' => ['500 Boxes of 10', true],
    'thousands' => ['1,200 Tablets', true],
    'plain number' => ['2800', true],
    '2 decimals' => ['10.5 L', true],
    'no digits' => ['Five hundred', false],
    '3 decimals' => ['10.555 L', false],
    'negative' => ['-5 Boxes', false],
    'too big' => ['1234567890123 Tablets', false],
    'too long' => ['5'.str_repeat('x', 100), false],
]);

it('says what to type when the quantity has no digits', function () {
    expect(qtErrors('Five hundred'))->toBe(['requisition.quantity_requested' => [
        'Qty Requested needs to include the quantity in numbers, with up to 2 decimal places, for example 500 Boxes of 10.',
    ]]);
});

it('saves the text as typed and the number read from it, on every request type', function (string $code) {
    [$case, $vendor] = newDraft($code);

    saveDraft($case, $vendor, ['requisition' => ['quantity_requested' => '  1,200 Boxes of 10  ']]);

    $r = qtRequisition($case);
    expect($r->quantity_requested_text)->toBe('1,200 Boxes of 10')
        ->and($r->quantity_requested)->toBe('1200.00')
        ->and($r->quantityRequestedWording())->toBe('1,200 Boxes of 10');
})->with(['AD_HOC_TENDER_UNABLE', 'AD_HOC_EMERGENCY', 'AD_HOC_EMERGENCY_TENDER_UNABLE', 'AD_HOC_NOT_AWARDED', 'TENDER_EXCESS', 'SPECIAL_REQUEST']);

it('clears both when Qty Requested is emptied', function () {
    [$case, $vendor] = newDraft();
    saveDraft($case, $vendor, ['requisition' => ['quantity_requested' => '500 Boxes']]);
    saveDraft($case, $vendor, ['requisition' => ['quantity_requested' => '']]);

    $r = qtRequisition($case);
    expect($r->quantity_requested_text)->toBeNull()->and($r->quantity_requested)->toBeNull();
});

it('sends the text to the form and shows it in the summary', function () {
    [$case, $vendor] = newDraft();
    saveDraft($case, $vendor, ['requisition' => ['quantity_requested' => '500 Boxes of 10', 'unit_of_measure' => 'Box']]);

    $props = pageProps($this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk());
    $summary = RequestSummary::for(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor);
    $shown = collect($summary['sections'])->flatMap(fn (array $s) => $s['blocks'])->where('type', 'fields')
        ->flatMap(fn (array $b) => $b['items'])->firstWhere('label', 'Qty Requested');

    expect($props['case']['requisition']['quantity_requested_text'])->toBe('500 Boxes of 10')
        // As typed: the unit is not added to text that has words.
        ->and($shown['value'])->toBe('500 Boxes of 10');
});

it('shows a plain number as before, with its unit', function () {
    [$case, $vendor] = newDraft();
    saveDraft($case, $vendor, ['requisition' => ['quantity_requested' => '2800', 'unit_of_measure' => 'Tablets']]);

    $this->actingAs($vendor);
    $summary = RequestSummary::for(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor);
    $shown = collect($summary['sections'])->flatMap(fn (array $s) => $s['blocks'])->where('type', 'fields')
        ->flatMap(fn (array $b) => $b['items'])->firstWhere('label', 'Qty Requested');

    expect($shown['value'])->toBe('2,800 Tablets');
});

it('reads the number on the form for the quotations, and takes text on the field', function () {
    $item = file_get_contents(resource_path('js/components/requests/ad-hoc/item-tender-section.tsx'));
    $quotes = file_get_contents(resource_path('js/components/requests/ad-hoc/quotation-section.tsx'));
    $lib = file_get_contents(resource_path('js/lib/quantity-text.ts'));

    expect($item)->not->toMatch("/field\\('quantity_requested'\\)\\}[^>]*inputMode=/s")
        ->and($quotes)->toContain('quantityNumber(text(state.requisition.quantity_requested))')
        // The same rule as the server's QuantityText::number.
        ->and($lib)->toContain('/\\d{1,3}(?:,\\d{3})+(?:\\.\\d+)?|\\d+(?:\\.\\d+)?/');
});

// Kyle, 2026-12-15: the request page (with its queries) has no Export.
it('has no Export on the request page', function () {
    expect(file_get_contents(resource_path('js/pages/requests/show.tsx')))->not->toContain("route('requests.export'");
});
