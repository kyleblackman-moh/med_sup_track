import { actionTextareaClass } from '@/components/cases/action-panel';
import { CaseTimeline } from '@/components/cases/case-timeline';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { RadioGroup } from '@/components/ui/radio-group';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { type ReturnedBanner, type RouteDestination, type RoutePanel } from '@/types/cases';
import { useForm } from '@inertiajs/react';
import { Undo2 } from 'lucide-react';
import { FormEvent, type ReactNode, useState } from 'react';

const TZ = 'America/Port_of_Spain';

/** Field label inside the panel (daisyUI fieldset label). */
const LABEL = 'label text-base-content text-sm font-medium capitalize';

function formatDateTime(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString('en-TT', { timeZone: TZ, dateStyle: 'medium', timeStyle: 'short' }) : '';
}

function Block({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="space-y-2">
            <h3 className="text-sm font-semibold capitalize">{title}</h3>
            {children}
        </section>
    );
}

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    caseId: string;
    reference: string | null;
    procurementType: string | null;
    itemDescription: string | null;
    statusLabel: string;
    returned: ReturnedBanner | null;
    panel: RoutePanel;
    /** NEXT-STEP-1: the destination chosen on the Next Step card; the server's suggestion otherwise. */
    initialDestination?: RouteDestination['value'] | null;
}

type FormData = { destination: string; note: string };

/**
 * Send a returned case onward (slice 10e): a right-hand sheet with why the case
 * came back, recent history and the destinations the server allows.
 * The suggestion and the sentences come from the server; the server checks
 * everything again. A confirm step restates the choice. Kyle, 2026-12-03
 * (Group C): a case goes to a unit, so there is no officer to choose.
 */
export function SendOnwardPanel({
    open,
    onOpenChange,
    caseId,
    reference,
    procurementType,
    itemDescription,
    statusLabel,
    returned,
    panel,
    initialDestination = null,
}: Props) {
    const initial: FormData = { destination: initialDestination ?? panel.suggested ?? '', note: '' };
    const form = useForm<FormData>(initial);
    const errors = form.errors as Record<string, string>;
    const [confirming, setConfirming] = useState(false);

    const chosen: RouteDestination | undefined = panel.destinations.find((d) => d.value === form.data.destination);
    const note = form.data.note.trim();
    const ready = chosen !== undefined && chosen.available && note.length >= panel.note_min && note.length <= panel.note_max;

    const close = (next: boolean) => {
        if (form.processing) {
            return;
        }
        if (!next) {
            setConfirming(false);
        }
        onOpenChange(next);
    };

    const review = (e: FormEvent) => {
        e.preventDefault();
        if (ready) {
            setConfirming(true);
        }
    };

    const send = () => {
        form.post(route('cases.route.onward', caseId), {
            preserveScroll: true,
            onSuccess: () => {
                form.setDefaults(initial);
                form.reset();
                setConfirming(false);
                onOpenChange(false);
            },
            onError: () => setConfirming(false),
        });
    };

    return (
        <Sheet open={open} onOpenChange={close}>
            <SheetContent side="right" className="w-full overflow-y-auto sm:max-w-lg">
                <SheetHeader className="pr-8">
                    <SheetTitle className="capitalize">Send Onward</SheetTitle>
                    <SheetDescription className="sr-only">Choose where this returned case goes next.</SheetDescription>
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono font-semibold">{reference ?? 'Case'}</span>
                        <span className="badge badge-outline badge-sm capitalize">{statusLabel}</span>
                    </div>
                    <p className="text-base-content/70 text-sm">
                        {[procurementType, itemDescription].filter((part) => part).join(' · ') || 'No item description'}
                    </p>
                </SheetHeader>

                <div className="mt-4 space-y-5">
                    {returned && (
                        <Block title="Why It Came Back">
                            <div role="status" className="alert alert-soft alert-warning items-start">
                                <Undo2 className="size-5" aria-hidden="true" />
                                <div className="space-y-1 text-sm">
                                    <p className="font-medium">
                                        Returned to CMO{returned.source ? ` by ${returned.source}` : ''}
                                        {returned.kind ? ` (${returned.kind})` : ''}
                                    </p>
                                    {returned.reason && <p className="whitespace-pre-line">{returned.reason}</p>}
                                    <p className="text-base-content/70">
                                        {[returned.by, returned.at ? formatDateTime(returned.at) : null].filter((part) => part).join(', ')}
                                    </p>
                                </div>
                            </div>
                        </Block>
                    )}

                    <Block title="Recent History">
                        <CaseTimeline entries={panel.timeline} />
                    </Block>

                    <div className="divider my-0" role="none" />

                    {confirming && chosen ? (
                        <div className="space-y-4">
                            <Block title="Check Before Sending">
                                <dl className="grid gap-2 text-sm">
                                    <div>
                                        <dt className="text-base-content/70">Send to</dt>
                                        <dd className="font-medium">{chosen.label}</dd>
                                        <dd className="text-base-content/70">{chosen.consequence}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-base-content/70">Note</dt>
                                        <dd className="whitespace-pre-line">{note}</dd>
                                    </div>
                                </dl>
                            </Block>
                            <div className="border-base-300 flex flex-wrap justify-end gap-2 border-t pt-3 capitalize">
                                <Button type="button" variant="ghost" size="sm" onClick={() => setConfirming(false)} disabled={form.processing}>
                                    Back
                                </Button>
                                <Button type="button" size="sm" className="active:scale-[0.97]" onClick={send} disabled={form.processing}>
                                    {form.processing && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                                    {form.processing ? 'Sending…' : chosen.button}
                                </Button>
                            </div>
                        </div>
                    ) : (
                        <form onSubmit={review} className="space-y-4" noValidate>
                            <RadioGroup
                                name="route-destination"
                                legend="Send to"
                                options={panel.destinations.map((d) => ({
                                    value: d.value,
                                    label: d.label,
                                    description: d.consequence,
                                    disabled: !d.available,
                                }))}
                                value={form.data.destination}
                                onChange={(value) => form.setData('destination', value)}
                                optionId={(d) => `route-${d.value}`}
                                describedBy="route-destination-hint route-destination-error"
                                intro={
                                    panel.suggested_line && (
                                        <p id="route-destination-hint" className="text-base-content/70 text-sm">
                                            {panel.suggested_line}
                                        </p>
                                    )
                                }
                            >
                                <InputError id="route-destination-error" message={errors.destination ?? errors.route} />
                            </RadioGroup>

                            <fieldset className="fieldset py-0">
                                <label className={LABEL} htmlFor="route-note">
                                    Note
                                </label>
                                <textarea
                                    id="route-note"
                                    rows={4}
                                    maxLength={panel.note_max}
                                    className={actionTextareaClass}
                                    value={form.data.note}
                                    onChange={(e) => form.setData('note', e.target.value)}
                                    aria-invalid={errors.note ? true : undefined}
                                    aria-describedby="route-note-hint route-note-error"
                                />
                                <p id="route-note-hint" className="label whitespace-normal">
                                    {panel.note_min} to {panel.note_max} characters. Shown to staff in the case history.
                                </p>
                                <InputError id="route-note-error" message={errors.note} />
                            </fieldset>

                            <div className="border-base-300 flex flex-wrap justify-end gap-2 border-t pt-3 capitalize">
                                <Button type="button" variant="ghost" size="sm" onClick={() => close(false)}>
                                    Cancel
                                </Button>
                                <Button type="submit" size="sm" className="active:scale-[0.97]" disabled={!ready}>
                                    Review
                                </Button>
                            </div>
                        </form>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
