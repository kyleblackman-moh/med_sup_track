<?php

use App\Enums\OrganisationType;
use App\Enums\Permission as PermissionName;
use App\Enums\Role as RoleName;
use App\Models\Organisation;
use Database\Seeders\OrganisationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** The expected matrix, written out independently of App\Enums\Role::permissions(). */
const EXPECTED_ROLE_PERMISSIONS = [
    'vendor_applicant' => ['case.submit', 'case.view_assigned', 'document.upload', 'document.download', 'case.withdraw_own', 'case.retract_own'],
    // Kyle, 2026-12-03 (Group E): the CMO's Office keeps History.
    'cmo_registry' => ['case.view_assigned', 'document.upload', 'document.download', 'hardcopy.confirm', 'case.intake', 'case.history.view', 'cases.list', 'tracking.view'],
    'cmo' => [
        'case.view_all', 'case.view_assigned', 'document.upload', 'document.download', 'hardcopy.confirm',
        'case.intake', 'case.route_to_review', 'query.forward', 'query.raise_to_vendor', 'file.prepare', 'letter.issue',
        'case.history.view', 'users.invite_vendor', 'assignment.reassign', 'delegation.manage',
        'case.withdraw', 'case.reject_final',
        'case.set_priority', // Kyle, 2026-12-08: Critical, Vital or Essential (the CMO only)
        // no audit.view (Kyle, 2026-12-07); no users.mfa.reset: a lost phone goes to ICT (Kyle, 2026-12-03)
        'cases.list', 'tracking.view', 'analytics.view', // 2026-11-24: sidebar pages
    ],
    // Kyle, 2026-12-03 (Group E): the review units have no File Tracking.
    'technocrat' => ['case.view_assigned', 'document.upload', 'document.download', 'technical.consider', 'query.raise_to_vendor', 'cases.list'],
    'cab_officer' => ['case.view_assigned', 'document.upload', 'document.download', 'funding.confirm', 'cases.list'],
    'legal_officer' => ['case.view_assigned', 'document.upload', 'document.download', 'legal.confirm', 'cases.list'], // no audit.view (Kyle, 2026-12-07)
    'ps_office' => ['case.view_all', 'document.upload', 'document.download', 'nonobjection.grant', 'case.history.view', 'cases.list', 'tracking.view', 'analytics.view'],
    'system_admin' => [
        'admin.access', 'users.view', 'users.create', 'users.invite_vendor', 'users.update_role',
        'users.disable', 'users.mfa.reset', 'users.grant_admin', 'mfa.authenticator', 'audit.view', 'system.health.view', 'jobs.retry',
        'config.manage',
        // Kyle, 2026-12-13: acts as any other user, and reads every case and Analytics.
        'users.switch', 'case.view_all', 'cases.list', 'analytics.view',
    ],
    'auditor' => [],
];

