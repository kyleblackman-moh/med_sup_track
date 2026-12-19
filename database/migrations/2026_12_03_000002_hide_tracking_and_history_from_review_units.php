<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kyle, 2026-12-03 (Group E), grants only (role_has_permissions rows):
 * - Technocrats, CAB and Legal no longer hold tracking.view (no Where Is The File).
 *   They never held case.history.view (no History).
 * - The CMO's Registry holds case.history.view (the CMO's Office keeps History).
 * App\Enums\Role and RolesAndPermissionsSeeder match. On a fresh database this
 * is a no-op.
 */
return new class extends Migration
{
    private const REVOKE = ['technocrat', 'cab_officer', 'legal_officer'];

    public function up(): void
    {
        $this->each(self::REVOKE, 'tracking.view', fn (Role $role, Permission $p) => $role->revokePermissionTo($p));
        $this->each(['cmo_registry'], 'case.history.view', fn (Role $role, Permission $p) => $role->givePermissionTo($p));
    }

    public function down(): void
    {
        $this->each(self::REVOKE, 'tracking.view', fn (Role $role, Permission $p) => $role->givePermissionTo($p));
        $this->each(['cmo_registry'], 'case.history.view', fn (Role $role, Permission $p) => $role->revokePermissionTo($p));
    }

    /** @param list<string> $roles */
    private function each(array $roles, string $permission, Closure $apply): void
    {
        $p = Permission::query()->where('name', $permission)->where('guard_name', 'web')->first();
        if ($p !== null) {
            Role::query()->whereIn('name', $roles)->where('guard_name', 'web')->get()->each(fn (Role $role) => $apply($role, $p));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
