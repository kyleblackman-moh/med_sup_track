<?php

namespace App\Submissions;

use App\Enums\CaseStatus;
use App\Models\ProcurementCase;
use Illuminate\Database\Eloquent\Builder;

/**
 * Kyle, 2026-12-16: the previous Ad Hoc purchase an Ad Hoc Price or Other
 * Variation is about. The vendor links one of their own organisation's Ad Hoc
 * applications already sent to the Ministry; the link changes nothing on it.
 * Reads without the viewer scope: the CALLER has authorised access to $case.
 */
final class PreviousPurchase
{
    /** The same words for every id that cannot be chosen, so nothing is learnt about another case. */
    public const NOT_AVAILABLE = 'Choose one of the Ad Hoc applications in the list.';

    /** Whether $id may be linked to $case. */
    public static function allows(ProcurementCase $case, string $id): bool
    {
        return self::choices($case)->whereKey($id)->exists();
    }

    /**
     * The applications $case may link, for the form's list, and the one it
     * already links (which may since have been retracted).
     *
     * @return list<array{id: string, reference: ?string, item: ?string, din: ?string, vendor_status_label: string}>
     */
    public static function options(ProcurementCase $case): array
    {
        $cases = self::choices($case)->with('requisition')->orderByDesc('submitted_at')->get();
        $linked = self::linked($case);
        if ($linked !== null && ! $cases->contains(fn (ProcurementCase $c) => $c->is($linked))) {
            $cases->prepend($linked);
        }

        return $cases->map(fn (ProcurementCase $c) => [
            'id' => (string) $c->getKey(),
            'reference' => $c->reference_no,
            'item' => $c->requisition?->item_description,
            'din' => ($din = trim((string) $c->requisition?->din)) !== '' ? $din : null,
            'vendor_status_label' => $c->status->vendorLabel(),
        ])->values()->all();
    }

    /** The linked application where $case's form shows it, else null. */
    public static function for(ProcurementCase $case): ?ProcurementCase
    {
        return RequestSections::isVisible(RequestSections::caseFormCode($case), 'previous_purchase') ? self::linked($case) : null;
    }

    /** "MOH-2026-0012 – Panadol 500mg (DIN 123)". */
    public static function describe(ProcurementCase $previous): string
    {
        $r = self::requisitionOf($previous);
        $item = trim((string) $r?->item_description);
        $din = trim((string) $r?->din);

        return $previous->reference_no.($item === '' ? '' : " – {$item}").($din === '' ? '' : " (DIN {$din})");
    }

    private static function linked(ProcurementCase $case): ?ProcurementCase
    {
        $id = $case->requisition?->previous_case_id;
        if ($id === null) {
            return null;
        }

        $linked = ProcurementCase::withoutGlobalScopes()->where('org_id', $case->org_id)->whereKey($id)->first();
        $linked?->setRelation('requisition', self::requisitionOf($linked));

        return $linked;
    }

    private static function requisitionOf(ProcurementCase $case): mixed
    {
        return $case->relationLoaded('requisition') ? $case->requisition : $case->requisition()->withoutGlobalScopes()->first();
    }

    /** @return Builder<ProcurementCase> */
    private static function choices(ProcurementCase $case): Builder
    {
        return ProcurementCase::withoutGlobalScopes()
            ->where('org_id', $case->org_id)
            ->whereKeyNot($case->getKey())
            ->whereNotNull('reference_no')
            ->whereNotIn('status', [CaseStatus::DRAFT->value, CaseStatus::RETRACTED->value])
            ->whereHas('procurementType', fn ($q) => $q->whereIn('code', ProcurementTypeProfile::AD_HOC_TYPES));
    }
}
