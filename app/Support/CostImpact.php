<?php

namespace App\Support;

use App\Enums\VariationChange;
use App\Enums\VariationKind;
use App\Models\CasePurchaseOrder;
use App\Models\CaseTenderAward;
use App\Models\CaseVariationRow;
use App\Models\ProcurementCase;
use Illuminate\Support\Collection;

/**
 * Kyle, 2026-12-10: the Cost Impact Summary of a Change of Price: what the new
 * price adds to (or takes off) the awarded tender. Worked out, never stored.
 *
 *   Original Estimated Cost  = Qty Awarded x existing price
 *   Purchased To Date        = the supplier's Qty Ordered added up x existing price
 *   Remaining                = (Qty Awarded - purchased) x new price
 *   Revised Total Cost       = Purchased To Date + Remaining
 *
 * The prices and Qty Ordered are free text, so each is read only when it holds
 * exactly one number (number()). Anything else is named in `problems` and no
 * figure is given: a guess would put a wrong cost in front of the Ministry.
 *
 * The form works out the same figures live (resources/js/lib/cost-impact.ts);
 * tests/Unit/CostImpactTest.php runs both on the same cases.
 */
final class CostImpact
{
    /**
     * One summary per requested price change with a new price entered; none on
     * any other form.
     *
     * @return list<array{supplier: string, problems: list<string>, figures: array<string, string>|null}>
     */
    public static function forCase(ProcurementCase $case): array
    {
        if (self::kind($case) !== VariationKind::PRICE->value) {
            return [];
        }

        return $case->requestedVariations
            ->filter(fn (CaseVariationRow $v) => VariationChange::tryFrom((string) $v->variation_type)?->isPrice() === true
                && trim((string) $v->proposed_detail) !== '')
            ->map(fn (CaseVariationRow $v) => self::forRow($v, $case->tenderAwards, $case->purchaseOrders))
            ->values()->all();
    }

    private static function kind(ProcurementCase $case): ?string
    {
        $kind = $case->requisition?->variation_kind;

        return $kind instanceof VariationKind ? $kind->value : $kind;
    }

    /**
     * @param  Collection<int, CaseTenderAward>  $awards
     * @param  Collection<int, CasePurchaseOrder>  $orders  Original tender orders; tender excesses are outside the award.
     * @return array{supplier: string, problems: list<string>, figures: array<string, string>|null}
     */
    private static function forRow(CaseVariationRow $row, Collection $awards, Collection $orders): array
    {
        $key = fn (?string $name) => mb_strtolower(trim((string) $name));
        $named = $awards->filter(fn (CaseTenderAward $a) => $key($a->supplier_name) !== '')->values();
        // As Existing Detail is filled (RequestSections::awardDetail): the same supplier, else the only award.
        $award = $named->first(fn (CaseTenderAward $a) => $key($a->supplier_name) === $key($row->supplier_name))
            ?? ($named->count() === 1 ? $named->first() : null);

        $quantities = [];
        foreach ($orders->values() as $i => $order) {
            $quantity = trim((string) $order->quantity_ordered);
            $unassigned = $order->award_id === null;
            if (($unassigned && $quantity === '') || (! $unassigned && $order->award_id !== $award?->id)) {
                continue;
            }
            $quantities[] = ['row' => $i + 1, 'quantity' => $quantity, 'assigned' => ! $unassigned || $named->count() === 1];
        }

        return [
            'supplier' => trim((string) ($row->supplier_name ?: $award?->supplier_name)),
            ...self::compute(
                $row->variation_type === VariationChange::PRICE_INCREASE->value,
                $award !== null,
                $award?->quantity_awarded === null ? null : (string) $award->quantity_awarded,
                $row->existing_detail,
                $row->proposed_detail,
                $quantities,
            ),
        ];
    }

