<?php

use App\Enums\CaseStatus as S;
use App\Http\Resources\Cases\StaffCaseDetail;
use App\Models\User;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\QueryRouteSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// Speed stage 4 (Kyle, 2026-12-16): while something is sent or checked the case page asks
// every few seconds for `flow` (and `documents`) alone, and the server works out only those.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed([RolesAndPermissionsSeeder::class, ProcurementTypeSeeder::class, QueryRouteSeeder::class]);
    $this->people = qvActors();
    $this->case = qvCase($this->people, S::IN_REVIEW);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function refreshCase(User $user, $case, string $only)
{
    $version = test()->actingAs($user)->get(route('cases.index'))->viewData('page')['version'];

    return test()->actingAs($user)->get(route('cases.show', $case), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'cases/show',
        'X-Inertia-Partial-Data' => $only,
    ]);
}

it('answers a refresh with those parts alone, the same as the whole page has', function () {
    $whole = $this->actingAs($this->people['cmo'])->get(route('cases.show', $this->case))->viewData('page')['props'];

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($this->people['cmo'])->get(route('cases.show', $this->case))->assertOk();
    $all = count(DB::getQueryLog());
    DB::flushQueryLog();
    $props = refreshCase($this->people['cmo'], $this->case, implode(',', StaffCaseDetail::REFRESHED))->assertOk()->json('props');
    DB::disableQueryLog();

    expect($props['documents'])->toEqual($whole['documents'])
        ->and($props['flow'] ?? null)->toEqual($whole['flow'])
        ->and($props)->not->toHaveKeys(['timeline'])->not->toHaveKeys(['queries']);

    DB::enableQueryLog();
    DB::flushQueryLog();
    refreshCase($this->people['cmo'], $this->case, 'flow')->assertOk();
    expect(count(DB::getQueryLog()))->toBeLessThan($all);
    DB::disableQueryLog();
});

it('gives a refresh no more than the page: 404 to someone who cannot see the case', function () {
    $outsider = $this->people['tech_other'] ?? null;
    $hidden = qvCase($this->people, S::DRAFT);

    refreshCase($this->people['cmo'], $hidden, 'flow,documents')->assertNotFound();
    if ($outsider !== null) {
        refreshCase($outsider, $this->case, 'flow,documents')->assertNotFound();
    }
});
