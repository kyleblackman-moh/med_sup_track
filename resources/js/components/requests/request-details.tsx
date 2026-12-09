import { StatusPill } from '@/components/ui/status-pill';
import { cn } from '@/lib/utils';
import { type StatusTone } from '@/types/cases';
import { type RequestSummaryView, type SummaryBlock, type SummaryFieldsBlock, type SummaryTableBlock } from '@/types/summary';
import { ChevronDown, NotebookText, TriangleAlert } from 'lucide-react';
import { Fragment, type ReactNode, useId, useState } from 'react';

type SummarySection = RequestSummaryView['sections'][number];

/** The server's empty value (App\Support\Display::EMPTY). */
const EMPTY = '—';

export const LABEL = 'text-base-content/70 text-xs font-semibold tracking-wide uppercase';
/** Shared with the case page's Documents tab. */
export const HEAD_ROW = 'bg-accent/45 text-base-content border-accent text-xs font-semibold tracking-wide uppercase';
export const CARD =
    'card bg-base-100 border-accent/80 border-l-secondary min-w-0 overflow-hidden border border-l-4 shadow-md print:break-inside-avoid-page';

/** Item and Tender: the reference shown as a chip beside the heading. */
const CONTRACT_REFERENCE = 'Contract Reference';
/** Item and Tender: the notes behind the Clinical & Purpose Notes button. */
const NOTE_FIELDS = ['Clinical Importance (Purpose of Drugs)', 'Purpose of Request', 'Purpose Summary'];
/** Awarded Supplier: the two totals shown beside the heading. */
const AWARD_COUNT = 'No. of Suppliers Awarded';
const AWARD_TOTAL = 'Total Cost of the Awards';
/** Orders: the two notes shown in the card's footer line. */
const ORDER_NOTES = ['Issues Affecting the Tender Qty', 'Outstanding Order Note'];

/**
 * The columns each table shows in its row, by the server's caption; the rest
 * open in the details row underneath. A table not listed here shows its first
 * five columns when it has more than six, otherwise every column and no arrow.
 */
const MAIN_COLUMNS: Record<string, string[]> = {
    'Awarded Suppliers': ['supplier_name', 'quantity_awarded', 'unit_cost', 'percentage', 'line_cost'],
    'Purchase Orders Under the Original Tender': ['supplier', 'po_number', 'quantity_ordered', 'quantity_delivered', 'delivery_status'],
    'Approved Tender Excesses': ['supplier', 'po_number', 'quantity_ordered', 'quantity_delivered', 'delivery_status'],
    'Stock Items': ['item_name', 'quantity', 'expiry_date'],
    Quotations: ['supplier_name', 'quantity_offered', 'unit_price', 'total_price', 'lead_time_days'],
};

const ROW_HINT = 'Click a row or its arrow to view the full details.';

function splitColumns(table: SummaryTableBlock) {
    const listed = MAIN_COLUMNS[table.caption];
    const main = listed ? table.columns.filter((c) => listed.includes(c.key)) : table.columns.length > 6 ? table.columns.slice(0, 5) : table.columns;
    const keys = new Set(main.map((c) => c.key));

    return { main, details: table.columns.filter((c) => !keys.has(c.key)) };
}

const isFields = (b: SummaryBlock): b is SummaryFieldsBlock => b.type === 'fields';
const isTable = (b: SummaryBlock): b is SummaryTableBlock => b.type === 'table';
const present = (value: string | undefined): value is string => value !== undefined && value !== '' && value !== EMPTY;

/** Takes the named fields out of the section's field blocks, dropping a block left empty. */
function takeFields(blocks: SummaryBlock[], labels: string[]): { taken: Record<string, string>; rest: SummaryBlock[] } {
    const taken: Record<string, string> = {};
    const rest = blocks
        .map((block) => {
            if (!isFields(block)) {
                return block;
            }
            const items = block.items.filter((item) => {
                if (labels.includes(item.label)) {
                    taken[item.label] = item.value;
                    return false;
                }
                return true;
            });
            return { ...block, items };
        })
        .filter((block) => !isFields(block) || block.items.length > 0);

    return { taken, rest };
}

