<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kyle, 2026-12-04, grants only: case.retract_own is new and held by
 * vendor_applicant only (a vendor retracts and re-submits its own request).
 * App\Enums\Role and RolesAndPermissionsSeeder match. down() takes the grant
 * back and leaves the permission row (no hard deletes).
 */
return new class extends Migration
{
    private const GUARD = 'web';

    public function up(): void
    {
        $grant = Permission::findOrCreate('case.retract_own', self::GUARD);
        $this->role('vendor_applicant')?->givePermissionTo($grant);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $grant = Permission::query()->where('name', 'case.retract_own')->where('guard_name', self::GUARD)->first();
        if ($grant !== null) {
            $this->role('vendor_applicant')?->revokePermissionTo($grant);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function role(string $name): ?Role
    {
        return Role::query()->where('name', $name)->where('guard_name', self::GUARD)->first();
    }
};
