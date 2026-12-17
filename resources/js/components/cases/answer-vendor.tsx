import { HardcopyUpload } from '@/components/cases/hardcopy-question';
import { MessageField } from '@/components/cases/queries-panel';
import InputError from '@/components/input-error';
import { PageRefresh } from '@/components/page-refresh';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FileDrop } from '@/components/ui/file-drop';
import { cn } from '@/lib/utils';
import { type CaseFlow } from '@/types/cases';
import { router, useForm } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowRight,
    ChevronRight,
    CircleAlert,
    CircleCheck,
    Clock,
    FileUp,
    type LucideIcon,
    MessageSquarePlus,
    Send,
    X,
} from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';

const LABEL = 'label text-base-content text-sm font-medium capitalize';

const QUESTIONS = { priority: 'Priority', hardcopy: 'Hardcopy Received?' } as const;

type When = 'now' | 'in_24_hours';

/** How long the "sent" picture stays before the pop-up closes by itself. */
const SENT_FOR_MS = 1600;

/**
 * Kyle, 2026-12-10: the end of each screen. Next leads to the next one; the
 * last has Complete, which opens the answer to the vendor. Complete waits for
 * the priority, the hardcopy answer and every screen to have been opened ("the
 * objective is to make sure they read all the information first"). At the end
 * of the content on purpose, not sticky.
 */
export function FlowFooter({
    flow,
    next,
    back,
    unread,
    onComplete,
}: {
    flow: CaseFlow;
    next: { label: string; go: () => void } | null;
    back: (() => void) | null;
    /** Labels of the screens not opened yet. */
    unread: string[];
    onComplete: () => void;
}) {
    const missing = flow.unanswered.map((key) => QUESTIONS[key]);
    const blocked = missing.length > 0 || unread.length > 0 || flow.waiting !== null;

    return (
        <div className="border-base-300 flex flex-wrap items-center justify-between gap-3 border-t pt-4 print:hidden">
            <div id="flow-hint" role="status" className="text-sm">
                {next === null && flow.waiting !== null && <p>An answer is already waiting to be sent.</p>}
                {next === null && flow.waiting === null && missing.length > 0 && (
                    <p>
                        Answer at the top first: <span className="font-semibold">{missing.join(', ')}</span>
                    </p>
                )}
                {next === null && unread.length > 0 && (
                    <p>
                        Read first: <span className="font-semibold">{unread.join(', ')}</span>
                    </p>
                )}
            </div>
            <div className="ml-auto flex flex-wrap items-center gap-2">
                {back && (
                    <Button type="button" variant="outline" onClick={back}>
                        <ArrowLeft aria-hidden="true" />
                        Back
                    </Button>
                )}
                {next ? (
                    <Button type="button" onClick={next.go}>
                        Next<span className="sr-only">: {next.label}</span>
                        <ArrowRight aria-hidden="true" />
                    </Button>
                ) : (
                    <Button type="button" disabled={blocked} aria-haspopup="dialog" aria-describedby="flow-hint" onClick={onComplete}>
                        <CircleCheck aria-hidden="true" />
                        Complete
                    </Button>
                )}
            </div>
        </div>
    );
}

