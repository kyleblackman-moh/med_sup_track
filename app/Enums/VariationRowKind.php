<?php

namespace App\Enums;

/**
 * case_variation_rows.kind (Kyle, 2026-11-30). One table, two form tables with
 * the same columns: "Subsequently Approved by MoH" (payload section
 * variation_rows: the earlier request MoH approved, shown on a Yes) and
 * "Details of Variation Requested" (payload section requested_variations: the
 * new request, Change of Manufacturer/Country of Origin). Rows saved before
 * 2026-11-30 are APPROVED.
 */
enum VariationRowKind: string
{
    case APPROVED = 'APPROVED';
    case REQUESTED = 'REQUESTED';

    /** The request payload's row section for this kind. */
    public function section(): string
    {
        return match ($this) {
            self::APPROVED => 'variation_rows',
            self::REQUESTED => 'requested_variations',
        };
    }

    public static function forSection(string $section): ?self
    {
        return match ($section) {
            'variation_rows' => self::APPROVED,
            'requested_variations' => self::REQUESTED,
            default => null,
        };
    }
}
