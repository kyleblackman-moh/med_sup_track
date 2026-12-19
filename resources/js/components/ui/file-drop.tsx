import InputError from '@/components/input-error';
import { formatSize } from '@/components/requests/supporting-documents';

import { cn } from '@/lib/utils';
import { FileText, Upload } from 'lucide-react';
import { type DragEvent, useEffect, useState } from 'react';

const isPdf = (file: File) => file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf');

/**
 * Kyle, 2026-12-11: one PDF, dropped on the box or chosen with a click or the
 * keyboard (the real file input is inside it). The server checks the file again.
 */
export function FileDrop({
    id,
    label,
    file,
    onFile,
    hint,
    error,
}: {
    id: string;
    label: string;
    file: File | null;
    onFile: (file: File) => void;
    /** What may be chosen ("PDF only, up to 20 MB."). */
    hint: string;
    error?: string;
}) {
    const [over, setOver] = useState(false);
    const [refused, setRefused] = useState<string | undefined>();

    // A file dropped beside the box would otherwise open in the browser and lose the form.
    useEffect(() => {
        const stop = (e: globalThis.DragEvent) => e.preventDefault();
        window.addEventListener('dragover', stop);
        window.addEventListener('drop', stop);
        return () => {
            window.removeEventListener('dragover', stop);
            window.removeEventListener('drop', stop);
        };
    }, []);

    const take = (files: FileList | null) => {
        if (!files || files.length === 0) {
            return; // the picker was closed: keep the file already chosen
        }
        if (files.length > 1) {
            setRefused('Add one file only.');
            return;
        }
        if (!isPdf(files[0])) {
            setRefused('This is not a PDF. Add a PDF file.');
            return;
        }
        setRefused(undefined);
        onFile(files[0]);
    };

    const drop = (e: DragEvent) => {
        e.preventDefault();
        setOver(false);
        take(e.dataTransfer.files);
    };

    const message = refused ?? error;

    return (
        <div className="grid min-w-0 gap-1.5">
            <span id={`${id}-label`} className="text-sm font-medium capitalize">
                {label}
            </span>
            <label
                htmlFor={id}
                onDragOver={(e) => {
                    e.preventDefault();
                    setOver(true);
                }}
                onDragLeave={(e) => {
                    if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOver(false);
                }}
                onDrop={drop}
                className={cn(
                    'rounded-box has-focus-visible:ring-ring flex min-w-0 cursor-pointer flex-col items-center gap-2 border-2 border-dashed px-4 py-6 text-center text-sm has-focus-visible:ring-2 motion-safe:transition-colors',
                    over ? 'border-primary bg-primary/5' : message ? 'border-error' : 'border-base-300 hover:border-primary hover:bg-base-200/50',
                )}
            >
                <input
                    id={id}
                    type="file"
                    accept="application/pdf,.pdf"
                    aria-labelledby={`${id}-label`}
                    aria-describedby={`${id}-hint ${id}-error`}
                    aria-required="true"
                    aria-invalid={message ? true : undefined}
                    className="sr-only"
                    onChange={(e) => {
                        take(e.target.files);
                        e.target.value = ''; // so choosing the same file again fires onChange
                    }}
                />
                {file ? (
                    <FileText className="text-primary size-6 shrink-0" aria-hidden="true" />
                ) : (
                    <Upload className="text-primary size-6 shrink-0" aria-hidden="true" />
                )}
                <span id={`${id}-hint`} aria-live="polite" className="grid w-full min-w-0 gap-0.5">
                    {file ? (
                        <>
                            <span className="truncate font-semibold" title={file.name}>
                                {file.name}
                            </span>
                            <span className="text-base-content/70 text-xs tabular-nums">
                                {formatSize(file.size)}. Drop or choose another to replace it.
                            </span>
                        </>
                    ) : (
                        <>
                            <span className="font-semibold">{over ? 'Drop the file here' : 'Drag and drop the PDF here, or click to choose'}</span>
                            <span className="text-base-content/70 text-xs">{hint}</span>
                        </>
                    )}
                </span>
            </label>
            <InputError id={`${id}-error`} message={message} />
        </div>
    );
}
