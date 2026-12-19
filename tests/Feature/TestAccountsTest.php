<?php

use App\Accounts\AccountEraser;
use App\Accounts\TestAccounts;
use App\Accounts\UserSwitch;
use App\Enums\CaseStatus;
use App\Enums\OrganisationType;
use App\Enums\Role;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\AccountActivation;
use App\Support\Audit;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-14: test accounts for every role, on non-live servers only,
// acted as through Act As and deleted with everything they made when testing ends.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    // The eraser deletes files after commit; never touch the real documents disk.
    Storage::fake('documents');
    Notification::fake();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function testAccountUsers()
{
    return User::query()->where('is_test_account', true);
}

/** The ICT Super Admin, password confirmed, with any earlier test accounts deleted. */
function testAccountsAdmin(): User
{
    $admin = caseUser(Role::SystemAdmin);
    confirmAdminPassword();
    if (testAccountUsers()->exists()) {
        TestAccounts::erase($admin);
    }

    return $admin;
}

it('creates one test account per role and a Test Vendor user', function () {
    $admin = testAccountsAdmin();

    $this->actingAs($admin)->post(route('admin.roles.test-accounts.store'))
        ->assertRedirect(route('admin.act-as.index'))
        ->assertSessionHas('success');

    expect(testAccountUsers()->count())->toBe(8);

    $cmo = User::where('email', 'cmo@'.TestAccounts::DOMAIN)->sole();
    expect($cmo->getRoleNames()->all())->toBe(['cmo'])
        ->and($cmo->user_type)->toBe('staff')
        ->and($cmo->isActive())->toBeTrue()
        ->and($cmo->name)->toBe('Test – '.Role::Cmo->label());

    $vendor = User::where('email', 'vendor_applicant@'.TestAccounts::DOMAIN)->sole();
    $org = Organisation::find($vendor->org_id);
    expect($org->name)->toBe(TestAccounts::VENDOR_ORGANISATION)
        ->and($org->type)->toBe(OrganisationType::Vendor);

    expect(testAccountUsers()->get()->filter(fn (User $u) => $u->hasRole('system_admin')))->toHaveCount(0);
    Notification::assertNotSentTo(testAccountUsers()->get(), AccountActivation::class);

    $row = DB::table('audit_logs')->where('action', 'test_accounts.created')->orderByDesc('id')->first();
    expect(json_decode($row->metadata, true)['created'] ?? null)->toBe(8);
});

it('adds nothing the second time', function () {
    $admin = testAccountsAdmin();

    $this->actingAs($admin)->post(route('admin.roles.test-accounts.store'));
    $this->actingAs($admin)->post(route('admin.roles.test-accounts.store'))
        ->assertSessionHas('success', fn (string $m) => str_starts_with($m, 'Created 0 test accounts'));

    expect(testAccountUsers()->count())->toBe(8);
});

it('is not there in production or for staff without Super Admin access', function () {
    $admin = testAccountsAdmin();

    $this->actingAs(caseUser(Role::Cmo))->post(route('admin.roles.test-accounts.store'))->assertNotFound();

    app()->detectEnvironment(fn () => 'production');
    $this->actingAs($admin)->post(route('admin.roles.test-accounts.store'))->assertNotFound();
    $this->actingAs($admin)->delete(route('admin.roles.test-accounts.destroy'))->assertNotFound();
});

/** The test account for a role (created on first use). */
function testAccountFor(User $admin, Role $role): User
{
    TestAccounts::create($admin);

    return User::where('email', TestAccounts::emailFor($role))->sole();
}

