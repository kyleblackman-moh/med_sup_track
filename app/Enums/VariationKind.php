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
            self::MANUFACTURER_ORIGIN => 'Change of Manufacturer/Country of Manufacture',
        };
    }
}
