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
 * Request form types that show Qty Requested only; the CALLER has authorised access.
 */
final class QuotationQuantity
{
    public static function sync(ProcurementCase $case): void
    {
        $code = (string) $case->procurementType()->value('code');
        if (! ProcurementTypeProfile::for($code)->isAdHocForm() || in_array('quantity_requested', RequestSections::hiddenFields($code), true)) {
            return;
        }

        $requested = CaseRequisition::withoutGlobalScopes()->where('case_id', $case->getKey())->value('quantity_requested');

        CaseQuotation::withoutGlobalScopes()->where('case_id', $case->getKey())->get()
            ->each(function (CaseQuotation $q) use ($requested) {
                $q->quantity_offered = $requested;
                if ($q->isDirty('quantity_offered')) {
                    $q->save();
                }
            });
    }
}
