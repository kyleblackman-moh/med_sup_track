<?php

use App\Accounts\UserSwitch;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-14: Delete Permanently on a user's page (non-live servers only).

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    // The eraser deletes files after commit; never touch the real documents disk.
    Storage::fake('documents');
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('deletes a user after the email is confirmed', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $cmo = caseUser(Role::Cmo);
    assign(makeCase(['status' => CaseStatus::IN_REVIEW]), Role::Cmo, $cmo);

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy', $cmo), ['confirm_email' => '  '.strtoupper($cmo->email).' '])
        ->assertRedirect(route('admin.users.index'))
        ->assertSessionHas('success', 'User deleted, with 1 case.');

    expect(User::whereKey($cmo->id)->exists())->toBeFalse();
});

it("requires the user's email to confirm", function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $cmo = caseUser(Role::Cmo);

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy', $cmo), ['confirm_email' => 'someone-else@example.test'])
        ->assertSessionHasErrors('confirm_email');

    expect(User::whereKey($cmo->id)->exists())->toBeTrue();
});

it('refuses your own account', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy', $admin), ['confirm_email' => $admin->email])
        ->assertSessionHasErrors('user');

    expect(User::whereKey($admin->id)->exists())->toBeTrue();
});

it('is not found in production and for a CMO', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);
    $target = caseUser(Role::Technocrat);
    confirmAdminPassword();

    $this->actingAs($cmo)->delete(route('admin.users.destroy', $target), ['confirm_email' => $target->email])->assertNotFound();

    app()->detectEnvironment(fn () => 'production');
    $this->actingAs($admin)->delete(route('admin.users.destroy', $target), ['confirm_email' => $target->email])->assertNotFound();

    expect(User::whereKey($target->id)->exists())->toBeTrue();
});

it('is not reachable while acting as someone', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $cmo = caseUser(Role::Cmo);
    $target = caseUser(Role::Technocrat);

    $this->actingAs($cmo)->withSession([UserSwitch::SESSION => $admin->id])
        ->delete(route('admin.users.destroy', $target), ['confirm_email' => $target->email])
        ->assertNotFound();

    expect(User::whereKey($target->id)->exists())->toBeTrue();
});

it('shows what will be deleted, and nothing on the live server', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $cmo = caseUser(Role::Cmo);
    assign(makeCase(['status' => CaseStatus::IN_REVIEW]), Role::Cmo, $cmo);

    $erase = pageProps($this->actingAs($admin)->get(route('admin.users.show', $cmo))->assertOk())['erase'];
    expect($erase['cases'])->toBe(1)->and($erase['refusal'])->toBeNull();

    app()->detectEnvironment(fn () => 'production');
    expect(pageProps($this->actingAs($admin)->get(route('admin.users.show', $cmo))->assertOk())['erase'])->toBeNull();
});
