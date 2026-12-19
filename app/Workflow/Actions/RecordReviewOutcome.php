<?php

namespace App\Workflow\Actions;

use App\Enums\CaseStatus;
use App\Enums\ReviewDesk;
use App\Enums\ReviewOutcome;
use App\Events\ReviewOutcomeRecorded;
use App\Models\CaseAssignment;
use App\Models\CaseTrackEvent;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Support\Audit;
use App\Workflow\FundingTicks;
use App\Workflow\TrackCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Shared implementation of RecordTechnicalReview and RecordFundingConfirmation
 * (slice 10b). In one transaction: lock the case, check it is IN_REVIEW, insert
 * one case_track_events row, recompute the track (TrackCalculator), write it to
 * the case and audit. Any failure, including the audit write, rolls back all
 * of it (fail closed).
 *
 * Who may record: the desk's permission through CasePolicy::act AND an active
 * assignment for that desk (assignment purpose). act() alone would also admit a
 * case.view_all holder without an assignment.
 *
 * A reviewer may change their outcome while the case is IN_REVIEW: each change
 * is a new row; nothing is edited or deleted.
 */
final class RecordReviewOutcome
{
    public const REASON_MIN = 10;

    public const REASON_MAX = 500;

    /** Kyle, 2026-12-02: the CAB officer's optional Vote #. */
    public const VOTE_NUMBER_MAX = 50;

    /** @throws ValidationException|AuthorizationException */
    public function handle(ReviewDesk $desk, ProcurementCase $case, User $actor, FundingTicks|string $outcome, ?string $reason, ?string $voteNumber = null): ProcurementCase
    {
        // Kyle, 2026-12-02: a Vote # is kept on funding rows only.
        $voteNumber = $desk === ReviewDesk::Funding && $voteNumber !== null && trim($voteNumber) !== '' ? trim($voteNumber) : null;
        if ($voteNumber !== null && mb_strlen($voteNumber) > self::VOTE_NUMBER_MAX) {
            throw ValidationException::withMessages(['vote_number' => 'The Vote # can be at most '.self::VOTE_NUMBER_MAX.' characters.']);
        }

        $gate = Gate::forUser($actor);
        $gate->authorize('view', $case);

        [$chosen, $reason, $ticks] = $this->validInput($desk, $outcome, $reason);

        return DB::transaction(function () use ($desk, $case, $actor, $gate, $chosen, $reason, $voteNumber, $ticks) {
            $locked = ProcurementCase::withoutGlobalScopes()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            $gate->authorize('act', [$locked, $desk->permission()->value]);

            if ($locked->status !== CaseStatus::IN_REVIEW) {
                throw ValidationException::withMessages([
                    'review' => 'The review is closed: outcomes can be recorded only while the case is In review.',
                ]);
            }

            if (! $this->isActiveReviewer($locked, $desk, $actor)) {
                throw new AuthorizationException('You are not assigned to this review.');
            }

            // This reviewer's outcome before this change (null on their first), for the audit.
            $before = TrackCalculator::reviewers($locked, $desk)->get((int) $actor->getKey())['latest'] ?? null;

            $event = (new CaseTrackEvent)->forceFill([
                'case_id' => $locked->getKey(),
                'track' => $desk,
                'outcome' => $chosen,
                'reason' => $reason,
                'vote_number' => $voteNumber,
                ...($ticks?->toArray() ?? []),
                'actor_id' => $actor->getKey(),
                'created_at' => CarbonImmutable::now('UTC'),
            ]);
            $event->save();

            $previous = $locked->{$desk->track()};
            $locked->forceFill([$desk->track() => TrackCalculator::compute($locked, $desk)])->save();

            // Outcome and track values only; the reason text stays out of the audit log.
            Audit::record(
                $desk->auditAction(),
                ['type' => 'case', 'id' => $locked->getKey()],
                $locked->getKey(),
                [
                    'outcome' => $chosen->value,
                    // Kyle, 2026-11-24: every change shows old and new, and the reason's id
                    // (the case_track_events row that holds the text), never the text.
                    'previous_outcome' => $before?->outcome?->value,
                    'previous_track' => $previous?->value,
                    'track' => $locked->{$desk->track()}->value,
                    'reason_given' => $reason !== null,
                    'reason_id' => $reason !== null ? (int) $event->getKey() : null,
                    'event_id' => (int) $event->getKey(),
                    // Kyle, 2026-12-02: funding only; a flag, never the Vote # typed.
                    ...($desk === ReviewDesk::Funding ? ['vote_number_given' => $voteNumber !== null] : []),
                    // Kyle, 2026-12-03 (Group E): every save shows the old and new ticks (flags only).
                    ...($ticks !== null ? [
                        'previous_ticks' => $before !== null ? FundingTicks::fromEvent($before)->toArray() : null,
                        'ticks' => $ticks->toArray(),
                        'funding_confirmed' => $ticks->confirmed(),
                    ] : []),
                ],
                $actor,
            );

            // NOTIF-2: after commit only (a rolled-back outcome sends nothing).
            $caseId = (string) $locked->getKey();
            DB::afterCommit(fn () => ReviewOutcomeRecorded::dispatch($caseId, $desk, $chosen, $previous));

            return $locked->refresh();
        });
    }

    /**
     * @return array{0: ReviewOutcome, 1: string|null, 2: FundingTicks|null}
     *
     * @throws ValidationException
     */
    private function validInput(ReviewDesk $desk, FundingTicks|string $outcome, ?string $reason): array
    {
        $ticks = null;
        if ($outcome instanceof FundingTicks) {
            $ticks = $outcome;
        } elseif ($desk === ReviewDesk::Funding && ($value = ReviewOutcome::tryFrom($outcome)) !== null && $value->desk() === $desk) {
            $ticks = FundingTicks::fromOutcome($value);
        }

        if ($desk === ReviewDesk::Funding && ($ticks === null || ! $ticks->any())) {
            throw ValidationException::withMessages(['outcome' => 'Tick at least one box.']);
        }

        $chosen = $ticks?->outcome() ?? (is_string($outcome) ? ReviewOutcome::tryFrom($outcome) : null);
        if ($chosen === null || $chosen->desk() !== $desk) {
            throw ValidationException::withMessages(['outcome' => 'Choose an outcome.']);
        }

        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);
        $length = $reason === null ? 0 : mb_strlen($reason);

        // Funding: a reason is required when Virement Required is ticked. Technical: when not favourable.
        $needsReason = $ticks !== null ? $ticks->virement : $chosen->isNegative();
        if ($needsReason && ($length < self::REASON_MIN || $length > self::REASON_MAX)) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of '.self::REASON_MIN.' to '.self::REASON_MAX.' characters.']);
        }
        if ($length > self::REASON_MAX) {
            throw ValidationException::withMessages(['reason' => 'The note can be at most '.self::REASON_MAX.' characters.']);
        }

        // Funding: the reason is kept only with Virement Required.
        if ($ticks !== null && ! $ticks->virement) {
            $reason = null;
        }

        return [$chosen, $reason, $ticks];
    }

    private function isActiveReviewer(ProcurementCase $case, ReviewDesk $desk, User $actor): bool
    {
        return CaseAssignment::query()
            ->where('case_id', $case->getKey())
            ->where('purpose', $desk->value)
            ->where('user_id', $actor->getKey())
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->exists();
    }
}
