<?php

namespace App\Enums;

/**
 * What one reviewer recorded on their track (slice 10b). Stored in
 * case_track_events.outcome; the case's track value is derived from these.
 *
 * Kyle, 2026-11-24: the CAB funding statuses are exactly three. The stored
 * values of the first and last are kept from slice 10b (case_track_events is
 * insert-only, so old rows are never rewritten; they read with the new labels):
 *   confirmed            Availability of Funds   funding confirmed
 *   verified_by_accounts Verified by Accounts    funding confirmed
 *   not_confirmed        Virement Required       not confirmed; reason required (internal)
 *
 * Kyle, 2026-12-02: Availability of Funds and Verified by Accounts are tick boxes;
 * the officer may tick both. Both ticked is stored as one more value (the outcome
 * column is one string of at most 20 characters):
 *   funds_and_verified   Availability of Funds; Verified by Accounts   funding confirmed
 */
enum ReviewOutcome: string
{
    case Favourable = 'favourable';
    case NotFavourable = 'not_favourable';
    case Confirmed = 'confirmed';
    case VerifiedByAccounts = 'verified_by_accounts';
    case FundsAndVerified = 'funds_and_verified';
    case NotConfirmed = 'not_confirmed';

    public function desk(): ReviewDesk
    {
        return match ($this) {
            self::Favourable, self::NotFavourable => ReviewDesk::Technical,
            self::Confirmed, self::VerifiedByAccounts, self::FundsAndVerified, self::NotConfirmed => ReviewDesk::Funding,
        };
    }

    /**
     * Positive outcomes complete the track. Kyle, 2026-12-03 (Group E): funding
     * completes only with Availability of Funds AND Verified by Accounts and no
     * Virement Required (FundingTicks::confirmed), so one box alone no longer does.
     */
    public function isPositive(): bool
    {
        return in_array($this, [self::Favourable, self::FundsAndVerified], true);
    }

    /** Negative outcomes need a reason and set the desk's negative track. One funding box alone is neither (Pending). */
    public function isNegative(): bool
    {
        return in_array($this, [self::NotFavourable, self::NotConfirmed], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Favourable => 'Favourable',
            self::NotFavourable => 'Not favourable',
            self::Confirmed => 'Availability of Funds',
            self::VerifiedByAccounts => 'Verified by Accounts',
            self::FundsAndVerified => 'Availability of Funds; Verified by Accounts',
            self::NotConfirmed => 'Virement Required',
        };
    }
}
