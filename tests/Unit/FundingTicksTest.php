<?php

use App\Enums\ReviewDesk;
use App\Enums\ReviewOutcome;
use App\Models\CaseTrackEvent;
use App\Workflow\FundingTicks;

// Kyle, 2026-12-03 (Group E): the CAB tick boxes and the gate rule. No DB.

it('confirms funding only with funds and verified ticked and no virement', function (bool $funds, bool $verified, bool $virement, bool $confirmed, ReviewOutcome $outcome) {
    $ticks = new FundingTicks($funds, $verified, $virement);

    expect($ticks->confirmed())->toBe($confirmed)
        ->and($ticks->outcome())->toBe($outcome)
        ->and($ticks->outcome()->isPositive())->toBe($confirmed);
})->with([
    'funds and verified' => [true, true, false, true, ReviewOutcome::FundsAndVerified],
    'all three' => [true, true, true, false, ReviewOutcome::NotConfirmed],
    'funds only' => [true, false, false, false, ReviewOutcome::Confirmed],
    'verified only' => [false, true, false, false, ReviewOutcome::VerifiedByAccounts],
    'funds and virement' => [true, false, true, false, ReviewOutcome::NotConfirmed],
    'virement only' => [false, false, true, false, ReviewOutcome::NotConfirmed],
]);

it('names the ticked boxes, in order', function () {
    expect((new FundingTicks(true, false, true))->label())->toBe('Availability of Funds; Virement Required')
        ->and((new FundingTicks(true, true, false))->label())->toBe('Availability of Funds; Verified by Accounts')
        ->and((new FundingTicks(false, false, false))->any())->toBeFalse();
});

it('reads an older row from its outcome, and a new row from its ticks', function () {
    $old = (new CaseTrackEvent)->setRawAttributes(['track' => 'funding', 'outcome' => 'funds_and_verified']);
    $new = (new CaseTrackEvent)->setRawAttributes([
        'track' => 'funding', 'outcome' => 'not_confirmed',
        'funds_available' => 1, 'verified_by_accounts' => 1, 'virement_required' => 1,
    ]);

    expect(FundingTicks::fromEvent($old)->toArray())->toBe(['funds_available' => true, 'verified_by_accounts' => true, 'virement_required' => false])
        ->and(FundingTicks::fromEvent($new)->toArray())->toBe(['funds_available' => true, 'verified_by_accounts' => true, 'virement_required' => true])
        ->and($new->label())->toBe('Availability of Funds; Verified by Accounts; Virement Required')
        ->and($new->track)->toBe(ReviewDesk::Funding);
});

it('leaves one box alone neither positive nor negative (the track stays Pending)', function () {
    expect(ReviewOutcome::Confirmed->isPositive())->toBeFalse()->and(ReviewOutcome::Confirmed->isNegative())->toBeFalse()
        ->and(ReviewOutcome::VerifiedByAccounts->isPositive())->toBeFalse()->and(ReviewOutcome::VerifiedByAccounts->isNegative())->toBeFalse()
        ->and(ReviewOutcome::NotConfirmed->isNegative())->toBeTrue()
        ->and(ReviewOutcome::NotFavourable->isNegative())->toBeTrue();
});
