import { cn } from '@/lib/utils';
import { type SummaryBlock, type SummaryFieldsBlock, type SummaryTableBlock } from '@/types/summary';
import { ChevronDown, ListChecks } from 'lucide-react';
import { Fragment, type ReactNode, useId, useState } from 'react';

/** The server's empty value (App\Support\Display::EMPTY). */
const EMPTY = '—';

/** The RFQ details band: the server's label, and the shorter one shown here. */
const RFQ_FIELDS: [string, string][] = [
    ['RFQ Number', 'RFQ Number'],
    ['RFQ Sent To', 'RFQ Sent To'],
    ['No. of Quotations', 'No. of Quotations'],
    ['Quotations Considered', 'Considered'],
    ['Basis of Recommendation', 'Basis of Rec.'],
];

/** The specs drawer under a quotation row: the server's column key and its label. */
const SPEC_COLUMNS: [string, string][] = [
    ['subtotal', 'Subtotal'],
    ['vat_rate', 'VAT %'],
    ['vat', 'VAT'],
    ['ex_stock', 'Ex Stock'],
    ['manufacturer', 'Manufacturer'],
    ['country_of_origin', 'Country of Origin'],
    ['country_of_manufacture', 'Country of Manufacture'],
    ['remarks', 'Remarks'],
    ['reason', 'Reason for Justification'],
];

const LABEL = 'text-base-content/70 text-xs font-semibold tracking-wide uppercase';

/** Every field of the section's field blocks, by the server's label. */
function fieldMap(blocks: SummaryBlock[]): Record<string, string> {
    return Object.fromEntries(
        blocks.filter((b): b is SummaryFieldsBlock => b.type === 'fields').flatMap((b) => b.items.map((item) => [item.label, item.value])),
    );
}

const present = (value: string | undefined): value is string => value !== undefined && value !== '' && value !== EMPTY;

/** A change against a price: lower is green, higher is red (the server sends "-66.15%"). */
function Variance({ value, suffix }: { value: string; suffix?: string }) {
    const n = Number.parseFloat(value);
    const tone = Number.isNaN(n) || n === 0 ? '' : n < 0 ? 'text-success' : 'text-error';

    return (
        <span className={cn('font-semibold tabular-nums', tone)}>
            {value}
            {suffix && <span className="font-medium"> {suffix}</span>}
        </span>
    );
}

function StripItem({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0 px-4 py-3 first:ps-0 max-md:ps-0">
            <dt className={LABEL}>{label}</dt>
            <dd className="mt-1 min-w-0">{children}</dd>
        </div>
    );
}

/**
 * Kyle, 2026-12-08: the Quotation Comparison on the case page's Request Details.
 * The header's RFQ Details button opens the five RFQ fields in a tinted band; a
 * four-part decision strip (recommended supplier, unit price with the tender
 * and previous prices, total incl. VAT, price variance); a six-column table
 * whose Specs button opens the rest of each row underneath; Notes on Bid in
 * one quiet footer line. Every value is the server's display text; in print
 * the band and every specs row show open.
 */
