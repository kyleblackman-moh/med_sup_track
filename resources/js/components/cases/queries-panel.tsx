import { actionTextareaClass } from '@/components/cases/action-panel';
import InputError from '@/components/input-error';
import { attachmentErrors, AttachmentPicker, QueryAttachmentList } from '@/components/queries/query-attachments';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { StatusPill } from '@/components/ui/status-pill';
import { cn } from '@/lib/utils';
import { type StaffQueries, type StaffQuery, type StaffQueryMessage } from '@/types/cases';
import { useForm } from '@inertiajs/react';
import { ChevronRight, MessageSquarePlus, Reply } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';

const BODY_MAX = 2000;
/** QueryService::SUBJECT_MAX. */
const SUBJECT_MAX = 150;

/** The message box shared by Raise, Answer and Add a Message (and the Queries page). */
export function MessageField({
    id,
    value,
    onChange,
    error,
    autoFocus,
}: {
    id: string;
    value: string;
    onChange: (v: string) => void;
    error?: string;
    autoFocus?: boolean;
}) {
    return (
        <fieldset className="fieldset py-0">
            <label className="label text-base-content text-sm font-medium capitalize" htmlFor={id}>
                Message
            </label>
            <textarea
                id={id}
                aria-label="Message"
                aria-required="true"
                autoFocus={autoFocus}
                rows={3}
                maxLength={BODY_MAX}
                className={actionTextareaClass}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                aria-invalid={error ? true : undefined}
                aria-describedby={`${id}-hint ${id}-error`}
            />
            <p id={`${id}-hint`} className="label">
                Up to {BODY_MAX} characters.
            </p>
            <InputError id={`${id}-error`} message={error} />
        </fieldset>
    );
}

/**
 * Kyle, 2026-12-08: Raise Query as a pop-up window (the header's Raise Query
 * and the Queries tab's New Query both open it). The case reference and item,
 * Send Query To (the routes the server allows this user; the first is chosen),
 * and the message. Cancel, the close button, Esc or a click outside close it;
 * a sent query calls onSent with the route's label.
 */
