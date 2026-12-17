<?php

use App\Enums\CaseStatus as S;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\CaseAssignment;
use App\Models\CaseQuery;
use App\Models\CaseTransition;
use App\Models\ProcurementCase;
use App\Models\ProcurementType;
use App\Models\QueryMessage;
use App\Queries\QueryAccess;
use Carbon\CarbonImmutable;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-03 (Group G): Time With Each Unit on the Analytics page
// (App\Analytics\UnitDwell). The dev database holds other rows, so every case
// here is submitted in 1999, and each test filters to its own dates.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    QueryAccess::forgetVendorRoles();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
});

function dwellAt(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'UTC');
}

/** A case submitted at $moves[0] that moved through $moves ([status, 'Y-m-d H:i' UTC]). */
function dwellFixtureCase(array $moves, ?ProcurementType $type = null): ProcurementCase
{
    $last = $moves[count($moves) - 1][0];
    $case = makeCase([
        'status' => $last,
        'reference_no' => 'NR-UD-'.Str::upper(Str::random(8)),
        'submitted_at' => dwellAt($moves[0][1]),
        'procurement_type_id' => ($type ?? testProcurementType())->id,
    ]);
    $from = S::DRAFT;
    foreach ($moves as [$status, $at]) {
        (new CaseTransition)->forceFill([
            'case_id' => $case->id, 'from_status' => $from, 'to_status' => $status, 'created_at' => dwellAt($at),
        ])->save();
        $from = $status;
    }

    return $case;
}

function dwellProps(array $query = [], ?Role $role = Role::Cmo): array
{
    return pagePropsWithDeferred(caseUser($role), route('analytics', $query));
}

/** @return array<string, array<string, mixed>> */
function dwellUnits(array $props): array
{
    return array_column($props['unitDwell']['units'], null, 'key');
}

// Props and access ------------------------------------------------------------------------------

it('sends Time With Each Unit, its filters and the request types to the CMO and the PS office', function (Role $role) {
    $props = dwellProps(role: $role);

    expect($props)->toHaveKeys(['unitDwell', 'dwellFilters', 'requestTypes'])
        ->and($props['unitDwell'])->toHaveKeys(['units', 'slowest', 'decision', 'longest', 'cases', 'stats'])
        ->and(array_column($props['unitDwell']['units'], 'key'))->toEqualCanonicalizing(['cmo', 'technocrats', 'cab', 'legal', 'ps', 'vendor'])
        ->and(count($props['unitDwell']['longest']))->toBeLessThanOrEqual(10)
        ->and($props['dwellFilters'])->toBe(['from' => null, 'to' => null, 'type' => null])
        ->and($props['requestTypes'])->not->toBeEmpty()
        ->and($props['requestTypes'][0])->toHaveKeys(['id', 'name']);
})->with([Role::Cmo, Role::PsOffice]);

it('refuses the page, filters and all, with 403 to staff without analytics.view', function () {
    // Sees every case and the staff case list, but has no analytics.view.
    $user = caseUser(Role::Technocrat);
    $user->givePermissionTo(Permission::CaseViewAll->value);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect($user->fresh()->can(Permission::AnalyticsView->value))->toBeFalse();

    $this->actingAs($user->fresh())->get(route('analytics', ['from' => '1999-01-01']))->assertForbidden();
});

it('refuses the page with 403 to other roles', function (Role $role) {
    $this->actingAs(caseUser($role))->get(route('analytics', ['from' => '1999-01-01']))->assertForbidden();
})->with([Role::Technocrat, Role::CabOfficer, Role::LegalOfficer, Role::CmoRegistry]);

// Figures ---------------------------------------------------------------------------------------

