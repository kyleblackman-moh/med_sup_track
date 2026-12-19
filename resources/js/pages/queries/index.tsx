import { MessageField } from '@/components/cases/queries-panel';
import InputError from '@/components/input-error';
import { PageContent, PageHeader } from '@/components/page-header';
import { attachmentErrors, AttachmentPicker, QueryAttachmentList } from '@/components/queries/query-attachments';
import { FlashMessages } from '@/components/requests/flash-messages';
import { PageNumbers } from '@/components/ui/join-pagination';
import { StatusPill } from '@/components/ui/status-pill';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { fullTime } from '@/lib/notifications';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type QueryAttachment, type StatusTone } from '@/types/cases';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowRight, FilterX, Forward, MessageSquareText, Reply, Send } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';

type QueryFilter = 'all' | 'answer' | 'forward' | 'awaiting' | 'responded';

interface QueryInboxRow {
    id: string;
    case_id: string;
    step: 'query_forward' | 'query_answer' | 'query_awaiting' | 'query_responded';
    action: string;
    /** Kyle, 2026-12-11: what the query waits for, in this reader's words (QueryInbox::state). */
    state: { label: string; tone: StatusTone };
    title: string;
    reference_no: string | null;
    item_description: string | null;
    organisation: string | null;
    waiting_since: string | null;
    days_waiting: number | null;
    url: string;
    /** Kyle, 2026-11-27: staff answer or forward here (QueryView::inbox); null for vendors, who use the link. */
    respond: QueryRespond | null;
}

interface QueryRespond {
    messages: {
        id: string;
        from_label: string;
        author: string | null;
        to_label: string;
        body: string;
        sent_on: string | null;
        held: boolean;
        attachments: QueryAttachment[];
    }[];
    answer: { url: string; label: string } | null;
    forward: { url: string; label: string; to: string } | null;
}

interface Props {
    /** Kyle, 2026-12-16: one page of rows (25). */
    queries: QueryInboxRow[];
    page: {
        current: number;
        last: number;
        total: number;
        from: number | null;
        to: number | null;
        prev_url: string | null;
        next_url: string | null;
    };
    filter: QueryFilter;
    counts: Record<QueryFilter, number>;
    forward_desk: boolean;
    /** Staff send queries, so they have Awaiting Response; a vendor only replies. */
    sends: boolean;
}

const EMPTY: Record<QueryFilter, string> = {
    all: 'There are no queries.',
    answer: 'No queries are waiting for your reply.',
    forward: 'No queries are waiting to be forwarded.',
    awaiting: 'No queries are waiting for a response.',
    responded: 'No queries have a response yet.',
};

/** The filters this reader has: only the CMO's desk forwards, and only staff wait for a response. */
function filtersFor(forwardDesk: boolean, sends: boolean): { value: QueryFilter; label: string }[] {
    return [
        { value: 'all', label: 'All' },
        { value: 'answer', label: sends ? 'To Answer' : 'Reply Needed' },
        ...(forwardDesk ? [{ value: 'forward' as const, label: 'To Forward' }] : []),
        ...(sends ? [{ value: 'awaiting' as const, label: 'Awaiting Response' }] : []),
        { value: 'responded', label: sends ? 'Response Received' : 'Replied' },
    ];
}

/** The row's own button: what opens under it. */
function respondButton(respond: QueryRespond): { label: string; icon: typeof Reply } {
    if (respond.forward) return { label: 'Forward', icon: Forward };
    if (respond.answer) return { label: 'Reply', icon: Reply };
    return { label: 'Read', icon: MessageSquareText };
}

/**
 * Kyle, 2026-11-27: answer or forward a query without leaving the page. The
 * latest messages, then the answer box or the forward confirmation, buttons
 * at the end. The server checks everything again and brings the user back
 * here (from: 'queries'). Kyle, 2026-12-11: opened by the row's Reply button,
 * with the box ready to type in.
 */
