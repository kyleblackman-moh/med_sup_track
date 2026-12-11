import InputError from '@/components/input-error';
import { pageBandSecondaryButton } from '@/components/page-band';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { Undo2 } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';

// RequestController::retract (EndCase::REASON_MAX).
const REASON_MAX = 2000;

/** One entry of the page prop `retractable` (RequestController::retractable). */
export interface RetractableCase {
    id: string;
    reference: string | null;
    item: string | null;
    din: string | null;
    vendor_status_label: string;
}

type Step = 'form' | 'confirm';

/** Kyle, 2026-12-09: the header and footer bands, divided from the body; Cancel and Continue on the right. */
const HEADER = 'border-accent border-b px-6 pt-5 pb-4 pr-14 text-left';
const FOOTER = 'border-accent border-t px-6 py-4 sm:justify-end';
type Errors = Partial<Record<'case' | 'reason', string>>;

const EMPTY = { caseId: '', reason: '' };

/** "{reference} – {item}", with " (DIN {din})" when the application has one. */
function optionLabel(c: RetractableCase): string {
    return `${c.reference ?? 'No reference'} – ${c.item ?? 'Not described yet'}${c.din ? ` (DIN ${c.din})` : ''}`;
}

/**
 * Kyle, 2026-12-04: the vendor takes an application back from the Ministry by
 * choosing it from a list of their own retractable applications (the page prop
 * `retractable`). Step one is the choice and the reason (Kyle, 2026-12-10: needed before Continue); step two shows
 * the chosen application and, on confirm, posts requests.retract with Inertia,
 * which opens the application for editing. The server decides everything: it
 * answers one neutral message on `case` for every failure.
 */
/**
 * onBand: the trigger sits on the page's blue band (PageBand). Kyle, 2026-12-09:
 * the trigger sits beside New Request; the rows have no Retract.
 */
