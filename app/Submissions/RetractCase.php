<?php

namespace App\Submissions;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Models\CaseAssignment;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Queries\QueryService;
use App\Support\Audit;
use App\Workflow\CaseTransitionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-04: the vendor takes a submitted request back to edit it and
 * re-submit (T18). The vendor names the application by reference, drug and DIN;
 * every failure (no match, another organisation, a status that cannot be
 * retracted, a second retract) gets the same neutral message, so a reference
 * that exists is never revealed.
 *
 * Nothing is deleted: open query threads are closed, active assignments get a
 * shared cancelled_at (the units that held the file are found by that
 * timestamp when the request is re-submitted), the transition and audit rows
 * are written. Audit carries ids, counts and flags, never the reason text.
 */
final class RetractCase
{
    public const NO_MATCH = 'No application of yours matches that reference, drug and DIN, or it can no longer be retracted.';

    public function __construct(private readonly CaseTransitionService $transitions, private readonly QueryService $queries) {}

    /**
     * Within the vendor's organisation: the reference is exact (outer spaces
     * ignored, case-insensitive); the drug and DIN must both match the SAME
     * requisition row. A blank DIN matches only a requisition with none.
     * The org and reference are filtered in SQL; the drug and DIN in PHP, so no
     * collation-dependent comparison decides a match.
     */
    public function find(User $vendor, string $reference, string $drug, ?string $din): ?ProcurementCase
    {
        $reference = mb_strtolower(trim($reference));
        $drug = mb_strtolower(trim($drug));
        $din = mb_strtolower(trim((string) $din));

        if ($vendor->org_id === null || $reference === '' || $drug === '') {
            return null;
        }

        $candidates = ProcurementCase::withoutGlobalScopes()
            ->where('org_id', $vendor->org_id)
            ->whereRaw('LOWER(LTRIM(RTRIM(reference_no))) = ?', [$reference])
            ->with('requisition')
            ->get();

        foreach ($candidates as $case) {
            $row = $case->requisition;
            if ($row === null || ! ($case->status instanceof CaseStatus) || ! $case->status->isRetractable()) {
                continue;
            }

            if (mb_strtolower(trim((string) $row->item_description)) === $drug
                && mb_strtolower(trim((string) $row->din)) === $din) {
                return $case;
            }
        }

        return null;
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

            $reason = $reason === null ? '' : trim($reason);
            Audit::record(AuditAction::CaseRetracted, ['type' => 'case', 'id' => $locked->getKey()], $locked->getKey(), [
                'case_id' => $locked->getKey(),
                'reference' => $locked->reference_no,
                'from_status' => $from->value,
                'has_reason' => $reason !== '',
                'reason_length' => mb_strlen($reason),
            ], $vendor);

            return new RetractResult($locked, true);
        });
    }
}
