<?php

use App\Http\Resources\Requests\AdHocFormConfig;
use App\Models\CaseQuotation;
use App\Models\CaseRequisition;
use App\Submissions\ExcessQuotations;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\SubmitCase;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-14: a Tender Excess's quotations are its awards': one per award, the supplier,
// unit price (the award's unit cost), brand, manufacturer and countries copied and locked; the
// Tender Price is the recommended award's unit cost. DatabaseTransactions.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function eqQuotations(string $caseId)
{
    return CaseQuotation::withoutGlobalScopes()->where('case_id', $caseId)->orderBy('sort_order')->get();
}

function eqAwards(): array
{
    return [
        ['supplier_name' => 'Supplier A', 'manufacturer' => 'Maker A', 'brand' => 'Brand A', 'quantity_awarded' => '2100', 'unit_cost' => '1.2500', 'country_of_origin' => 'Country A', 'country_of_manufacture' => 'Made A', 'percentage_awarded' => '75'],
        ['supplier_name' => 'Supplier B', 'manufacturer' => 'Maker B', 'brand' => 'Brand B', 'quantity_awarded' => '700', 'unit_cost' => '1.3000', 'country_of_origin' => 'Country B', 'country_of_manufacture' => 'Made B', 'percentage_awarded' => '25'],
    ];
}

it('copies each award onto its quotation, whatever was typed, and drops a quotation with no award', function () {
    [$case, $vendor] = newDraft('TENDER_EXCESS');

    saveDraft($case, $vendor, [
        'tender_awards' => eqAwards(),
        'quotations' => [
            adHocQuoteRow('Typed Supplier', '9.99', ['brand' => 'Typed', 'manufacturer' => 'Typed', 'country_of_origin' => 'Typed', 'lead_time_days' => 14, 'remarks' => 'Kept']),
            adHocQuoteRow('Other', '8.88', ['is_recommended' => true, 'reason_accepted_excluded' => 'Kept too']),
            adHocQuoteRow('No Award', '7.77'),
        ],
    ]);

    $quotations = eqQuotations($case->id);
    expect($quotations)->toHaveCount(2)
        ->and($quotations->pluck('supplier_name')->all())->toBe(['Supplier A', 'Supplier B'])
        ->and($quotations->pluck('unit_price')->all())->toBe(['1.2500', '1.3000'])
        ->and($quotations->pluck('brand')->all())->toBe(['Brand A', 'Brand B'])
        ->and($quotations->pluck('manufacturer')->all())->toBe(['Maker A', 'Maker B'])
        ->and($quotations->pluck('country_of_origin')->all())->toBe(['Country A', 'Country B'])
        ->and($quotations->pluck('country_of_manufacture')->all())->toBe(['Made A', 'Made B'])
        // What the vendor types stays: the remarks, the lead time, the recommendation and its reason.
        ->and($quotations[0]->remarks)->toBe('Kept')
        ->and((bool) $quotations[1]->is_recommended)->toBeTrue()
        ->and($quotations[1]->reason_accepted_excluded)->toBe('Kept too')
        // The Tender Price is the recommended award's Unit Cost.
        ->and(CaseRequisition::withoutGlobalScopes()->where('case_id', $case->id)->value('tender_price'))->toBe('1.3000');
});

it('adds a quotation for an award that has none, and recommends the only one', function () {
    [$case, $vendor] = newDraft('TENDER_EXCESS');

    saveDraft($case, $vendor, ['tender_awards' => [eqAwards()[0]], 'quotations' => []]);

    $quotations = eqQuotations($case->id);
    expect($quotations)->toHaveCount(1)
        ->and($quotations[0]->supplier_name)->toBe('Supplier A')
        ->and($quotations[0]->unit_price)->toBe('1.2500')
        ->and((bool) $quotations[0]->is_recommended)->toBeTrue()
        ->and((bool) $quotations[0]->considered)->toBeTrue()
        ->and(CaseRequisition::withoutGlobalScopes()->where('case_id', $case->id)->value('tender_price'))->toBe('1.2500');
});

it('follows a changed award on the next save', function () {
    [$case, $vendor] = newDraft('TENDER_EXCESS');
    saveDraft($case, $vendor, ['tender_awards' => eqAwards()]);
    $awardIds = DB::table('case_tender_awards')->where('case_id', $case->id)->orderBy('sort_order')->pluck('id')->all();

    $changed = eqAwards();
    $changed[0] = ['id' => (int) $awardIds[0], ...$changed[0], 'unit_cost' => '1.1000', 'brand' => 'New Brand'];
    saveDraft($case, $vendor, ['tender_awards' => [$changed[0]]]);

    $quotations = eqQuotations($case->id);
    expect($quotations)->toHaveCount(1)
        ->and($quotations[0]->unit_price)->toBe('1.1000')
        ->and($quotations[0]->brand)->toBe('New Brand');
});

it('leaves the other types\' quotations as typed', function () {
    [$case, $vendor] = newDraft('AD_HOC_TENDER_UNABLE');

    saveDraft($case, $vendor, ['tender_awards' => eqAwards(), 'quotations' => [adHocQuoteRow('Supplier C', '1.40')]]);

    expect(eqQuotations($case->id)->pluck('supplier_name')->all())->toBe(['Supplier C'])
        ->and(ExcessQuotations::applies('AD_HOC_TENDER_UNABLE'))->toBeFalse()
        ->and(ExcessQuotations::applies(ProcurementTypeProfile::TENDER_EXCESS))->toBeTrue();
});

it('copies them again at submit, under the lock', function () {
    [$case, $vendor] = readyDraft('TENDER_EXCESS');
    // Changed behind the form's back: submit puts the award's values back.
    DB::table('case_quotations')->where('case_id', $case->id)->update(['supplier_name' => 'Tampered', 'unit_price' => '99']);

    app(SubmitCase::class)->handle($case, $vendor);

    expect(eqQuotations($case->id)->pluck('supplier_name')->all())->not->toContain('Tampered')
        ->and(eqQuotations($case->id)->pluck('unit_price')->all())->not->toContain('99.0000');
});

it('tells the form which types and columns are copied', function () {
    expect(AdHocFormConfig::for()['quotations_from_awards'])->toBe([
        'types' => ['TENDER_EXCESS'],
        'locked' => [
            'supplier_name' => 'supplier_name', 'unit_price' => 'unit_cost', 'brand' => 'brand', 'manufacturer' => 'manufacturer',
            'country_of_origin' => 'country_of_origin', 'country_of_manufacture' => 'country_of_manufacture',
        ],
    ]);
});

it('drops Add Quotation and Remove on a Tender Excess, and locks the copied cells', function () {
    $source = file_get_contents(resource_path('js/components/requests/ad-hoc/quotation-section.tsx'));

    expect($source)->toContain('{!fromAwards && (')->toContain('lockedInput(')->toContain('readOnly');
});
