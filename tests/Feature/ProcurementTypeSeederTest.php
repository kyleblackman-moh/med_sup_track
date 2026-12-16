<?php

use App\Enums\DocumentPurpose;
use App\Models\ProcurementType;
use App\Models\ProcurementTypeDocument;
use App\Submissions\ProcurementTypeProfile;
use Database\Seeders\ProcurementTypeSeeder;
use Illuminate\Support\Facades\DB;

// ProcurementTypeSeeder: reference data. Seeded inside the test transaction,
// so it is rolled back like everything else.

beforeEach(function () {
    $this->seed(ProcurementTypeSeeder::class);
});

// Slice V2-1: five request types on the one request form. The old AD_HOC
// (slice F1) and the Pharm / Non-Pharm ad hoc types stay listed but inactive,
// so their cases stay readable. Changed on purpose.
const EXPECTED_TYPES = [
    // code => [name, category, is_active, sort_order]
    'AD_HOC_EMERGENCY' => ['Ad Hoc - Emergency', 'AD_HOC', true, 10],
    'AD_HOC_TENDER_UNABLE' => ['Ad Hoc - Tender Unable to Supply', 'AD_HOC', true, 20],
    'AD_HOC_EMERGENCY_TENDER_UNABLE' => ['Ad Hoc - Emergency/Tender Unable to Supply', 'AD_HOC', true, 30], // Kyle, 2026-12-14
    'AD_HOC_NOT_AWARDED' => ['Ad Hoc - Not Awarded', 'AD_HOC', true, 40],
    // Kyle, 2026-12-16
    'AD_HOC_EMERGENCY_NOT_AWARDED' => ['Ad Hoc - Emergency/Not Awarded', 'AD_HOC', true, 50],
    'AD_HOC_UNABLE_NOT_AWARDED' => ['Ad Hoc - Tender Unable to Supply/Not Awarded', 'AD_HOC', true, 60],
    'AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED' => ['Ad Hoc - Emergency/Tender Unable to Supply/Not Awarded', 'AD_HOC', true, 70],
    'AD_HOC_VARIATION' => ['Ad Hoc - Variation', 'AD_HOC', true, 80],
    'TENDER_VARIATION' => ['Variation of Tender', null, true, 90], // Kyle, 2026-12-07
    'TENDER_EXCESS' => ['Excess Tender', null, true, 100],
    'SPECIAL_REQUEST' => ['Special Purchase', null, true, 110], // Kyle, 2026-12-11 (was Special Request)
    'AD_HOC' => ['Ad Hoc Purchase', null, false, 120],
    'AD_HOC_PHARM' => ['Ad Hoc Purchase (Pharm)', 'PHARM', false, 130],
    'AD_HOC_NON_PHARM' => ['Ad Hoc Purchase (Non-Pharm)', 'NON_PHARM', false, 140],
    'NOT_SELECTED' => ['Not Selected', null, false, 150], // V2-1b: a new draft's type until one is chosen
];

const AD_HOC_REQUIRED = [
    ['original_rfq', 'Original RFQ / Procurement Request', true],
    ['supplier_quotations', 'All Supplier Quotations', true],
    ['evaluation_report', 'Evaluation and Reasons for Exclusions', true],
    ['technical_evidence', 'Technical / Sample Assessment Evidence', true],
    ['signed_request', 'Signed Request From the Applicant', true],
    ['stock_evidence', 'Stock Position and Consumption Evidence', true],
];

/** The request form's three categories; Bids required or not. */
function formDocuments(bool $bidsRequired, bool $previous = false): array
{
    return [
        ['bids', 'Bids', $bidsRequired],
        ['regulatory', 'Regulatory Documents', false],
        ['evidence', 'Evidence', false],
        ['other_supporting', 'Additional Documents', false],
        ...($previous ? [['previous_application', 'Previous Application', false]] : []), // Kyle, 2026-12-16
        ['signed_request', 'Upload Signed Documents', false], // Kyle, 2026-12-09
    ];
}

/** code => ordered list of [purpose, label, required]. */
function expectedDocuments(): array
{
    return [
        'AD_HOC_EMERGENCY' => formDocuments(true, previous: true),
        'AD_HOC_TENDER_UNABLE' => formDocuments(true, previous: true),
        'AD_HOC_NOT_AWARDED' => formDocuments(true),
        'AD_HOC_EMERGENCY_TENDER_UNABLE' => formDocuments(true, previous: true),
        'AD_HOC_EMERGENCY_NOT_AWARDED' => formDocuments(true),
        'AD_HOC_UNABLE_NOT_AWARDED' => formDocuments(true),
        'AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED' => formDocuments(true),
        'AD_HOC_VARIATION' => formDocuments(true, previous: true),
        'TENDER_EXCESS' => formDocuments(false),
        'TENDER_VARIATION' => formDocuments(false),
        'SPECIAL_REQUEST' => formDocuments(true), // Kyle, 2026-11-29
        'AD_HOC' => formDocuments(true),
        'AD_HOC_PHARM' => [
            ...AD_HOC_REQUIRED,
            ['other_supporting', 'Other Supporting Justification', false],
        ],
        'AD_HOC_NON_PHARM' => [
            ...AD_HOC_REQUIRED,
            ['product_specifications', 'Product Specifications / Technical Datasheets', false],
            ['rha_sample_confirmation', 'RHA / Institution Sample Evaluation Confirmations', false],
            ['supplier_correspondence', 'Supplier Correspondence and Lead-Time Confirmation', false],
            ['other_supporting', 'Other Supporting Justification', false],
        ],
        'NOT_SELECTED' => formDocuments(false),
    ];
}

