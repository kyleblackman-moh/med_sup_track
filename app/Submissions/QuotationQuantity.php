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
 */
final class QuotationQuantity
{
    public static function sync(ProcurementCase $case): void
    {
        $type = (string) $case->procurementType()->value('code');
        if (! ProcurementTypeProfile::for($type)->isAdHocForm()) {
            return;
        }

        $requisition = CaseRequisition::withoutGlobalScopes()->where('case_id', $case->getKey())->first();
        $code = RequestSections::formCode($type, $requisition?->variation_kind);
        if (in_array('quantity_requested', RequestSections::hiddenFields($code), true)) {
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
