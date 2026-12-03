import { ActionFacts, ActionPanel, actionTextareaClass } from '@/components/cases/action-panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { RadioGroup } from '@/components/ui/radio-group';
import { type ReviewForm } from '@/types/cases';
import { useForm } from '@inertiajs/react';
import { CircleCheck, ClipboardCheck } from 'lucide-react';
import { FormEvent, useState } from 'react';

const TZ = 'America/Port_of_Spain';

function formatDateTime(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString('en-TT', { timeZone: TZ, dateStyle: 'medium', timeStyle: 'short' }) : '';
}

/**
 * One reviewer's outcome form for their own track (slice 10b). Shown only for
 * the server's review_forms; the server checks permission, assignment and
 * status again on every save.
 *
 * Flow: choose an outcome; "Record Outcome" opens a summary to confirm; once
 * recorded the form becomes a summary with "Change Outcome". There is no draft:
 * recording is the save, and it can be changed while the case is in review.
 *
 * CAB funding (Kyle, 2026-11-24): the three statuses come from the server
 * (Availability of Funds, Verified by Accounts, Virement Required). The Reason
 * field is shown, required and sent only for the negative one (Virement
 * Required); the positive ones have no reason or note.
 *
 * Kyle, 2026-12-02: Availability of Funds and Verified by Accounts are tick
 * boxes (one or both); Virement Required is a third box that clears them (and
 * they clear it). Both positive boxes ticked are sent as funds_and_verified.
 * An optional Vote # goes with any funding status.
 */
const BOTH_POSITIVE = 'funds_and_verified';

/** The boxes ticked for a funding outcome value. */
function fundingTicks(outcome: string, positives: string[], negative: string | undefined): string[] {
    if (outcome === BOTH_POSITIVE) {
        return positives;
    }

    return outcome !== '' && (positives.includes(outcome) || outcome === negative) ? [outcome] : [];
}