export function RetractRequestDialog({
    retractable,
    onBand = false,
    className,
}: {
    retractable: RetractableCase[];
    onBand?: boolean;
    className?: string;
}) {
    const [open, setOpen] = useState(false);
    const [step, setStep] = useState<Step>('form');
    const [data, setData] = useState(EMPTY);
    const [errors, setErrors] = useState<Errors>({});
    const [busy, setBusy] = useState(false);
    const selectRef = useRef<HTMLSelectElement>(null);
    const confirmCancelRef = useRef<HTMLButtonElement>(null);
    // Focus follows the step: Cancel on the confirm step, the select when a failed retract returns to the form.
    const [focusStep, setFocusStep] = useState<Step | null>(null);

    const match = retractable.find((c) => c.id === data.caseId) ?? null;
    const ready = match !== null && data.reason.trim() !== '';

    useEffect(() => {
        if (focusStep === 'confirm') confirmCancelRef.current?.focus();
        if (focusStep === 'form') selectRef.current?.focus();
        if (focusStep !== null) setFocusStep(null);
    }, [focusStep, step]);

    // The list can change under an open dialog (a reload after another tab retracts): drop a choice that is no longer in it.
    useEffect(() => {
        if (data.caseId !== '' && !retractable.some((c) => c.id === data.caseId)) {
            setData((d) => ({ ...d, caseId: '' }));
            setStep('form');
        }
    }, [retractable, data.caseId]);

    const close = () => {
        if (busy) return;
        setOpen(false);
        setStep('form');
        setData(EMPTY);
        setErrors({});
    };

    const next = (e: FormEvent) => {
        e.preventDefault();
        if (!ready) return;
        setErrors({});
        setStep('confirm');
        setFocusStep('confirm');
    };

    const retract = () => {
        if (busy || match === null) return;
        router.post(
            route('requests.retract'),
            { case: match.id, reason: data.reason.trim() },
            {
                // The 422 redirects back to this page: keep the dialog mounted so its error survives.
                preserveState: 'errors',
                preserveScroll: true,
                onStart: () => setBusy(true),
                onError: (serverErrors) => {
                    setErrors(serverErrors as Errors);
                    setStep('form');
                    setFocusStep('form');
                },
                onSuccess: () => {
                    setOpen(false);
                    setStep('form');
                    setData(EMPTY);
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <>
            <button
                type="button"
                className={cn(onBand ? pageBandSecondaryButton : 'btn btn-outline btn-warning btn-sm capitalize', 'max-md:h-11', className)}
                onClick={() => setOpen(true)}
            >
                <Undo2 className="size-4" aria-hidden="true" />
                Retract
            </button>

            <Dialog open={open} onOpenChange={(next) => !next && close()}>
                {/* Kyle, 2026-12-09: the section cards' teal top line; the header and footer are set off by dividers. */}
                <DialogContent
                    className="border-t-secondary gap-0 border-t-4 p-0"
                    onOpenAutoFocus={(e) => {
                        e.preventDefault();
                        selectRef.current?.focus();
                    }}
                >
                    {step === 'form' || match === null ? (
                        <form onSubmit={next} className="grid min-w-0" noValidate>
                            <DialogHeader className={HEADER}>
                                <DialogTitle className="capitalize">Retract An Application</DialogTitle>
                                <DialogDescription>Choose the application you want to take back from the Ministry.</DialogDescription>
                            </DialogHeader>

                            {retractable.length === 0 ? (
                                <p className="px-6 py-5 text-sm">You have no applications that can be retracted right now.</p>
                            ) : (
                                // min-w-0: a fieldset is at least as wide as its widest option otherwise, which cut off the fields.
                                <fieldset className="fieldset w-full min-w-0 gap-4 px-6 py-5">
                                    <div className="grid min-w-0 gap-1.5">
                                        <label className="text-base-content text-sm font-medium capitalize" htmlFor="retract-case">
                                            Application *
                                        </label>
                                        <select
                                            ref={selectRef}
                                            id="retract-case"
                                            className="select w-full max-w-full min-w-0"
                                            required
                                            value={data.caseId}
                                            onChange={(e) => setData((d) => ({ ...d, caseId: e.target.value }))}
                                            aria-invalid={errors.case ? true : undefined}
                                            aria-describedby={errors.case ? 'retract-case-error' : undefined}
                                        >
                                            <option value="">Choose an application</option>
                                            {retractable.map((c) => (
                                                <option key={c.id} value={c.id}>
                                                    {optionLabel(c)}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError id="retract-case-error" message={errors.case} className="mt-1" />
                                    </div>

                                    <div className="grid min-w-0 gap-1.5">
                                        <label className="text-base-content text-sm font-medium capitalize" htmlFor="retract-reason">
                                            Reason *
                                        </label>
                                        <textarea
                                            id="retract-reason"
                                            required
                                            rows={3}
                                            maxLength={REASON_MAX}
                                            className="textarea w-full max-w-full min-w-0"
                                            placeholder="For example, the quantity needs to change before the Ministry reviews it."
                                            value={data.reason}
                                            onChange={(e) => setData((d) => ({ ...d, reason: e.target.value }))}
                                            aria-invalid={errors.reason ? true : undefined}
                                            aria-describedby={errors.reason ? 'retract-reason-error retract-reason-hint' : 'retract-reason-hint'}
                                        />
                                        <p id="retract-reason-hint" className="text-helper text-sm">
                                            Needed to continue. The Ministry sees it on the application's history.
                                        </p>
                                        <InputError id="retract-reason-error" message={errors.reason} className="mt-1" />
                                    </div>
                                </fieldset>
                            )}

                            <DialogFooter className={FOOTER}>
                                <button type="button" className="btn btn-sm capitalize max-md:h-11" onClick={close} disabled={busy}>
                                    Cancel
                                </button>
                                {retractable.length > 0 && (
                                    <button type="submit" className="btn btn-primary btn-sm capitalize max-md:h-11" disabled={!ready}>
                                        Continue
                                    </button>
                                )}
                            </DialogFooter>
                        </form>
                    ) : (
                        <div className="grid min-w-0">
                            <DialogHeader className={HEADER}>
                                <DialogTitle className="capitalize">Retract This Application?</DialogTitle>
                                <DialogDescription>
                                    <span className="font-mono font-medium">{match.reference ?? 'No reference'}</span>
                                </DialogDescription>
                            </DialogHeader>

                            <div className="grid gap-4 px-6 py-5">
                                <dl className="border-accent rounded-box grid gap-2 border p-3 text-sm">
                                    <div>
                                        <dt className="text-base-content/70 capitalize">Application</dt>
                                        <dd className="font-medium">{match.item ?? 'Not described yet'}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-base-content/70 capitalize">Status</dt>
                                        <dd className="font-medium">{match.vendor_status_label}</dd>
                                    </div>
                                </dl>

                                <p className="text-sm">This takes the application back from the Ministry. You can edit it and re-submit it.</p>
                            </div>

                            <DialogFooter className={FOOTER}>
                                <button
                                    ref={confirmCancelRef}
                                    type="button"
                                    className="btn btn-sm capitalize max-md:h-11"
                                    onClick={close}
                                    disabled={busy}
                                >
                                    Cancel
                                </button>
                                <button
                                    type="button"
                                    className="btn btn-warning btn-sm capitalize max-md:h-11"
                                    onClick={retract}
                                    disabled={busy}
                                    aria-busy={busy || undefined}
                                >
                                    {busy && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                                    Retract Application
                                </button>
                            </DialogFooter>
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
