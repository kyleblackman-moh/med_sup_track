<?php

namespace App\Accounts;

use App\Enums\AuditAction;
use App\Enums\OrganisationType;
use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\UserType;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Kyle, 2026-12-14: test accounts for trying each role before real staff are
 * added (docs/superpowers/specs/2026-12-14-test-accounts-design.md). One
 * account per role except the ICT Super Admin, plus a vendor user in the
 * "Test Vendor" organisation. The Super Admin uses them through Act As
 * (UserSwitch). Never in production: every entry point checks allowed().
 *
 * A test account is marked users.is_test_account (the ones made here use the
 * .test domain, which cannot receive mail; the Super Admin can also make one
 * with any email from the Users page). erase() removes them all through
 * AccountEraser.
 */
final class TestAccounts
{
    public const DOMAIN = 'moh-test-accounts.test';

    // Not "Test Vendor": DevUsersSeeder already uses that name for the local dev vendor.
    public const VENDOR_ORGANISATION = 'Test Vendor (Test Accounts)';

    /** Kyle, 2026-12-14: the password every test account gets (non-live servers only). */
    public const PASSWORD = 'P@ssword!';

    public static function allowed(?User $actor): bool
    {
        return $actor !== null
            && ! app()->isProduction()
            && $actor->can(Permission::UsersGrantAdmin->value);
    }

    public static function isTest(User $user): bool
    {
        return (bool) $user->is_test_account;
    }

    /** The roles that get a test account: every staff role but the ICT Super Admin, then the vendor role. */
    public static function roles(): array
    {
        $staff = array_filter(Role::cases(), fn (Role $r) => $r->userType() === UserType::Staff && $r !== Role::SystemAdmin);

        return [...array_values($staff), Role::VendorApplicant];
    }

    public static function emailFor(Role $role): string
    {
        return $role->value.'@'.self::DOMAIN;
    }

    /**
     * Create the test accounts that are missing. Returns how many were made.
     */
    public static function create(User $actor): int
    {
        return DB::transaction(function () use ($actor) {
            $existing = User::query()->where('email', 'like', '%@'.self::DOMAIN)->pluck('email')->map(fn ($e) => strtolower($e))->all();
            $moh = Organisation::query()->where('type', OrganisationType::Moh->value)->orderBy('name')->firstOrFail();
            $created = 0;

            foreach (self::roles() as $role) {
                if (in_array(self::emailFor($role), $existing, true)) {
                    continue;
                }

                self::make($actor, $role, $moh);
                $created++;
            }

            Audit::record(AuditAction::TestAccountsCreated, null, null, ['created' => $created], $actor);

            return $created;
        });
    }

    /**
     * Kyle, 2026-12-15 (Act As Role, Create & Act As): the test account for one role,
     * made now if it is missing. Returns it either way.
     */
    public static function forRole(User $actor, Role $role): User
    {
        return DB::transaction(function () use ($actor, $role) {
            $existing = User::query()->where('email', self::emailFor($role))->first();
            if ($existing !== null) {
                return $existing;
            }

            $moh = Organisation::query()->where('type', OrganisationType::Moh->value)->orderBy('name')->firstOrFail();
            $user = self::make($actor, $role, $moh);
            Audit::record(AuditAction::TestAccountsCreated, ['type' => 'user', 'id' => $user->id], null, ['created' => 1], $actor);

            return $user;
        });
    }

    /** One test account for $role with the standard email and password. */
    private static function make(User $actor, Role $role, Organisation $moh): User
    {
        $organisation = $role->userType() === UserType::Vendor ? self::vendorOrganisation() : $moh;

        $user = new User;
        $user->forceFill([
            'name' => 'Test – '.$role->label(),
            'email' => self::emailFor($role),
            'password' => Hash::make(self::PASSWORD),
            'org_id' => $organisation->id,
            'user_type' => $role->userType()->value,
            'auth_source' => 'local',
            'status' => User::STATUS_ACTIVE,
            'failed_login_attempts' => 0,
            'password_change_required' => false,
            'invited_by' => $actor->id,
            'is_test_account' => true,
        ])->save();
        $user->assignRole($role->value);

        return $user;
    }

    /** Kyle, 2026-12-14 ("relax for test"): test-account passwords need 8 characters, nothing more. */
    public const PASSWORD_MIN = 8;

