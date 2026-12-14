<?php

use App\Accounts\AccountEraser;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Models\User;
use App\Support\Audit;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-14: before go-live, delete a user with every case they touched
// (whole cases) and their audit rows. Never in production.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    // The eraser deletes files after commit; never touch the real documents disk.
    Storage::fake('documents');
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('erases a user and every case they touched', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);
    $touched = makeCase(['status' => CaseStatus::IN_REVIEW]);
    caseHistory($touched, CaseStatus::IN_REVIEW);
    assign($touched, Role::Cmo, $cmo);
    Audit::record('case.viewed', ['type' => 'case', 'id' => $touched->id], $touched->id, [], $admin);
    $untouched = makeCase(['status' => CaseStatus::IN_REVIEW]);
    caseHistory($untouched, CaseStatus::IN_REVIEW);

    $counts = AccountEraser::erase($admin, [$cmo->id]);

    expect($counts['users'])->toBe(1)
        ->and($counts['cases'])->toBe(1)
        ->and(User::whereKey($cmo->id)->exists())->toBeFalse()
        ->and(DB::table('cases')->where('id', $touched->id)->exists())->toBeFalse()
        ->and(DB::table('case_assignments')->where('case_id', $touched->id)->count())->toBe(0)
        ->and(DB::table('case_transitions')->where('case_id', $touched->id)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('case_id', $touched->id)->count())->toBe(0)
        ->and(DB::table('cases')->where('id', $untouched->id)->exists())->toBeTrue()
        ->and(DB::table('case_transitions')->where('case_id', $untouched->id)->count())->toBeGreaterThan(0);
});

it('erases a shared case but keeps the other user', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);
    $tech = caseUser(Role::Technocrat);
    $case = makeCase(['status' => CaseStatus::IN_REVIEW]);
    assign($case, Role::Cmo, $cmo);
    assign($case, Role::Technocrat, $tech);

    AccountEraser::erase($admin, [$cmo->id]);

    expect(DB::table('cases')->where('id', $case->id)->exists())->toBeFalse()
        ->and(User::whereKey($tech->id)->exists())->toBeTrue()
        ->and(DB::table('case_assignments')->where('user_id', $tech->id)->count())->toBe(0);
});

it('nulls who invited other users', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);
    $other = caseUser(Role::Technocrat, ['invited_by' => $cmo->id]);

    AccountEraser::erase($admin, [$cmo->id]);

    expect(User::whereKey($other->id)->value('invited_by'))->toBeNull();
});

it('refuses when the user made a letter template', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);
    DB::table('letter_templates')->insert([
        'code' => 'eraser_test', 'name' => 'Eraser Test', 'version' => 1, 'body' => '-', 'active' => false,
        'created_by' => $cmo->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(AccountEraser::refusal($admin, [$cmo->id]))->toContain('letter templates');
    expect(fn () => AccountEraser::erase($admin, [$cmo->id]))->toThrow(ValidationException::class);
    expect(User::whereKey($cmo->id)->exists())->toBeTrue();
});

it('refuses yourself and the last active Super Admin', function () {
    $admin = caseUser(Role::SystemAdmin);
    User::permission('users.grant_admin')->whereKeyNot($admin->id)->each(fn (User $u) => $u->forceFill(['status' => User::STATUS_DISABLED])->save());
    $other = caseUser(Role::SystemAdmin);

    expect(AccountEraser::refusal($admin, [$admin->id]))->toContain('your own account')
        ->and(AccountEraser::refusal($admin, [$other->id]))->toBeNull()
        ->and(AccountEraser::refusal($other, [$admin->id]))->toBeNull()
        ->and(AccountEraser::refusal($admin, [$other->id, $admin->id]))->not->toBeNull();

    $other->forceFill(['status' => User::STATUS_DISABLED])->save();
    $third = caseUser(Role::Cmo);
    expect(AccountEraser::refusal($third, [$admin->id]))->toContain('last active');
});

it('is refused on the live system', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);
    app()->detectEnvironment(fn () => 'production');

    expect(AccountEraser::refusal($admin, [$cmo->id]))->toContain('live system');
});

it('leaves one audit row with counts only', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);

    AccountEraser::erase($admin, [$cmo->id]);

    $rows = DB::table('audit_logs')->where('action', 'user.erased')->where('actor_user_id', $admin->id)->get();
    expect($rows)->toHaveCount(1)
        ->and(array_keys(json_decode($rows[0]->metadata, true)))->toEqualCanonicalizing(['users', 'cases', 'rows']);
});

it('previews the cases and audit rows that would go', function () {
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);
    $case = makeCase(['status' => CaseStatus::IN_REVIEW]);
    assign($case, Role::Cmo, $cmo);
    Audit::record('case.viewed', ['type' => 'case', 'id' => $case->id], $case->id, [], $admin);

    expect(AccountEraser::preview([$cmo->id]))->toBe(['cases' => 1, 'audit' => 1]);
});
