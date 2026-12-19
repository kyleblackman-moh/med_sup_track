import InputError from '@/components/input-error';
import { type RetractableCase } from '@/components/requests/retract-request-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { Ban, TriangleAlert } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';

// EndCase::REASON_MAX.
const REASON_MAX = 2000;

/** One entry of the page prop `withdrawable` (RequestController::withdrawable): the same fields as Retract's. */
export type WithdrawableCase = RetractableCase;

type Step = 'form' | 'confirm';

/** The Retract dialog's bands: header and footer set off by dividers, Cancel and the action on the right. */
const HEADER = 'border-accent border-b px-6 pt-5 pb-4 pr-14 text-left';
const FOOTER = 'border-accent border-t px-6 py-4 sm:justify-end';
// `withdraw`: EndCase's "cannot be withdrawn in its current status".
type Errors = Partial<Record<'case' | 'reason' | 'withdraw', string>>;

const EMPTY = { caseId: '', reason: '' };

/** "{reference} – {item}", with " (DIN {din})" when the application has one. */
function optionLabel(c: WithdrawableCase): string {
    return `${c.reference ?? 'No reference'} – ${c.item ?? 'Not described yet'}${c.din ? ` (DIN ${c.din})` : ''}`;
}

/**
 * Kyle, 2026-12-16: "Withdraw Application" on the Requests list, beside Retract. The
 * vendor chooses one of their applications with a non-objection, granted or with its
 * letter issued (the page prop `withdrawable`, T15V; Kyle, 2026-12-19), gives the reason, then confirms; it posts the
 * request page's own route (requests.withdraw), which opens the request with
 * the outcome. The server decides everything and checks again.
 */
export function WithdrawRequestDialog({ withdrawable, className }: { withdrawable: WithdrawableCase[]; className?: string }) {
    const [open, setOpen] = useState(false);
    const [step, setStep] = useState<Step>('form');
    const [data, setData] = useState(EMPTY);
    const [errors, setErrors] = useState<Errors>({});
    const [busy, setBusy] = useState(false);
    const selectRef = useRef<HTMLSelectElement>(null);
    const confirmCancelRef = useRef<HTMLButtonElement>(null);
    const [focusStep, setFocusStep] = useState<Step | null>(null);

    const match = withdrawable.find((c) => c.id === data.caseId) ?? null;
    const ready = match !== null && data.reason.trim() !== '';
    const caseError = errors.case ?? errors.withdraw;

    useEffect(() => {
        if (focusStep === 'confirm') confirmCancelRef.current?.focus();
        if (focusStep === 'form') selectRef.current?.focus();
        if (focusStep !== null) setFocusStep(null);
    }, [focusStep, step]);

    // The list can change under an open dialog: drop a choice that is no longer in it.
    useEffect(() => {
        if (data.caseId !== '' && !withdrawable.some((c) => c.id === data.caseId)) {
            setData((d) => ({ ...d, caseId: '' }));
            setStep('form');
        }
    }, [withdrawable, data.caseId]);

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

    const withdraw = () => {
        if (busy || match === null) return;
        router.post(
            route('requests.withdraw', match.id),
            { reason: data.reason.trim() },
            {
                // A 422 comes back to this page: keep the dialog mounted so its error shows.
                preserveState: 'errors',
                preserveScroll: true,
                onStart: () => setBusy(true),
                onError: (serverErrors) => {
                    setErrors(serverErrors as Errors);
                    setStep('form');
                    setFocusStep('form');
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <>
            <button
                type="button"
                className={cn('btn btn-outline btn-error btn-sm capitalize', 'max-md:h-11', className)}
                onClick={() => setOpen(true)}
            >
                <Ban className="size-4" aria-hidden="true" />
                Withdraw Application
            </button>

            <Dialog open={open} onOpenChange={(next) => !next && close()}>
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
                                <DialogTitle className="capitalize">Withdraw An Application</DialogTitle>
                                <DialogDescription>Choose the non-objection you want to withdraw.</DialogDescription>
                            </DialogHeader>

                            {withdrawable.length === 0 ? (
                                <p className="px-6 py-5 text-sm">
                                    You have no non-objections to withdraw. To take back an application still in progress, use Retract.
                                </p>
                            ) : (
                                <fieldset className="fieldset w-full min-w-0 gap-4 px-6 py-5">
                                    <div className="grid min-w-0 gap-1.5">
                                        <label className="text-base-content text-sm font-medium capitalize" htmlFor="withdraw-case">
                                            Application *
                                        </label>
                                        <select
                                            ref={selectRef}
                                            id="withdraw-case"
                                            className="select w-full max-w-full min-w-0"
                                            required
                                            value={data.caseId}
                                            onChange={(e) => setData((d) => ({ ...d, caseId: e.target.value }))}
                                            aria-invalid={caseError ? true : undefined}
                                            aria-describedby={caseError ? 'withdraw-case-error' : undefined}
                                        >
                                            <option value="">Choose an application</option>
                                            {withdrawable.map((c) => (
                                                <option key={c.id} value={c.id}>
                                                    {optionLabel(c)}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError id="withdraw-case-error" message={caseError} className="mt-1" />
                                    </div>

                                    <div className="grid min-w-0 gap-1.5">
                                        <label className="text-base-content text-sm font-medium capitalize" htmlFor="withdraw-list-reason">
                                            Reason *
                                        </label>
                                        <textarea
                                            id="withdraw-list-reason"
                                            required
                                            rows={3}
                                            maxLength={REASON_MAX}
                                            className="textarea w-full max-w-full min-w-0"
                                            value={data.reason}
                                            onChange={(e) => setData((d) => ({ ...d, reason: e.target.value }))}
                                            aria-invalid={errors.reason ? true : undefined}
                                            aria-describedby={
                                                errors.reason ? 'withdraw-list-reason-error withdraw-list-reason-hint' : 'withdraw-list-reason-hint'
                                            }
                                        />
                                        <p id="withdraw-list-reason-hint" className="text-helper text-sm">
                                            Tell the Ministry of Health why. Up to {REASON_MAX} characters.
                                        </p>
                                        <InputError id="withdraw-list-reason-error" message={errors.reason} className="mt-1" />
                                    </div>
                                </fieldset>
                            )}

                            <DialogFooter className={FOOTER}>
                                <button type="button" className="btn btn-sm capitalize max-md:h-11" onClick={close} disabled={busy}>
                                    Cancel
                                </button>
                                {withdrawable.length > 0 && (
                                    <button type="submit" className="btn btn-primary btn-sm capitalize max-md:h-11" disabled={!ready}>
                                        Continue
                                    </button>
                                )}
                            </DialogFooter>
                        </form>
                    ) : (
                        <div className="grid min-w-0">
                            <DialogHeader className={HEADER}>
                                <DialogTitle className="capitalize">Withdraw This Application?</DialogTitle>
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

                                <div role="alert" className="alert alert-soft alert-error items-start text-sm">
                                    <TriangleAlert className="size-5" aria-hidden="true" />
                                    <p>
                                        <span className="font-semibold">This cannot be undone.</span> The non-objection will no longer apply, and the
                                        CMO is notified. To go ahead later, submit a new request.
                                    </p>
                                </div>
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
                                    className="btn btn-error btn-sm capitalize max-md:h-11"
                                    onClick={withdraw}
                                    disabled={busy}
                                    aria-busy={busy || undefined}
                                >
                                    {busy && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                                    Withdraw Application
                                </button>
                            </DialogFooter>
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
