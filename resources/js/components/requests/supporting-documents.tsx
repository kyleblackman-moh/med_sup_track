import InputError from '@/components/input-error';
import { UploadProgress } from '@/components/requests/upload-progress';
import { useDocumentUploads, type UploadItem } from '@/components/requests/use-document-uploads';
import { type DocumentGroup, type RequestDocument, type UploadRules } from '@/types/requests';
import { router, usePage } from '@inertiajs/react';
import { CircleAlert, CircleCheck, FileText, LoaderCircle, RotateCw, Upload, X } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';

interface Props {
    caseId: string;
    groups: DocumentGroup[];
    rules?: UploadRules;
    /** Read-only lists (Show page): no upload, replace or remove. */
    readOnly?: boolean;
    /** Props reloaded while a file is being scanned (the AD_HOC page reloads its sections). */
    reloadProps?: string[];
    /** Inside a page section that already has its own heading (AD_HOC form): no h2 of its own. */
    embedded?: boolean;
    /** The list's name, when a page has more than one (its heading and caption). */
    title?: string;
    /** The heading's id; unique on the page. */
    headingId?: string;
}

/** What a file's scan state reads as. "Ready" only once the server says the scan is clean (fail-closed). */
const STATUS_TEXT: Record<RequestDocument['status_label'], string> = {
    Scanning: 'Checking',
    Ready: 'Ready',
    Rejected: 'Not accepted',
};

const REJECTED_TEXT = "This file didn't pass the virus check. Choose another file to replace it.";

