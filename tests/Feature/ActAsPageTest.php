<?php

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-14: the Act As page: every account the Super Admin may act as, by role.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('lists the accounts the Super Admin can act as, by role', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);
    $disabled = caseUser(Role::Technocrat, ['status' => User::STATUS_DISABLED]);
    $otherAdmin = caseUser(Role::SystemAdmin);

    $roles = collect(pageProps($this->actingAs($admin)->get(route('admin.act-as.index'))->assertOk())['roles'])->keyBy('value');
    $ids = fn (string $role) => collect($roles[$role]['users'])->pluck('id')->all();

    expect($roles->keys()->first())->toBe('vendor_applicant')
        ->and($roles->has('system_admin'))->toBeFalse()
        ->and($ids('cmo'))->toContain($cmo->id)
        ->and($ids('technocrat'))->not->toContain($disabled->id)
        ->and($roles->flatMap(fn ($r) => collect($r['users'])->pluck('id')))->not->toContain($otherAdmin->id)
        ->and($roles->flatMap(fn ($r) => collect($r['users'])->pluck('id')))->not->toContain($admin->id);
});

it('is not there for staff without Act As', function () {
    $cmo = caseUser(Role::Cmo);

    $this->actingAs($cmo)->get(route('admin.act-as.index'))->assertNotFound();
});

it('sends the Test Roles panel off the live server', function () {
    $admin = caseUser(Role::SystemAdmin);

    $panel = pageProps($this->actingAs($admin)->get(route('admin.act-as.index'))->assertOk())['test_accounts'];

    expect($panel)->toHaveCount(8)
        ->and(collect($panel)->pluck('role')->all())->not->toContain('system_admin')
        ->and(collect($panel)->last()['role'])->toBe('vendor_applicant');
});

it('sends no Test Roles panel on the live server', function () {
    $admin = caseUser(Role::SystemAdmin);
    app()->detectEnvironment(fn () => 'production');

    expect(pageProps($this->actingAs($admin)->get(route('admin.act-as.index'))->assertOk())['test_accounts'])->toBeNull();
});