    /**
     * Kyle, 2026-12-14: one test account with the email, password and role the
     * Super Admin chose (Users → Create Test Account). Active at once, no email.
     * Staff go in the MOH organisation; a vendor in $organisationId.
     */
    public static function createOne(User $actor, string $name, string $email, string $password, Role $role, ?string $organisationId): User
    {
        return DB::transaction(function () use ($actor, $name, $email, $password, $role, $organisationId) {
            $organisation = $role->userType() === UserType::Vendor
                ? Organisation::query()->where('type', OrganisationType::Vendor->value)->findOrFail($organisationId)
                : Organisation::query()->where('type', OrganisationType::Moh->value)->orderBy('name')->firstOrFail();

            $user = new User;
            $user->forceFill([
                'name' => $name !== '' ? $name : 'Test – '.$role->label(),
                'email' => $email,
                'password' => Hash::make($password),
                'org_id' => $organisation->id,
                'user_type' => $role->userType()->value,
                'auth_source' => 'local',
                'status' => User::STATUS_ACTIVE,
                'failed_login_attempts' => 0,
                'password_change_required' => false,
                'invited_by' => $actor->id,
                'is_test_account' => true,
            ])->save();
            $user->assignRole($role->value);

            Audit::record(AuditAction::TestAccountsCreated, ['type' => 'user', 'id' => $user->id], null, ['created' => 1], $actor);

            return $user;
        });
    }

    /**
     * What the Create Test Account dialog offers.
     *
     * @return array{roles: list<array{value: string, label: string, vendor: bool}>, organisations: list<array{id: string, name: string}>, password_rules: list<array{key: string, label: string, min: int}>}
     */
    public static function form(): array
    {
        return [
            'roles' => array_map(fn (Role $r) => [
                'value' => $r->value,
                'label' => $r->label(),
                'vendor' => $r->userType() === UserType::Vendor,
            ], self::roles()),
            'organisations' => Organisation::query()->where('type', OrganisationType::Vendor->value)->where('active', true)
                ->orderBy('name')->get(['id', 'name'])->map(fn (Organisation $o) => ['id' => $o->id, 'name' => $o->name])->all(),
            'password_rules' => [['key' => 'length', 'label' => 'At least '.self::PASSWORD_MIN.' characters', 'min' => self::PASSWORD_MIN]],
        ];
    }

    /**
     * One line per test role for the Test Roles panel: the role, and its
     * account when it exists.
     *
     * @return list<array{role: string, label: string, user_id: int|null, name: string|null}>
     */
    public static function panel(): array
    {
        $users = User::query()->where('email', 'like', '%@'.self::DOMAIN)->get()->keyBy(fn (User $u) => strtolower($u->email));

        return array_map(function (Role $role) use ($users) {
            $user = $users[self::emailFor($role)] ?? null;

            return [
                'role' => $role->value,
                'label' => $role->label(),
                'user_id' => $user?->id,
                'name' => $user?->name,
            ];
        }, self::roles());
    }

    /**
     * Kyle, 2026-12-14 ("Its just for Test Purposes so yes its safe to delete
     * for now until its live"): delete every test account, every case they
     * touched or the Test Vendor owns (whole cases), their audit rows, then the
     * Test Vendor organisation. AccountEraser does the work.
     *
     * @return array{users: int, cases: int, rows: int}
     *
     * @throws ValidationException (key test_accounts) when it refuses; nothing is deleted
     */
    public static function erase(User $actor): array
    {
        $users = User::query()->where('is_test_account', true)->pluck('id')->all();
        if ($users === []) {
            // Nothing to delete; the Test Vendor's cases are only ever removed with its test accounts.
            return ['users' => 0, 'cases' => 0, 'rows' => 0];
        }
        $vendorOrg = Organisation::query()->where('name', self::VENDOR_ORGANISATION)->value('id');

        $refuse = fn (string $message) => throw ValidationException::withMessages(['test_accounts' => $message.' Nothing was deleted.']);
        if ($vendorOrg !== null && DB::table('users')->where('org_id', $vendorOrg)->whereNotIn('id', $users)->exists()) {
            $refuse('The Test Vendor organisation has an account that is not a test account.');
        }
        if ($vendorOrg !== null && DB::table('user_invitations')->where('org_id', $vendorOrg)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhereNotIn('user_id', $users))->exists()) {
            $refuse('Someone was invited into the Test Vendor organisation who is not a test account.');
        }

        try {
            return AccountEraser::erase($actor, $users, $vendorOrg, AuditAction::TestAccountsDeleted);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['test_accounts' => $e->errors()['user'] ?? $e->getMessage()]);
        }
    }

    private static function vendorOrganisation(): Organisation
    {
        $organisation = Organisation::query()->where('name', self::VENDOR_ORGANISATION)->first();
        if ($organisation !== null) {
            return $organisation;
        }

        $organisation = new Organisation;
        $organisation->forceFill([
            'name' => self::VENDOR_ORGANISATION,
            'type' => OrganisationType::Vendor->value,
            'active' => true,
        ])->save();

        return $organisation;
    }
}
