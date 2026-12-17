<?php

use App\Accounts\UserSwitch;
use App\Enums\Role;
use App\Models\User;
use App\Support\Audit;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-13: the ICT Super Admin acts as any other user (users.switch)
// to see and do what they can, then returns. The audit log keeps who really did it.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    confirmAdminPassword();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function switchAuditRow(string $action, User $subject): ?object
{
    return DB::table('audit_logs')->where('action', $action)->where('subject_id', (string) $subject->id)->orderByDesc('id')->first();
}

it('lets the Super Admin act as a staff user, with a banner and an audit row', function () {
    $admin = caseUser(Role::SystemAdmin, ['name' => 'Switch Admin']);
    $cmo = caseUser(Role::Cmo, ['name' => 'Switch Cmo']);

    $this->actingAs($admin)->post(route('admin.users.switch', $cmo))
        ->assertRedirect()
        ->assertSessionHas('success', 'You are now Switch Admin - CMO, acting as Switch Cmo. Everything you do is recorded as done by you on their behalf.');

    expect(auth()->id())->toBe($cmo->id)
        ->and(session(UserSwitch::SESSION))->toBe($admin->id);

    $row = switchAuditRow('user.switch_started', $cmo);
    expect($row)->not->toBeNull()
        ->and((int) $row->actor_user_id)->toBe($admin->id);

    $props = pageProps($this->get(route('dashboard'))->assertOk());
    expect($props['switched'])->toBe(['by' => 'Switch Admin', 'label' => 'Switch Admin - CMO', 'account' => 'Switch Cmo'])
        ->and($props['auth']['user']['id'])->toBe($cmo->id);
});

it('returns the Super Admin to their own account and audits it', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);

    $this->actingAs($admin)->post(route('admin.users.switch', $cmo));
    $this->delete(route('switch.leave'))->assertRedirect(route('admin.users.show', $cmo));

    expect(auth()->id())->toBe($admin->id)
        ->and(session()->has(UserSwitch::SESSION))->toBeFalse();
    $row = switchAuditRow('user.switch_ended', $cmo);
    expect($row)->not->toBeNull()
        ->and((int) $row->actor_user_id)->toBe($admin->id);
});

it('answers 404 to Return when no switch is active', function () {
    $this->actingAs(caseUser(Role::Cmo))->delete(route('switch.leave'))->assertNotFound();
});

it('refuses to act as yourself, another Super Admin or a disabled account', function (Closure $target) {
    $admin = caseUser(Role::SystemAdmin);
    $user = $target($admin);

    $this->actingAs($admin)->post(route('admin.users.switch', $user))->assertForbidden();
    expect(auth()->id())->toBe($admin->id)
        ->and(session()->has(UserSwitch::SESSION))->toBeFalse()
        ->and(switchAuditRow('user.switch_started', $user))->toBeNull();
})->with([
    'yourself' => [fn (User $admin) => $admin],
    'another super admin' => [fn () => caseUser(Role::SystemAdmin)],
    'a disabled account' => [fn () => caseUser(Role::Cmo, ['status' => User::STATUS_DISABLED])],
]);

it('lets no one without users.switch act as another user', function () {
    $cmo = caseUser(Role::Cmo);
    $target = caseUser(Role::Technocrat);

    $status = $this->actingAs($cmo)->post(route('admin.users.switch', $target))->status();

    expect($status)->toBeIn([403, 404])
        ->and(auth()->id())->toBe($cmo->id);
});

it("blocks the acted-as user's sign-in settings while switched", function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo, ['name' => 'Keep This Name']);

    $this->actingAs($admin)->post(route('admin.users.switch', $cmo));
    $this->patch(route('profile.update'), ['name' => 'Changed', 'email' => $cmo->email])->assertSessionHas('error');

    expect($cmo->fresh()->name)->toBe('Keep This Name');
});

it('offers Act As This User on the detail page only where it is allowed', function () {
    $admin = caseUser(Role::SystemAdmin);

    $abilities = fn (User $u) => pageProps($this->actingAs($admin)->get(route('admin.users.show', $u))->assertOk())['abilities'];

    expect($abilities(caseUser(Role::Cmo))['switch_to'])->toBeTrue()
        ->and($abilities(caseUser(Role::SystemAdmin))['switch_to'])->toBeFalse();
});

it('records the Super Admin beside the acted-as user in the audit log viewer', function () {
    $admin = caseUser(Role::SystemAdmin, ['name' => 'Real Person']);
    $cmo = caseUser(Role::Cmo, ['name' => 'Acted Person']);

    $this->actingAs($admin)->post(route('admin.users.switch', $cmo));
    // Any audited action now: the actor is the CMO and the metadata names the admin.
    Audit::record('test.switched_action', null, null, [], $cmo);

    $row = DB::table('audit_logs')->where('action', 'test.switched_action')->orderByDesc('id')->first();
    expect((int) $row->actor_user_id)->toBe($cmo->id)
        ->and(json_decode($row->metadata, true)['switched_by_user_id'] ?? null)->toBe($admin->id);
});

it('lets a staff user hold several roles, and keeps a vendor to the Vendor role', function () {
    $admin = caseUser(Role::SystemAdmin);
    $user = caseUser(Role::Technocrat);
    $vendor = vendorUser(vendorOrg());

    $this->actingAs($admin)
        ->put(route('admin.users.role', $user), ['roles' => ['technocrat', 'cab_officer'], 'reason' => 'Covers both desks.'])
        ->assertSessionDoesntHaveErrors();
    expect($user->fresh()->getRoleNames()->sort()->values()->all())->toBe(['cab_officer', 'technocrat']);

    $this->actingAs($admin)
        ->put(route('admin.users.role', $vendor), ['roles' => ['vendor_applicant', 'cmo'], 'reason' => 'No.'])
        ->assertSessionHasErrors();
    expect($vendor->fresh()->getRoleNames()->all())->toBe(['vendor_applicant']);

    $this->actingAs($admin)
        ->put(route('admin.users.role', $user), ['roles' => [], 'reason' => 'None.'])
        ->assertSessionHasErrors(['roles' => 'Tick at least one role.']);
});
