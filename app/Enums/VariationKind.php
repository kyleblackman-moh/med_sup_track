<?php

namespace App\Enums;

/** case_requisitions.variation_kind: what a Tender Variation changes (Kyle, 2026-11-29). */
enum VariationKind: string
{
    case PRICE = 'PRICE';
    case MANUFACTURER_ORIGIN = 'MANUFACTURER_ORIGIN';

    public function label(): string
    {
        return match ($this) {
            self::PRICE => 'Price Variation',
            // Kyle, 2026-12-16: the button reads Other Variation (was Change of Manufacturer/Country of Manufacture).
            self::MANUFACTURER_ORIGIN => 'Other Variation',
        };
    }
}