export function QuotationComparison({ blocks, heading }: { blocks: SummaryBlock[]; heading: ReactNode }) {
    const bandId = useId();
    const [rfqOpen, setRfqOpen] = useState(false);
    const [openRows, setOpenRows] = useState<Set<number>>(new Set());
    const fields = fieldMap(blocks);
    const table = blocks.find((b): b is SummaryTableBlock => b.type === 'table');

    const toggleRow = (i: number) =>
        setOpenRows((rows) => {
            const next = new Set(rows);
            if (next.has(i)) {
                next.delete(i);
            } else {
                next.add(i);
            }
            return next;
        });

    const tender = fields['Tender Price'];
    const previous = fields['Previous Price'];
    const vsTender = fields['Change Against Tender Price'];
    const vsPrevious = fields['Change Against Previous Price'];
    const showVariance = present(vsTender) || present(vsPrevious);
    const notes = fields['Notes on Bid'];

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                {heading}
                <button
                    type="button"
                    className="btn btn-sm bg-base-100 border-base-300 capitalize print:hidden"
                    aria-expanded={rfqOpen}
                    aria-controls={bandId}
                    onClick={() => setRfqOpen((open) => !open)}
                >
                    <ListChecks className="size-4" aria-hidden="true" />
                    RFQ Details
                    <ChevronDown className={cn('size-4 motion-safe:transition-transform', rfqOpen && 'rotate-180')} aria-hidden="true" />
                </button>
            </div>

            <dl
                id={bandId}
                className={cn('bg-base-200 rounded-box gap-x-6 gap-y-3 p-4 sm:grid-cols-3 xl:grid-cols-5 print:grid', rfqOpen ? 'grid' : 'hidden')}
            >
                {RFQ_FIELDS.map(([key, label]) => (
                    <div key={key} className="min-w-0">
                        <dt className={LABEL}>{label}</dt>
                        <dd className="mt-0.5 text-sm break-words whitespace-pre-line">{fields[key] ?? EMPTY}</dd>
                    </div>
                ))}
            </dl>

            <dl className={cn('divide-base-300 grid md:divide-x', showVariance ? 'md:grid-cols-4' : 'md:grid-cols-3')}>
                <StripItem label="Recommended Supplier">
                    <span className="block truncate font-semibold">{fields['Recommended Quotation'] ?? EMPTY}</span>
                </StripItem>
                <StripItem label="Unit Price">
                    <span className="font-semibold tabular-nums">{fields['Recommended Unit Price'] ?? EMPTY}</span>
                    {(present(tender) || present(previous)) && (
                        <span className="text-base-content/70 ms-2 text-xs tabular-nums">
                            {present(tender) && <>Tender {tender}</>}
                            {present(tender) && present(previous) && ' · '}
                            {present(previous) && <>Prev {previous}</>}
                        </span>
                    )}
                </StripItem>
                <StripItem label="Total Cost (Incl. VAT)">
                    <span className="font-semibold tabular-nums">{fields['Total Cost (incl. VAT)'] ?? EMPTY}</span>
                </StripItem>
                {showVariance && (
                    <StripItem label="Price Variance">
                        <span className="flex flex-wrap gap-x-3 text-sm">
                            {present(vsTender) && <Variance value={vsTender} suffix="vs. Tender" />}
                            {present(vsPrevious) && <Variance value={vsPrevious} suffix="vs. Prev" />}
                        </span>
                    </StripItem>
                )}
            </dl>

            {table &&
                (table.rows.length === 0 ? (
                    <p className="text-base-content/70 text-sm">{table.empty}</p>
                ) : (
                    <div className="border-base-300 rounded-box max-w-full overflow-x-auto border print:overflow-visible">
                        <table className="table-sm table">
                            <caption className="sr-only">{table.caption}</caption>
                            <thead>
                                <tr className="bg-secondary text-secondary-content text-xs font-semibold tracking-wide uppercase">
                                    <th scope="col">Supplier</th>
                                    <th scope="col">Recommended</th>
                                    <th scope="col" className="text-right">
                                        Qty
                                    </th>
                                    <th scope="col" className="text-right">
                                        Unit Price
                                    </th>
                                    <th scope="col" className="text-right">
                                        Total (Incl. VAT)
                                    </th>
                                    <th scope="col">Lead Time</th>
                                    <th scope="col">
                                        <span className="sr-only">Specs</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {table.rows.map((row, i) => {
                                    const c = row.cells;
                                    const open = openRows.has(i);
                                    const specsId = `${bandId}-specs-${i}`;
                                    const sub = [c.brand, c.country_of_origin].filter(present).join(' · ');

                                    return (
                                        <Fragment key={row.label}>
                                            <tr className={cn(i % 2 === 1 && 'bg-accent/30')}>
                                                <th scope="row" className="min-w-40 text-left font-normal">
                                                    <span className="block font-semibold">{c.supplier_name ?? EMPTY}</span>
                                                    {sub && <span className="text-base-content/70 block text-xs">{sub}</span>}
                                                </th>
                                                <td>
                                                    {c.recommended === 'Yes' ? (
                                                        <span className="badge badge-sm badge-secondary font-semibold">Recommended</span>
                                                    ) : (
                                                        <span className="text-base-content/50">{EMPTY}</span>
                                                    )}
                                                </td>
                                                <td className="text-right tabular-nums">{c.quantity_offered ?? EMPTY}</td>
                                                <td className="text-right tabular-nums">{c.unit_price ?? EMPTY}</td>
                                                <td className="text-right font-semibold tabular-nums">{c.total_price ?? EMPTY}</td>
                                                <td className="whitespace-nowrap">{c.lead_time_days ?? EMPTY}</td>
                                                <td className="text-right print:hidden">
                                                    <button
                                                        type="button"
                                                        className="btn btn-ghost btn-xs capitalize"
                                                        aria-expanded={open}
                                                        aria-controls={specsId}
                                                        onClick={() => toggleRow(i)}
                                                    >
                                                        Specs
                                                        <span className="sr-only"> for {c.supplier_name ?? row.label}</span>
                                                        <ChevronDown
                                                            className={cn('size-3.5 motion-safe:transition-transform', open && 'rotate-180')}
                                                            aria-hidden="true"
                                                        />
                                                    </button>
                                                </td>
                                            </tr>
                                            <tr id={specsId} className={cn('bg-base-200 print:table-row', open ? 'table-row' : 'hidden')}>
                                                <td colSpan={7}>
                                                    <dl className="grid gap-x-6 gap-y-3 py-1 sm:grid-cols-3 xl:grid-cols-5">
                                                        <div className="min-w-0">
                                                            <dt className={LABEL}>Row</dt>
                                                            <dd className="mt-0.5 text-sm">{row.label}</dd>
                                                        </div>
                                                        {SPEC_COLUMNS.map(([key, label]) => (
                                                            <div key={key} className="min-w-0">
                                                                <dt className={LABEL}>{label}</dt>
                                                                <dd className="mt-0.5 text-sm break-words whitespace-pre-line tabular-nums">
                                                                    {c[key] ?? EMPTY}
                                                                </dd>
                                                            </div>
                                                        ))}
                                                    </dl>
                                                </td>
                                            </tr>
                                        </Fragment>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                ))}

            {present(notes) && (
                <p className="text-base-content/70 border-base-300 border-t pt-3 text-sm whitespace-pre-line">
                    <span className="font-semibold">Notes on Bid:</span> {notes}
                </p>
            )}
        </div>
    );
}