/**
 * Kyle, 2026-12-08 ("Calm" spec, step 1): the case page's Request Details.
 * Each section's heading sits above a light card; fields in a three-column
 * grid with thin dividers; light-blue table headers, no stripes; every wide
 * table opens the rest of a row underneath (row click or arrow). Values,
 * labels and captions are the server's (RequestSummary); this only arranges
 * them. The review page and the print form keep RequestSummary.
 */
export function RequestDetails({ summary, idPrefix = 'details' }: { summary: RequestSummaryView; idPrefix?: string }) {
    return (
        <div className="space-y-6">
            {summary.sections.map((section) => (
                <Section key={section.key} id={`${idPrefix}-${section.key}`} section={section} />
            ))}
        </div>
    );
}

function Section({ id, section }: { id: string; section: SummarySection }) {
    const headingId = useId();
    const notesId = useId();
    const [notesOpen, setNotesOpen] = useState(false);

    const reference = takeFields(section.blocks, [CONTRACT_REFERENCE]);
    const notes = takeFields(reference.rest, NOTE_FIELDS);
    const awards = takeFields(notes.rest, [AWARD_COUNT, AWARD_TOTAL]);
    const orderNotes = takeFields(awards.rest, ORDER_NOTES);
    // Kyle, 2026-12-08 (his Calm picture): Quotation Comparison is the quotations table only;
    // the RFQ and price fields stay on the review page and the print form.
    const blocks = section.key === 'quotation_comparison' ? orderNotes.rest.filter(isTable) : orderNotes.rest;

    const chip = reference.taken[CONTRACT_REFERENCE];
    const noteValues = NOTE_FIELDS.filter((label) => label in notes.taken);
    const hasNotes = noteValues.some((label) => present(notes.taken[label]));
    const tables = blocks.filter(isTable);
    const expandable = tables.some((t) => t.rows.length > 0 && splitColumns(t).details.length > 0);
    // A table gets its own caption line when the card holds anything besides it.
    const captioned = blocks.length > 1;

    // The server's line (RequestSummary::meta), else the row hint.
    const headerNote = section.meta || (expandable && !captioned ? ROW_HINT : null);

    return (
        <section id={id} aria-labelledby={headingId} className="min-w-0 space-y-2">
            <header className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 flex-wrap items-center gap-3">
                    <h2 id={headingId} className="font-display text-xl font-semibold capitalize">
                        {section.label}
                    </h2>
                    {present(chip) && (
                        <span className="badge bg-base-200 border-base-200 font-mono text-xs">
                            {CONTRACT_REFERENCE}: {chip}
                        </span>
                    )}
                </div>
                {hasNotes ? (
                    <button
                        type="button"
                        className="btn btn-sm bg-base-100 border-accent text-secondary capitalize print:hidden"
                        aria-expanded={notesOpen}
                        aria-controls={notesId}
                        onClick={() => setNotesOpen((open) => !open)}
                    >
                        <NotebookText className="size-4" aria-hidden="true" />
                        Clinical & Purpose Notes
                        <ChevronDown className={cn('size-4 motion-safe:transition-transform', notesOpen && 'rotate-180')} aria-hidden="true" />
                    </button>
                ) : (
                    headerNote && <p className="text-base-content/70 text-sm tabular-nums">{headerNote}</p>
                )}
            </header>

            <div className={CARD}>
                {blocks.map((block, i) => (
                    <Block key={i} block={block} captioned={captioned} />
                ))}

                {noteValues.length > 0 && (
                    <div id={notesId} className={cn('border-accent/60 px-6 pb-5 print:block', notesOpen ? 'block' : 'hidden')}>
                        <dl className="bg-base-200/50 rounded-box grid gap-4 p-4 sm:grid-cols-2">
                            {noteValues.map((label, n) => (
                                <div key={label} className={cn('min-w-0', n === 0 && 'sm:col-span-2')}>
                                    <dt className={LABEL}>{label}</dt>
                                    <dd
                                        className={cn(
                                            'mt-1 text-sm break-words whitespace-pre-line',
                                            !present(notes.taken[label]) && 'text-base-content/60',
                                        )}
                                    >
                                        {notes.taken[label]}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </div>
                )}

                {Object.keys(orderNotes.taken).length > 0 && (
                    <footer className="bg-base-200/40 border-accent/60 border-t px-6 py-2">
                        <p className="text-base-content/70 text-sm">
                            {ORDER_NOTES.filter((label) => label in orderNotes.taken).map((label, n) => (
                                <Fragment key={label}>
                                    {n > 0 && ' · '}
                                    <span className="font-semibold">{label}:</span> {orderNotes.taken[label]}
                                </Fragment>
                            ))}
                        </p>
                    </footer>
                )}
            </div>
        </section>
    );
}

function Block({ block, captioned }: { block: SummaryBlock; captioned: boolean }) {
    if (block.type === 'fields') {
        return <FieldGrid items={block.items} />;
    }

    if (block.type === 'warning') {
        return (
            <div role="status" className="alert alert-warning alert-soft border-accent/60 items-start rounded-none border-0 border-t px-6 text-sm">
                <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <div className="space-y-1">
                    <p className="font-semibold">{block.title}</p>
                    <ul className="space-y-0.5">
                        {block.lines.map((line) => (
                            <li key={line}>{line}</li>
                        ))}
                    </ul>
                </div>
            </div>
        );
    }

    return <DetailTable table={block} captioned={captioned} />;
}

/** Three columns with thin light-blue dividers between them; an empty value is muted. */
function FieldGrid({ items }: { items: { label: string; value: string }[] }) {
    return (
        <dl className="border-accent/60 grid gap-y-4 border-b px-6 py-5 last:border-b-0 sm:grid-cols-3">
            {items.map((item) => (
                <div key={item.label} className="border-accent/60 min-w-0 sm:px-4 sm:not-nth-[3n]:border-r sm:nth-[3n+1]:ps-0">
                    <dt className={LABEL}>{item.label}</dt>
                    <dd className={cn('mt-1 text-sm break-words whitespace-pre-line tabular-nums', !present(item.value) && 'text-base-content/60')}>
                        {item.value}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

function DetailTable({ table, captioned }: { table: SummaryTableBlock; captioned: boolean }) {
    const baseId = useId();
    const [open, setOpen] = useState<Set<number>>(new Set());
    const { main, details } = splitColumns(table);
    const expandable = details.length > 0 && table.rows.length > 0;

    const toggle = (i: number) =>
        setOpen((rows) => {
            const next = new Set(rows);
            if (next.has(i)) {
                next.delete(i);
            } else {
                next.add(i);
            }
            return next;
        });

    return (
        <div className="border-accent/60 min-w-0 border-b last:border-b-0">
            {captioned && (
                <div className="bg-base-200/40 border-accent/60 flex flex-wrap items-center justify-between gap-2 border-b px-6 py-2">
                    <h3 className="text-sm font-semibold capitalize">{table.caption}</h3>
                    {expandable && <p className="text-base-content/70 text-sm">{ROW_HINT}</p>}
                </div>
            )}
            {table.empty !== null ? (
                <p className="text-base-content/70 px-6 py-4 text-sm">{table.empty}</p>
            ) : (
                <div className="max-w-full overflow-x-auto print:overflow-visible">
                    <table className="table">
                        <caption className="sr-only">{table.caption}</caption>
                        <thead>
                            <tr className={HEAD_ROW}>
                                <th scope="col" className="ps-6">
                                    Row
                                </th>
                                {main.map((column) => (
                                    <th key={column.key} scope="col" className="whitespace-nowrap">
                                        {column.label}
                                    </th>
                                ))}
                                {expandable && (
                                    <th scope="col" className="pe-6 text-right">
                                        Details
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody>
                            {table.rows.map((row, i) => {
                                const isOpen = open.has(i);
                                const detailsId = `${baseId}-row-${i}`;
                                const name = row.cells[main[0]?.key] ?? row.label;

                                return (
                                    <Fragment key={row.label}>
                                        <tr
                                            className={cn(
                                                'border-accent/50',
                                                expandable && 'hover:bg-base-200/40 focus-within:bg-base-200/40 cursor-pointer transition-colors',
                                            )}
                                            // Kyle, 2026-12-08: a click anywhere on the row opens its details (the arrow is the keyboard control).
                                            onClick={expandable ? () => toggle(i) : undefined}
                                        >
                                            <td className="text-base-content/80 ps-6 font-mono text-sm tabular-nums">{i + 1}</td>
                                            {main.map((column, c) =>
                                                c === 0 ? (
                                                    <th key={column.key} scope="row" className="text-left font-semibold whitespace-nowrap">
                                                        {row.cells[column.key]}
                                                    </th>
                                                ) : (
                                                    <td key={column.key} className="tabular-nums">
                                                        <Cell value={row.cells[column.key]} tone={row.tones?.[column.key]} />
                                                    </td>
                                                ),
                                            )}
                                            {expandable && (
                                                <td className="pe-6 text-right print:hidden">
                                                    <button
                                                        type="button"
                                                        className="btn btn-sm btn-square bg-base-100 border-accent text-secondary"
                                                        aria-expanded={isOpen}
                                                        aria-controls={detailsId}
                                                        aria-label={`${isOpen ? 'Hide' : 'Show'} details for ${name}`}
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            toggle(i);
                                                        }}
                                                    >
                                                        <ChevronDown
                                                            className={cn('size-4 motion-safe:transition-transform', isOpen && 'rotate-180')}
                                                            aria-hidden="true"
                                                        />
                                                    </button>
                                                </td>
                                            )}
                                        </tr>
                                        {expandable && (
                                            <tr id={detailsId} className={cn('bg-base-200/25 print:table-row', isOpen ? 'table-row' : 'hidden')}>
                                                <td colSpan={main.length + 2} className="p-4">
                                                    <DetailsTable
                                                        caption={`Details: ${name}`}
                                                        columns={details}
                                                        cells={row.cells}
                                                        tones={row.tones}
                                                    />
                                                </td>
                                            </tr>
                                        )}
                                    </Fragment>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}

function DetailsTable({
    caption,
    columns,
    cells,
    tones,
}: {
    caption: string;
    columns: { key: string; label: string }[];
    cells: Record<string, string>;
    tones?: Record<string, StatusTone>;
}): ReactNode {
    return (
        <div className="border-accent bg-base-100 rounded-field max-w-full overflow-x-auto border">
            <table className="table-sm table">
                <caption className="sr-only">{caption}</caption>
                <thead>
                    <tr className={HEAD_ROW}>
                        {columns.map((column) => (
                            <th key={column.key} scope="col" className="whitespace-nowrap">
                                {column.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        {columns.map((column) => (
                            <td key={column.key} className="break-words whitespace-pre-line tabular-nums">
                                <Cell value={cells[column.key]} tone={tones?.[column.key]} />
                            </td>
                        ))}
                    </tr>
                </tbody>
            </table>
        </div>
    );
}

/** A cell the server gave a tone (delivery status, days to expiry) shows as a status badge. */
function Cell({ value, tone }: { value: string | undefined; tone?: StatusTone }) {
    return tone && value ? <StatusPill label={value} tone={tone} /> : <>{value}</>;
}