/** The outcome value for a set of ticked boxes ('' for none). */
function fundingOutcome(ticks: string[], positives: string[], negative: string | undefined): string {
    if (negative !== undefined && ticks.includes(negative)) {
        return negative;
    }
    const ticked = positives.filter((p) => ticks.includes(p));

    return ticked.length === positives.length && ticked.length > 1 ? BOTH_POSITIVE : (ticked[0] ?? '');
}
export function ReviewOutcomeForm({ caseId, form: def }: { caseId: string; form: ReviewForm }) {
    const form = useForm({ outcome: def.current?.outcome ?? '', reason: def.current?.reason ?? '', vote_number: def.current?.vote_number ?? '' });
    const errors = form.errors as Record<string, string>;
    const [editing, setEditing] = useState(def.current === null);
    const [confirming, setConfirming] = useState(false);
    const funding = def.track === 'funding';
    const positives = def.outcomes.filter((o) => o.positive).map((o) => o.value);
    const negativeValue = def.outcomes.find((o) => !o.positive)?.value;
    const ticks = fundingTicks(form.data.outcome, positives, negativeValue);
    const chosenLabel =
        form.data.outcome === BOTH_POSITIVE
            ? def.outcomes
                  .filter((o) => o.positive)
                  .map((o) => o.label)
                  .join('; ')
            : (def.outcomes.find((o) => o.value === form.data.outcome)?.label ?? '');
    const negative = form.data.outcome !== '' && form.data.outcome === negativeValue;
    const voteNumber = form.data.vote_number.trim();
    const toggle = (value: string, checked: boolean) => {
        const next = checked
            ? value === negativeValue
                ? [value]
                : [...ticks.filter((t) => t !== negativeValue), value]
            : ticks.filter((t) => t !== value);
        form.setData('outcome', fundingOutcome(next, positives, negativeValue));
    };
    // Funding: a reason only for Virement Required. Technical keeps its optional note.
    const showReason = !funding || negative;
    const choiceLabel = funding ? 'Status' : 'Outcome';
    const id = `review-${def.track}`;
    const reason = form.data.reason.trim();

    const review = (e: FormEvent) => {
        e.preventDefault();
        setConfirming(true);
    };

    const record = () => {
        form.transform((data) => ({ ...data, reason: showReason ? data.reason : '', vote_number: funding ? data.vote_number : '' }));
        form.post(route(def.track === 'technical' ? 'cases.technical' : 'cases.funding', caseId), {
            preserveScroll: true,
            preserveState: 'errors',
            onSuccess: () => setEditing(false),
            onFinish: () => setConfirming(false),
        });
    };

    const keepCurrent = () => {
        form.setData({ outcome: def.current?.outcome ?? '', reason: def.current?.reason ?? '', vote_number: def.current?.vote_number ?? '' });
        form.clearErrors();
        setEditing(false);
    };

    if (!editing && def.current) {
        return (
            <ActionPanel
                title={`Your ${def.label.toLowerCase()} is recorded`}
                icon={CircleCheck}
                description="Nothing else is needed from you on this case for now. You can change the outcome until the case is marked ready for file."
                actions={
                    <Button type="button" variant="outline" size="sm" className="active:scale-[0.97]" onClick={() => setEditing(true)}>
                        {funding ? 'Change Status' : 'Change Outcome'}
                    </Button>
                }
            >
                <ActionFacts
                    items={[
                        [choiceLabel, def.current.label],
                        ...(def.current.vote_number ? ([['Vote #', def.current.vote_number]] as [string, string][]) : []),
                        ...(def.current.reason ? ([['Reason or Note', def.current.reason]] as [string, string][]) : []),
                        ['Recorded', formatDateTime(def.current.recorded_at)],
                    ]}
                />
            </ActionPanel>
        );
    }

    return (
        <ActionPanel
            title={`Your ${def.label.toLowerCase()}`}
            icon={ClipboardCheck}
            description={def.current ? undefined : funding ? 'You have not recorded a funding status yet.' : 'You have not recorded an outcome yet.'}
            onSubmit={review}
            actions={
                <>
                    {def.current && (
                        <Button type="button" variant="outline" size="sm" className="active:scale-[0.97]" onClick={keepCurrent}>
                            {funding ? 'Keep Current Status' : 'Keep Current Outcome'}
                        </Button>
                    )}
                    <Button type="submit" size="sm" className="active:scale-[0.97]" disabled={form.processing || form.data.outcome === ''}>
                        {funding ? 'Record Status' : 'Record Outcome'}
                    </Button>
                </>
            }
        >
            {funding ? (
                <fieldset className="fieldset min-w-0 gap-2 py-0" aria-describedby={`${id}-outcome-hint ${id}-outcome-error`}>
                    <legend className="fieldset-legend pt-0 text-sm capitalize">CAB Status</legend>
                    <p id={`${id}-outcome-hint`} className="label whitespace-normal">
                        Tick one or both of the first two. Virement Required is on its own.
                    </p>
                    <div className="flex min-w-0 flex-col gap-2">
                        {def.outcomes.map((o) => (
                            <label
                                key={o.value}
                                htmlFor={`${id}-${o.value}`}
                                className="border-base-300 rounded-field text-base-content hover:border-base-content/30 has-[:checked]:border-primary has-[:checked]:bg-primary/5 flex min-h-11 w-full min-w-0 cursor-pointer items-start gap-3 border px-3 py-2.5 text-sm transition-colors duration-150 motion-reduce:transition-none md:min-h-10"
                            >
                                <input
                                    type="checkbox"
                                    id={`${id}-${o.value}`}
                                    aria-label={o.label}
                                    className="checkbox checkbox-sm mt-px shrink-0"
                                    checked={ticks.includes(o.value)}
                                    onChange={(e) => toggle(o.value, e.target.checked)}
                                />
                                <span className="font-medium break-words">{o.label}</span>
                            </label>
                        ))}
                    </div>
                    <InputError id={`${id}-outcome-error`} message={errors.outcome} />
                </fieldset>
            ) : (
                <RadioGroup
                    name={`${id}-outcome`}
                    legend="Outcome"
                    options={def.outcomes}
                    value={form.data.outcome}
                    onChange={(value) => form.setData('outcome', value)}
                    optionId={(o) => `${id}-${o.value}`}
                    describedBy={`${id}-outcome-error`}
                >
                    <InputError id={`${id}-outcome-error`} message={errors.outcome} />
                </RadioGroup>
            )}

            {funding && (
                <fieldset className="fieldset py-0">
                    <label className="label text-base-content text-sm font-medium capitalize" htmlFor={`${id}-vote-number`}>
                        Vote #
                    </label>
                    <input
                        id={`${id}-vote-number`}
                        aria-label="Vote #"
                        type="text"
                        maxLength={50}
                        className="input input-sm w-full max-w-xs"
                        value={form.data.vote_number}
                        onChange={(e) => form.setData('vote_number', e.target.value)}
                        aria-invalid={errors.vote_number ? true : undefined}
                        aria-describedby={`${id}-vote-number-hint ${id}-vote-number-error`}
                    />
                    <p id={`${id}-vote-number-hint`} className="label whitespace-normal">
                        Optional. Up to 50 characters.
                    </p>
                    <InputError id={`${id}-vote-number-error`} message={errors.vote_number} />
                </fieldset>
            )}

            {showReason && (
                <fieldset className="fieldset py-0">
                    <label className="label text-base-content text-sm font-medium capitalize" htmlFor={`${id}-reason`}>
                        {negative ? 'Reason (required)' : 'Note'}
                    </label>
                    <textarea
                        id={`${id}-reason`}
                        aria-label={negative ? 'Reason' : 'Note'}
                        required={negative}
                        aria-required={negative ? true : undefined}
                        rows={3}
                        maxLength={500}
                        className={actionTextareaClass}
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                        aria-invalid={errors.reason ? true : undefined}
                        aria-describedby={`${id}-reason-hint ${id}-reason-error`}
                    />
                    <p id={`${id}-reason-hint`} className="label whitespace-normal">
                        {negative ? '10 to 500 characters. Staff can see it; the vendor cannot.' : 'Up to 500 characters.'}
                    </p>
                    <InputError id={`${id}-reason-error`} message={errors.reason ?? errors.review} />
                </fieldset>
            )}
            {!showReason && <InputError id={`${id}-review-error`} message={errors.review} />}

            <Dialog open={confirming} onOpenChange={(open) => !form.processing && setConfirming(open)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{funding ? 'Record this funding status?' : 'Record this outcome?'}</DialogTitle>
                        <DialogDescription>Check the summary, then record it.</DialogDescription>
                    </DialogHeader>
                    <ActionFacts
                        items={[
                            ['Review', def.label],
                            [choiceLabel, chosenLabel],
                            ...(funding ? ([['Vote #', voteNumber === '' ? 'None' : voteNumber]] as [string, string][]) : []),
                            ...(showReason ? ([[negative ? 'Reason' : 'Note', reason === '' ? 'None' : reason]] as [string, string][]) : []),
                        ]}
                    />
                    <p className="text-base-content/70 text-sm">You can change it until the case is marked ready for file.</p>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setConfirming(false)} disabled={form.processing}>
                            Go Back
                        </Button>
                        <Button type="button" onClick={record} disabled={form.processing}>
                            {form.processing ? 'Recording…' : funding ? 'Record Status' : 'Record Outcome'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </ActionPanel>
    );
}