/** Complete: the letter or a query, then when to send it. */
export function AnswerVendorDialog({
    caseId,
    reference,
    flow,
    canRecordHardcopy,
    onClose,
}: {
    caseId: string;
    reference: string | null;
    flow: CaseFlow;
    canRecordHardcopy: boolean;
    onClose: () => void;
}) {
    const [kind, setKind] = useState<'letter' | 'query' | null>(null);
    const [choosing, setChoosing] = useState(false);
    // Kyle, 2026-12-11: once chosen, the pop-up shows the letter or query going (or its clock starting).
    const [sending, setSending] = useState<{ when: When; done: boolean } | null>(null);
    // A second request would cut off a scan still uploading, so the choices wait for it.
    const [uploading, setUploading] = useState(false);
    const letter = useForm<{ file: File | null; letter_date: string }>({ file: null, letter_date: flow.today });
    const query = useForm({ subject: '', body: '' });
    const processing = letter.processing || query.processing;
    const errors = { ...letter.errors, ...query.errors } as Record<string, string>;
    const maxBytes = flow.limits.max_size_kb * 1024;
    const tooLarge = letter.data.file !== null && letter.data.file.size > maxBytes;
    const ready =
        kind === 'letter'
            ? letter.data.file !== null && !tooLarge && letter.data.letter_date !== ''
            : query.data.body.trim().length >= flow.limits.body_min;

    const send = (when: When) => {
        setSending({ when, done: false });
        const options = {
            onSuccess: () => setSending({ when, done: true }),
            onError: () => {
                setSending(null);
                setChoosing(false);
            },
            // A lost connection calls neither of the two: back to the choice.
            onFinish: () => setSending((now) => (now?.done ? now : null)),
        };
        if (kind === 'letter') {
            letter.transform((data) => ({ ...data, when }));
            letter.post(route('cases.send.letter', caseId), { ...options, forceFormData: true });
        } else {
            query.transform((data) => ({ ...data, when }));
            query.post(route('cases.send.query', caseId), options);
        }
    };

    const toSend = (e: FormEvent) => {
        e.preventDefault();
        if (ready) {
            setChoosing(true);
        }
    };

    const title =
        kind === null
            ? 'Complete the Review'
            : sending
              ? kind === 'letter'
                  ? 'Non-Objection Letter'
                  : 'Query Vendor'
              : choosing
                ? 'When Should It Be Sent?'
                : kind === 'letter'
                  ? 'Upload Non-Objection Letter'
                  : 'Query Vendor';

    return (
        <Dialog open onOpenChange={(open) => !open && !processing && !uploading && onClose()}>
            <DialogContent>
                {/* Kyle, 2026-12-11: the reference above the title, and a rule under both. */}
                <DialogHeader className="border-base-300 -mx-6 gap-2 border-b px-6 pb-4 text-left">
                    <DialogDescription className="font-mono text-xs font-medium">{reference ?? 'This request'}</DialogDescription>
                    <DialogTitle>{title}</DialogTitle>
                </DialogHeader>

                {kind === null && (
                    <div className="grid min-w-0 grid-cols-1 gap-3">
                        {/* Kyle, 2026-12-11: not shown once the hardcopy is uploaded (unless its virus check refused it). */}
                        {(flow.hardcopy_scan === null || flow.hardcopy_scan.state === 'refused') && (
                            <div className="border-base-300 rounded-box mb-1 border p-4">
                                <HardcopyUpload
                                    caseId={caseId}
                                    flow={flow}
                                    canRecord={canRecordHardcopy}
                                    idPrefix="complete-hardcopy"
                                    onBusy={setUploading}
                                />
                            </div>
                        )}
                        <DecisionCard
                            icon={FileUp}
                            title="Upload Non-Objection Letter"
                            text="Approve the request. The vendor receives the signed letter."
                            primary
                            disabled={uploading}
                            onClick={() => setKind('letter')}
                        />
                        <DecisionCard
                            icon={MessageSquarePlus}
                            title="Query Vendor"
                            text="Ask for clarification before you decide."
                            disabled={!flow.can_query || uploading}
                            describedBy={flow.can_query ? undefined : 'query-unavailable'}
                            onClick={() => setKind('query')}
                        />
                        {!flow.can_query && (
                            <p id="query-unavailable" className="text-base-content/70 text-sm">
                                A query to the vendor is already open. Reply to it on the Queries tab.
                            </p>
                        )}
                    </div>
                )}

                {kind !== null && !choosing && (
                    <form onSubmit={toSend} noValidate className="grid min-w-0 gap-3">
                        {kind === 'letter' ? (
                            <LetterFields
                                data={letter.data}
                                onFile={(file) => letter.setData('file', file)}
                                onDate={(day) => letter.setData('letter_date', day)}
                                flow={flow}
                                fileError={tooLarge ? 'This file is too large.' : errors.file}
                                dateError={errors.letter_date}
                            />
                        ) : (
                            <>
                                <fieldset className="fieldset py-0">
                                    <label className={LABEL} htmlFor="vendor-query-subject">
                                        Subject
                                    </label>
                                    <input
                                        id="vendor-query-subject"
                                        type="text"
                                        className="input w-full"
                                        maxLength={flow.limits.subject}
                                        value={query.data.subject}
                                        onChange={(e) => query.setData('subject', e.target.value)}
                                        aria-invalid={errors.subject ? true : undefined}
                                        aria-describedby="vendor-query-subject-hint vendor-query-subject-error"
                                    />
                                    <p id="vendor-query-subject-hint" className="label">
                                        Optional.
                                    </p>
                                    <InputError id="vendor-query-subject-error" message={errors.subject} />
                                </fieldset>
                                <MessageField
                                    id="vendor-query-body"
                                    value={query.data.body}
                                    onChange={(v) => query.setData('body', v)}
                                    error={errors.body}
                                />
                            </>
                        )}
                        <InputError message={errors.send ?? errors.when} />
                        <DialogFooter>
                            <Button type="button" variant="ghost" onClick={() => setKind(null)}>
                                Back
                            </Button>
                            <Button type="submit" disabled={!ready}>
                                <Send aria-hidden="true" />
                                Send
                            </Button>
                        </DialogFooter>
                    </form>
                )}

                {kind !== null && sending && (
                    <SendingPicture what={kind === 'letter' ? 'letter' : 'query'} when={sending.when} done={sending.done} onEnd={onClose} />
                )}

                {kind !== null && choosing && !sending && (
                    <div className="grid gap-3">
                        <button
                            type="button"
                            className="btn btn-success h-auto py-4 capitalize"
                            disabled={processing}
                            onClick={() => send('in_24_hours')}
                        >
                            <Clock className="size-5 shrink-0" aria-hidden="true" />
                            Send in 24 Hours
                        </button>
                        <button type="button" className="btn btn-error h-auto py-4 capitalize" disabled={processing} onClick={() => send('now')}>
                            <Send className="size-5 shrink-0" aria-hidden="true" />
                            Send Immediately
                        </button>
                        <p role="status" className="text-base-content/70 text-sm">
                            You can cancel during the 24 hours. Once sent, it cannot be taken back.
                        </p>
                        <DialogFooter>
                            <Button type="button" variant="ghost" disabled={processing} onClick={() => setChoosing(false)}>
                                Back
                            </Button>
                        </DialogFooter>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * Kyle, 2026-12-11: what happens after Send Immediately or Send in 24 Hours.
 * While the server works, the paper plane (or the clock) waits inside a
 * turning ring; then the plane flies off, or the clock's hand goes round, and
 * a tick says it is done. The words say the same, so nothing depends on the
 * movement, and with reduced motion the pictures simply change.
 */
function SendingPicture({ what, when, done, onEnd }: { what: 'letter' | 'query'; when: When; done: boolean; onEnd: () => void }) {
    useEffect(() => {
        if (!done) {
            return;
        }
        const timer = window.setTimeout(onEnd, SENT_FOR_MS);
        return () => window.clearTimeout(timer);
        // Only once, when it is done.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [done]);

    const now = when === 'now';
    const Icon = now ? Send : Clock;
    const text = done
        ? now
            ? ['On Its Way', `The ${what} is going to the vendor.`]
            : ['Scheduled', `The ${what} goes to the vendor in 24 hours. You can cancel it until then.`]
        : now
          ? ['Sending…', `Sending the ${what} to the vendor.`]
          : ['Scheduling…', `Setting the ${what} to go in 24 hours.`];

    return (
        <div className="grid justify-items-center gap-4 overflow-hidden py-8 text-center motion-safe:transition motion-safe:duration-300 motion-safe:starting:scale-95 motion-safe:starting:opacity-0">
            <div className="relative grid size-28 place-items-center" aria-hidden="true">
                {!done && <span className="loading loading-ring text-primary absolute inset-0 size-28" />}
                <span
                    className={cn(
                        'grid size-16 place-items-center rounded-full motion-safe:transition-colors motion-safe:duration-500',
                        done ? 'bg-success text-success-content' : 'bg-primary text-primary-content',
                    )}
                >
                    <Icon
                        className={cn(
                            'col-start-1 row-start-1 size-7 ease-in motion-safe:transition motion-safe:duration-700',
                            done && (now ? 'translate-x-40 -translate-y-24 opacity-0' : 'rotate-[360deg] opacity-0'),
                        )}
                    />
                    <CircleCheck
                        className={cn(
                            'col-start-1 row-start-1 size-8 motion-safe:transition motion-safe:delay-500 motion-safe:duration-300',
                            done ? 'scale-100 opacity-100' : 'scale-50 opacity-0',
                        )}
                    />
                </span>
            </div>
            <div role="status" className="grid gap-1">
                <p className="text-lg font-semibold capitalize">{text[0]}</p>
                <p className="text-base-content/70 text-sm">{text[1]}</p>
            </div>
        </div>
    );
}

/** Kyle, 2026-12-11: one way to answer the vendor: an icon, its name and what it does. */
function DecisionCard({
    icon: Icon,
    title,
    text,
    primary = false,
    disabled,
    describedBy,
    onClick,
}: {
    icon: LucideIcon;
    title: string;
    text: string;
    primary?: boolean;
    disabled: boolean;
    describedBy?: string;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            className={cn(
                'btn h-auto w-full justify-start gap-4 p-4 text-left whitespace-normal',
                primary ? 'btn-primary' : 'btn-outline border-base-300 hover:bg-base-200 hover:text-base-content',
            )}
            disabled={disabled}
            aria-describedby={describedBy}
            onClick={onClick}
        >
            <span className={cn('rounded-field grid size-10 shrink-0 place-items-center', primary ? 'bg-primary-content/15' : 'bg-base-200')}>
                <Icon className="size-5" aria-hidden="true" />
            </span>
            <span className="grid min-w-0 grow gap-1">
                <span className="text-sm font-semibold capitalize">{title}</span>
                <span className="text-xs leading-normal font-normal">{text}</span>
            </span>
            <ChevronRight className="size-4 shrink-0" aria-hidden="true" />
        </button>
    );
}

function LetterFields({
    data,
    onFile,
    onDate,
    flow,
    fileError,
    dateError,
}: {
    data: { file: File | null; letter_date: string };
    onFile: (file: File | null) => void;
    onDate: (day: string) => void;
    flow: CaseFlow;
    fileError?: string;
    dateError?: string;
}) {
    return (
        <>
            <FileDrop
                id="letter-file"
                label="Signed Letter"
                file={data.file}
                onFile={onFile}
                hint={`PDF only, up to ${Math.round(flow.limits.max_size_kb / 1024)} MB.`}
                error={fileError}
            />
            <fieldset className="fieldset py-0">
                <label className={LABEL} htmlFor="sent-letter-date">
                    Letter Date
                </label>
                <DatePicker
                    id="sent-letter-date"
                    required
                    max={flow.today}
                    value={data.letter_date}
                    onChange={onDate}
                    invalid={Boolean(dateError)}
                    describedBy="sent-letter-date-hint sent-letter-date-error"
                />
                <p id="sent-letter-date-hint" className="label">
                    The date on the signed letter.
                </p>
                <InputError id="sent-letter-date-error" message={dateError} />
            </fieldset>
        </>
    );
}

/** On its way to the vendor now (not held for later), or its file is still being checked. */
export const isSending = ({ waiting }: CaseFlow) => (waiting !== null && !waiting.scheduled) || waiting?.checking === true;

/** What is waiting to go to the vendor (with Cancel Sending), or why the last one did not go. */
export function SendNotice({ caseId, flow }: { caseId: string; flow: CaseFlow }) {
    const [cancelling, setCancelling] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const { waiting, failure } = flow;
    const sending = isSending(flow);

    const cancel = () => {
        if (waiting === null) {
            return;
        }
        setCancelling(true);
        router.post(
            route('cases.send.cancel', [caseId, waiting.id]),
            {},
            { preserveScroll: true, onError: (errors) => setError(errors.send), onFinish: () => setCancelling(false) },
        );
    };

    return (
        <>
            {sending && <PageRefresh only={['flow']} />}
            {/* Kyle, 2026-12-11: only the hardcopy is being checked, so only its line changes. */}
            {!sending && flow.hardcopy_scan?.state === 'checking' && <PageRefresh only={['flow', 'documents']} />}

            {waiting === null && failure && (
                <div role="alert" className="alert alert-soft alert-error">
                    <CircleAlert className="size-5" aria-hidden="true" />
                    <span className="text-sm">{failure}</span>
                </div>
            )}

            {waiting !== null && (
                <div role="status" className="alert alert-soft alert-info alert-vertical sm:alert-horizontal items-start">
                    {waiting.scheduled ? (
                        <Clock className="size-5" aria-hidden="true" />
                    ) : (
                        <span className="loading loading-spinner loading-sm" aria-hidden="true" />
                    )}
                    <div className="min-w-0 text-sm">
                        <h2 className="font-semibold capitalize">
                            {waiting.kind === 'QUERY' ? 'Query' : 'Non-Objection Letter'}{' '}
                            {waiting.scheduled ? `Will Be Sent ${waiting.due_label}` : 'Is Being Sent'}
                        </h2>
                        {waiting.file_name && <p className="break-words">{waiting.file_name}</p>}
                        {waiting.subject && <p className="font-medium break-words">{waiting.subject}</p>}
                        {waiting.body && <p className="break-words whitespace-pre-line">{waiting.body}</p>}
                        <p>
                            {waiting.checking ? 'Checking the letter for viruses. ' : ''}
                            {waiting.by ? `Sent by ${waiting.by}.` : ''}
                        </p>
                        <InputError message={error} />
                    </div>
                    <button type="button" className="btn btn-sm capitalize" disabled={cancelling} onClick={cancel}>
                        <X className="size-4" aria-hidden="true" />
                        {cancelling ? 'Cancelling…' : 'Cancel Sending'}
                    </button>
                </div>
            )}
        </>
    );
}
