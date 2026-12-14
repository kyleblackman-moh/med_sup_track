<?php

namespace App\Http\Controllers\Admin;

use App\Accounts\TestAccounts;
use App\Enums\Role;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\UserView;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\SqlLike;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * Kyle, 2026-12-14: Admin > Roles & Permissions is where roles are given, not
 * a permission matrix. One row per staff account, one column per staff role,
 * a tick box in each cell. Ticking or unticking asks for a reason and saves
 * through PUT admin/users/{user}/role (UserController::updateRole, which
 * authorises, validates and audits it), then returns here. Vendor accounts
 * hold only the vendor role, so they are not listed. Same access as the Users
 * list (admin.access + users.view); a row or column the viewer may not change
 * is shown read-only.
 */
class RoleController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', User::class);

        $validator = Validator::make($request->query(), [
            'q' => ['nullable', 'string', 'min:2', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [
            'q.min' => 'Enter at least 2 characters of the name or email.',
        ]);

        if ($validator->fails()) {
            return to_route('admin.roles.index')->withErrors($validator);
        }

        $filters = $validator->validated();
        $actor = $request->user();
        $staffRoles = array_values(array_filter(Role::cases(), fn (Role $r) => $r->userType() === UserType::Staff));

        $counts = SpatieRole::query()
            ->where('guard_name', 'web')
            ->withCount('users as members_count')
            ->get()
            ->keyBy('name');

        $page = User::query()
            ->with(['organisation:id,name', 'roles:id,name'])
            ->where('users.user_type', UserType::Staff->value)
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->whereRaw(...SqlLike::contains('users.name', $v))
                ->orWhereRaw(...SqlLike::contains('users.email', $v))))
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->paginate(self::PER_PAGE)
            ->appends(Arr::except($request->query(), ['page']));

        return Inertia::render('admin/roles/index', [
            'roles' => array_map(fn (Role $r) => [
                'value' => $r->value,
                'label' => $r->label(),
                'description' => $r->description(),
                'members' => (int) ($counts[$r->value]->members_count ?? 0),
                // Whether this viewer may give or take away the role at all.
                'grantable' => UserPolicy::mayGrant($actor, $r),
            ], $staffRoles),
            'users' => [
                'data' => $page->getCollection()->map(fn (User $u) => [
                    ...Arr::only(UserView::row($u), ['id', 'name', 'email', 'status_label', 'status_tone']),
                    'roles' => $u->getRoleNames()->values()->all(),
                    'editable' => $actor->can('changeRole', $u),
                    'self' => $actor->is($u),
                ])->values()->all(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'total' => $page->total(),
                'prev_page_url' => $page->previousPageUrl(),
                'next_page_url' => $page->nextPageUrl(),
            ],
            'filters' => ['q' => $filters['q'] ?? ''],
            'reason_max' => UserController::REASON_MAX,
            // Kyle, 2026-12-14: the Test Roles panel (non-live servers, ICT Super Admin only).
            'test_accounts' => TestAccounts::allowed($actor) ? TestAccounts::panel() : null,
        ]);
    }
}
