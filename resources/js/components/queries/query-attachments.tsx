import InputError from '@/components/input-error';
import { cn } from '@/lib/utils';
import { type QueryAttachment } from '@/types/cases';
import { Paperclip, X } from 'lucide-react';
import { useState } from 'react';

/** QueryService::ATTACHMENTS_MAX. */
export const ATTACHMENTS_MAX = 5;

/** The messages of the `attachments` and `attachments.N` errors, in order. */
export function attachmentErrors(errors: Record<string, string>): string[] {
    return Object.entries(errors)
        .filter(([key]) => key === 'attachments' || key.startsWith('attachments.'))
        .map(([, message]) => message);
}

/**
 * Kyle, 2026-12-16: the files sent with a query message. A file opens once it
 * has been checked; until then (and if it was refused) its uploader sees it
 * with the server's status and no link. All text is from the server.
 */
export function QueryAttachmentList({ attachments }: { attachments: QueryAttachment[] }) {
    if (attachments.length === 0) {
        return null;
    }

    return (
        <ul className="mt-2 flex flex-wrap gap-2" aria-label="Attachments">
            {attachments.map((a) => (
                <li
                    key={a.id}
                    className="border-base-300 bg-base-100 rounded-box flex max-w-full min-w-0 items-center gap-1.5 border px-2 py-1 text-xs"
                >
                    <Paperclip className="text-base-content/70 size-3.5 shrink-0" aria-hidden="true" />
                    {a.url ? (
                        <a href={a.url} className="link link-hover min-w-0 truncate font-medium" download>
                            {a.name}
                        </a>
                    ) : (
                        <span className="min-w-0 truncate font-medium">{a.name}</span>
                    )}
                    <span className="text-base-content/70 shrink-0 tabular-nums">{a.size_label}</span>
                    {a.status_label && <span className="badge badge-soft badge-sm shrink-0">{a.status_label}</span>}
                </li>
            ))}
        </ul>
    );
}

/**
 * Kyle, 2026-12-16: "Attach Files" for a query message (the raise and every
 * reply, on either side). Up to ATTACHMENTS_MAX files; each chosen file can be
 * taken off again, and files past the limit are named as not added. PDF only,
 * as for any upload: the server checks the type, the size and the content, and
 * scans each file. The label is the button; the input inside it takes the focus.
 */
export function AttachmentPicker({
    id,
    files,
    onChange,
    errors,
    disabled,
}: {
    id: string;
    files: File[];
    onChange: (files: File[]) => void;
    errors: string[];
    disabled?: boolean;
}) {
    const [leftOut, setLeftOut] = useState(0);
    const off = disabled || files.length >= ATTACHMENTS_MAX;

    return (
        <div className="min-w-0 space-y-1.5">
            <div className="flex flex-wrap items-center gap-2">
                <label
                    htmlFor={id}
                    className={cn(
                        'btn btn-ghost btn-sm has-focus-visible:ring-ring capitalize has-focus-visible:ring-2 max-md:h-11',
                        off && 'btn-disabled',
                    )}
                >
                    <input
                        id={id}
                        type="file"
                        multiple
                        accept="application/pdf,.pdf"
                        className="sr-only"
                        disabled={off}
                        aria-describedby={`${id}-hint ${id}-error`}
                        onChange={(e) => {
                            const all = [...files, ...Array.from(e.target.files ?? [])];
                            setLeftOut(Math.max(0, all.length - ATTACHMENTS_MAX));
                            onChange(all.slice(0, ATTACHMENTS_MAX));
                            e.target.value = ''; // so choosing the same file again fires onChange
                        }}
                    />
                    <Paperclip className="size-4" aria-hidden="true" />
                    Attach Files
                </label>
                <span id={`${id}-hint`} className="text-base-content/70 text-helper">
                    Optional. Up to {ATTACHMENTS_MAX} PDF files.
                </span>
            </div>
            <p role="status" className="text-helper empty:hidden">
                {leftOut > 0 &&
                    files.length > 0 &&
                    `${leftOut === 1 ? '1 file was' : `${leftOut} files were`} not added. The limit is ${ATTACHMENTS_MAX}.`}
            </p>
            {files.length > 0 && (
                <ul className="flex flex-wrap gap-2" aria-label="Files to send">
                    {files.map((file, i) => (
                        <li
                            key={`${file.name}-${i}`}
                            className="border-base-300 bg-base-100 rounded-box flex max-w-full min-w-0 items-center gap-1 border py-0.5 ps-2 text-xs"
                        >
                            <span className="min-w-0 truncate">{file.name}</span>
                            <button
                                type="button"
                                className="btn btn-ghost btn-xs btn-square max-md:size-11"
                                disabled={disabled}
                                aria-label={`Remove ${file.name}`}
                                onClick={() => {
                                    setLeftOut(0);
                                    onChange(files.filter((_, j) => j !== i));
                                }}
                            >
                                <X className="size-3.5" aria-hidden="true" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <div id={`${id}-error`}>
                {errors.map((message) => (
                    <InputError key={message} message={message} />
                ))}
            </div>
        </div>
    );
}