export function RaiseQueryDialog({
    caseId,
    routes,
    reference,
    open,
    onOpenChange,
    onSent,
    initialRoute,
}: {
    caseId: string;
    routes: { id: number; label: string }[];
    reference: string;
    /** Kyle, 2026-12-09: the route chosen when the dialog opens (Query the Vendor picks the vendor's). */
    initialRoute?: number | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSent: (routeLabel: string) => void;
}) {
    const form = useForm<{ route: string; subject: string; body: string; attachments: File[] }>({
        route: routes.length > 0 ? String(routes[0].id) : '',
        subject: '',
        body: '',
        attachments: [],
    });
    const errors = form.errors as Record<string, string>;

    useEffect(() => {
        if (open && initialRoute != null && routes.some((r) => r.id === initialRoute)) {
            form.setData('route', String(initialRoute));
        }
        // Only when it opens: the user may change the choice afterwards.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, initialRoute]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const label = routes.find((r) => String(r.id) === form.data.route)?.label ?? '';
        form.post(route('cases.queries.store', caseId), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('subject', 'body', 'attachments');
                onOpenChange(false);
                onSent(label);
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={(o) => !form.processing && onOpenChange(o)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2 capitalize">
                        <MessageSquarePlus className="size-4 shrink-0" aria-hidden="true" />
                        Send Query
                    </DialogTitle>
                    <DialogDescription className="truncate font-mono text-sm">{reference}</DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} noValidate className="min-w-0 space-y-3">
                    <fieldset className="fieldset py-0">
                        <label className="label text-base-content text-sm font-medium capitalize" htmlFor="query-route">
                            Send Query To
                        </label>
                        <select
                            id="query-route"
                            className="select w-full"
                            value={form.data.route}
                            onChange={(e) => form.setData('route', e.target.value)}
                            aria-invalid={errors.route ? true : undefined}
                            aria-describedby="query-route-error"
                        >
                            {routes.map((r) => (
                                <option key={r.id} value={String(r.id)}>
                                    {r.label}
                                </option>
                            ))}
                        </select>
                        <InputError id="query-route-error" message={errors.route} />
                    </fieldset>
                    <fieldset className="fieldset py-0">
                        <label className="label text-base-content text-sm font-medium capitalize" htmlFor="query-subject">
                            Subject
                        </label>
                        <input
                            id="query-subject"
                            type="text"
                            className="input w-full"
                            maxLength={SUBJECT_MAX}
                            value={form.data.subject}
                            onChange={(e) => form.setData('subject', e.target.value)}
                            aria-invalid={errors.subject ? true : undefined}
                            aria-describedby="query-subject-hint query-subject-error"
                            autoFocus
                        />
                        <p id="query-subject-hint" className="label">
                            Optional. Up to {SUBJECT_MAX} characters.
                        </p>
                        <InputError id="query-subject-error" message={errors.subject} />
                    </fieldset>
                    <MessageField id="query-body" value={form.data.body} onChange={(v) => form.setData('body', v)} error={errors.body} />
                    {/* Kyle, 2026-12-16: files with the query. */}
                    <AttachmentPicker
                        id="query-files"
                        files={form.data.attachments}
                        onChange={(files) => form.setData('attachments', files)}
                        errors={attachmentErrors(errors)}
                        disabled={form.processing}
                    />
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="capitalize"
                            disabled={form.processing}
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            size="sm"
                            className="capitalize active:scale-[0.97]"
                            disabled={form.processing || form.data.route === '' || form.data.body.trim() === ''}
                        >
                            {form.processing && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                            {form.processing ? 'Sending…' : 'Send Query'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * The CMO's forward of a held message, with a confirmation that names the
 * destination. The button sits in the query's footer; it names the message
 * it forwards for screen readers.
 */
function ForwardMessage({ caseId, queryId, message }: { caseId: string; queryId: string; message: StaffQueryMessage }) {
    const [open, setOpen] = useState(false);
    const form = useForm({});
    const errors = Object.values(form.errors as Record<string, string>);

    if (!message.forward) {
        return null;
    }

    const submit = () =>
        form.post(route('cases.queries.forward', [caseId, queryId, message.id]), { preserveScroll: true, onSuccess: () => setOpen(false) });

    return (
        <>
            <Button type="button" size="sm" className="active:scale-[0.97]" onClick={() => setOpen(true)}>
                {message.forward.label}
                {message.sent_on && <span className="sr-only"> (message of {message.sent_on})</span>}
            </Button>
            <Dialog open={open} onOpenChange={(o) => !form.processing && setOpen(o)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{message.forward.title}</DialogTitle>
                        <DialogDescription>{message.forward.body}</DialogDescription>
                    </DialogHeader>
                    {errors.map((m) => (
                        <InputError key={m} message={m} />
                    ))}
                    <DialogFooter className="gap-2">
                        <Button type="button" variant="ghost" onClick={() => setOpen(false)} disabled={form.processing}>
                            Cancel
                        </Button>
                        <Button type="button" onClick={submit} disabled={form.processing}>
                            {form.processing && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                            {form.processing ? 'Forwarding…' : message.forward.label}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** Columns in the Queries table (the detail row spans them all). */
const COLUMNS = 6;

/**
 * One query as one table row group (Kyle, 2026-12-07: the Queries tab is a
 * table). The row shows the title, who it is between, who holds it, the
 * status, the date raised and the message count; the title is a button that
 * opens a detail row under it with the thread, the reply box behind its
 * button, and the buttons in a footer row. A query waiting on this user opens
 * by itself.
 */
function QueryRow({ caseId, query }: { caseId: string; query: StaffQuery }) {
    const reply = useForm<{ body: string; attachments: File[] }>({ body: '', attachments: [] });
    const close = useForm({});
    const [confirmClose, setConfirmClose] = useState(false);
    // Kyle, 2026-11-27: only what waits on this user (the server's rule), not every query they could add to.
    const actionNeeded = query.needs_my_answer || query.needs_my_forward;
    const [open, setOpen] = useState(actionNeeded);
    // Kyle, 2026-11-27: a query waiting on this user's answer opens with the answer box ready.
    const [replying, setReplying] = useState(query.needs_my_answer);
    const replyId = `query-${query.id}-reply`;
    const detailId = `query-${query.id}-detail`;
    const forwards = query.messages.filter((m) => m.forward);
    const replyError = reply.errors.body ?? (reply.errors as Record<string, string>).reply;
    const replyFileErrors = attachmentErrors(reply.errors as Record<string, string>);
    const showReply = query.can_reply && (replying || Boolean(replyError) || replyFileErrors.length > 0);
    const hasActions = query.can_close || query.can_reply || forwards.length > 0;
    const expanded = open || Boolean(replyError);

    const submitReply = (e: FormEvent) => {
        e.preventDefault();
        reply.post(route('cases.queries.reply', [caseId, query.id]), {
            preserveScroll: true,
            onSuccess: () => {
                reply.reset();
                setReplying(false);
            },
        });
    };

    const cancelReply = () => {
        reply.reset();
        reply.clearErrors();
        setReplying(false);
    };

    return (
        <tbody className="border-base-300 border-b last:border-b-0">
            <tr className={cn('hover:bg-base-200 align-top motion-safe:transition-colors', actionNeeded && 'bg-warning/10')}>
                <td className="min-w-56">
                    <button
                        type="button"
                        className="flex w-full min-w-0 items-start gap-2 text-left font-medium focus-visible:outline-2 focus-visible:outline-offset-2"
                        aria-expanded={expanded}
                        aria-controls={detailId}
                        onClick={() => setOpen(!expanded)}
                    >
                        <ChevronRight
                            className={cn('text-base-content/70 mt-0.5 size-4 shrink-0 motion-safe:transition-transform', expanded && 'rotate-90')}
                            aria-hidden="true"
                        />
                        <span className="min-w-0 break-words">
                            {query.subject && <span className="block font-semibold">{query.subject}</span>}
                            <span className={cn(query.subject && 'text-base-content/70 block text-xs')}>{query.title}</span>
                        </span>
                    </button>
                    {actionNeeded && <span className="badge badge-soft badge-warning badge-sm ms-6 mt-1 capitalize">Action needed</span>}
                </td>
                <td className="min-w-44">
                    {query.thread.from} <span aria-hidden="true">→</span>
                    <span className="sr-only">to</span> {query.thread.to}
                </td>
                <td className="min-w-32">{query.thread.holder ?? '—'}</td>
                <td>
                    <StatusPill label={query.status_label} tone={query.status_tone} className="capitalize" />
                </td>
                <td className="whitespace-nowrap tabular-nums">{query.raised_on ?? '—'}</td>
                <td className="text-right tabular-nums">{query.messages.length}</td>
            </tr>

            {expanded && (
                <tr id={detailId} className="bg-base-200/50">
                    <td colSpan={COLUMNS} className="p-0">
                        <form onSubmit={query.can_reply ? submitReply : (e) => e.preventDefault()} noValidate className="min-w-0 space-y-3 p-4">
                            {query.raised_by && (
                                <p className="text-base-content/70 text-sm">
                                    Raised by {query.raised_by}
                                    {query.raised_on && ` on ${query.raised_on}`}
                                </p>
                            )}
                            {query.waiting_on && <p className="text-sm">{query.waiting_on}</p>}
                            {query.read_only && (
                                <p className="text-base-content/70 text-sm">You can read this query. You are not one of its sides.</p>
                            )}

                            <ol className="list bg-base-100 rounded-box border-base-300 border">
                                {query.messages.map((m) => (
                                    <li key={m.id} className="list-row block space-y-1 py-2.5">
                                        <p className="text-xs">
                                            <span className="font-medium">{m.from_label}</span>
                                            {m.author && <span className="text-base-content/70"> ({m.author})</span>}
                                            <span className="text-base-content/70"> to {m.to_label}</span>
                                            {m.sent_on && <span className="text-base-content/70 tabular-nums"> · {m.sent_on}</span>}
                                        </p>
                                        <p className="text-sm whitespace-pre-line">{m.body}</p>
                                        <QueryAttachmentList attachments={m.attachments} />
                                        <p className="text-base-content/70 text-xs">{m.state}</p>
                                    </li>
                                ))}
                            </ol>

                            {showReply && (
                                <>
                                    <MessageField
                                        id={replyId}
                                        autoFocus
                                        value={reply.data.body}
                                        onChange={(v) => reply.setData('body', v)}
                                        error={replyError}
                                    />
                                    {/* Kyle, 2026-12-16: files with every reply. */}
                                    <AttachmentPicker
                                        id={`${replyId}-files`}
                                        files={reply.data.attachments}
                                        onChange={(files) => reply.setData('attachments', files)}
                                        errors={replyFileErrors}
                                        disabled={reply.processing}
                                    />
                                </>
                            )}

                            {hasActions && (
                                <div className="border-base-300 flex flex-wrap items-center justify-end gap-2 border-t pt-3 [&_.btn]:capitalize">
                                    {showReply ? (
                                        <>
                                            <Button type="button" variant="ghost" size="sm" disabled={reply.processing} onClick={cancelReply}>
                                                Cancel
                                            </Button>
                                            <Button
                                                type="submit"
                                                size="sm"
                                                className="active:scale-[0.97]"
                                                disabled={reply.processing || reply.data.body.trim() === ''}
                                            >
                                                {reply.processing && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                                                {reply.processing ? 'Sending…' : query.reply_label}
                                            </Button>
                                        </>
                                    ) : (
                                        <>
                                            {query.can_close && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="active:scale-[0.97]"
                                                    onClick={() => setConfirmClose(true)}
                                                >
                                                    Close Query
                                                </Button>
                                            )}
                                            {forwards.map((m) => (
                                                <ForwardMessage key={m.id} caseId={caseId} queryId={query.id} message={m} />
                                            ))}
                                            {query.can_reply && (
                                                <Button type="button" size="sm" className="active:scale-[0.97]" onClick={() => setReplying(true)}>
                                                    <Reply className="size-4" aria-hidden="true" />
                                                    {query.reply_label}
                                                </Button>
                                            )}
                                        </>
                                    )}
                                </div>
                            )}
                        </form>

                        {query.can_close && (
                            <Dialog open={confirmClose} onOpenChange={(o) => !close.processing && setConfirmClose(o)}>
                                <DialogContent>
                                    <DialogHeader>
                                        <DialogTitle>Close this query?</DialogTitle>
                                        <DialogDescription>Nobody can add to it once it is closed. The messages stay on the case.</DialogDescription>
                                    </DialogHeader>
                                    <InputError message={(close.errors as Record<string, string>).close} />
                                    <DialogFooter className="gap-2">
                                        <Button type="button" variant="ghost" onClick={() => setConfirmClose(false)} disabled={close.processing}>
                                            Cancel
                                        </Button>
                                        <Button
                                            type="button"
                                            disabled={close.processing}
                                            onClick={() =>
                                                close.post(route('cases.queries.close', [caseId, query.id]), {
                                                    preserveScroll: true,
                                                    onSuccess: () => setConfirmClose(false),
                                                })
                                            }
                                        >
                                            {close.processing ? 'Closing…' : 'Close Query'}
                                        </Button>
                                    </DialogFooter>
                                </DialogContent>
                            </Dialog>
                        )}
                    </td>
                </tr>
            )}
        </tbody>
    );
}

/**
 * OVERNIGHT-2 (D2): the staff Queries tab. Every word comes from the server's
 * QueryView DTO; the server authorises every request again. Kyle, 2026-12-07:
 * New Query (the Raise Query pop-up) sits above a table of the case's queries.
 */
export function QueriesPanel({ caseId, data, onNewQuery }: { caseId: string; data: StaffQueries; onNewQuery?: () => void }) {
    const waiting = data.queries.filter((q) => q.needs_my_answer || q.needs_my_forward).length;

    return (
        <section aria-labelledby="queries-heading" className="flex min-w-0 flex-col gap-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 id="queries-heading" className="flex flex-wrap items-center gap-2 text-lg font-semibold capitalize">
                    Queries
                    {waiting > 0 && <span className="badge badge-soft badge-warning badge-sm capitalize">{waiting} need your action</span>}
                </h2>
                {data.raise && onNewQuery && (
                    <Button type="button" size="sm" variant="outline" className="capitalize" onClick={onNewQuery}>
                        <MessageSquarePlus className="size-4" aria-hidden="true" />
                        New Query
                    </Button>
                )}
            </div>
            {data.queries.length === 0 ? (
                <p className="text-base-content/70 text-sm">There are no queries on this case.</p>
            ) : (
                <div className="rounded-box border-base-300 bg-base-100 max-w-full min-w-0 overflow-x-auto border">
                    <table className="table-sm table">
                        <caption className="sr-only">Queries on this case. Open a query to read its messages and reply.</caption>
                        <thead>
                            <tr>
                                <th scope="col">Query</th>
                                <th scope="col">From → To</th>
                                <th scope="col">With</th>
                                <th scope="col">Status</th>
                                <th scope="col">Raised</th>
                                <th scope="col" className="text-right">
                                    Messages
                                </th>
                            </tr>
                        </thead>
                        {data.queries.map((q) => (
                            <QueryRow key={q.id} caseId={caseId} query={q} />
                        ))}
                    </table>
                </div>
            )}
        </section>
    );
}
