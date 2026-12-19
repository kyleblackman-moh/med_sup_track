<?php

namespace App\Enums;

/** case_variation_rows.variation_type: the Variation Type list (Kyle, 2026-11-30). Other asks for variation_type_other. */
enum VariationChange: string
{
    case MANUFACTURER = 'MANUFACTURER';
    case COUNTRY_OF_ORIGIN = 'COUNTRY_OF_ORIGIN';
    case COUNTRY_OF_MANUFACTURE = 'COUNTRY_OF_MANUFACTURE'; // Kyle, 2026-12-16
    case BRAND = 'BRAND';
    // Kyle, 2026-11-30: Change of Price (the Bryden Pi letter: "Price Increase - from $80.00 to $83.00").
    case PRICE_INCREASE = 'PRICE_INCREASE';
    case PRICE_DECREASE = 'PRICE_DECREASE';
    case OTHER = 'OTHER';

    public function isPrice(): bool
    {
        return $this === self::PRICE_INCREASE || $this === self::PRICE_DECREASE;
    }

    public function label(): string
    {
        return match ($this) {
            self::MANUFACTURER => 'Change of Manufacturer',
            self::COUNTRY_OF_ORIGIN => 'Change of Country of Origin',
            self::COUNTRY_OF_MANUFACTURE => 'Change of Country of Manufacture',
            self::BRAND => 'Change of Brand',
            self::PRICE_INCREASE => 'Price Increase',
            self::PRICE_DECREASE => 'Price Decrease',
            self::OTHER => 'Other',
        };
    }
}
