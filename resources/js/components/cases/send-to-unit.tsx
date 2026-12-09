import { actionTextareaClass } from '@/components/cases/action-panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { type ActionConfirm } from '@/types/cases';
import { useForm } from '@inertiajs/react';
import { FormEvent } from 'react';

/** Field label inside an action panel (daisyUI fieldset label). */
const LABEL = 'label text-base-content text-sm font-medium capitalize';

interface Props {
    caseId: string;
    /** The action's route: cases.forward (Technocrats and CAB) or cases.legal.send (Legal Unit). */
    routeName: 'cases.forward' | 'cases.legal.send';
    /** The server's error key for the step as a whole ("forward", "send_to_legal"). */
    errorKey: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** NEXT-STEP-1: the server's title, what happens and the confirm button ("Send to Legal Unit"). */
    confirm: ActionConfirm;
    /** Kyle, 2026-12-09: after the send (the pop-up closes and a toast confirms it). */
    onSent?: () => void;
}

/**
 * Kyle, 2026-12-03 (Group C): a case is sent to a UNIT, never to a named officer,
 * so there is nobody to choose. Opened from the Next Step card; the dialog is
 * the confirmation (the server's words name the unit and what happens) with an
 * optional instruction. Used for Send to Technocrats and CAB and Send to Legal Unit.
 */
export function SendToUnit({ caseId, routeName, errorKey, open, onOpenChange: setOpen, confirm, onSent }: Props) {
    const form = useForm<{ instruction: string }>({ instruction: '' });
    const errors = form.errors as Record<string, string>;
    const id = `${errorKey}-instruction`;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route(routeName, caseId), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
                onSent?.();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !form.processing && setOpen(next)}>
            <DialogContent className="sm:max-w-xl">
                <form onSubmit={submit} className="grid gap-4" noValidate>
                    <DialogHeader>
                        <DialogTitle>{confirm.title}</DialogTitle>
                        <DialogDescription>{confirm.body}</DialogDescription>
                    </DialogHeader>

                    <fieldset className="fieldset py-0">
                        <label className={LABEL} htmlFor={id}>
                            Instruction
                        </label>
                        <textarea
                            id={id}
                            aria-label="Instruction"
                            rows={3}
                            maxLength={500}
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

                    <DialogFooter className="gap-2">
                        <Button type="button" variant="ghost" onClick={() => setOpen(false)} disabled={form.processing}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? 'Sending…' : confirm.button}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
