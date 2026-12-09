import { CARD, HEAD_ROW } from '@/components/requests/request-details';
import { rowLink } from '@/lib/row-link';
import { cn } from '@/lib/utils';
import { type StaffDocument } from '@/types/cases';
import { ChevronDown, Download } from 'lucide-react';
import { Fragment, useId, useState } from 'react';

const TZ = 'America/Port_of_Spain';

function formatDateTime(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString('en-TT', { timeZone: TZ, dateStyle: 'medium', timeStyle: 'short' }) : '—';
}

/**
 * Kyle, 2026-12-08 (his picture): the case page's Documents tab in the Calm
 * style of Request Details. The heading and count sit above a light card;
 * each row shows the document, its type, visibility and Download; a row click
 * (or its arrow) opens the version and upload details underneath.
 */
export function CaseDocuments({
    documents,
    downloadUrl,
    canDownload,
}: {
    documents: StaffDocument[];
    downloadUrl: (doc: StaffDocument) => string;
    /** The page's download_documents flag; each document also says whether it may be downloaded. */
    canDownload: boolean;
}) {
    const headingId = useId();
    const baseId = useId();
    const [open, setOpen] = useState<Set<string>>(new Set());

    const toggle = (id: string) =>
        setOpen((rows) => {
            const next = new Set(rows);
            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }
            return next;
        });

    const count = `${documents.length} ${documents.length === 1 ? 'Document' : 'Documents'}`;

    return (
        <section aria-labelledby={headingId} className="min-w-0 space-y-2">
            <header className="flex flex-wrap items-center justify-between gap-2">
                <h2 id={headingId} className="font-display text-xl font-semibold capitalize">
                    Documents
                </h2>
                <p className="text-base-content/70 text-sm">
                    <span className="capitalize">{count}</span>
                    {documents.length > 0 && ' · Click a row or its arrow to view the upload details.'}
                </p>
            </header>

            <div className={CARD}>
                {documents.length === 0 ? (
                    <p className="text-base-content/70 px-6 py-4 text-sm">No documents available.</p>
                ) : (
                    <div className="max-w-full overflow-x-auto print:overflow-visible">
                        <table className="table">
                            <caption className="sr-only">Documents on this case</caption>
                            <thead>
                                <tr className={HEAD_ROW}>
                                    <th scope="col" className="ps-6">
                                        Row
                                    </th>
                                    <th scope="col">Document</th>
                                    <th scope="col">Type</th>
                                    <th scope="col">Visibility</th>
                                    <th scope="col" className="text-right">
                                        Action
                                    </th>
                                    <th scope="col" className="pe-6 text-right">
                                        Details
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {documents.map((doc, i) => {
                                    const isOpen = open.has(doc.id);
                                    const detailsId = `${baseId}-doc-${i}`;

                                    return (
                                        <Fragment key={doc.id}>
                                            <tr className="border-accent/50 hover:bg-base-200/40 focus-within:bg-base-200/40 relative transition-colors">
                                                <td className="text-base-content/80 ps-6 font-mono text-sm tabular-nums">{i + 1}</td>
                                                <th scope="row" className="text-left font-semibold break-all">
                                                    {doc.display_name}
                                                </th>
                                                <td>{doc.purpose_label}</td>
                                                <td>
                                                    <span
                                                        className={cn(
                                                            'badge badge-sm font-semibold capitalize',
                                                            doc.visibility === 'Internal' ? 'badge-soft badge-neutral' : 'bg-base-200 border-accent',
                                                        )}
                                                    >
                                                        {doc.visibility}
                                                    </span>
                                                </td>
                                                <td className="text-right whitespace-nowrap">
                                                    {canDownload && doc.can_download && (
                                                        <a
                                                            href={downloadUrl(doc)}
                                                            className="btn btn-sm bg-base-100 border-accent text-secondary relative z-10 capitalize active:scale-[0.97]"
                                                        >
                                                            <Download className="size-4" aria-hidden="true" />
                                                            Download<span className="sr-only"> {doc.display_name}</span>
                                                        </a>
                                                    )}
                                                </td>
                                                <td className="pe-6 text-right print:hidden">
                                                    <button
                                                        type="button"
                                                        className={cn('btn btn-sm btn-square bg-base-100 border-accent text-secondary', rowLink)}
                                                        aria-expanded={isOpen}
                                                        aria-controls={detailsId}
                                                        aria-label={`${isOpen ? 'Hide' : 'Show'} upload details for ${doc.display_name}`}
                                                        onClick={() => toggle(doc.id)}
                                                    >
                                                        <ChevronDown
                                                            className={cn('size-4 motion-safe:transition-transform', isOpen && 'rotate-180')}
                                                            aria-hidden="true"
                                                        />
                                                    </button>
                                                </td>
                                            </tr>
                                            <tr id={detailsId} className={cn('bg-base-200/25 print:table-row', isOpen ? 'table-row' : 'hidden')}>
                                                <td colSpan={6} className="p-4">
                                                    <div className="border-accent bg-base-100 rounded-field max-w-full overflow-x-auto border">
                                                        <table className="table-sm table">
                                                            <caption className="sr-only">Upload details: {doc.display_name}</caption>
                                                            <thead>
                                                                <tr className={HEAD_ROW}>
                                                                    <th scope="col">Version</th>
                                                                    <th scope="col">Uploaded</th>
                                                                    <th scope="col">Uploaded By</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                <tr>
                                                                    <td className="tabular-nums">{doc.version}</td>
                                                                    <td className="whitespace-nowrap tabular-nums">
                                                                        {formatDateTime(doc.uploaded_at)}
                                                                    </td>
                                                                    <td>{doc.uploaded_by ?? '—'}</td>
                                                                </tr>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                </td>
                                            </tr>
                                        </Fragment>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </section>
    );
}
