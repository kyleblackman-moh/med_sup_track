<?php

use App\Accounts\TestAccounts;
use App\Accounts\UserSwitch;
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

it('sends every role but the Super Admin as a card, with its scope and tier', function () {
    $admin = caseUser(Role::SystemAdmin);

    $roles = collect(pageProps($this->actingAs($admin)->get(route('admin.act-as.index'))->assertOk())['roles'])->keyBy('value');

    expect($roles)->toHaveCount(8)
        ->and($roles['cmo']['label'])->toBe('CMO')
        ->and($roles['cmo']['description'])->toBe(Role::Cmo->description())
        ->and($roles['cmo']['tier'])->toBe('MOH Staff')
        ->and($roles['vendor_applicant']['tier'])->toBe('Vendor')
        ->and($roles['cmo']['can_create'])->toBeTrue()
        ->and($roles['auditor']['can_create'])->toBeTrue();
});

it('sends the test accounts count off the live server', function () {
    $admin = caseUser(Role::SystemAdmin);

    expect(pageProps($this->actingAs($admin)->get(route('admin.act-as.index'))->assertOk())['test_accounts'])->toHaveKey('created');
});

it('sends no test accounts and no Create & Act As on the live server', function () {
    $admin = caseUser(Role::SystemAdmin);
    app()->detectEnvironment(fn () => 'production');

    $props = pageProps($this->actingAs($admin)->get(route('admin.act-as.index'))->assertOk());

    expect($props['test_accounts'])->toBeNull()
        ->and(collect($props['roles'])->pluck('can_create')->unique()->all())->toBe([false]);
});

// Kyle, 2026-12-15: Create & Act As.

it('creates the role\'s test account and acts as it', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    User::query()->where('email', TestAccounts::emailFor(Role::Technocrat))->get()->each(fn (User $u) => $u->forceFill(['email' => 'old-'.$u->id.'@example.test'])->save());

    $this->actingAs($admin)->post(route('admin.act-as.create', 'technocrat'))
        ->assertRedirect()
        ->assertSessionHas(UserSwitch::SESSION, $admin->id);

    $user = User::query()->where('email', TestAccounts::emailFor(Role::Technocrat))->firstOrFail();
    expect((bool) $user->is_test_account)->toBeTrue()
        ->and($user->hasRole('technocrat'))->toBeTrue()
        ->and(auth()->id())->toBe($user->id);
});

it('acts as the existing test account without making another', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $existing = TestAccounts::forRole($admin, Role::Cmo);

    $this->actingAs($admin)->post(route('admin.act-as.create', 'cmo'))->assertRedirect();

    expect(User::query()->where('email', TestAccounts::emailFor(Role::Cmo))->count())->toBe(1)
        ->and(auth()->id())->toBe($existing->id);
});

it('refuses Create & Act As for the Super Admin role, on the live server and for other staff', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();

    $this->actingAs($admin)->post(route('admin.act-as.create', 'system_admin'))->assertNotFound();

    $cmo = caseUser(Role::Cmo);
    $this->actingAs($cmo)->post(route('admin.act-as.create', 'technocrat'))->assertNotFound();

    app()->detectEnvironment(fn () => 'production');
    $this->actingAs($admin)->post(route('admin.act-as.create', 'technocrat'))->assertNotFound();
});
