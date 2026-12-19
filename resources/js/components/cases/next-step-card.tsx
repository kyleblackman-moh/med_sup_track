import { formatDay, HardcopyRecordForm } from '@/components/cases/case-actions';
import { LegalDecisionForm, PrepareFileForm } from '@/components/cases/legal-actions';
import { IssueLetterForm } from '@/components/cases/letter-actions';
import { PsDecisionForm } from '@/components/cases/ps-actions';
import { ReviewOutcomeForm } from '@/components/cases/review-actions';
import { SendToUnit } from '@/components/cases/send-to-unit';
import InputError from '@/components/input-error';
import { LABEL } from '@/components/requests/request-details';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import {
    type LegalForm,
    type NextStepAction,
    type NextStepItem,
    type NextStepView,
    type PsForm,
    type ReviewForm,
    type RouteDestination,
} from '@/types/cases';
import { useForm } from '@inertiajs/react';
import { Circle, CircleCheck, FileDown, Info, MessagesSquare } from 'lucide-react';
import { useState } from 'react';

/** Actions that post with no input: the card's own confirmation dialog, then the route. */
const SIMPLE_ROUTES: Record<string, string> = {
    close_case: 'cases.close',
};

/** Kyle, 2026-12-03 (Group C): steps that send the case to a unit (no one to choose). */
const UNIT_ROUTES: Record<string, { route: 'cases.forward' | 'cases.legal.send'; errorKey: string }> = {
    forward_for_review: { route: 'cases.forward', errorKey: 'forward' },
    send_to_legal: { route: 'cases.legal.send', errorKey: 'send_to_legal' },
};

/** Actions whose form opens inside the card (each has its own confirmation step). */
const INLINE = ['prepare_file', 'legal_decision', 'ps_decision', 'issue_letter', 'record_technical', 'record_funding'];

/** Kyle, 2026-12-09: the inline forms and the send-to-unit steps open inside the card, never a second pop-up. */
const opensInCard = (key: string) => INLINE.includes(key) || key in UNIT_ROUTES;

interface Props {
    caseId: string;
    next: NextStepView;
    fileNoDefault: string | null;
    legalForm: LegalForm | null;
    psForm: PsForm | null;
    reviewForms: ReviewForm[];
    letterToday: string | null;
    /** Opens the Send Onward panel at the chosen destination; null when the user may not route the case. */
    onRoute: ((destination: RouteDestination['value']) => void) | null;
    /** OVERNIGHT-2 (D4): opens the Queries tab, where the forward or answer is done. */
    onOpenQueries: () => void;
    /** Kyle, 2026-12-09: Query the Vendor closes the pop-up and opens Send Query on the vendor's route. */
    onQueryVendor?: (() => void) | null;
    /** Kyle, 2026-12-09: a confirmation toast after a save or a send. */
    onNotify?: (message: string) => void;
    /** Kyle, 2026-12-09: closes the pop-up once the file has been sent on. */
    onSent?: () => void;
    /** The pop-up's other panels (corrections, final rejection), above the footer. */
    children?: React.ReactNode;
}

/** Kyle, 2026-12-09: one cell of the status strip ("Hardcopy Received · Not received yet"). All text from the server. */
function StripItem({ item }: { item: NextStepItem }) {
    // Kyle, 2026-11-26: a green tick once the desk has finished (recorded its outcome), whatever the outcome.
    const finished = item.finished ?? item.done;
    const Icon = finished ? CircleCheck : Circle;

    return (
        <div className="min-w-0 px-4 py-3">
            <dt className={LABEL}>{item.label}</dt>
            <dd className="mt-1 flex items-center gap-1.5 text-sm font-semibold">
                <Icon aria-hidden="true" className={finished ? 'text-success size-4 shrink-0' : 'text-base-content/50 size-4 shrink-0'} />
                <span className="sr-only">{finished ? 'Done: ' : 'Not done: '}</span>
                <span className="min-w-0 break-words">{item.state}</span>
            </dd>
        </div>
    );
}

