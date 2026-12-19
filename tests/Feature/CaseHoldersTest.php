<?php

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TrackStatus;
use App\Models\CaseAssignment;
use App\Models\CaseRequisition;
use App\Models\Organisation;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Workflow\CaseHolders;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-11-24: Current Holder = the active assignments for the current
// stage's work (both desks in parallel review), else the stage owner role.
// Kyle, 2026-12-03 (Group C): shown as units, one entry each, never named officers.
// DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function chCase(Organisation $org, array $attributes = []): ProcurementCase
{
    $case = makeCase([
        'org_id' => $org->id,
        'status' => CaseStatus::IN_REVIEW,
        'submitted_at' => now(),
        'reference_no' => 'NR-CH-'.Str::upper(Str::random(8)),
        'current_holder_role' => null,
        'technical_track' => TrackStatus::PENDING,
        'funding_track' => TrackStatus::PENDING,
        ...$attributes,
    ]);
    (new CaseRequisition)->forceFill(['case_id' => $case->id, 'item_description' => 'Item'])->save();

    return $case;
}

/** An assignment with its purpose, as the workflow actions write it. */
function chAssign(ProcurementCase $case, Role $role, ?User $user, string $purpose, bool $completed = false): CaseAssignment
{
    $a = new CaseAssignment;
    $a->forceFill([
        'case_id' => $case->id, 'role' => $role->value, 'user_id' => $user?->id, 'purpose' => $purpose,
        'assigned_at' => now(), 'completed_at' => $completed ? now() : null,
    ])->save();

    return $a;
}

// Kyle, 2026-12-03 (Group C): the holder is the UNIT, never a named officer: one entry per unit.
it('lists both units of a case in parallel review, one entry each and no names', function () {
    $case = chCase(vendorOrg());
    chAssign($case, Role::CmoRegistry, caseUser(Role::CmoRegistry), 'intake'); // the registry row is not a review holder
    chAssign($case, Role::Technocrat, caseUser(Role::Technocrat, ['name' => 'Tess Technocrat']), 'technical');
    chAssign($case, Role::Technocrat, caseUser(Role::Technocrat, ['name' => 'Tom Technocrat']), 'technical');
    chAssign($case, Role::CabOfficer, caseUser(Role::CabOfficer, ['name' => 'Carl Cab']), 'funding');
    chAssign($case, Role::CabOfficer, caseUser(Role::CabOfficer, ['name' => 'Cora Cab']), 'funding');

    expect(CaseHolders::for($case->fresh()))->toBe([
        ['role' => 'technocrat', 'label' => 'Technocrats', 'name' => null],
        ['role' => 'cab_officer', 'label' => 'CAB', 'name' => null],
    ])->and(CaseHolders::label($case->fresh()))->toBe('Technocrats, CAB');
});

it('does not list completed assignments', function () {
    $case = chCase(vendorOrg());
    chAssign($case, Role::Technocrat, caseUser(Role::Technocrat, ['name' => 'Old Tech']), 'technical', completed: true);
    chAssign($case, Role::CabOfficer, caseUser(Role::CabOfficer, ['name' => 'Carl Cab']), 'funding');

    expect(collect(CaseHolders::for($case->fresh()))->pluck('label')->all())->toBe(['CAB']);
});

it('drops a desk once its track is decided', function () {
    $case = chCase(vendorOrg(), ['technical_track' => TrackStatus::FAVOURABLE]);
    chAssign($case, Role::Technocrat, caseUser(Role::Technocrat), 'technical');
    chAssign($case, Role::CabOfficer, caseUser(Role::CabOfficer, ['name' => 'Carl Cab']), 'funding');

    expect(collect(CaseHolders::for($case->fresh()))->pluck('role')->all())->toBe(['cab_officer']);
});

it('names the Legal Unit, not the officers, while a case is with Legal', function () {
    $case = chCase(vendorOrg(), ['status' => CaseStatus::WITH_LEGAL, 'current_holder_role' => 'legal_officer']);
    chAssign($case, Role::LegalOfficer, caseUser(Role::LegalOfficer, ['name' => 'Lena Legal']), 'legal');
    chAssign($case, Role::LegalOfficer, caseUser(Role::LegalOfficer, ['name' => 'Leo Legal']), 'legal');

    expect(CaseHolders::for($case->fresh()))->toBe([['role' => 'legal_officer', 'label' => 'Legal Unit', 'name' => null]])
        ->and(CaseHolders::label($case->fresh()))->toBe('Legal Unit');
});

it('shows the stage owner unit when no assignment holds the case', function (array $attributes, ?string $label) {
    $case = chCase(vendorOrg(), $attributes);

    expect(CaseHolders::label($case->fresh()))->toBe($label);
})->with([
    'with the CMO (file prepared)' => [['status' => CaseStatus::FILE_PREPARED, 'current_holder_role' => 'cmo'], "CMO's Office"],
    'with the PS' => [['status' => CaseStatus::WITH_PS, 'current_holder_role' => 'ps_office'], 'PS Office'],
    'in review, both tracks decided' => [['technical_track' => TrackStatus::FAVOURABLE, 'funding_track' => TrackStatus::CONFIRMED], "CMO's Office"],
    'closed: no holder' => [['status' => CaseStatus::CLOSED], null],
]);

it('shows the holders on the staff case list and case page', function () {
    $org = vendorOrg();
    $case = chCase($org);
    chAssign($case, Role::Technocrat, caseUser(Role::Technocrat, ['name' => 'Tess Technocrat']), 'technical');
    chAssign($case, Role::CabOfficer, caseUser(Role::CabOfficer, ['name' => 'Carl Cab']), 'funding');
    $cmo = caseUser(Role::Cmo);

    $row = collect(pageProps($this->actingAs($cmo)->get(route('cases.index', ['org' => $org->id]))->assertOk())['cases']['data'])->firstWhere('id', $case->id);
    $page = pageProps($this->actingAs($cmo)->get(route('cases.show', $case))->assertOk());

    expect($row['holder_label'])->toBe('Technocrats, CAB')
        ->and($row['holders'])->toHaveCount(2)
        ->and($page['detail']['holder_label'] ?? $page['case']['holder_label'])->toBe('Technocrats, CAB');
});