function rolePermissionNames(string $role): array
{
    return Role::findByName($role, 'web')->permissions->pluck('name')->sort()->values()->all();
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('creates every role in the enum, and only those', function () {
    expect(Role::pluck('name')->sort()->values()->all())
        ->toBe(collect(RoleName::cases())->map->value->sort()->values()->all());
});

it('creates every permission in the enum, and only those', function () {
    expect(Permission::pluck('name')->sort()->values()->all())
        ->toBe(collect(PermissionName::values())->sort()->values()->all());
});

it('gives each role exactly its listed permissions', function (string $role, array $expected) {
    expect(rolePermissionNames($role))->toBe(collect($expected)->sort()->values()->all());
})->with(fn () => collect(EXPECTED_ROLE_PERMISSIONS)->map(fn ($perms, $role) => [$role, $perms])->all());

it('grants case.view_all to cmo, ps_office and system_admin only', function () {
    $holders = Role::whereHas('permissions', fn ($q) => $q->where('name', 'case.view_all'))
        ->pluck('name')->sort()->values()->all();

    expect($holders)->toBe(['cmo', 'ps_office', 'system_admin']);
});

// Kyle, 2026-12-13: the Super Admin reads every case but does case work only by acting as another user.
it('gives system_admin case.view_all as its only case permission', function () {
    $case = collect(rolePermissionNames('system_admin'))
        ->filter(fn (string $p) => preg_match('/^(case|document|query|nonobjection|hardcopy|technical|funding|file|legal|letter)\./', $p))
        ->values()
        ->all();

    expect($case)->toBe(['case.view_all']);
});

it('gives the auditor no case-content permissions', function (string $role) {
    $forbidden = collect(rolePermissionNames($role))
        ->filter(fn (string $p) => preg_match('/^(case|document|query|nonobjection)\./', $p))
        ->values()
        ->all();

    expect($forbidden)->toBe([]);
})->with(['auditor']);

it('grants assignment.reassign and delegation.manage to the cmo only (not system_admin)', function () {
    $holders = Role::whereHas('permissions', fn ($q) => $q->where('name', 'assignment.reassign'))
        ->pluck('name')->sort()->values()->all();

    expect($holders)->toBe(['cmo']);

    $delegation = Role::whereHas('permissions', fn ($q) => $q->where('name', 'delegation.manage'))
        ->pluck('name')->sort()->values()->all();
    expect($delegation)->toBe(['cmo']);
});

it('splits intake (cmo_registry, cmo) from routing to review (cmo only)', function () {
    $holders = fn (string $perm) => Role::whereHas('permissions', fn ($q) => $q->where('name', $perm))
        ->pluck('name')->sort()->values()->all();

    expect($holders('case.intake'))->toBe(['cmo', 'cmo_registry'])
        ->and($holders('case.route_to_review'))->toBe(['cmo']);
});

it('lets cmo_registry log intake but not route to review', function () {
    $registry = Role::findByName('cmo_registry', 'web');

    expect($registry->hasPermissionTo('case.intake'))->toBeTrue()
        ->and($registry->hasPermissionTo('case.route_to_review'))->toBeFalse();
});

it('no longer defines the retired permission names', function () {
    expect(Permission::whereIn('name', [
        'case.reassign', 'case.intake_route', 'user.create', 'users.manage', 'vendor_user.invite', 'user.reset_credentials',
    ])->count())->toBe(0);
});

it('is idempotent when the seeders run twice', function () {
    $this->seed(OrganisationSeeder::class);

    $counts = fn () => [
        'roles' => Role::count(),
        'permissions' => Permission::count(),
        'role_has_permissions' => DB::table(config('permission.table_names.role_has_permissions'))->count(),
        'organisations' => Organisation::count(),
    ];

    $before = $counts();

    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(OrganisationSeeder::class);

    expect($counts())->toBe($before)
        ->and($before['roles'])->toBe(count(RoleName::cases()))
        ->and($before['permissions'])->toBe(count(PermissionName::cases()));
});

// Tests run against the shared dev database (in a rolled-back transaction), which
// may already hold other organisations, so assert what the seeder itself does.
it('seeds exactly one Ministry of Health and no vendor', function () {
    $vendorsBefore = Organisation::where('type', OrganisationType::Vendor)->count();

    $this->seed(OrganisationSeeder::class);

    $moh = Organisation::where('name', 'Ministry of Health')->get();

    expect($moh)->toHaveCount(1)
        ->and($moh->first()->type)->toBe(OrganisationType::Moh)
        ->and($moh->first()->active)->toBeTrue()
        ->and(Organisation::where('type', OrganisationType::Vendor)->count())->toBe($vendorsBefore);
});

// Kyle, 2026-12-07: the audit log is for ICT only (was the CMO, Legal and ICT).
it('grants audit.view to system_admin only', function () {
    $holders = Role::whereHas('permissions', fn ($q) => $q->where('name', 'audit.view'))
        ->pluck('name')->sort()->values()->all();

    expect($holders)->toBe(['system_admin']);
});

it('grants users.invite_vendor to cmo and system_admin, and the other console permissions to system_admin only', function () {
    $holders = fn (string $perm) => Role::whereHas('permissions', fn ($q) => $q->where('name', $perm))
        ->pluck('name')->sort()->values()->all();

    expect($holders('users.invite_vendor'))->toBe(['cmo', 'system_admin']);
    foreach (['admin.access', 'users.view', 'users.create', 'users.update_role', 'users.disable', 'users.switch', 'system.health.view', 'jobs.retry'] as $perm) {
        expect($holders($perm))->toBe(['system_admin']);
    }
});
