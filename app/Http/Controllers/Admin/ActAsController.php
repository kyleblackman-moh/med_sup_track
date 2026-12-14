<?php

namespace App\Http\Controllers\Admin;

use App\Accounts\TestAccounts;
use App\Accounts\UserSwitch;
use App\Enums\Permission;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kyle, 2026-12-14: the Act As page. Every active account the ICT Super
 * Admin may act as (UserSwitch::allows), grouped by role in the order a
 * request travels. Acting as one gives everything that account can see and
 * change; only its own profile, password and MFA stay blocked. The Test
 * Roles panel sits here too (non-live servers only).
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

        return Inertia::render('admin/act-as/index', [
            'roles' => array_map(fn (Role $role) => [
                'value' => $role->value,
                'label' => $role->label(),
                'users' => $users->filter(fn (User $u) => $u->roles->contains('name', $role->value))
                    ->map(fn (User $u) => [
                        'id' => $u->id,
                        'name' => $u->name,
                        'email' => $u->email,
                        'organisation' => $u->organisation?->name,
                        'is_test' => (bool) $u->is_test_account,
                    ])->values()->all(),
            ], $roles),
            'test_accounts' => TestAccounts::allowed($actor) ? TestAccounts::panel() : null,
        ]);
    }
}
