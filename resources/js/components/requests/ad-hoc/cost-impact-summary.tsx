import { costImpact, type CostImpact } from '@/lib/cost-impact';
import { money } from '@/lib/quotation-price';
import { text } from './form-api';
import { type FormState } from './form-state';

const PRICE_TYPES = ['PRICE_INCREASE', 'PRICE_DECREASE'];

/** "2" to "$2.00"; up to four decimals are kept ("$0.2205"), as the server's Display::price. */
function unitPrice(value: string): string {
    const [whole, fraction = ''] = value.split('.');

    return money(`${whole}.${fraction.padEnd(2, '0')}`);
}

const quantity = (value: string) => money(value).slice(1);

/** One summary per requested price change with a new price typed (the server's CostImpact::forCase, live). */
export function costImpacts(state: FormState): (CostImpact & { key: string; supplier: string })[] {
    const name = (value: string) => value.trim().toLowerCase();
    const awards = state.rows.tender_awards.filter((award) => name(text(award.values.supplier_name)) !== '');

    return state.rows.requested_variations
        .filter((row) => PRICE_TYPES.includes(text(row.values.variation_type)) && text(row.values.proposed_detail).trim() !== '')
        .map((row) => {
            const supplier = text(row.values.supplier_name);
            const award = awards.find((a) => name(text(a.values.supplier_name)) === name(supplier)) ?? (awards.length === 1 ? awards[0] : undefined);
            const orders = state.rows.purchase_orders.flatMap((order, index) => {
                const ordered = text(order.values.quantity_ordered).trim();
                const awardId = text(order.values.award_id);
                const unassigned = !awards.some((a) => a.id !== null && String(a.id) === awardId);
                if (unassigned ? ordered === '' : awardId !== String(award?.id)) return [];

                return [{ row: index + 1, quantity: ordered, assigned: !unassigned || awards.length === 1 }];
            });

            return {
                key: row.key,
                supplier: supplier.trim() || text(award?.values.supplier_name).trim(),
                ...costImpact(
                    text(row.values.variation_type) === 'PRICE_INCREASE',
                    award !== undefined,
                    text(award?.values.quantity_awarded),
                    text(row.values.existing_detail),
                    text(row.values.proposed_detail),
                    orders,
                ),
            };
        });
}

/**
 * Kyle, 2026-12-10: "Cost Impact Summary", under the variation rows of a Change
 * of Price. Read-only and never saved: worked out live from the award, its
 * orders and the two prices, or a list of what still needs a number.
 */
export function CostImpactSummary({ state }: { state: FormState }) {
    const impacts = costImpacts(state);

    return (
        <section aria-labelledby="cost-impact-heading" className="min-w-0">
            {/* Kyle, 2026-12-11: collapsible; open to start with. */}
            <details open className="collapse-arrow border-base-300 rounded-box collapse min-w-0 border">
                <summary className="collapse-title hover:bg-base-200 min-h-0 py-3 ps-4 pe-10 motion-safe:transition-colors">
                    <h3 id="cost-impact-heading" className="text-sm font-semibold">
                        Cost Impact Summary
                    </h3>
                </summary>
                <div className="collapse-content grid min-w-0 gap-3 px-4">
                    {impacts.length === 0 && (
                        <p className="text-base-content/70 text-sm">Enter the new price above to see what it costs the Ministry.</p>
                    )}
                    {impacts.map((impact) => (
                        <div key={impact.key} className="grid min-w-0 gap-2">
                            {impacts.length > 1 && <p className="text-sm font-medium">{impact.supplier}</p>}
                            {impact.figures === null ? (
                                <div className="text-sm">
                                    <p>To work out the cost:</p>
                                    <ul className="space-y-0.5">
                                        {impact.problems.map((problem) => (
                                            <li key={problem}>{problem}</li>
                                        ))}
                                    </ul>
                                </div>
                            ) : (
                                <CostTable figures={impact.figures} caption={`Cost Impact Summary, ${impact.supplier}`} />
                            )}
                        </div>
                    ))}
                </div>
            </details>
        </section>
    );
}

function CostTable({ figures: f, caption }: { figures: NonNullable<CostImpact['figures']>; caption: string }) {
    const rows = [
        ['Original Estimated Cost', quantity(f.quantity), unitPrice(f.existing_price), money(f.original_cost)],
        ['Purchased To Date', quantity(f.purchased), unitPrice(f.existing_price), money(f.purchased_cost)],
        ['Remaining At New Price', quantity(f.remaining), unitPrice(f.new_price), money(f.remaining_cost)],
        ['Revised Total Cost', quantity(f.quantity), '', money(f.revised_cost)],
        [
            f.direction === 'increase' ? `Additional Expenditure Variance (${f.percent}% Increase)` : `Saving (${f.percent}% Decrease)`,
            '',
            '',
            money(f.difference),
        ],
    ];

    return (
        <div className="border-base-300 rounded-box overflow-x-auto border">
            <table className="table-sm table">
                <caption className="sr-only">{caption}</caption>
                <thead>
                    <tr>
                        <th scope="col">Description</th>
                        <th scope="col" className="text-right">
                            Qty
                        </th>
                        <th scope="col" className="text-right">
                            Unit Price
                        </th>
                        <th scope="col" className="text-right">
                            Cost
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map(([label, ...cells], i) => (
                        <tr key={i} className={i >= 3 ? 'font-semibold' : undefined}>
                            <th scope="row" className={i >= 3 ? 'text-left font-semibold' : 'text-left font-normal'}>
                                {label}
                            </th>
                            {cells.map((cell, c) => (
                                <td key={c} className="text-right tabular-nums">
                                    {cell}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
