import { actionTextareaClass } from '@/components/cases/action-panel';
import { formatDay } from '@/components/cases/case-actions';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { SegmentedToggle } from '@/components/ui/segmented-toggle';
import { type CaseFlow, type HardcopyRecord } from '@/types/cases';
import { router, useForm } from '@inertiajs/react';
import { FileCheck2, FileX2, Paperclip } from 'lucide-react';
import { type FormEvent, useRef, useState } from 'react';

/**
 * Kyle, 2026-12-11: answering the controls at the top of a case changes the page in place. Only
 * the props those answers change come back, so there is no progress bar, jump or banner; the
 * controls show the result themselves.
 */
export const IN_PLACE = {
    preserveScroll: true,
    preserveState: true,
    showProgress: false,
    only: ['case', 'can', 'flow', 'hardcopy', 'documents', 'gate', 'next_step', 'timeline', 'tracking'],
};

const REASON_MIN = 10;
const REASON_MAX = 500;

/**
 * Kyle, 2026-12-10: "Hardcopy Received?" beside the priority. Yes records
 * today's date (a badge beside the label) and allows the scan; No is an answer too. Changing a recorded
 * Yes to No asks for a reason (RecordHardcopy::reverse). Each choice saves at
 * once, and the server checks it again.
 */
export function HardcopyQuestion({
    caseId,
    flow,
    hardcopy,
    canRecord,
}: {
    caseId: string;
    flow: CaseFlow;
    hardcopy: HardcopyRecord | null;
    canRecord: boolean;
}) {
    const [saving, setSaving] = useState<string | null>(null);
    const [error, setError] = useState<string | undefined>();
    const [correcting, setCorrecting] = useState(false);

    const answer = (value: string) => {
        if (saving !== null || value === flow.hardcopy_answer) {
            return;
        }
        if (value === 'no' && flow.hardcopy_answer === 'yes') {
            setCorrecting(true);
            return;
        }
        setSaving(value);
        setError(undefined);
        router.post(
            value === 'yes' ? route('cases.hardcopy.store', caseId) : route('cases.hardcopy.no', caseId),
            value === 'yes' ? { received_on: flow.today } : {},
            {
                ...IN_PLACE,
                onError: (errors) => setError(errors.received_on ?? errors.hardcopy),
                onFinish: () => setSaving(null),
            },
        );
    };

    return (
        <>
            <SegmentedToggle
                id="hardcopy-received"
                label="Hardcopy Received?"
                badge={hardcopy && <span className="badge badge-soft badge-sm whitespace-nowrap">{formatDay(hardcopy.received_on)}</span>}
                options={[
                    { value: 'yes', label: 'Yes' },
                    { value: 'no', label: 'No' },
                ]}
                value={flow.hardcopy_answer}
                saving={saving}
                disabled={!canRecord}
                onChange={answer}
                describedBy={error ? 'hardcopy-received-error' : undefined}
            >
                <InputError id="hardcopy-received-error" message={error} />
            </SegmentedToggle>

            {correcting && <CorrectHardcopy caseId={caseId} onClose={() => setCorrecting(false)} />}
        </>
    );
}

/**
 * The scan of the hardcopy: choosing a file uploads it at once, and another
 * one replaces it. Shown in the controls card and again in the Complete
 * pop-up (Kyle, 2026-12-11), so idPrefix keeps the two apart.
 */
