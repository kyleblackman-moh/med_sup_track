<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kyle, 2026-12-08, grants only: case.set_priority is new and held by cmo only
 * (Critical, Vital or Essential is applied through the CMO). App\Enums\Role and
 * RolesAndPermissionsSeeder match. down() takes the grant back and leaves the
 * permission row (no hard deletes).
 */
return new class extends Migration
{
    private const GUARD = 'web';

    public function up(): void
    {
        $grant = Permission::findOrCreate('case.set_priority', self::GUARD);
        $this->role('cmo')?->givePermissionTo($grant);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $grant = Permission::query()->where('name', 'case.set_priority')->where('guard_name', self::GUARD)->first();
        if ($grant !== null) {
            $this->role('cmo')?->revokePermissionTo($grant);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function role(string $name): ?Role
    {
        return Role::query()->where('name', $name)->where('guard_name', self::GUARD)->first();
    }
};
