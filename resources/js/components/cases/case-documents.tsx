import { HEAD_ROW } from '@/components/requests/request-details';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { type StaffDocument } from '@/types/cases';
import { Download, ExternalLink, Eye } from 'lucide-react';
import { useState } from 'react';

const TZ = 'America/Port_of_Spain';

function formatDateTime(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString('en-TT', { timeZone: TZ, dateStyle: 'medium', timeStyle: 'short' }) : '—';
}

/**
 * Kyle, 2026-12-08: the case page's Documents tab as one plain bordered table
 * (no card, heading or details drawer): Row, Document, Type, Version,
 * Uploaded, Uploaded By, Visibility and Download, all in the row, under the
 * light-blue Calm header.
 */
export function CaseDocuments({
    documents,
    downloadUrl,
    viewUrl,
    canDownload,
}: {
    documents: StaffDocument[];
    downloadUrl: (doc: StaffDocument) => string;
    /** Kyle, 2026-12-09: the file shown in the View pop-up, to read before downloading. */
    viewUrl: (doc: StaffDocument) => string;
    /** The page's download_documents flag; each document also says whether it may be downloaded. */
    canDownload: boolean;
}) {
    const [viewing, setViewing] = useState<StaffDocument | null>(null);

    if (documents.length === 0) {
        return <p className="text-base-content/70 text-sm">No documents available.</p>;
    }

    return (
        <div className="border-accent bg-base-100 rounded-box max-w-full min-w-0 overflow-x-auto border">
            <table className="table">
                <caption className="sr-only">Documents on this case</caption>
                <thead>
                    <tr className={HEAD_ROW}>
                        <th scope="col" className="ps-6">
                            Row
                        </th>
                        <th scope="col">Document</th>
                        <th scope="col">Type</th>
                        <th scope="col">Version</th>
                        <th scope="col">Uploaded</th>
                        <th scope="col">Uploaded By</th>
                        <th scope="col">Visibility</th>
                        <th scope="col" className="pe-6 text-right">
                            Action
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {documents.map((doc, i) => (
                        <tr key={doc.id} className="border-accent/50 even:bg-base-200/50 hover:bg-base-200/40 transition-colors">
                            <td className="text-base-content/80 ps-6 font-mono text-sm tabular-nums">{i + 1}</td>
                            <th scope="row" className="text-left font-semibold break-all">
                                {doc.display_name}
                            </th>
                            <td>{doc.purpose_label}</td>
                            <td className="tabular-nums">{doc.version}</td>
                            <td className="whitespace-nowrap tabular-nums">{formatDateTime(doc.uploaded_at)}</td>
                            <td>{doc.uploaded_by ?? '—'}</td>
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
                            <td className="pe-6 text-right whitespace-nowrap">
                                {canDownload && doc.can_download && (
                                    <div className="inline-flex gap-2">
                                        {doc.view_as && (
                                            <button
                                                type="button"
                                                onClick={() => setViewing(doc)}
                                                className="btn btn-sm btn-ghost text-secondary capitalize active:scale-[0.97]"
                                            >
                                                <Eye className="size-4" aria-hidden="true" />
                                                View<span className="sr-only"> {doc.display_name}</span>
                                            </button>
                                        )}
                                        <a
                                            href={downloadUrl(doc)}
                                            className="btn btn-sm bg-base-100 border-accent text-secondary capitalize active:scale-[0.97]"
                                        >
                                            <Download className="size-4" aria-hidden="true" />
                                            Download<span className="sr-only"> {doc.display_name}</span>
                                        </a>
                                    </div>
                                )}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>

            {viewing && (
                <DocumentViewer doc={viewing} viewUrl={viewUrl(viewing)} downloadUrl={downloadUrl(viewing)} onClose={() => setViewing(null)} />
            )}
        </div>
    );
}

/**
 * Kyle, 2026-12-09: the View pop-up. A PDF in the browser's own viewer (a frame of this app's signed
 * file link), an image as an image; Download and Open In New Tab (for phones that cannot show a PDF in a
 * page) in the footer.
 */
function DocumentViewer({ doc, viewUrl, downloadUrl, onClose }: { doc: StaffDocument; viewUrl: string; downloadUrl: string; onClose: () => void }) {
    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="border-t-secondary flex h-[90dvh] w-11/12 max-w-5xl flex-col gap-0 border-t-4 p-0">
                <DialogHeader className="border-accent border-b px-6 pt-5 pr-14 pb-4 text-left">
                    <DialogTitle className="break-all normal-case">{doc.display_name}</DialogTitle>
                    <DialogDescription>
                        {doc.purpose_label} · Version {doc.version}
                    </DialogDescription>
                </DialogHeader>
                <div className="bg-base-200 min-h-0 flex-1">
                    {doc.view_as === 'pdf' ? (
                        <iframe src={viewUrl} title={doc.display_name} className="size-full border-0" />
                    ) : (
                        <div className="flex size-full items-center justify-center overflow-auto p-4">
                            <img src={viewUrl} alt={doc.display_name} className="max-h-full max-w-full object-contain" />
                        </div>
                    )}
                </div>
                <DialogFooter className="border-accent border-t px-6 py-4 sm:justify-end">
                    <a href={viewUrl} target="_blank" rel="noopener noreferrer" className="btn btn-ghost btn-sm text-secondary capitalize">
                        <ExternalLink className="size-4" aria-hidden="true" />
                        Open In New Tab
                    </a>
                    <a href={downloadUrl} className="btn btn-sm bg-base-100 border-accent text-secondary capitalize">
                        <Download className="size-4" aria-hidden="true" />
                        Download
                    </a>
                    <button type="button" className="btn btn-secondary btn-sm capitalize" onClick={onClose}>
                        Close
                    </button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
