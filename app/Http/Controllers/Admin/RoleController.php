<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * Kyle, 2026-12-03: Admin > Roles & Permissions. Read-only: who can do what,
 * for each role, and how many accounts hold it (linking to the filtered Users
 * list). The matrix itself is App\Enums\Role (kept in the database by the
 * seeder and data migrations), so roles are given to people in Admin > Users,
 * not edited here. Same access as the Users list (admin.access + users.view).
 */
class RoleController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', User::class);

        $counts = SpatieRole::query()
            ->where('guard_name', 'web')
            ->withCount([
                'users as members_count',
                'users as active_members_count' => fn ($q) => $q->where('users.status', User::STATUS_ACTIVE),
            ])
            ->get()
            ->keyBy('name');

        $roles = array_map(fn (Role $r) => [
            'value' => $r->value,
            'label' => $r->label(),
            'description' => $r->description(),
            'vendor' => $r->userType() === UserType::Vendor,
            'members' => (int) ($counts[$r->value]->members_count ?? 0),
            'active_members' => (int) ($counts[$r->value]->active_members_count ?? 0),
            'users_url' => route('admin.users.index', ['role' => $r->value]),
        ], Role::cases());

        $groups = array_map(fn (string $group) => [
            'name' => $group,
            'permissions' => array_values(array_map(fn (Permission $p) => [
                'name' => $p->value,
                'label' => $p->label(),
                'roles' => array_values(array_map(
                    fn (Role $r) => $r->value,
                    array_filter(Role::cases(), fn (Role $r) => in_array($p, $r->permissions(), true)),
                )),
            ], array_filter(Permission::cases(), fn (Permission $p) => $p->group() === $group))),
        ], Permission::GROUPS);

        return Inertia::render('admin/roles/index', [
            'roles' => $roles,
            'groups' => $groups,
        ]);
    }
}
