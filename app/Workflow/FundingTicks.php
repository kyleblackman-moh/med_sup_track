<?php

namespace App\Workflow;

use App\Enums\ReviewOutcome;
use App\Models\CaseTrackEvent;

/**
 * Kyle, 2026-12-03 (Group E): the CAB officer's three tick boxes, in any
 * combination: Availability of Funds, Verified by Accounts, Virement Required.
 *
 * ASSUMPTION (stated to Kyle): funding is confirmed only when Availability of
 * Funds AND Verified by Accounts are ticked AND Virement Required is not. Any
 * other combination leaves the funding track open (Virement Required shows as
 * Not Confirmed; one box alone stays Pending) and the CMO is told (bell).
 *
 * The ticks are stored on the case_track_events row (funds_available,
 * verified_by_accounts, virement_required); the outcome column keeps one
 * summary value for the older readers: not_confirmed when Virement Required is
 * ticked, else funds_and_verified, confirmed (funds only) or verified_by_accounts.
 */
final readonly class FundingTicks
{
    public const FUNDS = 'Availability of Funds';

    public const VERIFIED = 'Verified by Accounts';

    public const VIREMENT = 'Virement Required';

    public function __construct(
        public bool $funds,
        public bool $verified,
        public bool $virement,
    ) {}

    /** The ticks an outcome value from before 2026-12-03 stood for (old rows, and callers that pass a value). */
    public static function fromOutcome(ReviewOutcome $outcome): self
    {
        return match ($outcome) {
            ReviewOutcome::Confirmed => new self(true, false, false),
            ReviewOutcome::VerifiedByAccounts => new self(false, true, false),
            ReviewOutcome::FundsAndVerified => new self(true, true, false),
            default => new self(false, false, true),
        };
    }

    /** The ticks on a recorded funding row: its own columns, else what its outcome stood for. */
    public static function fromEvent(CaseTrackEvent $event): self
    {
        if ($event->funds_available === null && $event->verified_by_accounts === null && $event->virement_required === null) {
            return self::fromOutcome($event->outcome);
        }

        return new self((bool) $event->funds_available, (bool) $event->verified_by_accounts, (bool) $event->virement_required);
    }

    public function any(): bool
    {
        return $this->funds || $this->verified || $this->virement;
    }

    /** The gate rule above. */
    public function confirmed(): bool
    {
        return $this->funds && $this->verified && ! $this->virement;
    }

    public function outcome(): ReviewOutcome
    {
        return match (true) {
            $this->virement => ReviewOutcome::NotConfirmed,
            $this->funds && $this->verified => ReviewOutcome::FundsAndVerified,
            $this->funds => ReviewOutcome::Confirmed,
            default => ReviewOutcome::VerifiedByAccounts,
        };
    }

    /** "Availability of Funds; Virement Required" */
    public function label(): string
    {
        return implode('; ', array_keys(array_filter([self::FUNDS => $this->funds, self::VERIFIED => $this->verified, self::VIREMENT => $this->virement])));
    }

    /** @return array{funds_available: bool, verified_by_accounts: bool, virement_required: bool} */
    public function toArray(): array
    {
        return ['funds_available' => $this->funds, 'verified_by_accounts' => $this->verified, 'virement_required' => $this->virement];
    }
}