it('works out each unit from transitions, pool assignments and vendor queries', function () {
    $case = dwellFixtureCase([
        [S::SUBMITTED, '1999-03-01 14:00'],
        [S::CMO_INTAKE, '1999-03-02 14:00'],
        [S::IN_REVIEW, '1999-03-03 14:00'],
        [S::READY_FOR_FILE, '1999-03-10 14:00'],
        [S::FILE_PREPARED, '1999-03-10 15:00'],
        [S::WITH_LEGAL, '1999-03-11 14:00'],
        [S::WITH_PS, '1999-03-15 14:00'],
        [S::NON_OBJECTION_GRANTED, '1999-03-20 14:00'],
        [S::LETTER_ISSUED, '1999-03-20 15:00'],
        [S::CLOSED, '1999-03-20 16:00'],
    ]);
    // Whole-unit rows (user_id null) count.
    foreach ([['technocrat', 'technical', '1999-03-03 14:00', '1999-03-09 14:00'], ['cab_officer', 'funding', '1999-03-03 14:00', '1999-03-05 14:00']] as [$role, $purpose, $from, $to]) {
        (new CaseAssignment)->forceFill([
            'case_id' => $case->id, 'role' => $role, 'purpose' => $purpose, 'user_id' => null,
            'assigned_at' => dwellAt($from), 'completed_at' => dwellAt($to),
        ])->save();
    }
    // A query to the vendor, sent straight to them on 4 March and answered on 7 March.
    $technocrat = caseUser(Role::Technocrat);
    $vendor = vendorUser(vendorOrg());
    $query = (new CaseQuery)->forceFill([
        'case_id' => $case->id, 'type' => 'TECHNICAL', 'subject' => 'Technical query',
        'raised_by_role' => Role::Technocrat->value, 'raised_by_user_id' => $technocrat->id,
        'raised_to_role' => Role::VendorApplicant->value, 'via_cmo' => false, 'status' => 'CLOSED',
        'created_at' => dwellAt('1999-03-04 14:00'), 'answered_at' => dwellAt('1999-03-07 14:00'),
        'resolved_at' => dwellAt('1999-03-08 14:00'),
    ]);
    $query->save();
    foreach ([[$technocrat, Role::Technocrat, Role::VendorApplicant, '1999-03-04 14:00'], [$vendor, Role::VendorApplicant, Role::Technocrat, '1999-03-07 14:00']] as [$author, $from, $to, $at]) {
        (new QueryMessage)->forceFill([
            'query_id' => $query->id, 'author_id' => $author->id, 'author_role' => $from->value, 'recipient_role' => $to->value,
            'body' => 'Message', 'visibility' => 'external', 'created_at' => dwellAt($at),
        ])->save();
    }

    $props = dwellProps(['from' => '1999-03-01', 'to' => '1999-03-01']);
    $units = dwellUnits($props);

    expect($props['unitDwell']['cases'])->toBe(1)
        ->and($props['dwellFilters'])->toBe(['from' => '1999-03-01', 'to' => '1999-03-01', 'type' => null])
        ->and($units['cmo']['average'])->toEqual(3.0)        // 1 to 3 March, 10 to 11 March, granted to closed the same day
        ->and($units['technocrats']['average'])->toEqual(6.0)
        ->and($units['cab']['average'])->toEqual(2.0)
        ->and($units['legal']['average'])->toEqual(4.0)
        ->and($units['ps']['average'])->toEqual(5.0)
        ->and($units['vendor']['average'])->toEqual(3.0)     // to the vendor's reply, not the close
        ->and($props['unitDwell']['units'][0]['key'])->toBe('technocrats')
        ->and($props['unitDwell']['slowest']['label'])->toBe('Technocrats')
        ->and($props['unitDwell']['decision'])->toEqual(['average' => 19.0, 'median' => 19.0, 'cases' => 1])
        ->and($props['unitDwell']['longest'][0])->toMatchArray([
            'id' => (string) $case->id, 'reference' => $case->reference_no, 'unit' => 'technocrats', 'days' => 6,
        ]);
});

