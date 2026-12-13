import InputError from '@/components/input-error';
import { cn } from '@/lib/utils';
import { type VendorQuery } from '@/types/requests';
import { useForm } from '@inertiajs/react';
import { MessageSquareText, Reply, Send } from 'lucide-react';
import { type FormEvent, type ReactNode, useEffect, useRef, useState } from 'react';

const BODY_MAX = 2000;

/**
 * The reply box, behind a Reply button until the vendor wants it. Cancel and
 * Send Reply sit at the end (secondary first, primary last).
 */
function ReplyForm({ caseId, queryId, open, onOpen }: { caseId: string; queryId: string; open: boolean; onOpen: (open: boolean) => void }) {
    const form = useForm({ body: '' });
    const errors = form.errors as Record<string, string>;
    const id = `vendor-query-${queryId}-reply`;
    const error = errors.body ?? errors.reply;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('requests.queries.reply', [caseId, queryId]), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onOpen(false);
            },
        });
    };

    if (!open && !error) {
        return (
            <div className="flex justify-end">
                <button type="button" className="btn btn-sm capitalize max-md:h-11" onClick={() => onOpen(true)}>
                    <Reply className="size-4" aria-hidden="true" />
                    Reply
                </button>
            </div>
        );
    }

    return (
        <form onSubmit={submit} className="border-base-300 space-y-2 border-t pt-3" noValidate>
            <label htmlFor={id} className="grid gap-1.5">
                <span className="text-sm font-medium capitalize">Your Reply</span>
                <textarea
                    id={id}
                    aria-required="true"
                    autoFocus
                    rows={3}
                    maxLength={BODY_MAX}
                    className={cn('textarea w-full', error && 'textarea-error')}
                    value={form.data.body}
                    onChange={(e) => form.setData('body', e.target.value)}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={`${id}-hint ${id}-error`}
                />
            </label>
            <p id={`${id}-hint`} className="text-base-content/70 text-xs">
                Text only, up to {BODY_MAX} characters. To send a document, add it in Documents.
            </p>
            <InputError id={`${id}-error`} message={error} />
            <div className="flex justify-end gap-2">
                <button
                    type="button"
                    className="btn btn-ghost btn-sm capitalize max-md:h-11"
                    disabled={form.processing}
                    onClick={() => {
                        form.reset();
                        form.clearErrors();
                        onOpen(false);
                    }}
                >
                    Cancel
                </button>
                <button
                    type="submit"
                    className="btn btn-primary btn-sm capitalize max-md:h-11"
                    disabled={form.processing || form.data.body.trim() === ''}
                    aria-busy={form.processing || undefined}
                >
                    {form.processing ? (
                        <span className="loading loading-spinner loading-xs" aria-hidden="true" />
                    ) : (
                        <Send className="size-4" aria-hidden="true" />
                    )}
                    {form.processing ? 'Sending…' : 'Send Reply'}
                </button>
            </div>
        </form>
    );
}

/** One query's bar; it opens by itself when the query is being replied to. */
function QueryBar({ id, replying, children }: { id: string; replying: boolean; children: ReactNode }) {
    const [open, setOpen] = useState(replying);

    useEffect(() => {
        if (replying) setOpen(true);
    }, [replying]);

    return (
        <details
            id={`vendor-query-${id}`}
            open={open}
            onToggle={(e) => setOpen(e.currentTarget.open)}
            className="collapse-arrow border-base-300 bg-base-100 rounded-box collapse min-w-0 scroll-mt-24 border"
        >
            {children}
        </details>
    );
}

/**
 * OVERNIGHT-2 (D3): "Queries From the Ministry" on the vendor's request page.
 * Only what the server sends: external messages already delivered. Each query
 * is one bar (Blueprint collapse, details/summary): the whole bar opens it,
 * and it shows the title, status, date, message count and whether a reply is
 * waiting. Inside: the messages in order, then Reply, which brings the box to
 * the top of the page and changes its colour (Kyle, 2026-12-11).
 */
export function VendorQueries({
    caseId,
    queries,
    replyingTo,
    onReply,
}: {
    caseId: string;
    queries: VendorQuery[];
    /** Kyle, 2026-12-11: the query being replied to; the page puts this box at the top and it changes colour. */
    replyingTo: string | null;
    onReply: (queryId: string | null) => void;
}) {
    const sectionRef = useRef<HTMLElement>(null);
    const active = queries.some((q) => q.id === replyingTo);

    // The box has just moved up: bring it into view, ready to type in.
    useEffect(() => {
        if (replyingTo !== null) {
            sectionRef.current?.scrollIntoView({ block: 'start' });
            document.getElementById(`vendor-query-${replyingTo}-reply`)?.focus({ preventScroll: true });
        }
    }, [replyingTo]);

    if (queries.length === 0) {
        return null;
    }

    const waiting = queries.filter((q) => q.can_reply).length;

    return (
        <section
            ref={sectionRef}
            aria-labelledby="vendor-queries-heading"
            data-replying={active || undefined}
            className="card bg-base-100 border-base-300 data-replying:bg-warning/10 data-replying:border-warning min-w-0 scroll-mt-24 border motion-safe:transition-colors motion-safe:duration-300"
        >
            <div className="card-body min-w-0 gap-3 p-4">
                <h2 id="vendor-queries-heading" className="card-title flex-wrap text-lg capitalize">
                    <MessageSquareText className="text-primary size-5 shrink-0" aria-hidden="true" />
                    Queries From the Ministry
                    {waiting > 0 && <span className="badge badge-soft badge-warning badge-sm capitalize">{waiting} awaiting your reply</span>}
                </h2>
                <div className="grid gap-2">
                    {queries.map((q) => (
                        <QueryBar key={q.id} id={q.id} replying={replyingTo === q.id}>
                            <summary className="collapse-title hover:bg-base-200 min-h-0 py-3 ps-4 pe-10 motion-safe:transition-colors">
                                <span className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                                    <span className="min-w-0 font-medium max-sm:basis-full sm:flex-1 sm:truncate">{q.title}</span>
                                    <span className="text-base-content/70 flex flex-wrap items-center gap-2 text-sm">
                                        {q.can_reply && <span className="badge badge-soft badge-warning badge-sm capitalize">Reply needed</span>}
                                        <span className="badge badge-ghost badge-sm capitalize">{q.status_label}</span>
                                        <span className="tabular-nums">
                                            {q.messages.length} {q.messages.length === 1 ? 'message' : 'messages'}
                                        </span>
                                        {q.raised_on && <span className="tabular-nums">· {q.raised_on}</span>}
                                    </span>
                                </span>
                            </summary>
                            <div className="collapse-content min-w-0 space-y-3 px-4">
                                <ol className="space-y-3">
                                    {q.messages.map((m) => (
                                        <li key={m.id} className="border-base-300 space-y-1 border-l-2 pl-3">
                                            <p className="text-sm">
                                                <span className="font-medium">{m.from_label}</span>
                                                {m.sent_on && <span className="text-base-content/70 tabular-nums"> · {m.sent_on}</span>}
                                            </p>
                                            <p className="text-sm whitespace-pre-line">{m.body}</p>
                                        </li>
                                    ))}
                                </ol>
                                {q.can_reply && (
                                    <ReplyForm
                                        caseId={caseId}
                                        queryId={q.id}
                                        open={replyingTo === q.id}
                                        onOpen={(open) => onReply(open ? q.id : null)}
                                    />
                                )}
                            </div>
                        </QueryBar>
                    ))}
                </div>
            </div>
        </section>
    );
}
