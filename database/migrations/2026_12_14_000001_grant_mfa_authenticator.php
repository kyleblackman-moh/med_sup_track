<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kyle, 2026-12-14: only the ICT Super Admin signs in with an authenticator
 * app (mfa.authenticator); everyone else gets an emailed code.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const GRANTS = ['mfa.authenticator'];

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
