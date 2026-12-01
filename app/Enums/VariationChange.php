<?php

namespace App\Enums;

/** case_variation_rows.variation_type: the Variation Type list (Kyle, 2026-11-30). Other asks for variation_type_other. */
enum VariationChange: string
{
    case MANUFACTURER = 'MANUFACTURER';
    case COUNTRY_OF_ORIGIN = 'COUNTRY_OF_ORIGIN';
    case BRAND = 'BRAND';
    case OTHER = 'OTHER';

    public function label(): string
    {
        return match ($this) {
            self::MANUFACTURER => 'Change of Manufacturer',
            self::COUNTRY_OF_ORIGIN => 'Change of Country of Origin',
            self::BRAND => 'Change of Brand',
            self::OTHER => 'Other',
        };
    }
}
