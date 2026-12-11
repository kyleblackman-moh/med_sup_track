import { HardcopyUpload } from '@/components/cases/hardcopy-question';
import { MessageField } from '@/components/cases/queries-panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { type CaseFlow } from '@/types/cases';
import { router, useForm, usePoll } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, CircleAlert, CircleCheck, Clock, FileUp, LoaderCircle, MessageSquarePlus, Send, X } from 'lucide-react';
import { type FormEvent, useState } from 'react';

const LABEL = 'label text-base-content text-sm font-medium capitalize';

const QUESTIONS = { priority: 'Priority', hardcopy: 'Hardcopy Received?' } as const;

type When = 'now' | 'in_24_hours';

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
        const options = { onSuccess: onClose, onError: () => setChoosing(false) };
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
            : choosing
              ? 'When Should It Be Sent?'
              : kind === 'letter'
                ? 'Upload Non-Objection Letter'
                : 'Query Vendor';

    return (
        <Dialog open onOpenChange={(open) => !open && !processing && !uploading && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription className="font-mono">{reference ?? 'This request'}</DialogDescription>
                </DialogHeader>

                {kind === null && (
                    <div className="grid min-w-0 grid-cols-1 gap-3">
                        <div className="border-base-300 rounded-box mb-1 border p-3">
                            <HardcopyUpload
                                caseId={caseId}
                                flow={flow}
                                canRecord={canRecordHardcopy}
                                idPrefix="complete-hardcopy"
                                onBusy={setUploading}
                            />
                        </div>
                        <button
                            type="button"
                            className="btn btn-primary h-auto justify-start gap-3 py-4 text-left"
                            disabled={uploading}
                            onClick={() => setKind('letter')}
                        >
                            <FileUp className="size-5 shrink-0" aria-hidden="true" />
                            <span className="capitalize">Upload Non-Objection Letter</span>
                        </button>
                        <button
                            type="button"
                            className="btn btn-outline h-auto justify-start gap-3 py-4 text-left"
                            disabled={!flow.can_query || uploading}
                            aria-describedby={flow.can_query ? undefined : 'query-unavailable'}
                            onClick={() => setKind('query')}
                        >
                            <MessageSquarePlus className="size-5 shrink-0" aria-hidden="true" />
                            <span className="capitalize">Query Vendor</span>
                        </button>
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

                {kind !== null && choosing && (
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
                            {processing ? 'Sending…' : 'You can cancel during the 24 hours. Once sent, it cannot be taken back.'}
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
            <fieldset className="fieldset py-0">
                <label className={LABEL} htmlFor="letter-file">
                    Signed Letter
                </label>
                <input
                    id="letter-file"
                    type="file"
                    accept="application/pdf,.pdf"
                    aria-required="true"
                    className="file-input w-full"
                    onChange={(e) => onFile(e.target.files?.[0] ?? null)}
                    aria-invalid={fileError ? true : undefined}
                    aria-describedby="letter-file-hint letter-file-error"
                />
                <p id="letter-file-hint" className="label whitespace-normal">
                    {data.file ? `Chosen: ${data.file.name}` : `PDF only, up to ${Math.round(flow.limits.max_size_kb / 1024)} MB.`}
                </p>
                <InputError id="letter-file-error" message={fileError} />
            </fieldset>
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

/** A new file for an issued letter; the vendor keeps the earlier one until this one is checked. */
export function ReplaceLetterDialog({ caseId, flow, onClose }: { caseId: string; flow: CaseFlow; onClose: () => void }) {
    const form = useForm<{ file: File | null; letter_date: string }>({ file: null, letter_date: flow.today });
    const errors = form.errors as Record<string, string>;
    const tooLarge = form.data.file !== null && form.data.file.size > flow.limits.max_size_kb * 1024;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('cases.send.letter.replace', caseId), { forceFormData: true, onSuccess: onClose });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !form.processing && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Replace the Letter</DialogTitle>
                    <DialogDescription>
                        The vendor gets the new letter as soon as it passes the virus check. The earlier one stays in the records.
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} noValidate className="grid min-w-0 gap-3">
                    <LetterFields
                        data={form.data}
                        onFile={(file) => form.setData('file', file)}
                        onDate={(day) => form.setData('letter_date', day)}
                        flow={flow}
                        fileError={tooLarge ? 'This file is too large.' : errors.file}
                        dateError={errors.letter_date}
                    />
                    <InputError message={errors.send} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" disabled={form.processing} onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing || form.data.file === null || tooLarge || form.data.letter_date === ''}>
                            {form.processing ? 'Uploading…' : 'Replace Letter'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** What is waiting to go to the vendor (with Cancel Sending), or why the last one did not go. */
export function SendNotice({ caseId, flow }: { caseId: string; flow: CaseFlow }) {
    const [cancelling, setCancelling] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const { waiting, failure } = flow;
    const busy = (waiting !== null && !waiting.scheduled) || waiting?.checking || flow.hardcopy_scan?.state === 'checking';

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
            {busy && <PageRefresh />}

            {waiting === null && failure && (
                <div role="alert" className="alert alert-soft alert-error">
                    <CircleAlert className="size-5" aria-hidden="true" />
                    <span className="text-sm">{failure}</span>
                </div>
            )}

            {waiting !== null && (
                <div role="status" className="alert alert-soft alert-info alert-vertical sm:alert-horizontal items-start">
                    {waiting.scheduled ? <Clock className="size-5" aria-hidden="true" /> : <LoaderCircle className="size-5" aria-hidden="true" />}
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

/** While a virus check runs, the page asks again every few seconds. */
function PageRefresh() {
    usePoll(5000);

    return null;
}
