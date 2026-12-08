<?php

namespace App\Submissions;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Models\CaseAssignment;
use App\Models\CaseTransition;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Queries\QueryService;
use App\Support\Audit;
use App\Workflow\CaseTransitionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-04: the vendor takes a submitted request back to edit it and
 * re-submit (T18). The vendor chooses the application from a list of their own;
 * every failure (unknown id, another organisation, a status that cannot be
 * retracted, a second retract) gets the same neutral message.
 *
 * Nothing is deleted: open query threads are closed, active assignments get a
 * shared cancelled_at (the units that held the file are found by that
 * timestamp when the request is re-submitted), the transition and audit rows
 * are written. Audit carries ids, counts and flags, never the reason text.
 */
final class RetractCase
{
    public const NO_MATCH = 'That application can no longer be retracted.';

    public function __construct(
        private readonly CaseTransitionService $transitions,
        private readonly QueryService $queries,
        private readonly RetractionSnapshot $snapshots,
    ) {}

    /**
     * The vendor's own application by id (the ULID route key), filtered by the
     * vendor's organisation in SQL. Null for an unknown id, another
     * organisation's case or a status that cannot be retracted.
     */
    public function findForVendor(User $vendor, string $caseId): ?ProcurementCase
    {
        if ($vendor->org_id === null || $caseId === '') {
            return null;
        }

        $case = ProcurementCase::withoutGlobalScopes()
            ->where('org_id', $vendor->org_id)
            ->whereKey($caseId)
            ->first();

        return $case !== null && $case->status instanceof CaseStatus && $case->status->isRetractable() ? $case : null;
    }

    public function handle(ProcurementCase $case, User $vendor, ?string $reason): RetractResult
    {
        return DB::transaction(function () use ($case, $vendor, $reason) {
            $locked = ProcurementCase::withoutGlobalScopes()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->org_id !== $vendor->org_id || ! ($locked->status instanceof CaseStatus) || ! $locked->status->isRetractable()) {
                return new RetractResult(null, false);
            }

            $from = $locked->status;
            $now = CarbonImmutable::now('UTC');

            // One shared timestamp: the units that held the file are found by it on re-submit.
            $assignments = CaseAssignment::query()
                ->where('case_id', $locked->getKey())
                ->whereNull('completed_at')
                ->whereNull('cancelled_at')
                ->lockForUpdate()
                ->get();

            foreach ($assignments as $assignment) {
                $assignment->forceFill(['cancelled_at' => $now])->save();

                Audit::record(AuditAction::CaseAssignmentCancelled, ['type' => 'case_assignment', 'id' => $assignment->getKey()], $locked->getKey(), [
                    'role' => $assignment->role,
                    'purpose' => $assignment->purpose,
                    'user_id' => $assignment->user_id,
                    'case_status' => CaseStatus::RETRACTED->value,
                ], $vendor);
            }

            $this->queries->closeForRetraction($locked, $vendor);

            $this->transitions->transition($locked, CaseStatus::RETRACTED, $vendor, $reason);

            $locked->refresh();
            $locked->forceFill(['retraction_count' => (int) $locked->retraction_count + 1])->save();

            // Kyle, 2026-12-08: keep the application exactly as submitted (form and letter), tied to this retraction.
            $transitionId = CaseTransition::query()->where('case_id', $locked->getKey())
                ->where('to_status', CaseStatus::RETRACTED->value)->orderByDesc('id')->value('id');
            $snapshot = $this->snapshots->capture($locked, $vendor, $from, (int) $locked->retraction_count, $transitionId === null ? null : (int) $transitionId);

            $reason = $reason === null ? '' : trim($reason);
            Audit::record(AuditAction::CaseRetracted, ['type' => 'case', 'id' => $locked->getKey()], $locked->getKey(), [
                'case_id' => $locked->getKey(),
                'reference' => $locked->reference_no,
                'from_status' => $from->value,
                'has_reason' => $reason !== '',
                'reason_length' => mb_strlen($reason),
                // Kyle, 2026-12-08: the kept copy of the application as submitted.
                'snapshot_id' => $snapshot->getKey(),
                'retraction_number' => (int) $locked->retraction_count,
            ], $vendor);

            return new RetractResult($locked, true);
        });
    }
}
