import InputError from '@/components/input-error';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { xsrfToken } from '@/lib/notifications';
import { router } from '@inertiajs/react';
import { Undo2 } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';

// RequestController::retract (EndCase::REASON_MAX).
const REASON_MAX = 2000;

interface Match {
    id: string;
    reference: string;
    item: string | null;
    vendor_status_label: string;
}

type Step = 'form' | 'confirm';
type Errors = Partial<Record<'reference' | 'drug' | 'din' | 'reason', string>>;

const EMPTY = { reference: '', drug: '', din: '', reason: '' };

/**
 * Kyle, 2026-12-04: the vendor takes an application back from the Ministry by
 * its Reference Number, Drug and DIN. Step one asks the server whether those
 * name one of the organisation's applications that can still be retracted
 * (JSON, requests.retract.lookup, sent with fetch and the XSRF cookie like the
 * notification bell). Step two shows the match and, on confirm, posts
 * requests.retract with Inertia, which opens the application for editing. The
 * server decides everything: it answers one neutral message on Reference for
 * every failure.
 */
export function RetractRequestDialog() {
    const [open, setOpen] = useState(false);
    const [step, setStep] = useState<Step>('form');
    const [data, setData] = useState(EMPTY);
    const [errors, setErrors] = useState<Errors>({});
    const [match, setMatch] = useState<Match | null>(null);
    const [busy, setBusy] = useState(false);
    const referenceRef = useRef<HTMLInputElement>(null);
    const confirmCancelRef = useRef<HTMLButtonElement>(null);
    // Focus follows the step: Cancel on the confirm step, Reference when a failed retract returns to the form.
    const [focusStep, setFocusStep] = useState<Step | null>(null);

    useEffect(() => {
        if (focusStep === 'confirm') confirmCancelRef.current?.focus();
        if (focusStep === 'form') referenceRef.current?.focus();
        if (focusStep !== null) setFocusStep(null);
    }, [focusStep, step]);

    const set = (key: keyof typeof EMPTY, value: string) => setData((d) => ({ ...d, [key]: value }));

    const close = () => {
        if (busy) return;
        setOpen(false);
        setStep('form');
        setData(EMPTY);
        setErrors({});
        setMatch(null);
    };

    const payload = () => ({ reference: data.reference.trim(), drug: data.drug.trim(), din: data.din.trim() || null });

    const find = async (e: FormEvent) => {
        e.preventDefault();
        if (busy) return;
        setBusy(true);
        setErrors({});
        try {
            const response = await fetch(route('requests.retract.lookup'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify(payload()),
            });
            if (response.ok) {
                setMatch(((await response.json()) as { match: Match }).match);
                setStep('confirm');
                setFocusStep('confirm');
            } else if (response.status === 422) {
                const body = (await response.json()) as { errors?: Record<string, string[]> };
                setErrors(Object.fromEntries(Object.entries(body.errors ?? {}).map(([key, messages]) => [key, messages[0]])));
            } else {
                setErrors({ reference: 'Something went wrong. Try again.' });
            }
        } catch {
            setErrors({ reference: 'Something went wrong. Try again.' });
        } finally {
            setBusy(false);
        }
    };

    const retract = () => {
        if (busy) return;
        router.post(
            route('requests.retract'),
            { ...payload(), reason: data.reason.trim() || null },
            {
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
                    setMatch(null);
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const field = (key: 'reference' | 'drug' | 'din') => ({
        'aria-invalid': errors[key] ? true : undefined,
        'aria-describedby':
            [errors[key] ? `retract-${key}-error` : null, key === 'din' ? 'retract-din-hint' : null].filter(Boolean).join(' ') || undefined,
    });

    return (
        <>
            <button type="button" className="btn btn-outline btn-warning btn-sm capitalize max-md:h-11" onClick={() => setOpen(true)}>
                <Undo2 className="size-4" aria-hidden="true" />
                Retract
            </button>

            <Dialog open={open} onOpenChange={(next) => !next && close()}>
                <DialogContent
                    onOpenAutoFocus={(e) => {
                        e.preventDefault();
                        referenceRef.current?.focus();
                    }}
                >
                    {step === 'form' || match === null ? (
                        <form onSubmit={(e) => void find(e)} className="grid gap-4" noValidate>
                            <DialogHeader>
                                <DialogTitle className="capitalize">Retract An Application</DialogTitle>
                                <DialogDescription>Enter the details of the application you want to take back from the Ministry.</DialogDescription>
                            </DialogHeader>

                            <fieldset className="fieldset gap-3 py-0">
                                <div>
                                    <label className="label text-base-content text-sm font-medium capitalize" htmlFor="retract-reference">
                                        Reference Number *
                                    </label>
                                    <input
                                        ref={referenceRef}
                                        id="retract-reference"
                                        className="input input-sm w-full"
                                        required
                                        maxLength={40}
                                        autoComplete="off"
                                        value={data.reference}
                                        onChange={(e) => set('reference', e.target.value)}
                                        {...field('reference')}
                                    />
                                    <InputError id="retract-reference-error" message={errors.reference} className="mt-1" />
                                </div>

                                <div>
                                    <label className="label text-base-content text-sm font-medium capitalize" htmlFor="retract-drug">
                                        Drug *
                                    </label>
                                    <input
                                        id="retract-drug"
                                        className="input input-sm w-full"
                                        required
                                        maxLength={255}
                                        autoComplete="off"
                                        value={data.drug}
                                        onChange={(e) => set('drug', e.target.value)}
                                        {...field('drug')}
                                    />
                                    <InputError id="retract-drug-error" message={errors.drug} className="mt-1" />
                                </div>

                                <div>
                                    <label className="label text-base-content text-sm font-medium capitalize" htmlFor="retract-din">
                                        DIN
                                    </label>
                                    <input
                                        id="retract-din"
                                        className="input input-sm w-full"
                                        maxLength={40}
                                        autoComplete="off"
                                        value={data.din}
                                        onChange={(e) => set('din', e.target.value)}
                                        {...field('din')}
                                    />
                                    <p id="retract-din-hint" className="label text-helper">
                                        Leave blank if the application has no DIN
                                    </p>
                                    <InputError id="retract-din-error" message={errors.din} className="mt-1" />
                                </div>

                                <div>
                                    <label className="label text-base-content text-sm font-medium capitalize" htmlFor="retract-reason">
                                        Reason
                                    </label>
                                    <textarea
                                        id="retract-reason"
                                        rows={3}
                                        maxLength={REASON_MAX}
                                        className="textarea textarea-sm w-full"
                                        value={data.reason}
                                        onChange={(e) => set('reason', e.target.value)}
                                        aria-invalid={errors.reason ? true : undefined}
                                        aria-describedby={errors.reason ? 'retract-reason-error retract-reason-hint' : 'retract-reason-hint'}
                                    />
                                    <p id="retract-reason-hint" className="label text-helper">
                                        Optional. The Ministry sees it on the application's history.
                                    </p>
                                    <InputError id="retract-reason-error" message={errors.reason} className="mt-1" />
                                </div>
                            </fieldset>

                            <DialogFooter>
                                <button type="button" className="btn btn-sm capitalize max-md:h-11" onClick={close} disabled={busy}>
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    className="btn btn-primary btn-sm capitalize max-md:h-11"
                                    disabled={busy || data.reference.trim() === '' || data.drug.trim() === ''}
                                    aria-busy={busy || undefined}
                                >
                                    {busy && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                                    Find Application
                                </button>
                            </DialogFooter>
                        </form>
                    ) : (
                        <div className="grid gap-4">
                            <DialogHeader>
                                <DialogTitle className="capitalize">Retract This Application?</DialogTitle>
                                <DialogDescription>
                                    <span className="font-mono font-medium">{match.reference}</span>
                                </DialogDescription>
                            </DialogHeader>

                            <dl className="border-base-300 rounded-box grid gap-2 border p-3 text-sm">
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

                            <DialogFooter>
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