it('filters by submission date in Port of Spain and by request type', function () {
    $other = ProcurementType::create(['code' => 'UD-TEST-'.Str::upper(Str::random(6)), 'name' => 'Unit dwell test type', 'category' => 'PHARM']);

    // 02:00 UTC on 2 May is 22:00 on 1 May in Port of Spain.
    dwellFixtureCase([[S::SUBMITTED, '1999-05-02 02:00'], [S::WITH_LEGAL, '1999-05-03 14:00'], [S::WITH_PS, '1999-05-05 14:00']]);
    dwellFixtureCase([[S::SUBMITTED, '1999-05-02 14:00'], [S::WITH_LEGAL, '1999-05-02 15:00'], [S::WITH_PS, '1999-05-10 14:00']], $other);

    expect(dwellProps(['from' => '1999-05-01', 'to' => '1999-05-01'])['unitDwell']['cases'])->toBe(1)
        ->and(dwellProps(['from' => '1999-05-02', 'to' => '1999-05-02'])['unitDwell']['cases'])->toBe(1)
        ->and(dwellProps(['from' => '1999-05-01', 'to' => '1999-05-02'])['unitDwell']['cases'])->toBe(2);

    $typed = dwellProps(['from' => '1999-05-01', 'to' => '1999-05-02', 'type' => $other->id]);
    expect($typed['unitDwell']['cases'])->toBe(1)
        ->and($typed['dwellFilters']['type'])->toBe($other->id)
        ->and(dwellUnits($typed)['legal']['average'])->toEqual(8.0);
});

it('never counts a draft', function () {
    makeCase(['status' => S::DRAFT, 'submitted_at' => dwellAt('1999-06-01 14:00'), 'reference_no' => 'NR-UD-'.Str::upper(Str::random(8))]);

    expect(dwellProps(['from' => '1999-06-01', 'to' => '1999-06-01'])['unitDwell']['cases'])->toBe(0);
});

// Validation ------------------------------------------------------------------------------------

it('rejects filters that are not dates or not a request type', function (array $query, string $field) {
    $this->actingAs(caseUser(Role::Cmo))
        ->from(route('dashboard'))
        ->get(route('analytics', $query))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasErrors($field);
})->with([
    'from not a date' => [['from' => 'yesterday'], 'from'],
    'to in another format' => [['to' => '01/05/1999'], 'to'],
    'to before from' => [['from' => '1999-05-02', 'to' => '1999-05-01'], 'to'],
    'unknown type' => [['type' => 999999999], 'type'],
    'type not a number' => [['type' => 'abc'], 'type'],
]);

it('charges no unit for the days a case was retracted', function () {
    // In review 1 to 4 March (3 days), retracted 4 to 9 March (5 days), back with the CMO and withdrawn on 10 March.
    $case = dwellFixtureCase([
        [S::SUBMITTED, '1999-03-01 14:00'], [S::IN_REVIEW, '1999-03-01 15:00'], [S::RETRACTED, '1999-03-04 14:00'],
        [S::SUBMITTED, '1999-03-09 14:00'], [S::WITHDRAWN, '1999-03-10 14:00'],
    ]);
    // The old round's technical row was cancelled by the retraction (RetractCase).
    (new CaseAssignment)->forceFill([
        'case_id' => $case->id, 'role' => Role::Technocrat->value, 'purpose' => 'technical',
        'assigned_at' => dwellAt('1999-03-01 15:00'), 'cancelled_at' => dwellAt('1999-03-04 14:00'),
    ])->save();

    $units = dwellUnits(dwellProps(['from' => '1999-03-01', 'to' => '1999-03-01']));

    expect($units['technocrats']['average'])->toEqual(3.0)
        ->and($units['cmo']['average'])->toEqual(1.0) // 1 March (SUBMITTED to IN_REVIEW the same day: 0) plus 9 to 10 March
        ->and($units['legal']['cases'])->toBe(0);
});
