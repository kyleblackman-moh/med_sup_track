<?php

use App\Enums\ReviewDesk;
use App\Enums\ReviewOutcome;

// Kyle, 2026-12-02 (second list): the letter, the quotation Qty and the CAB status. No DB.

$root = fn (string $path) => file_get_contents(__DIR__.'/../../'.$path);

it('takes one or both positive CAB boxes, and Virement Required on its own', function () {
    expect(array_map(fn (ReviewOutcome $o) => $o->value, ReviewDesk::Funding->recordable()))
        ->toBe(['confirmed', 'verified_by_accounts', 'not_confirmed', 'funds_and_verified'])
        ->and(array_map(fn (ReviewOutcome $o) => $o->value, ReviewDesk::Technical->recordable()))->toBe(['favourable', 'not_favourable'])
        ->and(ReviewOutcome::FundsAndVerified->isPositive())->toBeTrue()
        ->and(ReviewOutcome::FundsAndVerified->desk())->toBe(ReviewDesk::Funding)
        ->and(strlen(ReviewOutcome::FundsAndVerified->value))->toBeLessThanOrEqual(20); // the outcome column
});

it('shows the CAB boxes and the Vote # on the officer\'s form', function () use ($root) {
    $form = $root('resources/js/components/cases/review-actions.tsx');

    expect($form)->toContain("const BOTH_POSITIVE = 'funds_and_verified';")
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

    expect($quote)->toContain('readOnly')->toContain('quotationPrice(requested,')
        ->and($root('app/Submissions/SaveRequisition.php'))->toContain('QuotationQuantity::sync($locked);')
        ->and($root('app/Submissions/SubmitCase.php'))->toContain('QuotationQuantity::sync($case);')
        ->and($root('resources/js/components/requests/ad-hoc/item-tender-section.tsx'))->toContain('(e.g. 20 boxes of xx)');
});
