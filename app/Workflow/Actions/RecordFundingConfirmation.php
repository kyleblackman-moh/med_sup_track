<?php

namespace App\Workflow\Actions;

use App\Enums\ReviewDesk;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Workflow\FundingTicks;

/**
 * A CAB officer records the funding status (slice 10b). Kyle, 2026-12-03: three
 * tick boxes in any combination (FundingTicks). An outcome value is still
 * accepted (dev sample, older callers) and read as the ticks it stood for.
 * See RecordReviewOutcome.
 */
final class RecordFundingConfirmation
{
    public function __construct(private readonly RecordReviewOutcome $record) {}

    public function handle(ProcurementCase $case, User $actor, FundingTicks|string $outcome, ?string $reason = null, ?string $voteNumber = null): ProcurementCase
    {
        return $this->record->handle(ReviewDesk::Funding, $case, $actor, $outcome, $reason, $voteNumber);
    }
}