export function formatSize(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(0)} KB`;
    }

    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/**
 * FORM-COMPACT-1 (3): supporting documents as a grid of compact cells, one
 * per category the server lists (Kyle, 2026-11-29: four across once the card
 * is 56rem wide, so Bids, Regulatory Documents, Evidence and Additional
 * Documents share one row; two across from 32rem; one below), each with its label, a "Choose File" button and its files. The
 * server decides what is listed and allowed (can_* flags) and validates
 * every upload; this only sends requests through Inertia. While anything is
 * being checked, the documents props are reloaded every 5 seconds, except
 * while files are being sent.
 */
export function SupportingDocuments({
    caseId,
    groups,
    rules,
    readOnly = false,
    reloadProps = ['documents', 'readiness'],
    embedded = false,
    title = 'Supporting Documents',
    headingId = 'documents-heading',
}: Props) {
    const checking = groups.some((group) => group.documents.some((doc) => doc.status_label === 'Scanning'));
    const reloadKey = reloadProps.join(','); // a stable dependency (the default array is new on every render)
    const [busyCells, setBusyCells] = useState(0);
    const uploading = busyCells > 0;

    useEffect(() => {
        if (!checking || uploading) {
            return;
        }
        const timer = window.setInterval(() => router.reload({ only: reloadKey.split(',') }), 5000);

        return () => window.clearInterval(timer);
    }, [checking, uploading, reloadKey]);

    return (
        <section aria-labelledby={headingId} className="grid gap-3">
            <div>
                <h2 id={headingId} className={embedded ? 'sr-only' : 'text-lg font-semibold capitalize'}>
                    {title}
                </h2>
                {!readOnly && rules && (
                    <p className="text-base-content/70 text-helper">PDF only, up to {Math.round(rules.max_size_kb / 1024)} MB each.</p>
                )}
            </div>

            {/* Kyle, 2026-12-09: one row per document type, Row first; the table scrolls inside its box on a phone. */}
            <div className="border-accent rounded-box max-w-full overflow-x-auto border">
                <table className="table-sm table">
                    <caption className="sr-only">{title}</caption>
                    <thead>
                        <tr className="bg-accent/45 text-base-content border-accent text-xs font-semibold tracking-wide uppercase">
                            <th scope="col" className="w-16">
                                Row
                            </th>
                            <th scope="col">Document Type</th>
                            <th scope="col">File Name</th>
                            <th scope="col" className="w-28">
                                Status
                            </th>
                            <th scope="col" className="w-40 text-end">
                                Actions
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {groups.map((group, index) => (
                            <DocumentCell
                                key={group.purpose}
                                row={index + 1}
                                caseId={caseId}
                                group={group}
                                rules={rules}
                                readOnly={readOnly || group.read_only === true}
                                reloadProps={reloadProps}
                                onBusyChange={(busy) => setBusyCells((n) => Math.max(0, n + (busy ? 1 : -1)))}
                            />
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

interface DocumentCellProps {
    /** Its row number in the table (1-based). */
    row: number;
    caseId: string;
    group: DocumentGroup;
    rules?: UploadRules;
    readOnly: boolean;
    reloadProps: string[];
    onBusyChange: (busy: boolean) => void;
}

/**
 * One category. Choosing files starts their upload (no Upload button). Each
 * file shows its progress, then "Checking" while the server scans it, then
 * "Ready", or a friendly failure with Retry. Changes are announced politely.
 */
function DocumentCell({ row, caseId, group, rules, readOnly, reloadProps, onBusyChange }: DocumentCellProps) {
    const uploads = useDocumentUploads({
        caseId,
        purpose: group.purpose,
        maxBytes: (rules?.max_size_kb ?? 25600) * 1024,
        reloadProps,
        onBusyChange,
    });
    const inputRef = useRef<HTMLInputElement>(null);
    // What the next files chosen are for: a new version of a document, and a failed attempt they take over from.
    const choosing = useRef<{ replaces: RequestDocument | null; retryKey: string | null }>({ replaces: null, retryKey: null });
    const [note, setNote] = useState<string | null>(null);
    const titleId = `upload-${group.purpose}-title`;
    const hintId = `upload-${group.purpose}-hint`;
    const canUpload = !readOnly && (group.documents.length === 0 || group.documents.some((doc) => doc.can_replace));
    const { setAnnouncement } = uploads;

    // Announce a file the server has finished checking (Checking to Ready or Not accepted).
    const seen = useRef(new Map(group.documents.map((doc) => [doc.id, doc.status_label])));
    useEffect(() => {
        const changed = group.documents.filter((doc) => seen.current.get(doc.id) === 'Scanning' && doc.status_label !== 'Scanning');
        seen.current = new Map(group.documents.map((doc) => [doc.id, doc.status_label]));
        if (changed.length > 0) {
            setAnnouncement(
                changed
                    .map((doc) => (doc.status_label === 'Ready' ? `${doc.display_name} is ready.` : `${doc.display_name}: ${REJECTED_TEXT}`))
                    .join(' '),
            );
        }
    }, [group.documents, setAnnouncement]);

    const open = (replaces: RequestDocument | null, retryKey: string | null = null) => {
        choosing.current = { replaces, retryKey };
        if (inputRef.current) {
            inputRef.current.multiple = replaces === null; // a new version is one file
            inputRef.current.click();
        }
    };

    const onChosen = (files: File[]) => {
        const { replaces, retryKey } = choosing.current;
        choosing.current = { replaces: null, retryKey: null };
        if (files.length === 0) {
            return;
        }
        if (retryKey) {
            uploads.dismiss(retryKey);
        }
        setNote(uploads.choose(replaces ? files.slice(0, 1) : files, replaces, group.documents));
    };

    const retry = (item: UploadItem) => {
        if (item.state.kind === 'failed' && item.state.resend) {
            uploads.resend(item.key);
        } else {
            open(item.replaces, item.key);
        }
    };

    const nothing = uploads.items.length === 0 && group.documents.length === 0;

    return (
        // Kyle, 2026-12-09: alternate rows shaded.
        <tr className="border-accent even:bg-base-200/50 align-top">
            <td className="text-base-content/70 tabular-nums">{row}</td>
            <th scope="row" className="min-w-48 font-normal">
                <span id={titleId} className="block text-sm leading-snug font-semibold capitalize">
                    {group.label}
                </span>
                {/* Kyle, 2026-12-08: the category's description shows under its heading. */}
                {group.hint && (
                    <span id={hintId} className="text-base-content/70 text-helper block">
                        {group.hint}
                    </span>
                )}
            </th>
            <td className="min-w-56">
                {nothing ? (
                    <p className="text-base-content/60 text-sm">No file attached.</p>
                ) : (
                    <ul className="grid gap-2" aria-label={`Files: ${group.label}`}>
                        {uploads.items.map((item) => (
                            <UploadRow key={item.key} item={item} onRetry={() => retry(item)} onDismiss={() => uploads.dismiss(item.key)} />
                        ))}
                        {group.documents.map((doc) => (
                            <DocumentRow key={doc.id} caseId={caseId} doc={doc} readOnly={readOnly} onReplace={() => open(doc)} />
                        ))}
                    </ul>
                )}
                {note && <p className="text-base-content/70 text-helper mt-1">{note}</p>}
            </td>
            <td>
                {group.is_required ? (
                    <span className="badge badge-sm badge-soft badge-warning capitalize">Required</span>
                ) : (
                    <span className="badge badge-sm badge-ghost text-base-content/70 capitalize">Optional</span>
                )}
            </td>
            <td className="text-end">
                {canUpload && (
                    <>
                        {/* The hidden input is the real file control; the button opens it. */}
                        <input
                            ref={inputRef}
                            id={`upload-${group.purpose}`}
                            type="file"
                            multiple
                            accept="application/pdf,.pdf"
                            aria-label={`Choose files for ${group.label}`}
                            className="sr-only"
                            tabIndex={-1}
                            aria-hidden
                            onChange={(e) => {
                                onChosen(Array.from(e.target.files ?? []));
                                e.target.value = ''; // so choosing the same file again fires onChange
                            }}
                        />
                        <button
                            type="button"
                            className="btn btn-sm btn-outline btn-secondary capitalize"
                            aria-describedby={group.hint ? hintId : undefined}
                            onClick={() => open(null)}
                        >
                            <Upload className="size-4" aria-hidden />
                            Choose File<span className="sr-only"> for {group.label}</span>
                        </button>
                    </>
                )}
                <p aria-live="polite" className="sr-only">
                    {uploads.announcement}
                </p>
            </td>
        </tr>
    );
}

/** A file name on one line, cut with an ellipsis; the whole name in the tooltip (and always to screen readers). */
function FileName({ name, meta }: { name: string; meta?: string }) {
    return (
        <div className="grid min-w-0 gap-0.5">
            <p className="flex min-w-0 items-center gap-2 text-sm font-medium">
                <FileText aria-hidden="true" className="text-base-content/60 size-4 shrink-0" />
                <span className="min-w-0 truncate" title={name}>
                    {name}
                </span>
            </p>
            {meta && <p className="text-base-content/70 text-helper truncate pl-6 tabular-nums">{meta}</p>}
        </div>
    );
}

/** A friendly failure line (icon and text; never only colour). */
function Failure({ children }: { children: string }) {
    return (
        <p className="text-error text-helper flex items-start gap-1.5">
            <CircleAlert aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
            <span className="min-w-0 break-words">{children}</span>
        </p>
    );
}

function UploadRow({ item, onRetry, onDismiss }: { item: UploadItem; onRetry: () => void; onDismiss: () => void }) {
    const { state } = item;

    return (
        <li className="border-base-300 bg-base-100 rounded-field grid gap-1.5 border px-3 py-2">
            <FileName name={item.file.name} meta={item.replaces ? `Replaces ${item.replaces.display_name}` : undefined} />
            {state.kind === 'waiting' && <p className="text-base-content/70 text-helper">Waiting to upload</p>}
            {state.kind === 'uploading' && <UploadProgress name={item.file.name} percent={state.percent} />}
            {state.kind === 'failed' && (
                <>
                    <Failure>{state.message}</Failure>
                    <div className="flex flex-wrap items-center gap-1 [&_.btn]:capitalize">
                        <button type="button" className="btn btn-sm btn-ghost" onClick={onDismiss}>
                            <X className="size-4" aria-hidden />
                            Dismiss<span className="sr-only"> {item.file.name}</span>
                        </button>
                        <button type="button" className="btn btn-sm" onClick={onRetry}>
                            <RotateCw className="size-4" aria-hidden />
                            Retry<span className="sr-only"> {item.file.name}</span>
                        </button>
                    </div>
                </>
            )}
        </li>
    );
}

function ScanState({ status }: { status: RequestDocument['status_label'] }) {
    const text = STATUS_TEXT[status];

    if (status === 'Ready') {
        return (
            <span className="text-success text-helper inline-flex items-center gap-1.5 font-medium">
                <CircleCheck aria-hidden="true" className="size-4 shrink-0" />
                {text}
            </span>
        );
    }
    if (status === 'Rejected') {
        return (
            <span className="text-error text-helper inline-flex items-center gap-1.5 font-medium">
                <CircleAlert aria-hidden="true" className="size-4 shrink-0" />
                {text}
            </span>
        );
    }

    return (
        <span className="text-base-content/70 text-helper inline-flex items-center gap-1.5 font-medium">
            <LoaderCircle aria-hidden="true" className="size-4 shrink-0 motion-safe:animate-spin" />
            {text}
        </span>
    );
}

function DocumentRow({ caseId, doc, readOnly, onReplace }: { caseId: string; doc: RequestDocument; readOnly: boolean; onReplace: () => void }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [confirming, setConfirming] = useState(false);
    const [reason, setReason] = useState('');
    const reasonId = `withdraw-${doc.id}`;
    const rejected = doc.status_label === 'Rejected';

    // The reason is optional (slice F1): the server accepts a removal without one.
    const withdraw = (e: FormEvent) => {
        e.preventDefault();
        router.post(
            route('requests.documents.withdraw', [caseId, doc.id]),
            { reason: reason.trim() === '' ? null : reason },
            { preserveScroll: true, onSuccess: () => setConfirming(false) },
        );
    };

    return (
        <li className="border-base-300 bg-base-100 rounded-field grid gap-1.5 border px-3 py-2">
            <FileName name={doc.display_name} meta={`Version ${doc.version} · ${formatSize(doc.size_bytes)}`} />
            <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1">
                <ScanState status={doc.status_label} />
                <div className="flex flex-wrap items-center gap-1 [&_.btn]:capitalize">
                    {doc.can_download && (
                        <a
                            href={route('documents.download', doc.id)}
                            className="link link-primary rounded-field focus-visible:outline-primary inline-flex min-h-8 items-center px-2 text-sm font-medium capitalize focus-visible:outline-2 focus-visible:outline-offset-2"
                        >
                            Download<span className="sr-only"> {doc.display_name}</span>
                        </a>
                    )}
                    {!readOnly && doc.can_replace && !rejected && (
                        <button type="button" className="btn btn-sm btn-ghost" onClick={onReplace}>
                            Replace<span className="sr-only"> {doc.display_name}</span>
                        </button>
                    )}
                    {!readOnly && doc.can_withdraw && !confirming && (
                        <button type="button" className="btn btn-sm btn-ghost" onClick={() => setConfirming(true)}>
                            Remove<span className="sr-only"> {doc.display_name}</span>
                        </button>
                    )}
                </div>
            </div>

            {rejected && (
                <>
                    <Failure>{REJECTED_TEXT}</Failure>
                    {!readOnly && doc.can_replace && (
                        <div>
                            <button type="button" className="btn btn-sm capitalize" onClick={onReplace}>
                                <RotateCw className="size-4" aria-hidden />
                                Retry<span className="sr-only">: choose a file to replace {doc.display_name}</span>
                            </button>
                        </div>
                    )}
                </>
            )}

            {confirming && (
                <form onSubmit={withdraw} className="border-base-300 mt-1 grid gap-2 border-t pt-2">
                    <label id={`${reasonId}-label`} htmlFor={reasonId} className="label text-base-content text-sm font-medium whitespace-normal">
                        Why are you removing this file?
                    </label>
                    <textarea
                        id={reasonId}
                        aria-labelledby={`${reasonId}-label`}
                        maxLength={500}
                        rows={2}
                        className="textarea textarea-sm w-full"
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                    />
                    <InputError message={errors.reason ?? errors.document} />
                    <div className="flex flex-wrap justify-end gap-2 [&_.btn]:capitalize">
                        <button type="button" className="btn btn-sm btn-ghost" onClick={() => setConfirming(false)}>
                            Cancel
                        </button>
                        <button type="submit" className="btn btn-sm btn-error">
                            Remove File
                        </button>
                    </div>
                </form>
            )}
        </li>
    );
}
