<?php

use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-14: Admin > Roles & Permissions is a grid for giving roles:
// one row per staff account, one tick box per staff role. No permission matrix.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('lists staff roles as columns and staff accounts as rows, with no permission list', function () {
    $admin = caseUser(Role::SystemAdmin);
    $tech = caseUser(Role::Technocrat, ['name' => 'Grid Person '.Str::random(6)]);
    $vendor = vendorUser(vendorOrg());

    $props = pageProps($this->actingAs($admin)->get(route('admin.roles.index', ['q' => $tech->name]))->assertOk());

    $staffRoles = array_values(array_filter(Role::cases(), fn (Role $r) => $r !== Role::VendorApplicant));
    expect(collect($props['roles'])->pluck('value')->all())->toBe(array_map(fn (Role $r) => $r->value, $staffRoles))
        ->and($props)->not->toHaveKey('groups')
        ->and(collect($props['roles'])->every(fn (array $r) => $r['grantable']))->toBeTrue();

    $row = collect($props['users']['data'])->sole();
    expect($row['id'])->toBe($tech->id)
        ->and($row['roles'])->toBe(['technocrat'])
        ->and($row['editable'])->toBeTrue()
        ->and($row['self'])->toBeFalse();

    $vendorProps = pageProps($this->actingAs($admin)->get(route('admin.roles.index', ['q' => $vendor->email]))->assertOk());
    expect($vendorProps['users']['data'])->toBe([]);
});

it('shows the viewer their own row read-only', function () {
    $admin = caseUser(Role::SystemAdmin, ['name' => 'Grid Self '.Str::random(6)]);

    $row = collect(pageProps($this->actingAs($admin)->get(route('admin.roles.index', ['q' => $admin->name]))->assertOk())['users']['data'])->sole();

    expect($row['self'])->toBeTrue()->and($row['editable'])->toBeFalse();
});

it('gives a role from the grid and returns to the grid', function () {
    $admin = caseUser(Role::SystemAdmin);
    $tech = caseUser(Role::Technocrat);
    confirmAdminPassword();
    $grid = route('admin.roles.index', ['q' => 'Grid']);

    $this->actingAs($admin)->from($grid)
        ->put(route('admin.users.role', $tech), ['roles' => ['cmo', 'technocrat'], 'reason' => 'Covering for the CMO.', 'return' => 'roles'])
        ->assertRedirect($grid)
        ->assertSessionHas('success');

    expect($tech->fresh()->getRoleNames()->sort()->values()->all())->toBe(['cmo', 'technocrat']);
});

it('refuses a short search', function () {
    $this->actingAs(caseUser(Role::SystemAdmin))->get(route('admin.roles.index', ['q' => 'a']))
        ->assertRedirect(route('admin.roles.index'))
        ->assertSessionHasErrors('q');
});

it('is not there for anyone without the admin console', function (Role $role) {
    $this->actingAs(caseUser($role))->get(route('admin.roles.index'))->assertNotFound();
})->with([Role::Cmo, Role::Technocrat, Role::PsOffice]);

it('sends the Test Roles panel off the live server', function () {
    $admin = caseUser(Role::SystemAdmin);

    $panel = pageProps($this->actingAs($admin)->get(route('admin.roles.index'))->assertOk())['test_accounts'];

    expect($panel)->toHaveCount(8)
        ->and(collect($panel)->pluck('role')->all())->not->toContain('system_admin')
        ->and(collect($panel)->last()['role'])->toBe('vendor_applicant');
});

it('sends no Test Roles panel on the live server', function () {
    $admin = caseUser(Role::SystemAdmin);
    app()->detectEnvironment(fn () => 'production');

    expect(pageProps($this->actingAs($admin)->get(route('admin.roles.index'))->assertOk())['test_accounts'])->toBeNull();
});
