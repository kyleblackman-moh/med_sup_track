import InputError from '@/components/input-error';
import { attachmentErrors, AttachmentPicker, QueryAttachmentList } from '@/components/queries/query-attachments';
import { cn } from '@/lib/utils';
import { type VendorQuery } from '@/types/requests';
import { useForm } from '@inertiajs/react';
import { MessageSquareText, Reply, Send } from 'lucide-react';
import { type FormEvent, type ReactNode, useEffect, useRef, useState } from 'react';

const BODY_MAX = 2000;
const count = (n: number) => n.toLocaleString('en-US');

/** "Ministry of Health" → "MH": the capitalised words' first letters, for the avatar. */
function initials(label: string): string {
    const letters = label
        .split(/\s+/)
        .filter((word) => /^[A-Z]/.test(word))
        .map((word) => word[0]);
    return (letters.length > 0 ? letters : [label[0] ?? '?']).slice(0, 2).join('');
}

/**
 * The reply box, behind a Reply button until the vendor wants it. Kyle,
 * 2026-12-13: a compact box with a live count; Cancel and Send Reply on the
 * right of the footer (Send turns on once something is typed). On success the
 * reply joins the thread above. Kyle, 2026-12-16: files can go with it (Attach
 * Files on the left of the footer, in place of the "add it in Documents" note).
 */
function ReplyForm({ caseId, queryId, open, onOpen }: { caseId: string; queryId: string; open: boolean; onOpen: (open: boolean) => void }) {
    const form = useForm<{ body: string; attachments: File[] }>({ body: '', attachments: [] });
    const errors = form.errors as Record<string, string>;
    const id = `vendor-query-${queryId}-reply`;
    const error = errors.body ?? errors.reply;
    const fileErrors = attachmentErrors(errors);
    const length = form.data.body.length;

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

    if (!open && !error && fileErrors.length === 0) {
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
        <form onSubmit={submit} className="space-y-2" noValidate>
            <fieldset className="fieldset py-0">
                <label id={`${id}-label`} htmlFor={id} className="label text-base-content text-sm font-medium capitalize">
                    Your Reply
                </label>
                <textarea
                    id={id}
                    aria-labelledby={`${id}-label`}
                    aria-required="true"
                    autoFocus
                    rows={3}
                    maxLength={BODY_MAX}
                    placeholder="Type your reply to the Ministry"
                    className={cn('textarea min-h-20 w-full', error && 'textarea-error')}
                    value={form.data.body}
                    onChange={(e) => form.setData('body', e.target.value)}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={`${id}-count ${id}-error`}
                />
                <p id={`${id}-count`} className="text-base-content/70 text-helper text-right tabular-nums" aria-live="polite">
                    {count(length)} / {count(BODY_MAX)}
                </p>
                <InputError id={`${id}-error`} message={error} />
            </fieldset>
            <div className="flex flex-wrap items-start justify-between gap-2">
                <AttachmentPicker
                    id={`${id}-files`}
                    files={form.data.attachments}
                    onChange={(files) => form.setData('attachments', files)}
                    errors={fileErrors}
                    disabled={form.processing}
                />
                <div className="flex gap-2">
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
            </div>
        </form>
    );
}

/** One message: the Ministry's in a tinted callout with an amber edge and its initials; the vendor's own plainer. */
function Message({ message }: { message: VendorQuery['messages'][number] }) {
    return (
        <li className="flex min-w-0 items-start gap-3">
            <div className="avatar avatar-placeholder shrink-0">
                <div className={cn('w-8 rounded-full', message.mine ? 'bg-base-300 text-base-content' : 'bg-warning text-warning-content')}>
                    <span className="text-xs font-semibold" aria-hidden="true">
                        {message.mine ? 'You' : initials(message.from_label)}
                    </span>
                </div>
            </div>
            <div
                className={cn(
                    'rounded-box min-w-0 flex-1 border-l-4 px-4 py-3',
                    message.mine ? 'bg-base-200 border-base-300' : 'bg-warning/10 border-warning',
                )}
            >
                <p className="text-helper flex flex-wrap gap-x-2">
                    <span className="text-base-content font-semibold">{message.from_label}</span>
                    {message.sent_on && <span className="text-base-content/70 tabular-nums">{message.sent_on}</span>}
                </p>
                <p className="mt-1 text-sm whitespace-pre-line">{message.body}</p>
                <QueryAttachmentList attachments={message.attachments} />
            </div>
        </li>
    );
}

/** One query: open ones show their thread; answered ones fold away (and open by themselves when replied to). */
function QueryItem({ query, replying, children }: { query: VendorQuery; replying: boolean; children: ReactNode }) {
    const [open, setOpen] = useState(query.can_reply || replying);

    useEffect(() => {
        if (replying) setOpen(true);
    }, [replying]);

    return (
        <li className="min-w-0">
            <details
                id={`vendor-query-${query.id}`}
                open={open}
                onToggle={(e) => setOpen(e.currentTarget.open)}
                className="collapse-arrow collapse min-w-0 scroll-mt-24 rounded-none"
            >
                {children}
            </details>
        </li>
    );
}

/**
 * OVERNIGHT-2 (D3): "Queries From the Ministry" on the vendor's request page.
 * Only what the server sends: external messages already delivered. Kyle,
 * 2026-12-13: one card, one "Reply Needed" pill in its heading, the queries
 * divided by lines inside it (no boxes in boxes, no repeated tags). Each
 * query's messages are a thread; Reply opens a compact box under it, and the
 * page brings the card to the top (Kyle, 2026-12-11).
 */
export function VendorQueries({
    caseId,
    queries,
    replyingTo,
    onReply,
}: {
    caseId: string;
    queries: VendorQuery[];
    /** Kyle, 2026-12-11: the query being replied to; the page puts this card at the top. */
    replyingTo: string | null;
    onReply: (queryId: string | null) => void;
}) {
    const sectionRef = useRef<HTMLElement>(null);

    // The card has just moved up: bring it into view, ready to type in.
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
        <section ref={sectionRef} aria-labelledby="vendor-queries-heading" className="card bg-base-100 border-base-300 min-w-0 scroll-mt-24 border">
            <div className="card-body min-w-0 gap-2 p-4 sm:p-5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="vendor-queries-heading" className="card-title text-lg capitalize">
                        <MessageSquareText className="text-primary size-5 shrink-0" aria-hidden="true" />
                        Queries From the Ministry
                    </h2>
                    {waiting > 0 && <span className="badge badge-soft badge-warning badge-sm capitalize">{waiting} Reply Needed</span>}
                </div>
                <ul className="divide-base-300 divide-y">
                    {queries.map((q) => (
                        <QueryItem key={q.id} query={q} replying={replyingTo === q.id}>
                            <summary className="collapse-title min-h-0 px-0 py-3 pe-8">
                                <span className="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-0.5">
                                    <span className="text-sm font-semibold capitalize">{q.title}</span>
                                    <span className="text-base-content/70 text-helper tabular-nums">
                                        {q.raised_on && <>Raised {q.raised_on} · </>}
                                        {q.messages.length} {q.messages.length === 1 ? 'message' : 'messages'}
                                        {!q.can_reply && <> · {q.status_label}</>}
                                    </span>
                                </span>
                            </summary>
                            <div className="collapse-content min-w-0 space-y-3 px-0">
                                <ol className="space-y-2">
                                    {q.messages.map((m) => (
                                        <Message key={m.id} message={m} />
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
                        </QueryItem>
                    ))}
                </ul>
            </div>
        </section>
    );
}
