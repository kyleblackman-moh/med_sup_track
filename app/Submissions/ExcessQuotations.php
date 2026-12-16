<?php

namespace App\Submissions;

use App\Enums\TechnicalStatus;
use App\Models\CaseQuotation;
use App\Models\CaseTenderAward;
use App\Models\ProcurementCase;
use Illuminate\Support\Collection;

/**
 * Kyle, 2026-12-14: on a Tender Excess the quotations are the awarded
 * suppliers' quotations: one per award. Each one's
 * Supplier, Unit Price (the award's Unit Cost), Brand, Manufacturer, Country of
 * Origin and Country of Manufacture are copied from its award and cannot be
 * edited; there is no Add Quotation and no Remove. The rest (VAT %, Ex Stock,
 * Lead Time, Remarks, Recommended and its justification) is typed as before.
 * With one award its quotation is the recommended one. Kyle, 2026-12-15: no Tender
 * Price any more (the Price Comparison is gone from Tender Excess).
 *
 * Kyle, 2026-12-16: the Supplier is a list of the awarded suppliers, one quotation each. Choosing
 * another swaps the two, so a quotation belongs to its supplier, not to a position (pair()).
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

        [$pairs, $extra] = self::pair($quotations, $awards);

        foreach ($pairs as $i => [$quotation, $award]) {
            $quotation ??= (new CaseQuotation)->forceFill([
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
        }

        // A quotation with no award left is removed (a draft's own rows, as Remove did).
        if ($extra !== []) {
            CaseQuotation::withoutGlobalScopes()->where('case_id', $caseId)->whereIn('id', array_map(fn (CaseQuotation $q) => $q->getKey(), $extra))->delete();
        }
    }

    /**
     * Kyle, 2026-12-16: each award with its quotation, in the quotations' order: first the one whose
     * copied columns are all the award's, then the one with its supplier's name, then whichever is left
     * (a renamed supplier). Awards with no quotation yet come last, with null. The form pairs them the
     * same way (form-state.ts, quotationsFromAwards).
     *
     * @param  Collection<int, CaseQuotation>  $quotations
     * @param  Collection<int, CaseTenderAward>  $awards
     * @return array{0: list<array{0: ?CaseQuotation, 1: CaseTenderAward}>, 1: list<CaseQuotation>} the pairs, and the quotations left over
     */
    public static function pair(Collection $quotations, Collection $awards): array
    {
        $name = fn (mixed $value) => mb_strtolower(trim((string) $value));
        $rules = [
            fn (CaseQuotation $q, CaseTenderAward $a) => collect(self::LOCKED)
                ->every(fn (string $from, string $column) => (string) $q->getAttribute($column) === (string) $a->getAttribute($from)),
            fn (CaseQuotation $q, CaseTenderAward $a) => $name($q->supplier_name) !== '' && $name($q->supplier_name) === $name($a->supplier_name),
            fn () => true,
        ];

        $quotations = $quotations->values()->all();
        $free = $awards->values()->all();
        $awardOf = [];
        foreach ($rules as $matches) {
            foreach ($quotations as $i => $quotation) {
                if (isset($awardOf[$i])) {
                    continue;
                }
                foreach ($free as $key => $award) {
                    if ($matches($quotation, $award)) {
                        $awardOf[$i] = $award;
                        unset($free[$key]);
                        break;
                    }
                }
            }
        }

        $pairs = [];
        $extra = [];
        foreach ($quotations as $i => $quotation) {
            if (isset($awardOf[$i])) {
                $pairs[] = [$quotation, $awardOf[$i]];
            } else {
                $extra[] = $quotation;
            }
        }

        return [[...$pairs, ...array_map(fn (CaseTenderAward $a) => [null, $a], array_values($free))], $extra];
    }
}
