<?php

use App\Enums\ReviewDesk;
use App\Enums\ReviewOutcome;

// Kyle, 2026-12-02 (second list): the letter, the quotation Qty and the CAB status. No DB.

$root = fn (string $path) => file_get_contents(__DIR__.'/../../'.$path);

// Kyle, 2026-12-03 (Group E): three boxes in any combination; only both positive
// boxes without Virement Required confirm funding (one box alone is neither).
it('stores the CAB boxes as one of four outcome values, and confirms funding only with both positive boxes', function () {
    expect(array_map(fn (ReviewOutcome $o) => $o->value, ReviewDesk::Funding->recordable()))
        ->toBe(['confirmed', 'verified_by_accounts', 'not_confirmed', 'funds_and_verified'])
        ->and(array_map(fn (ReviewOutcome $o) => $o->value, ReviewDesk::Technical->recordable()))->toBe(['favourable', 'not_favourable'])
        ->and(ReviewOutcome::FundsAndVerified->isPositive())->toBeTrue()
        ->and(ReviewOutcome::Confirmed->isPositive())->toBeFalse()
        ->and(ReviewOutcome::VerifiedByAccounts->isPositive())->toBeFalse()
        ->and(ReviewOutcome::Confirmed->isNegative())->toBeFalse()
        ->and(ReviewOutcome::VerifiedByAccounts->isNegative())->toBeFalse()
        ->and(ReviewOutcome::NotConfirmed->isNegative())->toBeTrue()
        ->and(ReviewOutcome::FundsAndVerified->desk())->toBe(ReviewDesk::Funding)
        ->and(strlen(ReviewOutcome::FundsAndVerified->value))->toBeLessThanOrEqual(20); // the outcome column
});

it('shows the CAB boxes and the Vote # on the officer\'s form', function () use ($root) {
    $form = $root('resources/js/components/cases/review-actions.tsx');

    expect($form)->toContain('const FUNDING_BOXES')
        ->toContain("{ key: 'funds_available', label: 'Availability of Funds' }")
        ->toContain("{ key: 'verified_by_accounts', label: 'Verified by Accounts' }")
        ->toContain("{ key: 'virement_required', label: 'Virement Required' }")
        ->toContain("'Record Funding Confirmation'")
        ->not->toContain('BOTH_POSITIVE')
        ->toContain('type="checkbox"')->toContain('Vote #')->toContain('maxLength={50}')
        ->and($root('resources/js/components/cases/gate-tracker.tsx'))->toContain('Vote #: {r.vote_number}');
});

it('addresses the letter to the CMO by post, not by name, in the new order', function () use ($root) {
    $config = $root('config/procurement.php');
    $letter = $root('app/Letters/RequestLetter.php');

    expect($config)->toContain("'salutation' => env('LETTER_SALUTATION', 'Dear CMO,')")->not->toContain('LETTER_RECIPIENT_NAME')
        ->and($letter)->not->toContain("\$r['name']")
        // Kyle, 2026-12-03: RFQ second, Clinical Importance fifth.
        ->and(strpos($letter, "['Request for Quotations and Evaluation'"))->toBeLessThan(strpos($letter, "['Procurement Background'"))
        ->and(strpos($letter, "['Clinical Importance of '"))->toBeGreaterThan(strpos($letter, "['Current Stock Position'"))
        ->and(substr_count($letter, "'Country of Manufacture', 'Brand'"))->toBe(2)
        ->and($root('resources/views/letters/partials/annex.blade.php'))->toContain("'Country of Origin', 'Country of Manufacture', 'Remarks'");
});

it('fills each quotation Qty from the Qty Requested', function () use ($root) {
    $quote = $root('resources/js/components/requests/ad-hoc/quotation-section.tsx');

    expect($quote)->toContain('readOnly')->toContain(': requested,')
        ->and($root('app/Submissions/SaveRequisition.php'))->toContain('QuotationQuantity::sync($locked);')
        ->and($root('app/Submissions/SubmitCase.php'))->toContain('QuotationQuantity::sync($case);')
        ->and($root('resources/js/components/requests/ad-hoc/item-tender-section.tsx'))->toContain('with the number in digits.')->not->toContain('(e.g. 500 Boxes of 10)'); // Kyle, 2026-12-16: no example in the hint
});
