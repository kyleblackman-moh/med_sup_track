import { ActionPanel, actionTextareaClass } from '@/components/cases/action-panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { type ActionConfirm } from '@/types/cases';
import { useForm } from '@inertiajs/react';
import { Send } from 'lucide-react';
import { FormEvent } from 'react';

/** Field label inside an action panel (daisyUI fieldset label). */
const LABEL = 'label text-base-content text-sm font-medium capitalize';

interface Props {
    caseId: string;
    /** The action's route: cases.forward (Technocrats and CAB) or cases.legal.send (Legal Unit). */
    routeName: 'cases.forward' | 'cases.legal.send';
    /** The server's error key for the step as a whole ("forward", "send_to_legal"). */
    errorKey: string;
    /** NEXT-STEP-1: the server's title, what happens and the confirm button ("Send to Legal Unit"). */
    confirm: ActionConfirm;
    /** Kyle, 2026-12-09: Cancel folds the form away again. */
    onCancel: () => void;
    /** Kyle, 2026-12-09: after the send (the pop-up closes and a toast confirms it). */
    onSent?: () => void;
}

/**
 * Kyle, 2026-12-03 (Group C): a case is sent to a UNIT, never to a named officer,
 * so there is nobody to choose. Used for Send to Technocrats and CAB and Send to Legal Unit.
 *
 * Kyle, 2026-12-09: one pop-up, not two. Choosing the step on the Next Step pop-up opens this form
 * inside it (the server's words name the unit and what happens) with the Instruction field ready to
 * type in; the send button is the confirmation.
 */
export function SendToUnit({ caseId, routeName, errorKey, confirm, onCancel, onSent }: Props) {
    const form = useForm<{ instruction: string }>({ instruction: '' });
    const errors = form.errors as Record<string, string>;
    const id = `${errorKey}-instruction`;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route(routeName, caseId), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onSent?.();
            },
        });
    };

    return (
        <ActionPanel
            title={confirm.title}
            icon={Send}
            description={confirm.body}
            onSubmit={submit}
            actions={
                <>
                    <Button type="button" variant="ghost" size="sm" className="capitalize" onClick={onCancel} disabled={form.processing}>
                        Cancel
                    </Button>
                    <Button type="submit" size="sm" className="capitalize active:scale-[0.97]" disabled={form.processing}>
                        {form.processing && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                        {form.processing ? 'Sending…' : confirm.button}
                    </Button>
                </>
            }
        >
            <fieldset className="fieldset py-0">
                <label className={LABEL} htmlFor={id}>
                    Instruction
                </label>
                <textarea
                    id={id}
                    aria-label="Instruction"
                    rows={3}
                    maxLength={500}
                    autoFocus
                    className={actionTextareaClass}
                    value={form.data.instruction}
                    onChange={(e) => form.setData('instruction', e.target.value)}
                    aria-invalid={errors.instruction ? true : undefined}
                    aria-describedby={`${id}-hint ${id}-error`}
                />
                <p id={`${id}-hint`} className="label whitespace-normal">
                    Optional. Up to 500 characters. Shown to staff in the case timeline.
                </p>
                <InputError id={`${id}-error`} message={errors.instruction} />
            </fieldset>

            <InputError message={errors[errorKey] ?? errors.technocrats ?? errors.cab_officers ?? errors.route} />
        </ActionPanel>
    );
}
