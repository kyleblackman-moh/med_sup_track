import { actionTextareaClass } from '@/components/cases/action-panel';
import { formatDay } from '@/components/cases/case-actions';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { RadioGroup } from '@/components/ui/radio-group';
import { type CaseFlow, type HardcopyRecord } from '@/types/cases';
import { router, useForm } from '@inertiajs/react';
import { FileCheck2, FileX2, LoaderCircle } from 'lucide-react';
import { type FormEvent, useState } from 'react';

const REASON_MIN = 10;
const REASON_MAX = 500;

/**
 * Kyle, 2026-12-10: "Hardcopy Received?" beside the priority. Yes records
 * today's date and offers the scan; No is an answer too. Changing a recorded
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
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const [correcting, setCorrecting] = useState(false);

    const answer = (value: string) => {
        if (saving || value === flow.hardcopy_answer) {
            return;
        }
        if (value === 'no' && flow.hardcopy_answer === 'yes') {
            setCorrecting(true);
            return;
        }
        setSaving(true);
        setError(undefined);
        router.post(
            value === 'yes' ? route('cases.hardcopy.store', caseId) : route('cases.hardcopy.no', caseId),
            value === 'yes' ? { received_on: flow.today } : {},
            {
                preserveScroll: true,
                onError: (errors) => setError(errors.received_on ?? errors.hardcopy),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <div className="min-w-0 space-y-2">
            <RadioGroup
                name="hardcopy-received"
                legend="Hardcopy Received?"
                options={[
                    { value: 'yes', label: 'Yes' },
                    { value: 'no', label: 'No' },
                ]}
                value={flow.hardcopy_answer}
                onChange={answer}
                disabled={saving || !canRecord}
                describedBy={error ? 'hardcopy-received-error' : undefined}
                inline
            >
                <InputError id="hardcopy-received-error" message={error} />
            </RadioGroup>

            {hardcopy && (
                <>
                    <p className="text-sm">
                        Received on <span className="font-semibold">{formatDay(hardcopy.received_on)}</span>
                    </p>
                    {canRecord && <ScanUpload caseId={caseId} flow={flow} />}
                </>
            )}

            {correcting && <CorrectHardcopy caseId={caseId} onClose={() => setCorrecting(false)} />}
        </div>
    );
}

/** The scan of the hardcopy: choosing a file uploads it, and another one replaces it. */
function ScanUpload({ caseId, flow }: { caseId: string; flow: CaseFlow }) {
    const form = useForm<{ file: File | null }>({ file: null });
    const scan = flow.hardcopy_scan;

    const upload = (file: File | undefined, input: HTMLInputElement) => {
        if (!file) {
            return;
        }
        form.transform(() => ({ file }));
        form.post(route('cases.hardcopy.scan', caseId), {
            preserveScroll: true,
            forceFormData: true,
            onFinish: () => {
                input.value = '';
            },
        });
    };

    return (
        <fieldset className="fieldset py-0" disabled={form.processing}>
            <label className="label text-base-content text-sm font-medium capitalize" htmlFor="hardcopy-scan">
                {scan ? 'Replace the Hardcopy' : 'Upload the Hardcopy'}
            </label>
            <input
                id="hardcopy-scan"
                type="file"
                accept="application/pdf,.pdf"
                className="file-input file-input-sm w-full"
                onChange={(e) => upload(e.target.files?.[0], e.target)}
                aria-invalid={form.errors.file ? true : undefined}
                aria-describedby="hardcopy-scan-hint hardcopy-scan-error"
            />
            <div id="hardcopy-scan-hint" role="status" className="label flex min-w-0 items-center gap-2 whitespace-normal">
                {form.processing ? (
                    'Uploading…'
                ) : scan ? (
                    <FileState name={scan.name} state={scan.state} />
                ) : (
                    `Optional. PDF only, up to ${Math.round(flow.limits.max_size_kb / 1024)} MB.`
                )}
            </div>
            <InputError id="hardcopy-scan-error" message={form.errors.file} />
        </fieldset>
    );
}

/** An uploaded file and its virus check, in words and an icon. */
function FileState({ name, state }: { name: string; state: 'checking' | 'ready' | 'refused' }) {
    const [Icon, text] = {
        checking: [LoaderCircle, 'Checking for viruses'],
        ready: [FileCheck2, 'Uploaded'],
        refused: [FileX2, 'Did not pass the virus check. Upload it again.'],
    }[state] as [typeof LoaderCircle, string];

    return (
        <>
            <Icon className={state === 'refused' ? 'text-error size-4 shrink-0' : 'size-4 shrink-0'} aria-hidden="true" />
            <span className="min-w-0 break-words">
                {name}: {text}
            </span>
        </>
    );
}

function CorrectHardcopy({ caseId, onClose }: { caseId: string; onClose: () => void }) {
    const form = useForm({ reason: '' });
    const errors = form.errors as Record<string, string>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('cases.hardcopy.reverse', caseId), { preserveScroll: true, onSuccess: onClose });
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
