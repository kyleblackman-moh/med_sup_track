<?php

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-14: Users → Create Test Account (non-live servers only).

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function testAccountInput(array $overrides = []): array
{
    return [
        'name' => '',
        'email' => 'tester-'.strtolower(Str::random(8)).'@example.test',
        'password' => 'P@ssword!',
        'password_confirmation' => 'P@ssword!',
        'role' => 'technocrat',
        ...$overrides,
    ];
}

it('creates an active test account', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $input = testAccountInput();

    $response = $this->actingAs($admin)->post(route('admin.users.test-account.store'), $input);

    $user = User::where('email', $input['email'])->sole();
    $response->assertRedirect(route('admin.users.show', $user));
    expect($user->is_test_account)->toBeTrue()
        ->and($user->isActive())->toBeTrue()
        ->and($user->name)->toBe('Test – '.Role::Technocrat->label())
        ->and($user->password_change_required)->toBeFalse()
        ->and($user->hasRole('technocrat'))->toBeTrue()
        ->and(Hash::check('P@ssword!', $user->password))->toBeTrue();
    Notification::assertNothingSent();
});

it('accepts P@ssword! but rejects a password under 8 characters', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();

    $this->actingAs($admin)->post(route('admin.users.test-account.store'), testAccountInput(['password' => 'Short1!', 'password_confirmation' => 'Short1!']))
        ->assertSessionHasErrors('password');
});

it('rejects a taken email', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();

    $this->actingAs($admin)->post(route('admin.users.test-account.store'), testAccountInput(['email' => $admin->email]))
        ->assertSessionHasErrors('email');
});

it('needs an organisation for a vendor', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    $input = testAccountInput(['role' => 'vendor_applicant']);
    $org = vendorOrg();

    $this->actingAs($admin)->post(route('admin.users.test-account.store'), $input)->assertSessionHasErrors('organisation_id');

    $this->actingAs($admin)->post(route('admin.users.test-account.store'), [...$input, 'organisation_id' => $org->id])->assertSessionHasNoErrors();
    expect(User::where('email', $input['email'])->value('org_id'))->toBe($org->id);
});

it('cannot make a Super Admin', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();

    $this->actingAs($admin)->post(route('admin.users.test-account.store'), testAccountInput(['role' => 'system_admin']))
        ->assertSessionHasErrors('role');
});

it('is not found in production', function () {
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    app()->detectEnvironment(fn () => 'production');

    $this->actingAs($admin)->post(route('admin.users.test-account.store'), testAccountInput())->assertNotFound();
    expect(pageProps($this->actingAs($admin)->get(route('admin.users.index'))->assertOk())['test_account_form'])->toBeNull();
});