function RespondHere({ id, row, respond, onClose }: { id: string; row: QueryInboxRow; respond: QueryRespond; onClose: () => void }) {
    const answer = useForm<{ body: string; from: string; attachments: File[] }>({ body: '', from: 'queries', attachments: [] });
    const forward = useForm({ from: 'queries' });
    const fileErrors = attachmentErrors(answer.errors as Record<string, string>);
    const errors = Object.values({ ...(answer.errors as Record<string, string>), ...(forward.errors as Record<string, string>) }).filter(
        (m) => m !== answer.errors.body && !fileErrors.includes(m),
    );
    const sending = answer.processing || forward.processing;
    const options = { preserveScroll: true, onSuccess: onClose };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (respond.forward) {
            forward.post(respond.forward.url, options);
        } else if (respond.answer) {
            answer.post(respond.answer.url, options);
        }
    };

    return (
        <form
            id={id}
            onSubmit={submit}
            noValidate
            className="min-w-0 space-y-3 motion-safe:transition-opacity motion-safe:duration-200 motion-safe:starting:opacity-0"
        >
            <ol className="list bg-base-100 border-base-300 rounded-box border" aria-label={`Latest messages, ${row.reference_no ?? row.title}`}>
                {respond.messages.map((m) => (
                    <li key={m.id} className="list-row block space-y-1 py-2.5">
                        <p className="text-xs">
                            <span className="font-medium">{m.from_label}</span>
                            {m.author && <span className="text-base-content/70"> ({m.author})</span>}
                            <span className="text-base-content/70"> to {m.to_label}</span>
                            {m.sent_on && <span className="text-base-content/70 tabular-nums"> · {m.sent_on}</span>}
                        </p>
                        <p className="text-sm whitespace-pre-line">{m.body}</p>
                        <QueryAttachmentList attachments={m.attachments} />
                    </li>
                ))}
            </ol>

            {!respond.forward && respond.answer && (
                <>
                    <MessageField
                        id={`inbox-answer-${row.id}`}
                        autoFocus
                        value={answer.data.body}
                        onChange={(v) => answer.setData('body', v)}
                        error={answer.errors.body}
                    />
                    {/* Kyle, 2026-12-16: files with every reply. */}
                    <AttachmentPicker
                        id={`inbox-answer-${row.id}-files`}
                        files={answer.data.attachments}
                        onChange={(files) => answer.setData('attachments', files)}
                        errors={fileErrors}
                        disabled={sending}
                    />
                </>
            )}
            {respond.forward && (
                <p className="text-sm">The message goes to {respond.forward.to} as written. You are recorded as the person who forwarded it.</p>
            )}
            {errors.map((m) => (
                <InputError key={m} message={m} />
            ))}

            <div className="border-base-300 flex flex-wrap justify-end gap-2 border-t pt-3">
                <button type="button" className="btn btn-ghost btn-sm capitalize" disabled={sending} onClick={onClose}>
                    {respond.forward || respond.answer ? 'Cancel' : 'Close'}
                </button>
                {(respond.forward || respond.answer) && (
                    <button
                        type="submit"
                        className="btn btn-primary btn-sm capitalize active:scale-[0.97]"
                        disabled={sending || (!respond.forward && answer.data.body.trim() === '')}
                        aria-busy={sending || undefined}
                    >
                        {sending ? (
                            <span className="loading loading-spinner loading-xs" aria-hidden="true" />
                        ) : (
                            <Send className="size-4" aria-hidden="true" />
                        )}
                        {sending ? 'Sending…' : (respond.forward?.label ?? respond.answer?.label)}
                    </button>
                )}
            </div>
        </form>
    );
}

function waitingText(days: number | null): string {
    if (days === null) return 'Waiting';
    if (days === 0) return 'Today';
    return days === 1 ? '1 day' : `${days} days`;
}

/**
 * QUERIES-1: the sidebar's Queries page (Blueprint: support ticket queue,
 * trimmed to what this inbox holds). The queries waiting on the signed-in
 * user first, oldest first; then (Kyle, 2026-12-11) the ones awaiting a
 * response and the ones responded to, newest first. Staff reply or forward
 * right here: Reply opens the box, brings the query to the top and changes
 * its colour. A vendor's Reply opens the request page, where they answer.
 * The filter is kept in ?filter=.
 */
