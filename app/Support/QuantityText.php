<?php

namespace App\Support;

/**
 * Kyle, 2026-12-15: Qty Requested is typed as text ("500 Boxes of 10", "1,200 Tablets")
 * on every request type. The first number in it is the quantity the form works with
 * (quotation Qty, award and recommended totals, the letter's figures); the text is
 * shown as typed. The text must hold that number in digits, up to 2 decimal places.
 */
final class QuantityText
{
    /** Maximum length of the typed text (case_requisitions.quantity_requested_text, nvarchar(100)). */
    public const MAX = 100;

    /**
     * Passes when the first number in the text fits decimal(14,2): up to 12 whole digits
     * (or thousands groups) and 2 decimal places, not followed by another digit. A minus
     * sign right before it ("-5") fails: a quantity is never negative.
     */
    public const RULE = '/^(?:[^\d-]|-(?!\d))*(?:\d{1,3}(?:,\d{3}){1,3}|\d{1,12})(?:\.\d{1,2})?(?![\d]|[.,]\d)/';

    /** The first number in the text, commas removed ("1,200.5 Tablets" => "1200.5"); null when there is none. */
    public static function number(?string $text): ?string
    {
        if ($text === null || preg_match('/\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?/', $text, $match) !== 1) {
            return null;
        }

        return str_replace(',', '', $match[0]);
    }

    /** The text as typed, or null when it is only a number (shown formatted, with its unit, as before). */
    public static function wording(?string $text): ?string
    {
        $text = $text === null ? '' : trim($text);

        return $text === '' || preg_match('/^[\d,.\s]+$/', $text) === 1 ? null : $text;
    }
}
