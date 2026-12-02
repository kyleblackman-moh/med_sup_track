<?php

use App\Enums\RfqAudience;
use App\Http\Resources\Requests\RequestSummary;
use App\Models\CaseRequisition;
use App\Models\CaseStockExpiry;
use App\Models\ProcurementCase;
use App\Submissions\ExpiryRisk;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Submissions\RequisitionMessages;
use App\Support\Display;
use App\Support\QuotationPrice;
use Carbon\CarbonImmutable;

// Kyle, 2026-12-02: the request form changes (item, awarded supplier, stock, quotations). No DB.

$source = fn (string $file) => file_get_contents(__DIR__.'/../../resources/js/components/'.$file);

it('charges the VAT % typed on a quotation, and none without one', function () {
    expect(QuotationPrice::compute('2800', '1.5975', '12.5'))->toBe(['subtotal' => '4473.00', 'vat' => '559.13', 'total' => '5032.13'])
        ->and(QuotationPrice::compute('10', '10', '15'))->toBe(['subtotal' => '100.00', 'vat' => '15.00', 'total' => '115.00'])
        ->and(QuotationPrice::compute('10', '10', null))->toBe(['subtotal' => '100.00', 'vat' => '0.00', 'total' => '100.00'])
        ->and(QuotationPrice::compute('10', '10', 'abc'))->toBe(['subtotal' => '100.00', 'vat' => '0.00', 'total' => '100.00']);
});

it('counts the days left before an expiry date', function () {
    $today = CarbonImmutable::parse('2026-12-02');

    expect(ExpiryRisk::daysRemaining(CarbonImmutable::parse('2027-01-01'), $today))->toBe(30)
        ->and(ExpiryRisk::daysRemaining(CarbonImmutable::parse('2026-12-02'), $today))->toBe(0)
        ->and(ExpiryRisk::daysRemaining(CarbonImmutable::parse('2026-11-30'), $today))->toBe(-2)
        ->and(ExpiryRisk::daysRemaining(null, $today))->toBeNull()
        ->and(Display::daysRemaining(30))->toBe('30 days')
        ->and(Display::daysRemaining(1))->toBe('1 day')
        ->and(Display::daysRemaining(0))->toBe('Expires today')
        ->and(Display::daysRemaining(-2))->toBe('Expired')
        ->and(Display::daysRemaining(1200))->toBe('1,200 days')
        ->and(Display::daysRemaining(null))->toBe('—');
});

/** A case with $onHand on hand and stock items of $quantities (raw: no DB). */
function stockCase(?string $onHand, array $quantities): ProcurementCase
{
    $case = new ProcurementCase;
    $case->setRelation('requisition', (new CaseRequisition)->setRawAttributes(['quantity_on_hand' => $onHand]));
    $case->setRelation('stockExpiries', collect(array_map(fn ($q) => (new CaseStockExpiry)->setRawAttributes(['quantity' => $q]), $quantities)));

    return $case;
}

it('prompts when the stock items do not add up to the quantity on hand', function () {
    expect(ExpiryRisk::listedQuantity(stockCase('881', ['500', '381'])->stockExpiries))->toBe('881.00')
        ->and(RequestSummary::listedMismatch(stockCase('881', ['500', '381.00'])))->toBeNull()
        ->and(RequestSummary::listedMismatch(stockCase('881', ['500', '300'])))->toBe('The quantities listed add up to 800, but the Qty on Hand is 881.')
        // Nothing to compare: no quantities listed, or no quantity on hand.
        ->and(RequestSummary::listedMismatch(stockCase('881', [null])))->toBeNull()
        ->and(RequestSummary::listedMismatch(stockCase(null, ['5'])))->toBeNull();
});

it('asks for the new columns: quantity required on a stock item, the rest optional', function () {
    $required = RequestSections::requiredFields(ProcurementTypeProfile::AD_HOC_TENDER_UNABLE);

    expect($required['stock']['stock_expiries.quantity'])->toBeTrue()
        ->and($required['stock']['stock_expiries.batch_number'])->toBeFalse()
        ->and($required['awarded_supplier']['tender_awards.country_of_manufacture'])->toBeFalse()
        ->and($required['quotation_comparison']['quotations.country_of_manufacture'])->toBeFalse()
        ->and($required['quotation_comparison']['quotations.vat_rate'])->toBeFalse()
        ->and($required['quotation_comparison'])->not->toHaveKey('quotations.charges_vat')
        ->and(RequisitionMessages::columnLabel('stock_expiries', 'batch_number'))->toBe('Batch Number')
        ->and(RequisitionMessages::columnLabel('quotations', 'vat_rate'))->toBe('VAT %')
        ->and(RequisitionMessages::FIELD_LABELS['price_note'] ?? null)->toBe('Notes on Bid');
});

it('sends the RFQ to all registered suppliers', function () {
    expect(RfqAudience::ALL_REGISTERED->label())->toBe('All Registered Suppliers (i.e. with NIPDEC and OPR)')
        ->and(RfqAudience::ALL_REGISTERED->phrase())->toBe('all registered suppliers (i.e. with NIPDEC and OPR)');
});

it('shows the changes on the form', function () use ($source) {
    $item = $source('requests/ad-hoc/item-tender-section.tsx');
    $award = $source('requests/ad-hoc/awarded-supplier-section.tsx');
    $stock = $source('requests/ad-hoc/stock-section.tsx');
    $quote = $source('requests/ad-hoc/quotation-section.tsx');
    $price = $source('requests/ad-hoc/price-section.tsx');

    expect($item)->toContain('The smallest unit of issue')
        ->and($award)->toContain("label: 'Country of Manufacture'")->toContain("over ? 'alert alert-soft alert-error py-2 text-sm' : 'alert alert-soft alert-warning py-2 text-sm'")
        ->and($stock)->toContain("label: 'Batch Number'")->toContain("label: 'Qty'")->toContain("label: 'Days to Expiry'")
        ->and($stock)->toContain('The quantities listed add up to')
        ->and($quote)->toContain("label: 'VAT %'")->toContain("label: 'Country of Manufacture'")
        ->and($quote)->not->toContain('charges_vat')->not->toContain('RadioGroupField')
        ->and($price)->toContain('label="Notes on Bid"');
});
