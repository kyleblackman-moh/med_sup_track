<?php

namespace App\Enums;

/** case_requisitions.rfq_audience. */
enum RfqAudience: string
{
    case ALL_REGISTERED = 'ALL_REGISTERED';
    case SPECIFIED = 'SPECIFIED';

    public function label(): string
    {
        return match ($this) {
            // Kyle, 2026-11-26: the request form's names for them. Kyle, 2026-12-02: the RFQ
            // always goes to every registered supplier; Other Suppliers is no longer offered
            // (kept for cases saved with it).
            self::ALL_REGISTERED => 'All Registered Suppliers (i.e. with NIPDEC and OPR)',
            self::SPECIFIED => 'Other Suppliers',
        };
    }

    /** In running text: "issued to all registered suppliers (i.e. with NIPDEC and OPR)". */
    public function phrase(): string
    {
        return match ($this) {
            self::ALL_REGISTERED => 'all registered suppliers (i.e. with NIPDEC and OPR)',
            self::SPECIFIED => 'other suppliers',
        };
    }
}
