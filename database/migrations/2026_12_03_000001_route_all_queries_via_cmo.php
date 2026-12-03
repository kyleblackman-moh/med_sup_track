<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kyle, 2026-12-03 (D3, D4), data only (additive):
 * - Every query route goes via the CMO (query_routes.via_cmo = true). There is
 *   no direct Technocrat-vendor messaging any more. Queries already raised keep
 *   the via_cmo they were raised with.
 * - A CMO-to-vendor route (cmo -> vendor_applicant, TECHNICAL), unless one exists.
 * - The CMO role holds query.raise_to_vendor.
 * QueryRouteSeeder and App\Enums\Role match. On a fresh database the seeders
 * do the same, so each step skips what is missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('query_routes')->where('via_cmo', false)->update(['via_cmo' => true, 'updated_at' => CarbonImmutable::now('UTC')]);

        $key = ['from_role' => 'cmo', 'to_role' => 'vendor_applicant'];
        if (DB::table('query_routes')->exists() && ! DB::table('query_routes')->where($key)->exists()) {
            $now = CarbonImmutable::now('UTC');
            DB::table('query_routes')->insert([...$key,
                'via_cmo' => true, 'query_type' => 'TECHNICAL', 'description' => 'The CMO to the vendor.',
                'active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $role = Role::query()->where('name', 'cmo')->where('guard_name', 'web')->first();
        $permission = Permission::query()->where('name', 'query.raise_to_vendor')->where('guard_name', 'web')->first();
        if ($role !== null && $permission !== null) {
            $role->givePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Data only: the earlier via_cmo values are not recorded, so they are not restored.
        $role = Role::query()->where('name', 'cmo')->where('guard_name', 'web')->first();
        $permission = Permission::query()->where('name', 'query.raise_to_vendor')->where('guard_name', 'web')->first();
        if ($role !== null && $permission !== null) {
            $role->revokePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
