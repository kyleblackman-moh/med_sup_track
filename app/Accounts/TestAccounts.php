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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Kyle, 2026-12-14: test accounts for trying each role before real staff are
 * added (docs/superpowers/specs/2026-12-14-test-accounts-design.md). One
 * account per role except the ICT Super Admin, plus a vendor user in the
 * "Test Vendor" organisation. The Super Admin uses them through Act As
 * (UserSwitch). Never in production: every entry point checks allowed().
 *
 * A test account is known by its email domain alone (.test cannot receive
 * mail, so no real person is ever emailed). erase() is the one approved
 * exception to the no-delete and append-only rules: it removes the test
 * accounts and everything they made, and nothing else.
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
        return str_ends_with(strtolower($user->email), '@'.self::DOMAIN);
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
                ])->save();
                $user->assignRole($role->value);
                $created++;
            }

            Audit::record(AuditAction::TestAccountsCreated, null, null, ['created' => $created], $actor);

            return $created;
        });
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

    /** Tables whose append-only triggers erase() switches off inside its own transaction. */
    private const PROTECTED = ['audit_logs', 'case_transitions', 'case_track_events'];

    /**
     * Rows that belong to a case, by table, with the user columns on them, in
     * delete order (children first). query_messages hang off queries.
     */
    private const CASE_TABLES = [
        'case_retraction_snapshots' => ['created_by'],
        'case_sends' => ['created_by', 'cancelled_by'],
        'notifications' => [],
        'letters' => ['acting_for_id', 'hardcopy_dispatched_by', 'issued_by', 'revoked_by'],
        'documents' => ['uploaded_by', 'withdrawn_by'],
        'queries' => ['acting_for_id', 'cancelled_by', 'raised_by_user_id', 'resolved_by'],
        'case_assignments' => ['user_id', 'assigned_by'],
        'case_track_events' => ['actor_id'],
        'case_transitions' => ['actor_id', 'acting_for_id'],
        'case_purchase_orders' => [],
        'case_quotations' => ['technical_status_set_by'],
        'case_tender_awards' => [],
        'case_stock_expiries' => [],
        'case_variation_rows' => [],
        'case_variations' => [],
        'case_requisitions' => [],
    ];

    private const QUERY_MESSAGE_USER_COLUMNS = ['acting_for_id', 'author_id', 'forwarded_by_cmo_id', 'forwarded_to_user_id'];

    private const CASE_USER_COLUMNS = [
        'created_by', 'funding_completed_by', 'hardcopy_received_by', 'submitted_by', 'technical_completed_by',
        'hardcopy_answered_no_by', 'letter_recorded_by', 'priority_set_by',
    ];

    /** Rows outside cases that may point at a test account: deleted with it. */
    private const USER_TABLES = [
        'login_codes' => ['user_id'],
        'delegations' => ['from_user_id', 'to_user_id', 'created_by', 'revoked_by'],
        'user_invitations' => ['user_id', 'accepted_user_id', 'invited_by', 'revoked_by'],
        'admin_action_reasons' => ['actor_user_id', 'target_user_id'],
    ];

    /** Rows that point at a test account but are not test data: erase() refuses. */
    private const REFUSE_TABLES = [
        'letter_templates' => ['created_by'],
    ];

    /**
     * Every foreign key column to users, cases or organisations that erase()
     * handles. The coverage test fails when a migration adds one that is not here.
     */
    public const COVERED = [
        'case_retraction_snapshots.created_by', 'case_retraction_snapshots.case_id',
        'case_sends.created_by', 'case_sends.cancelled_by', 'case_sends.case_id',
        'notifications.case_id',
        'letters.acting_for_id', 'letters.hardcopy_dispatched_by', 'letters.issued_by', 'letters.revoked_by', 'letters.case_id',
        'documents.uploaded_by', 'documents.withdrawn_by', 'documents.case_id',
        'queries.acting_for_id', 'queries.cancelled_by', 'queries.raised_by_user_id', 'queries.resolved_by', 'queries.case_id',
        'query_messages.acting_for_id', 'query_messages.author_id', 'query_messages.forwarded_by_cmo_id', 'query_messages.forwarded_to_user_id',
        'case_assignments.user_id', 'case_assignments.assigned_by', 'case_assignments.case_id',
        'case_track_events.actor_id', 'case_track_events.case_id',
        'case_transitions.actor_id', 'case_transitions.acting_for_id', 'case_transitions.case_id',
        'case_purchase_orders.case_id', 'case_quotations.technical_status_set_by', 'case_quotations.case_id',
        'case_tender_awards.case_id', 'case_stock_expiries.case_id', 'case_variation_rows.case_id',
        'case_variations.case_id', 'case_requisitions.case_id',
        'cases.created_by', 'cases.funding_completed_by', 'cases.hardcopy_received_by', 'cases.submitted_by',
        'cases.technical_completed_by', 'cases.hardcopy_answered_no_by', 'cases.letter_recorded_by', 'cases.priority_set_by', 'cases.org_id',
        'login_codes.user_id', 'delegations.from_user_id', 'delegations.to_user_id', 'delegations.created_by', 'delegations.revoked_by',
        'user_invitations.user_id', 'user_invitations.accepted_user_id', 'user_invitations.invited_by', 'user_invitations.revoked_by',
        'user_invitations.org_id', 'admin_action_reasons.actor_user_id', 'admin_action_reasons.target_user_id',
        'letter_templates.created_by', 'users.disabled_by', 'users.invited_by', 'users.org_id',
        // ON DELETE CASCADE: a test account's passkeys go with it.
        'passkeys.user_id',
    ];

    /**
     * Kyle, 2026-12-14 ("Its just for Test Purposes so yes its safe to delete
     * for now until its live"): delete the test accounts, the Test Vendor's
     * cases with everything on them, every row that points at a test account
     * (audit rows included), then the accounts and the Test Vendor. One
     * transaction; the append-only triggers are switched off inside it and back
     * on before it commits (a rollback restores them too). Refuses, deleting
     * nothing, when a test account touched anything that is not test data.
     *
     * @return array{users: int, cases: int, rows: int}
     *
     * @throws ValidationException (key test_accounts) when it refuses
     */
    public static function erase(User $actor): array
    {
        $result = DB::transaction(function () use ($actor) {
            $users = User::query()->where('email', 'like', '%@'.self::DOMAIN)->pluck('id')->all();
            if ($users === []) {
                // Nothing to delete; the Test Vendor's cases are only ever removed with its test accounts.
                return [['users' => 0, 'cases' => 0, 'rows' => 0], [], []];
            }
            $vendorOrg = Organisation::query()->where('name', self::VENDOR_ORGANISATION)->value('id');
            $cases = $vendorOrg === null ? [] : DB::table('cases')->where('org_id', $vendorOrg)->pluck('id')->all();
            $queries = DB::table('queries')->whereIn('case_id', $cases ?: [''])->pluck('id')->all();

            self::refuseRealData($users, $cases, $vendorOrg);

            $storageKeys = DB::table('documents')->whereIn('case_id', $cases ?: [''])->pluck('storage_key')->all();
            $rows = 0;

            self::withoutAppendOnlyTriggers(function () use ($users, $cases, $queries, &$rows) {
                $inCases = $cases ?: [''];
                $ofUsers = $users ?: [0];

                // Links inside the test cases that would block the deletes below.
                DB::table('case_sends')->whereIn('case_id', $inCases)->update(['document_id' => null]);
                DB::table('documents')->whereIn('case_id', $inCases)->update(['supersedes_id' => null]);
                DB::table('case_assignments')->whereIn('case_id', $inCases)->update(['reassigned_from_id' => null]);
                DB::table('case_purchase_orders')->whereIn('case_id', $inCases)->update(['award_id' => null]);

                foreach (array_keys(self::CASE_TABLES) as $table) {
                    if ($table === 'queries') {
                        $rows += DB::table('query_messages')->whereIn('query_id', $queries ?: [''])->delete();
                    }
                    $rows += DB::table($table)->whereIn('case_id', $inCases)->delete();
                }
                $rows += DB::table('cases')->whereIn('id', $inCases)->delete();

                $rows += DB::table('audit_logs')
                    ->where(fn ($q) => $q->whereIn('actor_user_id', $ofUsers)
                        ->orWhereIn('case_id', $inCases)
                        ->orWhere(fn ($s) => $s->where('subject_type', 'user')->whereIn('subject_id', array_map('strval', $ofUsers))))
                    ->delete();

                foreach (self::USER_TABLES as $table => $columns) {
                    $rows += DB::table($table)->where(function ($q) use ($columns, $ofUsers) {
                        foreach ($columns as $column) {
                            $q->orWhereIn($column, $ofUsers);
                        }
                    })->delete();
                }
                $rows += DB::table('notifications')->where('notifiable_type', User::class)->whereIn('notifiable_id', $ofUsers)->delete();
                foreach (['model_has_roles', 'model_has_permissions'] as $table) {
                    $rows += DB::table($table)->where('model_type', User::class)->whereIn('model_id', $ofUsers)->delete();
                }
                if (Schema::hasTable('sessions')) {
                    $rows += DB::table('sessions')->whereIn('user_id', $ofUsers)->delete();
                }
            });

            $deletedUsers = DB::table('users')->whereIn('id', $users ?: [0])->delete();
            if ($vendorOrg !== null) {
                DB::table('organisations')->where('id', $vendorOrg)->delete();
            }

            $counts = ['users' => $deletedUsers, 'cases' => count($cases), 'rows' => $rows];
            Audit::record(AuditAction::TestAccountsDeleted, null, null, $counts, $actor);

            return [$counts, $cases, $storageKeys];
        });

        [$counts, $cases, $storageKeys] = $result;
        self::deleteFiles($cases, $storageKeys);

        return $counts;
    }

    /** @param list<int> $users @param list<string> $cases */
    private static function refuseRealData(array $users, array $cases, ?string $vendorOrg): void
    {
        if ($users === []) {
            return;
        }

        $refuse = fn (string $message) => throw ValidationException::withMessages(['test_accounts' => $message.' Nothing was deleted.']);
        $anyUser = function ($query, array $columns) use ($users) {
            return $query->where(function ($q) use ($columns, $users) {
                foreach ($columns as $column) {
                    $q->orWhereIn($column, $users);
                }
            });
        };

        $realCase = function (string $table, array $columns) use ($anyUser, $cases) {
            return $columns === [] ? null : $anyUser(DB::table($table), $columns)->whereNotIn('case_id', $cases ?: [''])->value('case_id');
        };

        foreach (self::CASE_TABLES as $table => $columns) {
            if (($caseId = $realCase($table, $columns)) !== null) {
                $refuse('A test account worked on case '.self::caseLabel($caseId).', which is not a test case.');
            }
        }

        $caseId = $anyUser(DB::table('query_messages')->join('queries', 'queries.id', '=', 'query_messages.query_id'), array_map(fn ($c) => "query_messages.{$c}", self::QUERY_MESSAGE_USER_COLUMNS))
            ->whereNotIn('queries.case_id', $cases ?: [''])->value('queries.case_id');
        if ($caseId !== null) {
            $refuse('A test account wrote a message on case '.self::caseLabel($caseId).', which is not a test case.');
        }

        if (($caseId = $anyUser(DB::table('cases'), self::CASE_USER_COLUMNS)->whereNotIn('id', $cases ?: [''])->value('id')) !== null) {
            $refuse('A test account worked on case '.self::caseLabel($caseId).', which is not a test case.');
        }

        foreach (self::REFUSE_TABLES as $table => $columns) {
            if ($anyUser(DB::table($table), $columns)->exists()) {
                $refuse("A test account created a record in {$table}.");
            }
        }

        if ($anyUser(DB::table('users'), ['disabled_by', 'invited_by'])->whereNotIn('id', $users)->exists()) {
            $refuse('A test account invited or disabled a real account.');
        }

        if ($vendorOrg !== null && DB::table('users')->where('org_id', $vendorOrg)->whereNotIn('id', $users)->exists()) {
            $refuse('The Test Vendor organisation has an account that is not a test account.');
        }

        if ($vendorOrg !== null && DB::table('user_invitations')->where('org_id', $vendorOrg)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhereNotIn('user_id', $users))->exists()) {
            $refuse('Someone was invited into the Test Vendor organisation who is not a test account.');
        }
    }

    private static function caseLabel(string $caseId): string
    {
        return (string) (DB::table('cases')->where('id', $caseId)->value('reference_no') ?? $caseId);
    }

    private static function withoutAppendOnlyTriggers(callable $work): void
    {
        $sqlsrv = DB::getDriverName() === 'sqlsrv';

        if ($sqlsrv) {
            foreach (self::PROTECTED as $table) {
                DB::statement("ALTER TABLE {$table} DISABLE TRIGGER ALL");
            }
        }

        try {
            $work();
        } finally {
            if ($sqlsrv) {
                // A rollback restores the triggers too (DDL is transactional on SQL Server). If the
                // transaction is already doomed, re-enabling fails: log that, keep the real error.
                try {
                    foreach (self::PROTECTED as $table) {
                        DB::statement("ALTER TABLE {$table} ENABLE TRIGGER ALL");
                    }
                } catch (Throwable $e) {
                    Log::warning('TestAccounts could not re-enable the append-only triggers; the rollback restores them.', ['error' => $e->getMessage()]);
                }
            }
        }
    }

    /** After the commit, as CaseEraser does: a file that will not go is logged, not fatal. */
    private static function deleteFiles(array $cases, array $storageKeys): void
    {
        $disk = Storage::disk('documents');

        foreach ($storageKeys as $key) {
            try {
                $disk->delete($key);
            } catch (Throwable $e) {
                Log::warning('TestAccounts could not delete a file.', ['storage_key' => $key, 'error' => $e->getMessage()]);
            }
        }
        foreach ($cases as $caseId) {
            foreach (["cases/{$caseId}", "quarantine/cases/{$caseId}"] as $directory) {
                try {
                    $disk->deleteDirectory($directory);
                } catch (Throwable $e) {
                    Log::warning('TestAccounts could not delete a folder.', ['directory' => $directory, 'error' => $e->getMessage()]);
                }
            }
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
