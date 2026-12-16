<?php

namespace App\Accounts;

use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Kyle, 2026-12-14 ("as of right now delete everything because the audit log
 * will have to be cleared"): permanently delete users before go-live, with
 * every case they touched (whole cases, never part of one) and their audit
 * rows. docs/superpowers/specs/2026-12-14-act-as-page-and-user-deletion-design.md.
 *
 * The one approved exception to the no-delete and append-only rules, never in
 * production. Used by Delete Permanently (one user) and Delete Test Accounts.
 * One transaction; the append-only triggers are off inside it (a rollback
 * restores them). The touched cases are fixed in a temporary table first, so
 * the set cannot shrink as rows are deleted, and no list of case ids is ever
 * bound (SQL Server allows 2,100 parameters).
 */
final class AccountEraser
{
    /** Tables whose append-only triggers are switched off inside the transaction. */
    private const PROTECTED = ['audit_logs', 'case_transitions', 'case_track_events'];

    /** The temporary table of the cases being deleted (this connection only). */
    private const ERASE_CASES = '#erase_cases';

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

    /** Rows outside cases that point at an erased user: deleted with them. */
    private const USER_TABLES = [
        'login_codes' => ['user_id'],
        'delegations' => ['from_user_id', 'to_user_id', 'created_by', 'revoked_by'],
        'user_invitations' => ['user_id', 'accepted_user_id', 'invited_by', 'revoked_by'],
        'admin_action_reasons' => ['actor_user_id', 'target_user_id'],
    ];

    /** Other users' "who did this" columns: cleared, the other user stays. */
    private const USER_LINK_COLUMNS = ['invited_by', 'disabled_by'];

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
        // Only the Test Vendor organisation is ever deleted; TestAccounts refuses while it has other invitations.
        'user_invitations.org_id', 'admin_action_reasons.actor_user_id', 'admin_action_reasons.target_user_id',
        // Refused (refusal()): a template is used on letters.
        'letter_templates.created_by',
        'users.disabled_by', 'users.invited_by', 'users.org_id',
        // ON DELETE CASCADE: passkeys go with their user.
        'passkeys.user_id',
    ];

    /**
     * The cases these users touched, or that belong to $organisationId: a
     * query selecting cases.id (a subquery, never a bound list of ids).
     *
     * @param  list<int>  $userIds
     */
    public static function casesTouchedBy(array $userIds, ?string $organisationId = null): Builder
    {
        $users = $userIds ?: [0];

        return DB::table('cases')->select('cases.id')->where(function (Builder $q) use ($users, $organisationId) {
            foreach (self::CASE_USER_COLUMNS as $column) {
                $q->orWhereIn("cases.{$column}", $users);
            }
            foreach (self::CASE_TABLES as $table => $columns) {
                if ($columns !== []) {
                    $q->orWhereIn('cases.id', self::anyOf(DB::table($table)->select('case_id'), $columns, $users));
                }
            }
            $q->orWhereIn('cases.id', self::anyOf(
                DB::table('query_messages')->join('queries', 'queries.id', '=', 'query_messages.query_id')->select('queries.case_id'),
                array_map(fn ($c) => "query_messages.{$c}", self::QUERY_MESSAGE_USER_COLUMNS),
                $users,
            ));
            if ($organisationId !== null) {
                $q->orWhere('cases.org_id', $organisationId);
            }
        });
    }

    /**
     * What Delete Permanently would remove, for the confirm dialog.
     *
     * @param  list<int>  $userIds
     * @return array{cases: int, audit: int}
     */
    public static function preview(array $userIds): array
    {
        $cases = self::casesTouchedBy($userIds);

        return [
            'cases' => DB::table('cases')->whereIn('id', $cases)->count(),
            'audit' => self::auditRows($userIds, self::casesTouchedBy($userIds))->count(),
        ];
    }

    /**
     * Why erase() would refuse these users, or null when it would not.
     *
     * @param  list<int>  $userIds
     */
    public static function refusal(User $actor, array $userIds): ?string
    {
        if (app()->isProduction()) {
            return 'Users cannot be deleted on the live system. Disable the account instead.';
        }
        if (in_array($actor->id, $userIds, true)) {
            return 'You cannot delete your own account.';
        }

        $admins = User::permission(Permission::UsersGrantAdmin->value);
        if ((clone $admins)->whereIn('users.id', $userIds ?: [0])->exists()
            && ! (clone $admins)->where('status', User::STATUS_ACTIVE)->whereNotIn('users.id', $userIds ?: [0])->exists()) {
            return 'This is the last active ICT Super Admin. Give the role to someone else first.';
        }

        if (DB::table('letter_templates')->whereIn('created_by', $userIds ?: [0])->exists()) {
            return 'This user made letter templates, which are used on letters. Reassign or remove them first.';
        }

        return null;
    }

    /**
     * Delete the users, every case they touched (and every case of
     * $organisationId), everything on those cases, their audit rows and every
     * row that points at them; then the organisation when given. Records one
     * audit row ($action, counts only) as $actor.
     *
     * @param  list<int>  $userIds
     * @return array{users: int, cases: int, rows: int}
     *
     * @throws ValidationException (key user) when it refuses; nothing is deleted
     */
    public static function erase(User $actor, array $userIds, ?string $organisationId = null, AuditAction $action = AuditAction::UserErased): array
    {
        [$counts, $cases, $storageKeys] = DB::transaction(function () use ($actor, $userIds, $organisationId, $action) {
            if (($reason = self::refusal($actor, $userIds)) !== null) {
                throw ValidationException::withMessages(['user' => $reason.' Nothing was deleted.']);
            }

            // unprepared (PDO::exec): a #table made by a prepared statement is dropped when that statement ends.
            DB::unprepared('CREATE TABLE '.self::ERASE_CASES.' (id char(26) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY)');

            try {
                DB::table(self::ERASE_CASES)->insertUsing(['id'], self::casesTouchedBy($userIds, $organisationId));
                $erase = fn () => DB::table(self::ERASE_CASES)->select('id');

                $cases = DB::table(self::ERASE_CASES)->pluck('id')->all();
                $storageKeys = DB::table('documents')->whereIn('case_id', $erase())->pluck('storage_key')->all();
                $users = $userIds ?: [0];
                $rows = 0;

                self::withoutAppendOnlyTriggers(function () use ($erase, $users, &$rows) {
                    // Links inside the erased cases that would block the deletes below.
                    DB::table('case_sends')->whereIn('case_id', $erase())->update(['document_id' => null]);
                    DB::table('documents')->whereIn('case_id', $erase())->update(['supersedes_id' => null]);
                    DB::table('case_assignments')->whereIn('case_id', $erase())->update(['reassigned_from_id' => null]);
                    DB::table('case_purchase_orders')->whereIn('case_id', $erase())->update(['award_id' => null]);

                    // Kyle, 2026-12-16: a request left behind loses its link to an erased previous purchase.
                    DB::table('case_requisitions')->whereIn('previous_case_id', $erase())->update(['previous_case_id' => null]);

                    // Audit rows first: they read the case set, not the case rows.
                    $rows += self::auditRows($users, $erase())->delete();

                    foreach (array_keys(self::CASE_TABLES) as $table) {
                        if ($table === 'queries') {
                            $rows += DB::table('query_messages')
                                ->whereIn('query_id', DB::table('queries')->select('id')->whereIn('case_id', $erase()))
                                ->delete();
                        }
                        $rows += DB::table($table)->whereIn('case_id', $erase())->delete();
                    }
                    $rows += DB::table('cases')->whereIn('id', $erase())->delete();

                    foreach (self::USER_LINK_COLUMNS as $column) {
                        DB::table('users')->whereIn($column, $users)->whereNotIn('id', $users)->update([$column => null]);
                    }
                    foreach (self::USER_TABLES as $table => $columns) {
                        $rows += self::anyOf(DB::table($table), $columns, $users)->delete();
                    }
                    $rows += DB::table('notifications')->where('notifiable_type', User::class)->whereIn('notifiable_id', $users)->delete();
                    foreach (['model_has_roles', 'model_has_permissions'] as $table) {
                        $rows += DB::table($table)->where('model_type', User::class)->whereIn('model_id', $users)->delete();
                    }
                    if (Schema::hasTable('sessions')) {
                        $rows += DB::table('sessions')->whereIn('user_id', $users)->delete();
                    }
                });

                $deletedUsers = DB::table('users')->whereIn('id', $users)->delete();
                if ($organisationId !== null) {
                    DB::table('organisations')->where('id', $organisationId)->delete();
                }
            } finally {
                // A rollback removes the table too; if the transaction is doomed this fails, so log it and keep the real error.
                try {
                    DB::unprepared('IF OBJECT_ID(\'tempdb..'.self::ERASE_CASES.'\') IS NOT NULL DROP TABLE '.self::ERASE_CASES);
                } catch (Throwable $e) {
                    Log::warning('AccountEraser could not drop its temporary table; the rollback removes it.', ['error' => $e->getMessage()]);
                }
            }

            $counts = ['users' => $deletedUsers, 'cases' => count($cases), 'rows' => $rows];
            Audit::record($action, null, null, $counts, $actor);

            return [$counts, $cases, $storageKeys];
        });

        self::deleteFiles($cases, $storageKeys);

        return $counts;
    }

    /** Audit rows by these users, on these cases, or about these users. */
    private static function auditRows(array $userIds, Builder $cases): Builder
    {
        $users = $userIds ?: [0];

        return DB::table('audit_logs')->where(fn (Builder $q) => $q->whereIn('actor_user_id', $users)
            ->orWhereIn('case_id', $cases)
            ->orWhere(fn (Builder $s) => $s->where('subject_type', 'user')->whereIn('subject_id', array_map('strval', $users))));
    }

    /** $query where any of $columns is one of $users. */
    private static function anyOf(Builder $query, array $columns, array $users): Builder
    {
        return $query->where(function (Builder $q) use ($columns, $users) {
            foreach ($columns as $column) {
                $q->orWhereIn($column, $users);
            }
        });
    }

    private static function withoutAppendOnlyTriggers(callable $work): void
    {
        foreach (self::PROTECTED as $table) {
            DB::statement("ALTER TABLE {$table} DISABLE TRIGGER ALL");
        }

        try {
            $work();
        } finally {
            // A rollback restores the triggers too (DDL is transactional on SQL Server). If the
            // transaction is already doomed, re-enabling fails: log that, keep the real error.
            try {
                foreach (self::PROTECTED as $table) {
                    DB::statement("ALTER TABLE {$table} ENABLE TRIGGER ALL");
                }
            } catch (Throwable $e) {
                Log::warning('AccountEraser could not re-enable the append-only triggers; the rollback restores them.', ['error' => $e->getMessage()]);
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
                Log::warning('AccountEraser could not delete a file.', ['storage_key' => $key, 'error' => $e->getMessage()]);
            }
        }
        foreach ($cases as $caseId) {
            foreach (["cases/{$caseId}", "quarantine/cases/{$caseId}"] as $directory) {
                try {
                    $disk->deleteDirectory($directory);
                } catch (Throwable $e) {
                    Log::warning('AccountEraser could not delete a folder.', ['directory' => $directory, 'error' => $e->getMessage()]);
                }
            }
        }
    }
}