/** The card's own confirmation for an action with no input. */
function ConfirmAction({
    caseId,
    action,
    open,
    onOpenChange,
}: {
    caseId: string;
    action: NextStepAction;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const form = useForm({});
    const errors = Object.values(form.errors as Record<string, string>);

    const submit = () => form.post(route(SIMPLE_ROUTES[action.key], caseId), { preserveScroll: true, onSuccess: () => onOpenChange(false) });

    return (
        <Dialog open={open} onOpenChange={(next) => !form.processing && onOpenChange(next)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{action.confirm.title}</DialogTitle>
                    <DialogDescription>{action.confirm.body}</DialogDescription>
                </DialogHeader>
                {errors.map((message) => (
                    <InputError key={message} message={message} />
                ))}
                <DialogFooter className="gap-2">
                    <Button type="button" variant="ghost" onClick={() => onOpenChange(false)} disabled={form.processing}>
                        Cancel
                    </Button>
                    <Button type="button" onClick={submit} disabled={form.processing}>
                        {form.processing ? 'Saving…' : action.confirm.button}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * NEXT-STEP-1: what happens next, what is missing, and the actions this user
 * may take now, at the top of the staff case page's action column on every tab
 * (ActionPanel, buttons in its footer). Every word comes from the server's
 * NextStep DTO; this only renders it. A user without the permission sees no
 * button. Disabled actions stay visible with their reason. Kyle, 2026-12-07:
 * the instruction sentence is not shown; the buttons are the step.
 * Kyle, 2026-12-03 (D5): no "Where this file is" block; Export PDF sits right
 * beside the primary action. The cover sheet is gone (D6).
 */
export function NextStepCard({
    caseId,
    next,
    fileNoDefault,
    legalForm,
    psForm,
    reviewForms,
    letterToday,
    onRoute,
    onOpenQueries,
    onQueryVendor,
    onNotify,
    onSent,
    children,
}: Props) {
    // Kyle, 2026-11-26: ?next=<action> opens that step at once (its dialog, or its form in the card).
    const wanted = new URLSearchParams(window.location.search).get('next');
    const linked = wanted !== null && next.actions.some((a) => a.key === wanted && a.enabled) ? wanted : null;
    const [dialog, setDialog] = useState<string | null>(() => (linked !== null && !opensInCard(linked) ? linked : null));
    const [expanded, setExpanded] = useState<string | null>(() => (linked !== null && opensInCard(linked) ? linked : null));

    // Buttons at the end of the panel: secondary first, then Export PDF, the primary step last.
    const secondary = next.actions.filter((a) => !a.primary);
    const primary = next.actions.filter((a) => a.primary);
    const ordered = [...secondary, ...primary];
    const expandedAction = next.actions.find((a) => a.key === expanded) ?? null;
    const reasons = ordered.filter((a) => a.disabled_reason);
    const hardcopyForms = next.checklist.filter((item) => item.hardcopy_form);

    /** Inline forms (they carry their own confirmation step); everything else opens a dialog or the panel. */
    const inlineForm = (action: NextStepAction) => {
        switch (action.key) {
            case 'prepare_file':
                return (
                    fileNoDefault !== null && <PrepareFileForm caseId={caseId} defaultFileNo={fileNoDefault} submitLabel={action.confirm.button} />
                );
            case 'legal_decision':
                return legalForm && <LegalDecisionForm caseId={caseId} form={legalForm} />;
            case 'ps_decision':
                return psForm && <PsDecisionForm caseId={caseId} form={psForm} />;
            case 'issue_letter':
                return letterToday && <IssueLetterForm caseId={caseId} today={letterToday} confirm={action.confirm} />;
            case 'forward_for_review':
            case 'send_to_legal':
                // Kyle, 2026-12-09: in this pop-up, with the Instruction field ready (no second pop-up).
                return (
                    <SendToUnit
                        caseId={caseId}
                        routeName={UNIT_ROUTES[action.key].route}
                        errorKey={UNIT_ROUTES[action.key].errorKey}
                        confirm={action.confirm}
                        onCancel={() => setExpanded(null)}
                        onSent={() => {
                            setExpanded(null);
                            onSent?.();
                            onNotify?.(action.destination ? `Sent to ${action.destination}` : action.confirm.button);
                        }}
                    />
                );
            case 'record_technical':
            case 'record_funding': {
                const form = reviewForms.find((f) => `record_${f.track}` === action.key);
                return form && <ReviewOutcomeForm caseId={caseId} form={form} />;
            }
            default:
                return null;
        }
    };

    const open = (action: NextStepAction) => {
        if (action.key === 'raise_vendor_query') {
            // Kyle, 2026-12-09: the Send Query pop-up, on the vendor's route (else the Queries tab).
            (onQueryVendor ?? onOpenQueries)();
        } else if (action.route !== null) {
            onRoute?.(action.route);
        } else if (opensInCard(action.key)) {
            setExpanded(expanded === action.key ? null : action.key);
        } else {
            setDialog(action.key);
        }
    };

    const button = (action: NextStepAction) => (
        <Button
            key={action.key}
            type="button"
            size="sm"
            variant={action.primary ? 'default' : 'outline'}
            className="capitalize active:scale-[0.97]"
            disabled={!action.enabled}
            aria-expanded={opensInCard(action.key) ? expanded === action.key : undefined}
            aria-describedby={action.disabled_reason ? `next-step-${action.key}-reason` : undefined}
            onClick={() => open(action)}
        >
            {action.label}
        </Button>
    );

    // Kyle, 2026-12-09: a flat status strip (each check, then who holds the file), the
    // hardcopy date beside its Save, and one footer: Export PDF left, the steps right.
    return (
        <div className="flex min-w-0 flex-col">
            <div className="flex min-w-0 flex-col gap-4 p-4">
                {(next.checklist.length > 0 || next.holder) && (
                    <dl className="border-accent rounded-box divide-accent grid min-w-0 divide-y border sm:auto-cols-fr sm:grid-flow-col sm:divide-x sm:divide-y-0">
                        {next.checklist.map((item) => (
                            <StripItem key={item.key} item={item} />
                        ))}
                        {next.holder && (
                            <div className="min-w-0 px-4 py-3">
                                <dt className={LABEL}>Held By</dt>
                                <dd className="mt-1 text-sm font-semibold">{next.holder}</dd>
                            </div>
                        )}
                    </dl>
                )}

                {hardcopyForms.map(
                    (item) =>
                        item.hardcopy_form && (
                            <HardcopyRecordForm
                                key={item.key}
                                caseId={caseId}
                                dates={item.hardcopy_form}
                                onSaved={(day) => onNotify?.(`Hardcopy Received · ${formatDay(day)}`)}
                            />
                        ),
                )}

                {reasons.map((action) => (
                    <p key={action.key} id={`next-step-${action.key}-reason`} className="text-base-content/70 flex items-start gap-2 text-sm">
                        <Info className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        <span>{action.disabled_reason}</span>
                    </p>
                ))}

                {/* The step's own form opens under the strip. */}
                {expandedAction && inlineForm(expandedAction)}

                {next.queries.length > 0 && (
                    <section aria-labelledby="open-queries-heading" className="min-w-0 space-y-2">
                        <h3 id="open-queries-heading" className={LABEL}>
                            Open Queries
                        </h3>
                        <ul className="list border-accent rounded-box border">
                            {next.queries.map((q) => (
                                <li key={q.id} className="list-row items-center gap-3 px-3 py-2.5 text-sm">
                                    <div className="list-col-grow min-w-0 space-y-0.5">
                                        <p className="font-medium">{q.title}</p>
                                        <p className="text-base-content/70">
                                            {q.status_label}
                                            {!q.action && q.waiting_on && ` · ${q.waiting_on}`}
                                        </p>
                                    </div>
                                    {q.action && (
                                        <Button type="button" size="sm" variant="outline" className="capitalize" onClick={onOpenQueries}>
                                            <MessagesSquare className="size-4" aria-hidden="true" />
                                            {q.action}
                                            <span className="sr-only">: {q.title}</span>
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {children}
            </div>

            <footer className="border-base-300 bg-base-100 sticky bottom-0 flex flex-wrap items-center justify-between gap-2 border-t px-4 py-3">
                {/* Backlog, 2026-11-25: the request letter, for anyone who can see the case (the route checks it). */}
                <a href={route('cases.letter', caseId)} className="btn btn-ghost btn-sm capitalize" download>
                    <FileDown className="size-4" aria-hidden="true" />
                    Export PDF
                </a>
                <div className="flex flex-wrap justify-end gap-2">
                    {secondary.map(button)}
                    {primary.map(button)}
                </div>
            </footer>

            {next.actions
                .filter((a) => a.key in SIMPLE_ROUTES)
                .map((action) => (
                    <ConfirmAction
                        key={action.key}
                        caseId={caseId}
                        action={action}
                        open={dialog === action.key}
                        onOpenChange={(o) => setDialog(o ? action.key : null)}
                    />
                ))}
        </div>
    );
}
