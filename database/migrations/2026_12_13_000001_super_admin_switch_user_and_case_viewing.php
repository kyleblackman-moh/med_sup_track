<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kyle, 2026-12-13, grants only: the ICT Super Admin (system_admin) may act
 * as another user (users.switch, new) and, from its own account, read every
 * case, the Cases page and Analytics (case.view_all, cases.list,
 * analytics.view). App\Enums\Role and RolesAndPermissionsSeeder match.
 * down() takes the grants back and leaves the permission rows (no hard deletes).
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const GRANTS = ['users.switch', 'case.view_all', 'cases.list', 'analytics.view'];

    public function up(): void
    {
        $role = $this->role('system_admin');
        foreach (self::GRANTS as $name) {
            $role?->givePermissionTo(Permission::findOrCreate($name, self::GUARD));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $role = $this->role('system_admin');
        foreach (self::GRANTS as $name) {
            $permission = Permission::query()->where('name', $name)->where('guard_name', self::GUARD)->first();
            if ($role !== null && $permission !== null && $role->hasPermissionTo($permission)) {
                $role->revokePermissionTo($permission);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function role(string $name): ?Role
    {
        return Role::query()->where('name', $name)->where('guard_name', self::GUARD)->first();
    }
};
