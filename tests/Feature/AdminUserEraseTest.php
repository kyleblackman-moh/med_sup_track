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

// Kyle, 2026-12-14: delete several accounts from the Users list.
it('deletes several ticked accounts after DELETE is typed', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $cmo = caseUser(Role::Cmo);
    $legal = caseUser(Role::LegalOfficer);
    assign(makeCase(['status' => CaseStatus::IN_REVIEW]), Role::Cmo, $cmo);

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy-many'), ['ids' => [$cmo->id, $legal->id], 'confirm' => 'DELETE'])
        ->assertRedirect(route('admin.users.index'))
        ->assertSessionHas('success', 'Deleted 2 accounts, with 1 case.');

    expect(User::whereKey([$cmo->id, $legal->id])->exists())->toBeFalse();
});

it('needs DELETE typed before deleting several accounts', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $cmo = caseUser(Role::Cmo);

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy-many'), ['ids' => [$cmo->id], 'confirm' => 'delete'])
        ->assertSessionHasErrors('confirm');

    expect(User::whereKey($cmo->id)->exists())->toBeTrue();
});

it('never deletes an ICT Super Admin, or yourself, from the list', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $otherAdmin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);

    foreach ([$otherAdmin, $admin] as $refused) {
        $this->actingAs($admin)
            ->delete(route('admin.users.destroy-many'), ['ids' => [$cmo->id, $refused->id], 'confirm' => 'DELETE'])
            ->assertSessionHasErrors('ids');
    }

    expect(User::whereKey([$cmo->id, $otherAdmin->id, $admin->id])->count())->toBe(3);
});

it('marks which list rows can be ticked, and none on the live system', function () {
    $admin = caseUser(Role::SystemAdmin);
    $otherAdmin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);

    $props = pageProps($this->actingAs($admin)->get(route('admin.users.index')));
    expect($props['bulk_erase'])->toBeTrue();

    foreach ([[$cmo, true], [$otherAdmin, false], [$admin, false]] as [$user, $erasable]) {
        $row = collect(pageProps($this->actingAs($admin)->get(route('admin.users.index', ['q' => $user->email])))['users']['data'])->firstWhere('id', $user->id);
        expect($row['erasable'])->toBe($erasable);
    }

    app()->detectEnvironment(fn () => 'production');
    $props = pageProps($this->actingAs($admin)->get(route('admin.users.index', ['q' => $cmo->email])));
    expect($props['bulk_erase'])->toBeFalse()
        ->and(collect($props['users']['data'])->firstWhere('id', $cmo->id)['erasable'])->toBeFalse();
});

it('refuses to delete several accounts on the live system', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $cmo = caseUser(Role::Cmo);
    app()->detectEnvironment(fn () => 'production');

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy-many'), ['ids' => [$cmo->id], 'confirm' => 'DELETE'])
        ->assertNotFound();
});
