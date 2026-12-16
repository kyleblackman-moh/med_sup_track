<?php

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Http\Resources\Requests\RequestDetailResource;
use App\Models\ProcurementCase;
use App\Models\ProcurementType;
use App\Submissions\ChangeRequestType;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Submissions\SubmitCase;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-14: Emergency and Tender Unable to Supply are checkboxes, so a request can be both:
// "Ad Hoc - Emergency/Tender Unable to Supply" (AD_HOC_EMERGENCY_TENDER_UNABLE), its own type with the
// same documents, the requirements of Tender Unable to Supply, and read as an emergency. Kyle, 2026-12-16:
// the ticks, or Not Awarded, or a variation: never a tick with the others. DatabaseTransactions only.

const CT_COMBINED = ProcurementTypeProfile::AD_HOC_EMERGENCY_TENDER_UNABLE;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    Storage::fake('documents');
    Queue::fake();
});

it('is an active Ad Hoc type named for both reasons, with the same documents as Tender Unable to Supply', function () {
    $type = procurementTypeByCode(CT_COMBINED);
    $documents = fn (string $code) => procurementTypeByCode($code)->documents()->orderBy('sort_order')
        ->get(['purpose', 'label', 'is_required'])->map->only(['purpose', 'label', 'is_required'])->all();

    expect($type->name)->toBe('Ad Hoc - Emergency/Tender Unable to Supply')
        ->and($type->is_active)->toBeTrue()
        ->and($documents(CT_COMBINED))->toBe($documents(ProcurementTypeProfile::AD_HOC_TENDER_UNABLE))
        ->and($documents(CT_COMBINED))->toBe($documents(ProcurementTypeProfile::AD_HOC_EMERGENCY));
});

it('sends a type for every combination of the two ticks and Not Awarded, and how each choice is offered', function () {
    $options = collect(RequestDetailResource::typeOptions())->keyBy('code');

    foreach (ProcurementTypeProfile::COMBINED as $code => $reasons) {
        expect($options[$code]['combines'])->toBe($reasons)
            ->and($options[$code]['group'])->toBe('Ad Hoc')
            ->and($options[$code]['pick'])->toBeNull();
    }
    expect($options->pluck('pick', 'code')->filter()->all())->toBe(ProcurementTypeProfile::PICKS)
        ->and($options->except(array_keys(ProcurementTypeProfile::COMBINED))->pluck('combines')->flatten()->all())->toBe([]);
});

it('submits Not Awarded and a variation, each on its own, without awards or orders', function (string $code, ?string $kind) {
    [$case, $vendor] = readyDraft($code);
    if ($kind !== null) {
        saveDraft($case, $vendor, ['requisition' => ['variation_kind' => $kind]]);
        makeDocument($case, 'previous_application', ['uploaded_by' => $vendor->id, 'scan_status' => 'CLEAN']);
    }

    app(SubmitCase::class)->handle(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor);
    $submitted = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);

    expect($submitted->status)->toBe(CaseStatus::SUBMITTED)
        ->and($submitted->procurementType->code)->toBe($code)
        ->and(DB::table('case_tender_awards')->where('case_id', $case->id)->count())->toBe(0)
        ->and(DB::table('case_purchase_orders')->where('case_id', $case->id)->count())->toBe(0)
        ->and(DB::table('case_requisitions')->where('case_id', $case->id)->value('variation_kind'))->toBe($kind);
})->with([
    'not awarded' => ['AD_HOC_NOT_AWARDED', null],
    'price variation' => ['AD_HOC_VARIATION', 'PRICE'],
]);

it('does not change a draft to a ticked reason with Not Awarded', function (string $code) {
    [$case, $vendor] = newDraft(ProcurementTypeProfile::AD_HOC_EMERGENCY);

    $this->actingAs($vendor)->put(route('requests.type', $case->id), ['procurement_type' => $code])->assertSessionHasErrors('procurement_type');
    expect(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id)->procurementType->code)->toBe(ProcurementTypeProfile::AD_HOC_EMERGENCY);
})->with(ProcurementTypeProfile::MIXED_AD_HOC);

