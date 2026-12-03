<?php

use App\Enums\Permission;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-03: Admin > Roles & Permissions, read-only, for the ICT Super Admin.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('shows every role and permission to the ICT Super Admin, matching the role matrix', function () {
    $response = $this->actingAs(caseUser(Role::SystemAdmin))->get(route('admin.roles.index'))->assertOk();
    $props = pageProps($response);

    $roles = collect($props['roles'])->keyBy('value');
    $rows = collect($props['groups'])->flatMap(fn (array $g) => $g['permissions'])->keyBy('name');

    expect($roles->keys()->all())->toBe(array_map(fn (Role $r) => $r->value, Role::cases()))
        ->and($roles['system_admin']['label'])->toBe('ICT Super Admin')
        ->and($roles['system_admin']['members'])->toBeGreaterThanOrEqual(1)
        ->and($roles['cmo']['users_url'])->toContain('role=cmo')
        ->and($rows->keys()->sort()->values()->all())->toBe(collect(Permission::values())->sort()->values()->all())
        ->and($rows['users.mfa.reset']['roles'])->toBe(['system_admin'])
        ->and($rows['users.grant_admin']['roles'])->toBe(['system_admin'])
        ->and($rows['funding.confirm']['roles'])->toBe(['cab_officer']);
});

it('is not there for anyone without the admin console', function (Role $role) {
    $this->actingAs(caseUser($role))->get(route('admin.roles.index'))->assertNotFound();
})->with([Role::Cmo, Role::Technocrat, Role::PsOffice]);
