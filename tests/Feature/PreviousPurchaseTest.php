<?php

use App\Enums\CaseStatus;
use App\Models\CaseRequisition;
use App\Models\ProcurementCase;
use App\Submissions\PreviousPurchase;
use App\Submissions\RequestSections;
use App\Submissions\SubmissionReadiness;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-16: an Ad Hoc Price or Other Variation names its previous Ad Hoc purchase: one of the vendor's own
// applications already sent, an uploaded PDF, or both. DatabaseTransactions only.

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

/** A sent application of $code for $vendor's organisation. */
function sentApplication(string $code, $vendor = null): ProcurementCase
{
    [$case] = newDraft($code, $vendor);
    // Past the model, which lets only CaseTransitionService change a status.
    DB::table('cases')->where('id', $case->id)->update(['status' => CaseStatus::CMO_INTAKE->value, 'reference_no' => 'T-'.substr((string) $case->id, -10), 'submitted_at' => now()]);

    return $case->fresh();
}

function linkOf(ProcurementCase $case): ?string
{
    return CaseRequisition::withoutGlobalScopes()->where('case_id', $case->id)->value('previous_case_id');
}

function previousKeys(ProcurementCase $case): array
{
    $errors = app(SubmissionReadiness::class)->evaluate(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id))->errors;

    return array_values(array_filter(array_column($errors, 'key'), fn ($k) => RequestSections::sectionOf($k) === 'previous_purchase'));
}

it('links one of the vendor\'s own sent Ad Hoc applications and leaves out every other id', function () {
    [$case, $vendor] = newDraft('AD_HOC_EMERGENCY');
    $own = sentApplication('AD_HOC_NOT_AWARDED', $vendor);
    $tender = sentApplication('TENDER_EXCESS', $vendor);
    [$draft] = newDraft('AD_HOC_EMERGENCY', $vendor);
    $other = sentApplication('AD_HOC_EMERGENCY'); // another vendor's

    $save = fn (?string $id) => $this->actingAs($vendor)->put("/requests/{$case->id}", ['requisition' => ['variation_kind' => 'PRICE', 'previous_case_id' => $id]]);

    foreach ([$tender, $draft, $case, $other] as $refused) {
        $save((string) $refused->id)->assertSessionHasNoErrors();
        expect(linkOf($case))->toBeNull()
            ->and(session('saved')['not_saved'][0]['message'])->toBe(PreviousPurchase::NOT_AVAILABLE);
    }
    expect(previousKeys($case))->toBe(['requisition.previous_case_id']);

    $save((string) $own->id)->assertSessionHasNoErrors();
    expect(linkOf($case))->toBe((string) $own->id)
        ->and(previousKeys($case))->toBe([])
        ->and(array_column(PreviousPurchase::options($case->fresh()->load('requisition')), 'id'))->toBe([(string) $own->id])
        ->and($own->fresh()->status)->toBe(CaseStatus::CMO_INTAKE);
});

it('accepts a checked PDF instead of a link, and not one still being checked', function () {
    [$case, $vendor] = newDraft('AD_HOC_VARIATION');
    $this->actingAs($vendor)->put("/requests/{$case->id}", ['requisition' => ['variation_kind' => 'MANUFACTURER_ORIGIN']]);

    $document = makeDocument($case, 'previous_application', ['scan_status' => 'PENDING', 'uploaded_by' => $vendor->id]);
    expect(previousKeys($case))->toBe(['requisition.previous_case_id']);

    $document->forceFill(['scan_status' => 'CLEAN'])->save();
    expect(previousKeys($case))->toBe([]);
});
