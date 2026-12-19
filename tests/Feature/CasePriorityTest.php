<?php

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Models\ProcurementCase;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-08: Critical, Vital or Essential, applied through the CMO only. DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function priorityCase(array $attributes = []): ProcurementCase
{
    $case = makeCase([
        'status' => CaseStatus::SUBMITTED,
        'reference_no' => 'NR-PR-'.Str::upper(Str::random(8)),
        'submitted_at' => CarbonImmutable::now('UTC')->subDay(),
        'current_holder_role' => 'cmo_registry',
        ...$attributes,
    ]);
    assign($case, Role::CmoRegistry);

    return $case;
}

it('lets the CMO set the priority, and audits the old and new values only', function () {
    $case = priorityCase();
    $cmo = caseUser(Role::Cmo);

    $this->actingAs($cmo)->post(route('cases.priority', $case), ['priority' => 'CRITICAL'])->assertSessionHasNoErrors();
    $this->actingAs($cmo)->post(route('cases.priority', $case), ['priority' => 'VITAL'])->assertSessionHasNoErrors();

    $row = DB::table('cases')->where('id', $case->id)->first();
    $audits = DB::table('audit_logs')->where('case_id', $case->id)->where('action', 'case.priority_set')->orderBy('id')->get();

    expect($row->priority)->toBe('VITAL')
        ->and((int) $row->priority_set_by)->toBe($cmo->id)
        ->and($row->priority_set_at)->not->toBeNull()
        ->and($audits)->toHaveCount(2);
});

it('refuses anyone but the CMO', function (string $role) {
    $case = priorityCase();
    $user = caseUser($role);

    $status = $this->actingAs($user)->post(route('cases.priority', $case), ['priority' => 'CRITICAL'])->status();

    expect($status)->toBeIn([403, 404])
        ->and(DB::table('cases')->where('id', $case->id)->value('priority'))->toBeNull();
})->with(['cmo_registry', 'technocrat', 'cab_officer', 'legal_officer', 'ps_office']);

it('refuses a vendor, even on its own request', function () {
    $case = priorityCase();
    $vendor = vendorUser($case->organisation()->first());

    $status = $this->actingAs($vendor)->post(route('cases.priority', $case), ['priority' => 'CRITICAL'])->status();

    expect($status)->toBeIn([403, 404])
        ->and(DB::table('cases')->where('id', $case->id)->value('priority'))->toBeNull();
});

it('accepts only Critical, Vital or Essential', function () {
    $case = priorityCase();

    $this->actingAs(caseUser(Role::Cmo))->post(route('cases.priority', $case), ['priority' => 'OTHER'])
        ->assertSessionHasErrors('priority');

    expect(DB::table('cases')->where('id', $case->id)->value('priority'))->toBeNull();
});

it('does not set a priority on a retracted request', function () {
    $case = priorityCase(['status' => CaseStatus::RETRACTED]);

    $response = $this->actingAs(caseUser(Role::Cmo))->post(route('cases.priority', $case), ['priority' => 'CRITICAL']);

    expect(in_array($response->status(), [302, 403, 404], true))->toBeTrue()
        ->and(DB::table('cases')->where('id', $case->id)->value('priority'))->toBeNull();
});
