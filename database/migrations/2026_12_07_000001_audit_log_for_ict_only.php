<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kyle, 2026-12-07, grants only: the audit log is for ICT (system_admin) only.
 * audit.view is taken from the CMO's Office and the Legal Unit. App\Enums\Role
 * and RolesAndPermissionsSeeder match. down() gives the grants back and the
 * permission row is never deleted.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const ROLES = ['cmo', 'legal_officer'];

    public function up(): void
    {
        $grant = Permission::query()->where('name', 'audit.view')->where('guard_name', self::GUARD)->first();
        if ($grant !== null) {
            foreach (self::ROLES as $name) {
                $this->role($name)?->revokePermissionTo($grant);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $grant = Permission::findOrCreate('audit.view', self::GUARD);
        foreach (self::ROLES as $name) {
            $this->role($name)?->givePermissionTo($grant);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function role(string $name): ?Role
    {
        return Role::query()->where('name', $name)->where('guard_name', self::GUARD)->first();
    }
};
