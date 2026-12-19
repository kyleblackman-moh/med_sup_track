<?php

use App\Enums\DeliveryState;
use App\Http\Resources\Requests\RequestSummary;

// Kyle, 2026-12-08 ("Calm" spec, step 2): the badge tones the server sends with the
// summary's order and stock rows. Pure functions: no DB.

it('gives each delivery status its badge tone', function (?DeliveryState $state, ?string $tone) {
    expect(RequestSummary::deliveryTone($state))->toBe($tone);
})->with([
    'delivered' => [DeliveryState::FULLY_DELIVERED, 'success'],
    'partial' => [DeliveryState::PARTIALLY_DELIVERED, 'warning'],
    'not delivered' => [DeliveryState::NOT_DELIVERED, 'neutral'],
    'other stays plain' => [DeliveryState::OTHER, null],
    'old free text stays plain' => [null, null],
]);

it('marks expired stock and stock expiring within 90 days red (Kyle, 2026-12-10)', function (?int $days, ?string $tone) {
    expect(RequestSummary::expiryTone($days))->toBe($tone);
})->with([
    'expired' => [-3, 'danger'],
    'expires today' => [0, 'danger'],
    'tomorrow' => [1, 'danger'],
    '90 days' => [90, 'danger'],
    '91 days' => [91, null],
    'no date' => [null, null],
]);
