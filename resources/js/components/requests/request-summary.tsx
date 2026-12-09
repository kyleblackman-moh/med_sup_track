import { QuotationComparison } from '@/components/requests/quotation-comparison';
import { type RequestSummaryView, type SummaryBlock } from '@/types/summary';
import { TriangleAlert } from 'lucide-react';
import { useId } from 'react';

type SummarySection = RequestSummaryView['sections'][number];

/**
 * V2-3: the ONE read-only request summary, shown by the Review step, the
 * vendor's request page and the staff case page. Sections, numbering, labels
 * and every value come from the server (RequestSummary): this only lays them
 * out. Stacked bordered cards (Blueprint, flat), definition lists and compact
 * read-only tables; no inputs. Print-friendly: nothing sticky, and tables wrap
 * instead of overflowing the page.
 */
export function RequestSummary({
    summary,
    idPrefix = 'summary',
    compactQuotations = false,
}: {
    summary: RequestSummaryView;
    idPrefix?: string;
    /** Kyle, 2026-12-08: the case page's Request Details shows the Quotation Comparison as a decision view. */
    compactQuotations?: boolean;
}) {
    return (
        <div className="space-y-4">
            {summary.sections.map((section) => (
                <Section key={section.key} id={`${idPrefix}-${section.key}`} section={section} compactQuotations={compactQuotations} />
            ))}
        </div>
    );
}

function Section({ id, section, compactQuotations }: { id: string; section: SummarySection; compactQuotations: boolean }) {
    const headingId = useId();
    const heading = (
        <h2 id={headingId} className="font-display card-title text-xl font-semibold capitalize">
            {`${section.number}. ${section.label}`}
        </h2>
    );

    if (compactQuotations && section.key === 'quotation_comparison') {
        return (
            <section
                id={id}
                aria-labelledby={headingId}
                className="card bg-base-100 border-base-300 border-l-secondary min-w-0 border border-l-4 shadow-lg print:break-inside-avoid-page"
            >
                <div className="card-body min-w-0 p-4 md:p-5">
                    <QuotationComparison blocks={section.blocks} heading={heading} />
                </div>
            </section>
        );
    }

    return (
        <section
            id={id}
            aria-labelledby={headingId}
            className="card bg-base-100 border-base-300 border-l-secondary min-w-0 border border-l-4 shadow-lg print:break-inside-avoid-page"
        >
            <div className="card-body min-w-0 gap-4 p-4 md:p-5">
                {heading}
                <div className="space-y-5">
                    {section.blocks.map((block, i) => (
                        <Block key={i} block={block} />
                    ))}
                </div>
            </div>
        </section>
    );
}

function Block({ block }: { block: SummaryBlock }) {
    if (block.type === 'fields') {
        // Kyle, 2026-12-08 (his spec, "Field list"): a light-blue rule before each field.
        return (
            <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2 xl:grid-cols-3">
                {block.items.map((item) => (
                    <div key={item.label} className="border-base-300 min-w-0 border-l-2 pl-2">
                        <dt className="text-base-content/70 text-xs font-semibold tracking-wide uppercase">{item.label}</dt>
                        <dd className="mt-0.5 text-sm break-words whitespace-pre-line tabular-nums">{item.value}</dd>
                    </div>
                ))}
            </dl>
        );
    }

    if (block.type === 'warning') {
        return (
            <div className="alert alert-warning alert-soft items-start text-sm">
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

    return (
        <div className="min-w-0 space-y-2">
            <h3 className="text-sm font-semibold capitalize">{block.caption}</h3>
            {block.empty !== null ? (
                <p className="text-base-content/70 text-sm">{block.empty}</p>
            ) : (
                // A wide table scrolls inside its own bordered box on screen; in print it wraps.
                <div className="border-base-300 rounded-box max-w-full overflow-x-auto border print:overflow-visible">
                    <table className="table-sm table text-[13px]">
                        <caption className="sr-only">{block.caption}</caption>
                        <thead>
                            <tr className="bg-secondary text-secondary-content text-xs font-semibold tracking-wide uppercase">
                                <th scope="col" className="whitespace-nowrap">
                                    <span className="sr-only">Row</span>
                                </th>
                                {block.columns.map((column) => (
                                    <th key={column.key} scope="col">
                                        {column.label}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {block.rows.map((row) => (
                                <tr key={row.label} className="even:bg-accent/30">
                                    <th scope="row" className="text-left font-medium whitespace-nowrap">
                                        {row.label}
                                    </th>
                                    {block.columns.map((column) => (
                                        <td key={column.key} className="break-words tabular-nums">
                                            {row.cells[column.key]}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
