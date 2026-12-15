<?php

namespace App\Submissions;

use App\Enums\TechnicalStatus;
use App\Models\CaseQuotation;
use App\Models\CaseRequisition;
use App\Models\CaseTenderAward;
use App\Models\ProcurementCase;

/**
 * Kyle, 2026-12-14: on a Tender Excess the quotations are the awarded
 * suppliers' quotations: one per award, in the awards' order. Each one's
 * Supplier, Unit Price (the award's Unit Cost), Brand, Manufacturer, Country of
 * Origin and Country of Manufacture are copied from its award and cannot be
 * edited; there is no Add Quotation and no Remove. The rest (VAT %, Ex Stock,
 * Lead Time, Remarks, Recommended and its justification) is typed as before.
 * With one award its quotation is the recommended one. The Tender Price is the
 * recommended quotation's unit price, so it equals the awarded supplier's unit cost.
 *
 * Run by SaveRequisition after every save and by SubmitCase under its lock, so
 * whatever the browser sent, the saved rows match the awards. The CALLER has
 * authorised access.
 */
final class ExcessQuotations
{
    /** The request types whose quotations come from the awards. */
    public const TYPES = [ProcurementTypeProfile::TENDER_EXCESS];

    /** Quotation column => the award column it is copied from. */
    public const LOCKED = [
        'supplier_name' => 'supplier_name',
        'unit_price' => 'unit_cost',
        'brand' => 'brand',
        'manufacturer' => 'manufacturer',
        'country_of_origin' => 'country_of_origin',
        'country_of_manufacture' => 'country_of_manufacture',
    ];

    public static function applies(?string $typeCode): bool
    {
        return in_array($typeCode, self::TYPES, true);
    }

    public static function sync(ProcurementCase $case): void
    {
        if (! self::applies((string) $case->procurementType()->value('code'))) {
            return;
        }

        $caseId = $case->getKey();
        $awards = CaseTenderAward::withoutGlobalScopes()->where('case_id', $caseId)->orderBy('sort_order')->orderBy('id')->get()->values();
        $quotations = CaseQuotation::withoutGlobalScopes()->where('case_id', $caseId)->orderBy('sort_order')->orderBy('id')->get()->values();
        $single = $awards->count() === 1;
        $recommendedCost = null;

        foreach ($awards as $i => $award) {
            /** @var CaseQuotation $quotation */
            $quotation = $quotations->get($i) ?? (new CaseQuotation)->forceFill([
                'case_id' => $caseId,
                'considered' => true,
                'technical_status' => TechnicalStatus::PENDING,
            ]);

            foreach (self::LOCKED as $column => $from) {
                $quotation->setAttribute($column, $award->getAttribute($from));
            }
            $quotation->sort_order = $i;
            if ($single) {
                $quotation->is_recommended = true;
            }

            if (! $quotation->exists || $quotation->isDirty()) {
                $quotation->save();
            }

            if ($quotation->is_recommended) {
                $recommendedCost = $award->unit_cost;
            }
        }

        // A quotation with no award left is removed (a draft's own rows, as Remove did).
        $extra = $quotations->slice($awards->count())->map(fn (CaseQuotation $q) => $q->getKey())->values()->all();
        if ($extra !== []) {
            CaseQuotation::withoutGlobalScopes()->where('case_id', $caseId)->whereIn('id', $extra)->delete();
        }

        $requisition = CaseRequisition::withoutGlobalScopes()->where('case_id', $caseId)->first();
        if ($requisition !== null) {
            $requisition->tender_price = $recommendedCost;
            if ($requisition->isDirty('tender_price')) {
                $requisition->save();
            }
        }
    }
}
