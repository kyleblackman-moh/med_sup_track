<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kyle, 2026-12-03, grants only (permissions and role_has_permissions rows):
 * - A lost phone goes to ICT: the CMO no longer holds users.mfa.reset (the
 *   System Admin, ICT Super Admin, keeps it).
 * - users.grant_admin is new and held by system_admin only: ICT may give or
 *   remove the ICT Super Admin role in Admin > Users.
 * App\Enums\Role and RolesAndPermissionsSeeder match. down() puts the grants
 * back and leaves the users.grant_admin row (no hard deletes).
 */
return new class extends Migration
{
    private const GUARD = 'web';

    public function up(): void
    {
        $grant = Permission::findOrCreate('users.grant_admin', self::GUARD);
        $this->role('system_admin')?->givePermissionTo($grant);

        $reset = Permission::query()->where('name', 'users.mfa.reset')->where('guard_name', self::GUARD)->first();
        if ($reset !== null) {
            $this->role('cmo')?->revokePermissionTo($reset);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $grant = Permission::query()->where('name', 'users.grant_admin')->where('guard_name', self::GUARD)->first();
        if ($grant !== null) {
            $this->role('system_admin')?->revokePermissionTo($grant);
        }

        $reset = Permission::query()->where('name', 'users.mfa.reset')->where('guard_name', self::GUARD)->first();
        if ($reset !== null) {
            $this->role('cmo')?->givePermissionTo($reset);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function role(string $name): ?Role
    {
        return Role::query()->where('name', $name)->where('guard_name', self::GUARD)->first();
    }
};