export default function QueriesIndex({ queries, page, filter, counts, forward_desk, sends }: Props) {
    const breadcrumbs: BreadcrumbItem[] = [{ title: 'Queries', href: route('queries.index') }];
    const filters = filtersFor(forward_desk, sends);
    const active = filters.find((f) => f.value === filter) ?? filters[0];
    const mine = counts.answer + counts.forward;

    const [openId, setOpenId] = useState<string | null>(null);
    const headingRef = useRef<HTMLHeadingElement>(null);
    const rows = [...queries].sort((a, b) => Number(b.id === openId) - Number(a.id === openId));

    // The opened query is now the first row: bring the top of the list into view.
    useEffect(() => {
        if (openId !== null) {
            headingRef.current?.scrollIntoView({ block: 'start' });
        }
    }, [openId]);

    const choose = (next: QueryFilter) =>
        router.get(route('queries.index'), next === 'all' ? {} : { filter: next }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setOpenId(null),
        });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Queries" />

            <PageContent>
                <PageHeader
                    title="Queries"
                    subtitle={<span className="capitalize">{mine === 0 ? 'Nothing waiting on you.' : `${mine} waiting on you, oldest first.`}</span>}
                />

                <FlashMessages />

                <section aria-labelledby="queries-list-heading" className="card bg-base-100 border-base-300 min-w-0 border">
                    <div className="border-base-300 flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3">
                        <h2 ref={headingRef} id="queries-list-heading" className="scroll-mt-24 text-base font-semibold capitalize">
                            {filter === 'all' ? 'All Queries' : active.label}
                            <span className="text-base-content/70 ms-2 font-normal tabular-nums">{page.total}</span>
                        </h2>
                        {/* A segmented toggle (aria-pressed), not radios: RadioGuardTest keeps radios to the shared RadioGroup. */}
                        <div role="group" aria-label="Show queries" className="flex max-w-full flex-wrap gap-2">
                            {filters.map((f) => (
                                <button
                                    key={f.value}
                                    type="button"
                                    className={cn('btn btn-sm capitalize', filter === f.value && 'btn-active')}
                                    aria-pressed={filter === f.value}
                                    onClick={() => filter !== f.value && choose(f.value)}
                                >
                                    {f.label}
                                    <span className="badge badge-ghost badge-sm tabular-nums">{counts[f.value]}</span>
                                </button>
                            ))}
                        </div>
                    </div>

                    {queries.length === 0 ? (
                        <div className="text-base-content/70 flex flex-col items-center gap-3 px-4 py-14 text-center text-sm">
                            <MessageSquareText className="text-base-content/40 size-6" aria-hidden="true" />
                            <p>{EMPTY[filter]}</p>
                            {filter !== 'all' && (
                                <button type="button" className="btn btn-ghost btn-sm capitalize" onClick={() => choose('all')}>
                                    <FilterX className="size-4" aria-hidden="true" />
                                    Show all queries
                                </button>
                            )}
                        </div>
                    ) : (
                        <ul className="list" aria-label="Queries">
                            {rows.map((row) => (
                                <InboxRow
                                    key={row.id}
                                    row={row}
                                    open={row.id === openId}
                                    onOpen={() => setOpenId(row.id)}
                                    onClose={() => setOpenId(null)}
                                />
                            ))}
                        </ul>
                    )}
                    {page.last > 1 && (
                        <PageNumbers
                            label="Queries pages"
                            from={page.from}
                            to={page.to}
                            total={page.total}
                            current={page.current}
                            last={page.last}
                            prevUrl={page.prev_url}
                            nextUrl={page.next_url}
                        />
                    )}
                </section>
            </PageContent>
        </AppLayout>
    );
}

QueriesIndex.layout = withAppShell;

function InboxRow({ row, open, onOpen, onClose }: { row: QueryInboxRow; open: boolean; onOpen: () => void; onClose: () => void }) {
    const button = row.respond && respondButton(row.respond);
    const mine = row.step === 'query_answer' || row.step === 'query_forward';
    const boxId = `inbox-respond-${row.id}`;
    const name = row.reference_no ?? row.title;

    return (
        <li
            className={cn(
                'list-row border-base-300 items-center rounded-none border-b last:border-b-0 motion-safe:transition-colors max-sm:flex max-sm:flex-col max-sm:items-stretch max-sm:gap-3',
                open && 'bg-warning/10',
            )}
        >
            <div className="w-20 shrink-0 sm:text-center">
                <div className="text-base font-semibold capitalize tabular-nums">{waitingText(row.days_waiting)}</div>
                {row.waiting_since && row.days_waiting !== 0 && (
                    <time dateTime={row.waiting_since} title={fullTime(row.waiting_since)} className="text-base-content/70 text-helper">
                        {row.step === 'query_responded' ? 'ago' : 'waiting'}
                    </time>
                )}
            </div>
            <div className="grid min-w-0 gap-1">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="text-sm font-semibold">{row.title}</span>
                    <StatusPill label={row.state.label} tone={row.state.tone} className="capitalize" />
                </div>
                <div className="text-base-content/70 text-helper flex flex-wrap items-center gap-x-3 gap-y-1">
                    {row.reference_no && <span className="text-base-content font-mono font-medium">{row.reference_no}</span>}
                    {row.item_description && <span className="min-w-0 truncate">{row.item_description}</span>}
                    {row.organisation && <span>{row.organisation}</span>}
                </div>
            </div>
            <div className="flex flex-wrap items-center gap-2">
                <Link
                    href={row.url}
                    className={cn('btn btn-sm capitalize', row.respond ? 'btn-ghost' : mine && 'btn-primary')}
                    aria-label={`${row.respond ? 'Open Case' : row.action}: ${name}`}
                >
                    {row.respond ? 'Open Case' : row.action}
                    <ArrowRight className="size-4" aria-hidden="true" />
                </Link>
                {button && (
                    <button
                        type="button"
                        className={cn('btn btn-sm capitalize active:scale-[0.97]', mine && 'btn-primary')}
                        aria-expanded={open}
                        aria-controls={open ? boxId : undefined}
                        onClick={open ? onClose : onOpen}
                    >
                        <button.icon className="size-4" aria-hidden="true" />
                        {button.label}
                        <span className="sr-only">: {name}</span>
                    </button>
                )}
            </div>
            {open && row.respond && (
                <div className="list-col-wrap min-w-0 sm:col-span-3 sm:col-start-1">
                    <RespondHere id={boxId} row={row} respond={row.respond} onClose={onClose} />
                </div>
            )}
        </li>
    );
}
