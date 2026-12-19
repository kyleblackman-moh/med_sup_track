<?php

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TrackStatus;
use App\Models\CaseAssignment;
use App\Models\ProcurementCase;
use Carbon\CarbonImmutable;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\QueryRouteSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-03 (Group E): Technocrats, CAB and Legal see no Where Is The
// File, no History and no "where the file is"; CAB has no queries at all. The
// server does not send the data (there are no separate tracking or history
// endpoints since the File Tracking page left on 2026-11-29). DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    $this->seed(QueryRouteSeeder::class);
    Storage::fake('documents');
    Queue::fake();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/** A case at $status with $role assigned on $purpose; returns [case, user]. */
function rvCase(Role $role, string $purpose, CaseStatus $status): array
{
    $vendor = vendorUser(vendorOrg());
    $case = makeCase([
        'org_id' => $vendor->org_id,
        'created_by' => $vendor->id,
        'status' => $status,
        'reference_no' => 'NR-RV-'.Str::upper(Str::random(8)),
        'submitted_at' => CarbonImmutable::now('UTC')->subDay(),
        'technical_track' => TrackStatus::PENDING,
        'funding_track' => TrackStatus::PENDING,
    ]);
    $user = caseUser($role);
    (new CaseAssignment)->forceFill([
        'case_id' => $case->id, 'role' => $role->value, 'purpose' => $purpose, 'user_id' => $user->id, 'assigned_at' => now()->subMinute(),
    ])->save();

    return [ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $user];
}

it('sends no tracking, history or assignments to Technocrats, CAB and Legal', function (Role $role, string $purpose, CaseStatus $status) {
    [$case, $user] = rvCase($role, $purpose, $status);

    $props = pageProps($this->actingAs($user)->get(route('cases.show', $case))->assertOk());

    expect($props['tracking'])->toBeNull()
        ->and($props['timeline'])->toBeNull()
        ->and($props['assignments'])->toBe([])
        ->and($user->can('tracking.view'))->toBeFalse()
        ->and($user->can('case.history.view'))->toBeFalse();
})->with([
    'technocrat' => [Role::Technocrat, 'technical', CaseStatus::IN_REVIEW],
    'cab' => [Role::CabOfficer, 'funding', CaseStatus::IN_REVIEW],
    'legal' => [Role::LegalOfficer, 'legal', CaseStatus::WITH_LEGAL],
]);

it('keeps tracking and history for the CMO\'s Office and the PS Office', function (Role $role) {
    [$case] = rvCase(Role::Technocrat, 'technical', CaseStatus::IN_REVIEW);

    $props = pageProps($this->actingAs(caseUser($role))->get(route('cases.show', $case))->assertOk());

    expect($props['tracking'])->not->toBeNull()
        ->and($props['timeline'])->toBeArray();
})->with(['cmo' => [Role::Cmo], 'ps office' => [Role::PsOffice]]);

it('gives CAB nothing to read or raise on the Queries tab', function () {
    [$case, $cab] = rvCase(Role::CabOfficer, 'funding', CaseStatus::IN_REVIEW);

    $props = pageProps($this->actingAs($cab)->get(route('cases.show', $case))->assertOk());

    expect($props['queries'])->toBe(['queries' => [], 'raise' => null])
        ->and($props['next_step']['queries'])->toBe([]);
    $this->actingAs($cab)->post(route('cases.queries.store', $case), ['route' => 1, 'body' => 'A question for someone.'])
        ->assertForbidden(); // no route to raise on (CaseQueryController)
});

it('lets Technocrats still raise their queries (via the CMO)', function () {
    [$case, $tech] = rvCase(Role::Technocrat, 'technical', CaseStatus::IN_REVIEW);

    $raise = pageProps($this->actingAs($tech)->get(route('cases.show', $case))->assertOk())['queries']['raise'];

    expect($raise)->not->toBeNull()
        ->and(collect($raise['routes'])->pluck('label')->implode(' | '))->toContain("via the CMO's Office");
});

it('hides the tabs in the page when the server sends nothing', function () {
    $show = file_get_contents(resource_path('js/pages/cases/show.tsx'));

    expect($show)->toContain('tracking: tracking !== null')
        ->toContain('history: timeline !== null')
        // Kyle, 2026-12-08: Raise Query is a pop-up, so the tab waits for a query.
        ->toContain('queries: queryOnly || queries.queries.length > 0,');
});