    /**
     * @param  list<array{row: int, quantity: string, assigned: bool}>  $orders
     * @return array{problems: list<string>, figures: array<string, string>|null}
     */
    public static function compute(bool $increase, bool $hasAward, ?string $awarded, ?string $existing, ?string $proposed, array $orders): array
    {
        $problems = [];
        $total = self::number($awarded);
        $from = self::number($existing);
        $to = self::number($proposed);

        if (! $hasAward) {
            $problems[] = 'The Supplier Name must match an awarded supplier.';
        } elseif ($total === null || Decimal::compare($total, '0') === 0) {
            $problems[] = 'Enter the Qty Awarded for this supplier.';
        }
        if ($from === null || Decimal::compare($from, '0') === 0) {
            $problems[] = 'Existing Detail needs a single price, such as $2.00.';
        }
        if ($to === null || Decimal::compare($to, '0') === 0) {
            $problems[] = 'Proposed Variation Detail needs a single price, such as $3.00.';
        }
        if ($problems === [] && Decimal::compare($to, $from) !== ($increase ? 1 : -1)) {
            $problems[] = $increase
                ? 'The new price must be higher than the existing price for a Price Increase.'
                : 'The new price must be lower than the existing price for a Price Decrease.';
        }

        $purchased = '0';
        foreach ($orders as $order) {
            $quantity = self::number($order['quantity']);
            if (! $order['assigned']) {
                $problems[] = "Order Row {$order['row']}: choose the Supplier.";
            } elseif ($quantity === null) {
                $problems[] = "Order Row {$order['row']}: Qty Ordered needs a single number, such as 3,000.";
            } else {
                $purchased = Decimal::add($purchased, $quantity);
            }
        }
        if ($problems === [] && Decimal::compare($purchased, $total) > 0) {
            $problems[] = 'The Qty Ordered so far ('.Display::quantity($purchased).') is more than the Qty Awarded ('.Display::quantity($total).').';
        }

        $original = $problems === [] ? Decimal::round2(Decimal::mul($total, $from)) : null;
        if ($original !== null && Decimal::compare($original, '0') === 0) {
            $problems[] = 'The original cost is less than one cent.';
        }
        if ($problems !== []) {
            return ['problems' => $problems, 'figures' => null];
        }

        $remaining = Decimal::sub($total, $purchased);
        $purchasedCost = Decimal::round2(Decimal::mul($purchased, $from));
        $remainingCost = Decimal::round2(Decimal::mul($remaining, $to));
        $revised = Decimal::round2(Decimal::add($purchasedCost, $remainingCost));
        $difference = Decimal::round2(ltrim(Decimal::sub($revised, $original), '-'));

        return ['problems' => [], 'figures' => [
            'direction' => $increase ? 'increase' : 'decrease',
            'quantity' => self::trim($total),
            'purchased' => self::trim($purchased),
            'remaining' => self::trim($remaining),
            'existing_price' => self::trim($from),
            'new_price' => self::trim($to),
            'original_cost' => $original,
            'purchased_cost' => $purchasedCost,
            'remaining_cost' => $remainingCost,
            'revised_cost' => $revised,
            'difference' => $difference, // always positive: the direction says which way
            'percent' => self::trim(Decimal::round2(Decimal::div(Decimal::mul($difference, '100'), $original))),
        ]];
    }

    /**
     * The table's rows as the review, the case page and the letter print them.
     *
     * @param  array<string, string>  $f
     * @return list<array{0: string, 1: string, 2: string, 3: string}> description, quantity, unit price, cost
     */
    public static function rows(array $f): array
    {
        $last = $f['direction'] === 'increase' ? "Additional Expenditure Variance ({$f['percent']}% Increase)" : "Saving ({$f['percent']}% Decrease)";

        return [
            ['Original Estimated Cost', Display::quantity($f['quantity']), Display::price($f['existing_price']), Display::money($f['original_cost'])],
            ['Purchased To Date', Display::quantity($f['purchased']), Display::price($f['existing_price']), Display::money($f['purchased_cost'])],
            ['Remaining At New Price', Display::quantity($f['remaining']), Display::price($f['new_price']), Display::money($f['remaining_cost'])],
            ['Revised Total Cost', Display::quantity($f['quantity']), '', Display::money($f['revised_cost'])],
            [$last, '', '', Display::money($f['difference'])],
        ];
    }

    /**
     * The one number in a free text ("$3.00 per unit" is "3.00", "4 vials" is
     * "4", "3,000" is "3000"). Null when there is none or more than one, for a
     * negative, a percentage or cents, and where a word changes its size ("4 dozen").
     */
    public static function number(?string $text): ?string
    {
        $text = trim((string) $text);
        if (preg_match('/[%¢]|\d\s*(?:k|m|mil|million|thousand|hundred|dozen|doz|cents?|percent|per\s+cent)\b/iu', $text) === 1) {
            return null;
        }
        if (preg_match_all('/\d+(?:,\d+)*(?:\.\d+)?|(?<![\p{L}\d.])\.\d+/u', $text, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        [$figure, $at] = $matches[0][0];
        if (preg_match('/[-−]\s*\$?\s*$/u', substr($text, 0, $at)) === 1
            || preg_match('/^(?:(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,4})?|\.\d{1,4})$/', $figure) !== 1) {
            return null;
        }
        $plain = str_replace(',', '', $figure);

        return str_starts_with($plain, '.') ? '0'.$plain : $plain;
    }

    private static function trim(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
