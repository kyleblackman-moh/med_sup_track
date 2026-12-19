import { ActionFacts, ActionPanel, actionTextareaClass } from '@/components/cases/action-panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { RadioGroup } from '@/components/ui/radio-group';
import { type LegalForm } from '@/types/cases';
import { useForm } from '@inertiajs/react';
import { FolderPen, Gavel } from 'lucide-react';
import { FormEvent, useState } from 'react';

/** Field label inside an action panel (daisyUI fieldset label). */
const LABEL = 'label text-base-content text-sm font-medium capitalize';

/**
 * Create File Number (Kyle, 2026-12-03, Group D2; was Prepare File) for CMO staff.
 * The input starts with the server's file_no_default (the next running number
 * in the series); the CMO may type the Registry's own number instead.
 */
export function PrepareFileForm({ caseId, defaultFileNo, submitLabel }: { caseId: string; defaultFileNo: string; submitLabel: string }) {
    const form = useForm({ file_no: defaultFileNo });
    const errors = form.errors as Record<string, string>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        // Kyle, 2026-12-07: keep the page state (the Next Step panel stays open), so the
        // button changes straight to "Send to Legal Unit" without reopening the panel.
        form.post(route('cases.prepare', caseId), { preserveScroll: true, preserveState: true });
    };

    return (
        <ActionPanel
            title="Create File Number"
            icon={FolderPen}
            description="Check the file number, or type the Registry's own, and save it."
            onSubmit={submit}
            actions={
                <Button type="submit" size="sm" className="active:scale-[0.97]" disabled={form.processing || form.data.file_no.trim() === ''}>
                    {form.processing ? 'Saving…' : submitLabel}
                </Button>
            }
        >
            <fieldset className="fieldset py-0">
                <label className={LABEL} htmlFor="file-no">
                    File Number
                </label>
                <Input
                    id="file-no"
                    aria-required="true"
                    className="input-sm max-w-sm font-mono"
                    maxLength={30}
                    value={form.data.file_no}
                    onChange={(e) => form.setData('file_no', e.target.value)}
                    aria-invalid={errors.file_no ? true : undefined}
                    aria-describedby="file-no-hint file-no-error"
                />
                <p id="file-no-hint" className="label whitespace-normal">
                    The next number in the file series. You can change it. Up to 30 characters. Staff only.
                </p>
                <InputError id="file-no-error" message={errors.file_no ?? errors.prepare} />
            </fieldset>
        </ActionPanel>
    );
}

export function LegalDecisionForm({ caseId, form: def }: { caseId: string; form: LegalForm }) {
    const form = useForm<{ decision: string; reason: string }>({ decision: '', reason: '' });
    const errors = form.errors as Record<string, string>;
    const [confirming, setConfirming] = useState(false);
    const chosen = def.decisions.find((d) => d.value === form.data.decision);
    const needsReason = chosen?.needs_reason === true;
    const reason = form.data.reason.trim();

    const review = (e: FormEvent) => {
        e.preventDefault();
        setConfirming(true);
    };

    const record = () =>
        form.post(route('cases.legal.decide', caseId), {
            preserveScroll: true,
            preserveState: 'errors',
            onFinish: () => setConfirming(false),
        });

    return (
        <ActionPanel
            title="Legal Decision"
            icon={Gavel}
            description="Choose the decision. A return needs a reason."
            onSubmit={review}
            actions={
                <Button type="submit" size="sm" className="active:scale-[0.97]" disabled={form.processing || form.data.decision === ''}>
                    Record Decision
                </Button>
            }
        >
            <RadioGroup
                name="legal-decision"
                legend="Decision"
                options={def.decisions}
                value={form.data.decision}
                onChange={(value) => form.setData('decision', value)}
                optionId={(d) => `legal-${d.value}`}
                describedBy="legal-decision-error"
            >
                <InputError id="legal-decision-error" message={errors.decision ?? errors.legal_decision} />
            </RadioGroup>

            <fieldset className="fieldset py-0">
                <label className={LABEL} htmlFor="legal-reason">
                    {needsReason ? 'Reason for the Query (required)' : 'Note'}
                </label>
                <textarea
                    id="legal-reason"
                    aria-required={needsReason ? true : undefined}
                    rows={3}
                    maxLength={500}
                    className={actionTextareaClass}
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                    aria-invalid={errors.reason ? true : undefined}
                    aria-describedby="legal-reason-hint legal-reason-error"
                />
                <p id="legal-reason-hint" className="label whitespace-normal">
                    {needsReason ? '10 to 500 characters. Staff can see it; the vendor cannot.' : 'Up to 500 characters. Staff only.'}
                </p>
                <InputError id="legal-reason-error" message={errors.reason} />
            </fieldset>

            <Dialog open={confirming} onOpenChange={(open) => !form.processing && setConfirming(open)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Record this Legal decision?</DialogTitle>
                        <DialogDescription>Check the summary. Once recorded, the decision cannot be changed here.</DialogDescription>
                    </DialogHeader>
                    <ActionFacts
                        items={[
                            ['Decision', chosen?.label ?? ''],
                            [needsReason ? 'Reason' : 'Note', reason === '' ? 'None' : reason],
                            ['Next', chosen?.next ?? ''],
                        ]}
                    />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setConfirming(false)} disabled={form.processing}>
                            Go Back
                        </Button>
                        <Button type="button" onClick={record} disabled={form.processing}>
                            {form.processing ? 'Recording…' : 'Record Decision'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </ActionPanel>
    );
}
