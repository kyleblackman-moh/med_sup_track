<?php

namespace App\Support;

/**
 * Kyle, 2026-11-23: a request form quotation row's computed money, never typed:
 *
 *   Subtotal    = Quantity x Unit Price, rounded half-up to 2 dp
 *   VAT         = Subtotal x VAT % / 100, rounded half-up to 2 dp
 *   Total Price = Subtotal + VAT (the two rounded parts, so a row always sums exactly)
 *
 * Exact decimal strings (bcmath, see Decimal); never floats. Kyle, 2026-12-02: NIPDEC
 * types the VAT % on each quotation (case_quotations.vat_rate, "12.50"); without one,
 * VAT is 0.00 and the total is the subtotal. (Was: a VAT tick at the configured rate.)
 * The form computes the same figures live
 * (resources/js/lib/quotation-price.ts, kept in step by QuotationPriceTest).
 */
final class QuotationPrice
{
    /** @return array{subtotal: string, vat: string, total: string}|null null without both quantity and unit price */
    public static function compute(?string $quantity, ?string $unitPrice, ?string $vatPercent = null): ?array
    {
        if ($quantity === null || $unitPrice === null || ! is_numeric($quantity) || ! is_numeric($unitPrice)) {
            return null;
        }

        $subtotal = Decimal::round2(Decimal::mul($quantity, $unitPrice));
        $vat = $vatPercent === null || ! is_numeric($vatPercent)
            ? '0.00'
            : Decimal::round2(Decimal::div(Decimal::mul($subtotal, $vatPercent), '100'));

        return ['subtotal' => $subtotal, 'vat' => $vat, 'total' => Decimal::round2(Decimal::add($subtotal, $vat))];
    }

    /**
     * The recommended quotation's unit price against a reference price (tender or previous):
     * (quoted - reference) / reference x 100, half-up to 2 dp ("12.50", "-3.00"). Null without
     * both prices, or when the reference is zero. The form shows the same live
     * (priceChange in resources/js/lib/quotation-price.ts).
     */
    public static function changePercent(?string $quoted, ?string $reference): ?string
    {
        if ($quoted === null || $reference === null || ! is_numeric($quoted) || ! is_numeric($reference) || Decimal::compare($reference, '0') <= 0) {
            return null;
        }

        return Decimal::round2(Decimal::div(Decimal::mul(Decimal::sub($quoted, $reference), '100'), $reference));
    }
}