export function HardcopyUpload({
    caseId,
    flow,
    canRecord,
    idPrefix = 'hardcopy',
    onBusy,
}: {
    caseId: string;
    flow: CaseFlow;
    canRecord: boolean;
    idPrefix?: string;
    onBusy?: (busy: boolean) => void;
}) {
    const inputRef = useRef<HTMLInputElement>(null);
    const form = useForm<{ file: File | null }>({ file: null });
    const scan = flow.hardcopy_scan;
    const received = flow.hardcopy_answer === 'yes';
    const id = `${idPrefix}-scan`;

    const upload = (file: File | undefined) => {
        if (!file) {
            return;
        }
        form.transform(() => ({ file }));
        form.post(route('cases.hardcopy.scan', caseId), {
            ...IN_PLACE,
            forceFormData: true,
            onStart: () => onBusy?.(true),
            onFinish: () => onBusy?.(false),
        });
    };

    return (
        <div role="group" aria-labelledby={`${id}-label`} className="min-w-0">
            <div className="mb-1.5 flex h-6 items-center">
                <span id={`${id}-label`} className="text-sm font-semibold capitalize">
                    Upload Hardcopy
                </span>
            </div>
            <div className="flex min-h-8.5 min-w-0 items-center gap-3">
                <input
                    ref={inputRef}
                    type="file"
                    accept="application/pdf,.pdf"
                    aria-label="Choose the hardcopy PDF"
                    className="sr-only"
                    tabIndex={-1}
                    aria-hidden
                    onChange={(e) => {
                        upload(e.target.files?.[0]);
                        e.target.value = ''; // so choosing the same file again fires onChange
                    }}
                />
                <button
                    type="button"
                    className="btn btn-sm bg-base-100 border-accent shrink-0 capitalize"
                    disabled={!canRecord || !received || form.processing}
                    aria-describedby={`${id}-hint ${id}-error`}
                    onClick={() => inputRef.current?.click()}
                >
                    <Paperclip className="size-4" aria-hidden="true" />
                    {received && scan ? 'Replace PDF' : 'Attach PDF'}
                </button>
                <div id={`${id}-hint`} role="status" className="text-base-content/70 flex min-w-0 items-center gap-1.5 text-xs">
                    {form.processing ? (
                        <>
                            <span className="loading loading-spinner loading-xs" aria-hidden="true" />
                            Uploading…
                        </>
                    ) : !received ? (
                        'Available once Hardcopy Received is Yes.'
                    ) : scan ? (
                        <FileState name={scan.name} state={scan.state} />
                    ) : (
                        `Optional PDF, up to ${Math.round(flow.limits.max_size_kb / 1024)} MB.`
                    )}
                </div>
            </div>
            <InputError id={`${id}-error`} message={form.errors.file} />
        </div>
    );
}

/** An uploaded file and its virus check, in words and an icon. */
function FileState({ name, state }: { name: string; state: 'checking' | 'ready' | 'refused' }) {
    const text = { checking: 'Checking for viruses', ready: 'Uploaded', refused: 'Failed virus check' }[state];

    return (
        <>
            {state === 'checking' && <span className="loading loading-spinner loading-xs shrink-0" aria-hidden="true" />}
            {state === 'ready' && <FileCheck2 className="text-success size-4 shrink-0" aria-hidden="true" />}
            {state === 'refused' && <FileX2 className="text-error size-4 shrink-0" aria-hidden="true" />}
            {/* One line, so the row keeps its height; the full name shows on hover. */}
            <span className="min-w-0 truncate" title={name}>
                {name}
            </span>
            <span className="shrink-0 font-medium">{text}</span>
        </>
    );
}

function CorrectHardcopy({ caseId, onClose }: { caseId: string; onClose: () => void }) {
    const form = useForm({ reason: '' });
    const errors = form.errors as Record<string, string>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('cases.hardcopy.reverse', caseId), { ...IN_PLACE, onSuccess: onClose });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !form.processing && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4" noValidate>
                    <DialogHeader>
                        <DialogTitle>Change the Answer to No?</DialogTitle>
                        <DialogDescription>This removes the recorded date. Say why; the reason is kept in the records.</DialogDescription>
                    </DialogHeader>
                    <fieldset className="fieldset py-0">
                        <label className="label text-base-content text-sm font-medium capitalize" htmlFor="hardcopy-no-reason">
                            Reason
                        </label>
                        <textarea
                            id="hardcopy-no-reason"
                            aria-required="true"
                            rows={3}
                            maxLength={REASON_MAX}
                            className={actionTextareaClass}
                            value={form.data.reason}
                            onChange={(e) => form.setData('reason', e.target.value)}
                            aria-invalid={errors.reason || errors.hardcopy ? true : undefined}
                            aria-describedby="hardcopy-no-reason-hint hardcopy-no-reason-error"
                        />
                        <p id="hardcopy-no-reason-hint" className="label">
                            {REASON_MIN} to {REASON_MAX} characters.
                        </p>
                        <InputError id="hardcopy-no-reason-error" message={errors.reason ?? errors.hardcopy} />
                    </fieldset>
                    <DialogFooter>
                        <Button type="button" variant="ghost" size="sm" onClick={onClose} disabled={form.processing}>
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            size="sm"
                            className="capitalize"
                            disabled={form.processing || form.data.reason.trim().length < REASON_MIN}
                        >
                            {form.processing ? 'Saving…' : 'Change to No'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