/** Stored documents for a type, ordered by sort_order, as [purpose, label, required]. */
function storedDocuments(string $code): array
{
    return ProcurementType::where('code', $code)->firstOrFail()->documents
        ->map(fn (ProcurementTypeDocument $d) => [$d->purpose->value, $d->label, $d->is_required])
        ->all();
}

function seededCounts(): array
{
    return [
        'types' => DB::table('procurement_types')->count(),
        'documents' => DB::table('procurement_type_documents')->count(),
    ];
}

it('seeds exactly the listed procurement types, the request types active', function () {
    $actual = ProcurementType::orderBy('sort_order')->get()->mapWithKeys(fn (ProcurementType $t) => [
        $t->code => [$t->name, $t->category?->value, $t->is_active, $t->sort_order],
    ])->all();

    expect($actual)->toBe(EXPECTED_TYPES)
        ->and(ProcurementType::where('is_active', true)->orderBy('sort_order')->pluck('code')->all())
        ->toBe(ProcurementTypeProfile::REQUEST_TYPES);
});

it('seeds exactly the listed documents for each type, in order', function (string $code) {
    expect(storedDocuments($code))->toBe(expectedDocuments()[$code]);
})->with(array_keys(EXPECTED_TYPES));

it('requires Bids for the three Ad Hoc types only, no file for Excess and Variation', function () {
    $required = fn (string $code) => collect(storedDocuments($code))->filter(fn ($d) => $d[2])->pluck(0)->all();
    $sixRequired = array_column(AD_HOC_REQUIRED, 0);

    expect($required('AD_HOC_EMERGENCY'))->toBe(['bids'])
        ->and($required('AD_HOC_TENDER_UNABLE'))->toBe(['bids'])
        ->and($required('AD_HOC_NOT_AWARDED'))->toBe(['bids'])
        ->and($required('TENDER_EXCESS'))->toBe([])
        ->and($required('TENDER_VARIATION'))->toBe([])
        ->and($required('AD_HOC'))->toBe(['bids'])
        ->and($required('AD_HOC_PHARM'))->toBe($sixRequired)
        ->and($required('AD_HOC_NON_PHARM'))->toBe($sixRequired)
        ->and($required('NOT_SELECTED'))->toBe([]);
});

it('numbers sort_order 10, 20, 30... within each type, uniquely', function () {
    foreach (ProcurementType::with('documents')->get() as $type) {
        $orders = $type->documents->pluck('sort_order')->all();

        expect($orders)->toBe(array_map(fn ($i) => ($i + 1) * 10, array_keys($orders)))
            ->and(array_unique($orders))->toBe($orders);
    }
});

it('stores only valid DocumentPurpose values and no duplicate (type, purpose)', function () {
    $rows = DB::table('procurement_type_documents')->get(['procurement_type_id', 'purpose']);

    foreach ($rows as $row) {
        expect(DocumentPurpose::tryFrom($row->purpose))->not->toBeNull();
    }

    expect($rows->map(fn ($r) => $r->procurement_type_id.'|'.$r->purpose)->duplicates()->all())->toBe([]);
});

it('is idempotent', function () {
    $before = seededCounts();

    $this->seed(ProcurementTypeSeeder::class);

    expect(seededCounts())->toBe($before);
});

it('corrects a changed label, required flag or type field, and removes unlisted documents', function () {
    $type = ProcurementType::where('code', 'AD_HOC_PHARM')->firstOrFail();
    $type->documents()->where('purpose', 'original_rfq')->update(['label' => 'Edited', 'is_required' => false]);
    $type->documents()->create(['purpose' => 'purchase_orders_delivery', 'label' => 'Stale', 'is_required' => true, 'sort_order' => 99]);
    $type->update(['name' => 'Edited name', 'is_active' => true]);

    $this->seed(ProcurementTypeSeeder::class);

    // Slice F1: AD_HOC_PHARM is inactive now, so the seeder resets it to false (was true).
    expect(storedDocuments('AD_HOC_PHARM'))->toBe(expectedDocuments()['AD_HOC_PHARM'])
        ->and($type->fresh()->name)->toBe('Ad Hoc Purchase (Pharm)')
        ->and($type->fresh()->is_active)->toBeFalse();
});

it('gives each request-form category a short hint and the old types none', function () {
    $hints = fn (string $code) => ProcurementType::where('code', $code)->firstOrFail()->documents
        ->mapWithKeys(fn (ProcurementTypeDocument $d) => [$d->purpose->value => $d->hint])->all();

    foreach (ProcurementTypeProfile::REQUEST_TYPES as $code) {
        foreach ($hints($code) as $hint) {
            expect($hint)->toBeString()->not->toBe('')
                ->and(mb_strlen($hint))->toBeLessThanOrEqual(255);
        }
    }
    foreach ($hints('AD_HOC') as $hint) {
        expect($hint)->toBeString()->not->toBe('')
            ->and(mb_strlen($hint))->toBeLessThanOrEqual(255);
    }
    expect(array_filter($hints('AD_HOC_PHARM')))->toBe([]);
});

it('matches AD_HOC by code: one row, same id, config corrected on every run', function () {
    $type = ProcurementType::where('code', 'AD_HOC')->sole();
    $type->documents()->where('purpose', 'bids')->update(['is_required' => false, 'hint' => null]);

    $this->seed(ProcurementTypeSeeder::class);

    expect(ProcurementType::where('code', 'AD_HOC')->pluck('id')->all())->toBe([$type->id])
        ->and(storedDocuments('AD_HOC'))->toBe(expectedDocuments()['AD_HOC'])
        ->and($type->documents()->where('purpose', 'bids')->value('hint'))->not->toBeNull();
});

it('contains no vendor name in the seeder source', function () {
    $source = file_get_contents(database_path('seeders/ProcurementTypeSeeder.php'));

    expect(stripos($source, 'nipdec'))->toBeFalse();
});
