<?php

namespace App\Http\Controllers\Admin;

use App\Accounts\TestAccounts;
use App\Accounts\UserSwitch;
use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\LandingPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kyle, 2026-12-14: the Act As page. Every active account the ICT Super
 * Admin may act as (UserSwitch::allows), grouped by role in the order a
 * request travels. Acting as one gives everything that account can see and
 * change; only its own profile, password and MFA stay blocked.
 *
 * Kyle, 2026-12-15 (Act As Role redesign): one card per role with its scope and
 * tier. A role is Ready when it has an account to act as; a Missing role offers
 * Create & Act As (its test account, non-live servers only: TestAccounts::allowed).
 */
class ActAsController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user();
        abort_unless($actor->can(Permission::UsersSwitch->value), 403);

        $users = User::query()
            ->with(['roles.permissions', 'permissions', 'organisation:id,name'])
            ->where('status', User::STATUS_ACTIVE)
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user) => UserSwitch::allows($actor, $user));

        $roles = array_values(array_filter(Role::cases(), fn (Role $r) => $r !== Role::SystemAdmin));
        $testAccounts = TestAccounts::allowed($actor);

        return Inertia::render('admin/act-as/index', [
            'roles' => array_map(fn (Role $role) => [
                'value' => $role->value,
                'label' => $role->label(),
                // The card's scope line and tier (display only).
                'description' => $role->description(),
                'tier' => $role->userType() === UserType::Vendor ? 'Vendor' : 'MOH Staff',
                // The test account first, then the rest by name.
                'users' => $users->filter(fn (User $u) => $u->roles->contains('name', $role->value))
                    ->sortBy(fn (User $u) => [$u->is_test_account ? 0 : 1, $u->name])
                    ->map(fn (User $u) => [
                        'id' => $u->id,
                        'name' => $u->name,
                        'email' => $u->email,
                        'organisation' => $u->organisation?->name,
                        'is_test' => (bool) $u->is_test_account,
                    ])->values()->all(),
                'can_create' => $testAccounts && in_array($role, TestAccounts::roles(), true),
            ], $roles),
            // Create Missing Test Accounts and Delete Test Accounts (non-live servers, ICT Super Admin).
            'test_accounts' => $testAccounts ? [
                'created' => User::query()->where('is_test_account', true)->count(),
            ] : null,
        ]);
    }

    /** Kyle, 2026-12-15: Create & Act As. The role's test account (made if missing), then act as it. */
    public function createAndSwitch(Request $request, string $role): RedirectResponse
    {
        $actor = $request->user();
        abort_unless(TestAccounts::allowed($actor), 404);
        $role = Role::tryFrom($role);
        abort_unless($role !== null && in_array($role, TestAccounts::roles(), true), 404);

        $user = TestAccounts::forRole($actor, $role);
        Gate::authorize('switchTo', $user);
        UserSwitch::start($request, $actor, $user);

        return redirect(LandingPage::for($user))->with('success', 'You are acting as '.UserSwitch::label($user).'. Everything you do is recorded as done by you on their behalf.');
    }
}
