<?php

use App\Enums\Permission;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-11-24: every sidebar page has a permission the UI can check
// (nav flags) and the page checks it. The new ones are held by exactly the
// roles that could open the page before. DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

const NAV_STAFF_CASE_ROLES = ['cmo_registry', 'cmo', 'technocrat', 'cab_officer', 'legal_officer', 'ps_office'];

it('grants the sidebar permissions to the roles that could open each page', function (Permission $permission, array $roles) {
    $holders = collect(Role::cases())->filter(fn (Role $r) => in_array($permission, $r->permissions(), true))->map->value->values()->all();

    expect($holders)->toEqualCanonicalizing($roles);
})->with([
    // Kyle, 2026-12-13: the Super Admin reads every case and Analytics.
    'cases.list' => [Permission::CasesList, [...NAV_STAFF_CASE_ROLES, 'system_admin']],
    'analytics.view' => [Permission::AnalyticsView, ['cmo', 'ps_office', 'system_admin']],
    'audit.view' => [Permission::AuditView, ['system_admin']], // Kyle, 2026-12-07: ICT only
    'users.view' => [Permission::UsersView, ['system_admin']],
    'system.health.view' => [Permission::SystemHealthView, ['system_admin']],
]);

it('shares a nav flag per sidebar item, matching the routes', function (string $role, array $flags) {
    $user = $role === 'vendor_applicant' ? vendorUser(vendorOrg()) : caseUser(Role::from($role));
    $nav = pageProps($this->actingAs($user)->get(homeUrl($user))->assertOk())['nav'];

    expect(collect($nav)->only(['cases', 'queries', 'analytics', 'audit', 'users', 'it_health'])->all())->toEqual($flags);

    $this->actingAs($user)->get(route('cases.index'))->assertStatus($flags['cases'] ? 200 : 403);
    $this->actingAs($user)->get(route('analytics'))->assertStatus($flags['analytics'] ? 200 : 403);
})->with([
    'cmo' => ['cmo', ['cases' => true, 'queries' => true, 'analytics' => true, 'audit' => false, 'users' => false, 'it_health' => false]],
    'technocrat' => ['technocrat', ['cases' => true, 'queries' => true, 'analytics' => false, 'audit' => false, 'users' => false, 'it_health' => false]],
    'ps_office' => ['ps_office', ['cases' => true, 'queries' => true, 'analytics' => true, 'audit' => false, 'users' => false, 'it_health' => false]],
    'vendor' => ['vendor_applicant', ['cases' => false, 'queries' => true, 'analytics' => false, 'audit' => false, 'users' => false, 'it_health' => false]],
]);

// Kyle, 2026-12-16: the ICT Super Admin's sidebar is Administration only; a second, working role brings the rest back.
it('shows the Super Admin no To Do, Application Requests, Queries or Analytics', function () {
    $admin = caseUser(Role::SystemAdmin);
    $nav = fn ($user) => pageProps($this->actingAs($user)->get(route('profile.edit'))->assertOk())['nav'];

    expect($nav($admin))->toMatchArray([
        'dashboard' => false, 'cases' => false, 'queries' => false, 'analytics' => false, 'queue' => false,
        'users' => true, 'act_as' => true, 'audit' => true, 'it_health' => true, 'home' => '/admin',
    ]);
    $this->actingAs($admin)->get(route('analytics'))->assertOk(); // hidden, not refused

    $both = caseUser(Role::SystemAdmin);
    $both->assignRole(Role::Cmo->value);
    expect($nav($both))->toMatchArray(['dashboard' => true, 'cases' => true, 'queries' => true, 'analytics' => true, 'home' => '/dashboard']);
});
