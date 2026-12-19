<?php

namespace App\Workflow\Actions;

use App\Enums\AuditAction;
use App\Enums\CasePriority;
use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Kyle, 2026-12-08: the CMO sets an application's priority: Critical, Vital
 * or Essential. Not a status transition. Needs case.set_priority (the CMO
 * only) through CasePolicy::act, while the case is with the Ministry (not a
 * draft, not retracted, not ended). The audit row carries the old and new
 * values only. Vendors never see the priority.
 */
final class SetCasePriority
{
    /** From submission until the letter is issued (not while Retracted). */
    public const STATUSES = RecordHardcopy::STATUSES;

    /** @throws ValidationException */
    public function set(ProcurementCase $case, User $actor, CasePriority $priority): ProcurementCase
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $case);

        return DB::transaction(function () use ($case, $actor, $gate, $priority) {
            $locked = ProcurementCase::withoutGlobalScopes()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            $gate->authorize('act', [$locked, Permission::CaseSetPriority->value]);
            if (! in_array($locked->status, self::STATUSES, true)) {
                throw ValidationException::withMessages([
                    'priority' => 'The priority can be set once the application is submitted, and until its letter is issued.',
                ]);
            }

            $from = $locked->priority;
            if ($from === $priority) {
                return $locked;
            }

            $locked->forceFill([
                'priority' => $priority,
                'priority_set_by' => $actor->getKey(),
                'priority_set_at' => CarbonImmutable::now('UTC'),
            ])->save();

            Audit::record(
                AuditAction::CasePrioritySet,
                ['type' => 'case', 'id' => $locked->getKey()],
                $locked->getKey(),
                ['from' => $from?->value, 'to' => $priority->value],
                $actor,
            );

            return $locked;
        });
    }

    /** Whether $user may set the priority of $case now (the page's flag; the action re-checks). */
    public static function allowed(User $user, ProcurementCase $case): bool
    {
        return $case->status instanceof CaseStatus
            && in_array($case->status, self::STATUSES, true)
            && Gate::forUser($user)->allows('act', [$case, Permission::CaseSetPriority->value]);
    }
}
