<?php

namespace App\Submissions;

use App\Models\CaseQuotation;
use App\Models\CaseRequisition;
use App\Models\ProcurementCase;

/**
 * Kyle, 2026-12-02: every quotation's Qty is the required quantity (the Qty
 * Requested on the form, the quantity the RFQ asked for). The vendor does not
 * type it: the server copies it onto each quotation row. Run by SaveRequisition
 * after every save and by SubmitCase under its lock, so the rows always match.
 * Request form types that show Qty Requested only (Kyle, 2026-12-10: the Tender Variation
 * template does not, so its quotations keep the Qty typed); the CALLER has authorised access.
 *
 * Kyle, 2026-12-15: Tender Excess only. On Ad Hoc, Tender Variation and Special Request the
 * vendor types each quotation's Qty.
 */
final class QuotationQuantity
{
    /** Whether the form (its form code) copies the Qty Requested onto the quotations: Tender Excess only. */
    public static function copies(string $formCode): bool
    {
        return in_array($formCode, ExcessQuotations::TYPES, true)
            && ! in_array('quantity_requested', RequestSections::hiddenFields($formCode), true);
    }

    public static function sync(ProcurementCase $case): void
    {
        $type = (string) $case->procurementType()->value('code');
        if (! ProcurementTypeProfile::for($type)->isAdHocForm()) {
            return;
        }

        $requisition = CaseRequisition::withoutGlobalScopes()->where('case_id', $case->getKey())->first();
        $code = RequestSections::formCode($type, $requisition?->variation_kind);
        if (! self::copies($code)) {
            return;
        }

        $requested = $requisition?->quantity_requested;

        CaseQuotation::withoutGlobalScopes()->where('case_id', $case->getKey())->get()
            ->each(function (CaseQuotation $q) use ($requested) {
                $q->quantity_offered = $requested;
                if ($q->isDirty('quantity_offered')) {
                    $q->save();
                }
            });
    }
}