it('asks for what Tender Unable to Supply asks for (the stricter of the two)', function () {
    expect(RequestSections::requiredFields(CT_COMBINED))->toBe(RequestSections::requiredFields(ProcurementTypeProfile::AD_HOC_TENDER_UNABLE))
        ->and(RequestSections::requiredFields(CT_COMBINED))->not->toBe(RequestSections::requiredFields(ProcurementTypeProfile::AD_HOC_EMERGENCY));
});

it('reads as an emergency, in its own colour', function () {
    expect(ProcurementTypeProfile::isEmergency(CT_COMBINED))->toBeTrue()
        ->and(ProcurementTypeProfile::isEmergency(ProcurementTypeProfile::AD_HOC_EMERGENCY))->toBeTrue()
        ->and(ProcurementTypeProfile::isEmergency(ProcurementTypeProfile::AD_HOC_TENDER_UNABLE))->toBeFalse()
        ->and(ProcurementTypeProfile::isEmergency(null))->toBeFalse()
        ->and(ProcurementTypeProfile::tone(CT_COMBINED))->toBe('emergency-tender-unable');

    $case = makeCase(['procurement_type_id' => procurementTypeByCode(CT_COMBINED)->id, 'status' => CaseStatus::SUBMITTED, 'reference_no' => 'NR-CT-'.random_int(100000, 999999), 'submitted_at' => now()]);
    $row = collect(pageProps($this->actingAs(caseUser(Role::Cmo))->get(route('cases.index', ['q' => $case->reference_no])))['cases']['data'])
        ->firstWhere('id', $case->id);

    expect($row['procurement_type'])->toBe('Ad Hoc - Emergency/Tender Unable to Supply')
        ->and($row['emergency'])->toBeTrue()
        ->and($row['type_tone'])->toBe('emergency-tender-unable');
});

it('changes a draft from Emergency to both and back, audited with codes only', function () {
    [$case, $vendor] = newDraft(ProcurementTypeProfile::AD_HOC_EMERGENCY);

    $this->actingAs($vendor)->put(route('requests.type', $case->id), ['procurement_type' => CT_COMBINED])->assertSessionHasNoErrors();
    $fresh = fn () => ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
    expect($fresh()->procurementType->code)->toBe(CT_COMBINED);

    app(ChangeRequestType::class)->handle($fresh(), $vendor, ProcurementTypeProfile::AD_HOC_TENDER_UNABLE);
    $audits = DB::table('audit_logs')->where('case_id', $case->id)->where('action', AuditAction::DraftTypeChanged->value)->orderBy('id')->pluck('metadata')
        ->map(fn ($m) => json_decode($m, true))->all();

    expect($audits)->toBe([
        ['from' => ProcurementTypeProfile::AD_HOC_EMERGENCY, 'to' => CT_COMBINED],
        ['from' => CT_COMBINED, 'to' => ProcurementTypeProfile::AD_HOC_TENDER_UNABLE],
    ]);
});

it('submits a complete request that is both', function () {
    [$case, $vendor] = readyDraft(CT_COMBINED);

    app(SubmitCase::class)->handle($case, $vendor);
    $submitted = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);

    expect($submitted->status)->toBe(CaseStatus::SUBMITTED)
        ->and($submitted->procurementType->code)->toBe(CT_COMBINED)
        ->and($submitted->reference_no)->not->toBeNull();
});

it('shows Emergency and Tender Unable to Supply as checkboxes, Not Awarded as a radio, and the combined type never as a card', function () {
    $cards = file_get_contents(resource_path('js/components/requests/ad-hoc/type-cards.tsx'));
    $rows = file_get_contents(resource_path('js/components/ui/radio-group.tsx'));

    expect($cards)->toContain('<CheckOption')
        ->toContain("option.combines.length > 0 || option.pick === 'variation'")
        ->toContain("option.pick === 'check'")
        ->toContain('variation.options.map(')
        ->toContain('<RadioOption')
        ->not->toContain('disabledMember')
        ->not->toContain('AD_HOC_EMERGENCY')
        ->and($rows)->toContain('export function CheckOption')
        ->toContain('type="checkbox"')
        ->and(ProcurementType::where('code', CT_COMBINED)->value('category'))->not->toBeNull();
});