it('deletes the test accounts and everything they made, and nothing else', function () {
    $admin = testAccountsAdmin();
    $vendor = testAccountFor($admin, Role::VendorApplicant);
    $tech = User::where('email', TestAccounts::emailFor(Role::Technocrat))->sole();

    $draft = makeCase(['org_id' => $vendor->org_id, 'created_by' => $vendor->id]);
    $submitted = makeCase(['org_id' => $vendor->org_id, 'created_by' => $vendor->id, 'submitted_by' => $vendor->id, 'status' => CaseStatus::IN_REVIEW]);
    caseHistory($submitted, CaseStatus::IN_REVIEW);
    assign($submitted, Role::Technocrat, $tech);
    Audit::record('case.viewed', ['type' => 'case', 'id' => $submitted->id], $submitted->id, [], $tech);

    $real = makeCase();
    caseHistory($real, CaseStatus::IN_REVIEW);
    Audit::record('case.viewed', ['type' => 'case', 'id' => $real->id], $real->id, [], $admin);

    $this->actingAs($admin)->delete(route('admin.roles.test-accounts.destroy'))
        ->assertRedirect(route('admin.act-as.index'))
        ->assertSessionHas('success');

    expect(testAccountUsers()->count())->toBe(0)
        ->and(Organisation::where('name', TestAccounts::VENDOR_ORGANISATION)->exists())->toBeFalse()
        ->and(DB::table('cases')->whereIn('id', [$draft->id, $submitted->id])->count())->toBe(0)
        ->and(DB::table('case_transitions')->where('case_id', $submitted->id)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('case_id', $submitted->id)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('actor_user_id', $tech->id)->count())->toBe(0)
        // Real data stays.
        ->and(DB::table('cases')->where('id', $real->id)->exists())->toBeTrue()
        ->and(DB::table('case_transitions')->where('case_id', $real->id)->count())->toBeGreaterThan(0)
        ->and(DB::table('audit_logs')->where('case_id', $real->id)->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'test_accounts.deleted')->where('actor_user_id', $admin->id)->exists())->toBeTrue();
});

it('deletes a real case a test account worked on, and keeps its real users', function () {
    $admin = testAccountsAdmin();
    $tech = testAccountFor($admin, Role::Technocrat);
    $vendor = vendorUser(vendorOrg());
    $real = makeCase(['status' => CaseStatus::IN_REVIEW, 'org_id' => $vendor->org_id, 'submitted_by' => $vendor->id]);
    assign($real, Role::Technocrat, $tech);

    $this->actingAs($admin)->delete(route('admin.roles.test-accounts.destroy'))
        ->assertSessionHas('success');

    expect(testAccountUsers()->count())->toBe(0)
        ->and(DB::table('cases')->where('id', $real->id)->exists())->toBeFalse()
        ->and(User::whereKey($vendor->id)->exists())->toBeTrue();
});

it('refuses while the Super Admin is acting as a test account', function () {
    $admin = testAccountsAdmin();
    TestAccounts::create($admin);

    $this->actingAs($admin)->withSession([UserSwitch::SESSION => $admin->id])
        ->delete(route('admin.roles.test-accounts.destroy'))
        ->assertSessionHasErrors('test_accounts');

    expect(testAccountUsers()->count())->toBe(8);
});

it('covers every foreign key to users, cases and organisations', function () {
    $missing = [];
    foreach (Schema::getTables() as $table) {
        foreach (Schema::getForeignKeys($table['name']) as $fk) {
            if (in_array($fk['foreign_table'], ['users', 'cases', 'organisations'], true)) {
                foreach ($fk['columns'] as $column) {
                    if (! in_array("{$table['name']}.{$column}", AccountEraser::COVERED, true)) {
                        $missing[] = "{$table['name']}.{$column} -> {$fk['foreign_table']}";
                    }
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

it('turns the append-only protection back on afterwards', function () {
    $admin = testAccountsAdmin();
    TestAccounts::create($admin);
    TestAccounts::erase($admin);

    $triggers = collect(DB::select("SELECT OBJECT_NAME(parent_id) AS tbl, is_disabled FROM sys.triggers WHERE OBJECT_NAME(parent_id) IN ('audit_logs', 'case_transitions', 'case_track_events')"));

    expect($triggers->pluck('tbl')->unique()->sort()->values()->all())->toBe(['audit_logs', 'case_track_events', 'case_transitions'])
        ->and($triggers->every(fn ($t) => (int) $t->is_disabled === 0))->toBeTrue();
});

it('leaves the dev seeder\'s "Test Vendor" organisation and its cases alone', function () {
    $admin = testAccountsAdmin();
    $devOrg = Organisation::firstOrCreate(['name' => 'Test Vendor'], ['type' => OrganisationType::Vendor, 'active' => true]);
    $devCase = makeCase(['org_id' => $devOrg->id]);
    TestAccounts::create($admin);

    TestAccounts::erase($admin);

    expect(Organisation::whereKey($devOrg->id)->exists())->toBeTrue()
        ->and(DB::table('cases')->where('id', $devCase->id)->exists())->toBeTrue()
        ->and(testAccountUsers()->count())->toBe(0);
});

it('deletes nothing when there are no test accounts', function () {
    $admin = testAccountsAdmin();

    expect(TestAccounts::erase($admin))->toBe(['users' => 0, 'cases' => 0, 'rows' => 0]);
});
