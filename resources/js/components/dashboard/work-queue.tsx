import { ExpiryFlag } from '@/components/cases/expiry-flag';
import { PriorityBadge } from '@/components/cases/priority-panel';
import { DataTable, DataTableCell, DataTableHeaderCell, DataTableRow, dataTableRefClass } from '@/components/ui/data-table';
import { EmptyState } from '@/components/ui/empty-state';
import { type FilterChip } from '@/components/ui/filter-chips';
import { TypeBadge } from '@/components/ui/type-badge';
import { useLiveSearch } from '@/hooks/use-live-search';
import { rowLink } from '@/lib/row-link';
import { cn } from '@/lib/utils';
import { type CasePriority, type ExpiryFlag as ExpiryFlagData, type StatusTone } from '@/types/cases';
import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    Clock3,
    FlaskConical,
    HandCoins,
    Landmark,
    Lock,
    Scale,
    Search,
    Siren,
    Stethoscope,
    Undo2,
    X,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';

/** One WorkQueue item (WorkQueue::for), as the "workQueue" prop sends it. */
export interface WorkQueueItem {
    id: string;
    case_id: string;
    step: string;
    action: string;
    reference_no: string | null;
    item_description: string | null;
    organisation: string | null;
    status_label: string;
    status_tone: StatusTone;
    waiting_since: string | null;
    days_waiting: number | null;
    /** Kyle, 2026-11-24: stock may expire before use; null when there is nothing to flag. */
    expiry_flag?: ExpiryFlagData | null;
    /** Kyle, 2026-11-26: who acts ("cmo", "technocrats", …) and its To Do heading ("CMO to Action"), from the server. */
    desk?: string;
    desk_label?: string;
}

export interface WorkQueueData {
    groups: { key: string; label: string; count: number }[];
    items: WorkQueueItem[];
    truncated: boolean;
}

/** DASH-1: a factual text tag on a row, with an icon (never colour alone). */
interface QueueTag {
    key: string;
    label: string;
    tone: StatusTone;
    icon: string;
}

/** DASH-1: a queue row as the table shows it (DashboardView::rows). */
export interface QueueRow extends WorkQueueItem {
    href: string;
    type_label: string | null;
    /** Kyle, 2026-12-09: the type's colour (ProcurementTypeProfile::TONES). */
    type_tone?: string;
    /** Elapsed time as plain text from the server ("Today", "3 days"); never coloured. */
    waiting: string;
    tags: QueueTag[];
    /** Kyle, 2026-12-08: the (latest) submission date as text, and the CMO's priority (null until set). */
    submitted?: string | null;
    priority?: CasePriority | null;
}

/** DASH-1: one filter chip, built by the server (DashboardView::queue); the shared FilterChip shape. */
export type QueueFilter = FilterChip;

/** DASH-1: the queue card after the server applied the filter and the search. */
export interface DashboardQueue {
    filter: string;
    search: string;
    filters: QueueFilter[];
    items: QueueRow[];
    /** Kyle, 2026-11-26: the rows under their desk headings, in the server's order; empty desks left out. */
    sections: { key: string; label: string; items: QueueRow[] }[];
    total: number;
    /** The empty state to show, with its server wording; null when there are rows. */
    empty: { message: string; clear: boolean } | null;
    clear_href: string;
    truncated: boolean;
}

/** The props the search or the clear link reloads. */
const QUEUE_PROPS = ['queue'];

/** The longest search the server accepts (DashboardView::SEARCH_MAX). */
const SEARCH_MAX = 100;

/** Display only: an icon per desk (WorkQueue::DESKS keys). Unknown keys get none. */
export const DESK_ICONS: Record<string, LucideIcon> = {
    cmo: Stethoscope,
    technocrats: FlaskConical,
    cab: HandCoins,
    legal: Scale,
    ps: Landmark,
};

const HEADERS = ['Reference', 'Medication / Supply Item', 'Tender Type', 'Priority', 'Waiting', 'Action'] as const;

/** Display only: the readiness tags (server tags other than Emergency, which marks the tender type) and their look. */
const READINESS: Record<string, { icon: LucideIcon; className: string }> = {
    hardcopy: { icon: Lock, className: 'badge badge-sm badge-soft badge-warning' },
    returned: { icon: Undo2, className: 'badge badge-sm badge-soft badge-warning' },
};

/** The row's Review button: opens the pop-up, above the row's stretched link. */
const REVIEW_BTN =
    'btn btn-sm bg-base-100 border-base-300 text-base-content relative z-10 whitespace-nowrap capitalize transition-transform active:scale-[0.97]';

type SortOrder = 'recent' | 'longest';

/** Kyle, 2026-12-11: both orders, side by side, so the one in use is always the one marked. */
const SORT_LABELS: Record<SortOrder, string> = { recent: 'Most Recent First', longest: 'Longest Waiting First' };

/** The request type as a badge in its own colour (Kyle, 2026-12-09); an Emergency request keeps its icon. */
function TenderBadge({ item }: { item: QueueRow }) {
    const urgent = item.tags.some((tag) => tag.key === 'emergency');

    return (
        <TypeBadge tone={item.type_tone}>
            {urgent && <Siren className="size-3 shrink-0" aria-hidden="true" />}
            {item.type_label ?? '—'}
        </TypeBadge>
    );
}

/** Kyle, 2026-12-11: the CMO's priority (Critical, Vital or Essential) in its own column; "Not Set" until it is chosen. */
function Priority({ item }: { item: QueueRow }) {
    return item.priority ? (
        <PriorityBadge priority={item.priority} className="badge-sm" />
    ) : (
        <span className="text-base-content/70 text-xs">Not Set</span>
    );
}

/** The readiness tags ("Hardcopy Pending", "Returned by …"), or a dash when nothing is outstanding. */
function Readiness({ item }: { item: QueueRow }) {
    const tags = item.tags.filter((tag) => READINESS[tag.key]);
    if (tags.length === 0) {
        return <span className="text-base-content/60">—</span>;
    }

    return (
        <span className="flex flex-wrap gap-1">
            {tags.map((tag) => {
                const { icon: Icon, className } = READINESS[tag.key];

                return (
                    <span key={tag.key} className={cn(className, 'gap-1 whitespace-nowrap capitalize')}>
                        <Icon className="size-3 shrink-0" aria-hidden="true" />
                        {tag.label}
                    </span>
                );
            })}
        </span>
    );
}

/** The item name, then the vendor and any expiry flag. */
function ItemCell({ item }: { item: QueueRow }) {
    return (
        <>
            <span className="text-base-content block truncate text-sm font-semibold" title={item.item_description ?? undefined}>
                {item.item_description ?? '—'}
            </span>
            <span className="text-base-content/70 mt-0.5 flex min-w-0 items-center gap-1.5 text-xs">
                <ExpiryFlag flag={item.expiry_flag} />
                <span className="truncate">{item.organisation ?? '—'}</span>
            </span>
        </>
    );
}

/** The plain waiting text with its clock (never coloured: no targets until sla_policies has them). */
function Waiting({ item }: { item: QueueRow }) {
    return (
        <span className="text-base-content/80 inline-flex items-center gap-1.5 tabular-nums">
            <Clock3 className="size-4 shrink-0" aria-hidden="true" />
            {item.waiting}
        </span>
    );
}

/** Where the pop-up's main button goes: the case's Next Step pop-up, or the Queries tab for a query task. */
function nextStepHref(item: QueueRow): string {
    return item.href.includes('?') ? item.href : `${item.href}#next-step`;
}

/**
 * Kyle, 2026-12-08 (his Stitch mock-up): Review opens a pop-up (a native modal
 * dialog, like the case page's Next Step) with the task's facts; its main
 * button goes to the case's Next Step, where the action itself is taken.
 */
function ReviewDialog({ item, onClose }: { item: QueueRow | null; onClose: () => void }) {
    const ref = useRef<HTMLDialogElement>(null);

    useEffect(() => {
        const dialog = ref.current;
        if (item && dialog && !dialog.open) {
            dialog.showModal();
        }
    }, [item]);

    const facts: [string, string][] = item
        ? [
              ['Vendor', item.organisation ?? '—'],
              ['Waiting Time', item.waiting],
              ['Queue Stage', item.desk_label ?? item.status_label],
              ['Submitted', item.submitted ?? '—'],
          ]
        : [];

    return (
        <dialog ref={ref} className="modal" aria-labelledby="review-title" onClose={onClose}>
            {item && (
                <div className="modal-box w-11/12 max-w-lg shadow-none">
                    <header className="border-base-300 flex items-start justify-between gap-3 border-b pb-3">
                        <div className="min-w-0">
                            <p className={cn(dataTableRefClass, 'text-base-content/70')}>{item.reference_no ?? '—'}</p>
                            <h2 id="review-title" className="font-display text-lg leading-snug font-semibold">
                                {item.item_description ?? '—'}
                            </h2>
                        </div>
                        <form method="dialog">
                            <button type="submit" className="btn btn-ghost btn-sm btn-square" aria-label="Close review" autoFocus>
                                <X className="size-4" aria-hidden="true" />
                            </button>
                        </form>
                    </header>

                    <div className="mt-4 flex flex-wrap items-center gap-2">
                        <TenderBadge item={item} />
                        <PriorityBadge priority={item.priority} className="badge-sm" />
                        <Readiness item={item} />
                    </div>

                    <dl className="bg-base-200 border-base-300 rounded-box mt-4 grid grid-cols-2 gap-4 border p-4">
                        {facts.map(([label, value]) => (
                            <div key={label} className="min-w-0">
                                <dt className="text-base-content/70 text-xs font-semibold tracking-wide uppercase">{label}</dt>
                                <dd className="text-base-content mt-0.5 truncate text-sm tabular-nums" title={value}>
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>

                    <p className="text-base-content/80 mt-4 text-sm">
                        Next step: <span className="text-base-content font-semibold capitalize">{item.action}</span>
                    </p>

                    <div className="modal-action">
                        <form method="dialog">
                            <button type="submit" className="btn btn-sm btn-ghost capitalize">
                                Cancel
                            </button>
                        </form>
                        <Link
                            href={nextStepHref(item)}
                            className="btn btn-sm btn-primary gap-1.5 capitalize transition-transform active:scale-[0.97]"
                        >
                            {item.action}
                            <ArrowRight className="size-4" aria-hidden="true" />
                        </Link>
                    </div>
                </div>
            )}
            <form method="dialog" className="modal-backdrop">
                <button type="submit">Close</button>
            </form>
        </dialog>
    );
}

/** By when each task arrived, newest or oldest first; a task with no time goes last in both. */
function sortRows(items: QueueRow[], order: SortOrder): QueueRow[] {
    const time = (item: QueueRow) => (item.waiting_since ? Date.parse(item.waiting_since) : null);

    return [...items].sort((a, b) => {
        const [x, y] = [time(a), time(b)];
        if (x === null || y === null) {
            return Number(x === null) - Number(y === null);
        }
        return order === 'recent' ? y - x : x - y;
    });
}

interface WorkQueueProps {
    queue: DashboardQueue;
    /** The empty state's next action (the Application Requests list), when the user has one. */
    casesHref?: string | null;
}

/**
 * Kyle, 2026-12-08 (his Stitch mock-up): the "Approval Queue": one table of the
 * tasks waiting on the user (Reference, Medication / Supply Item, Tender Type,
 * Priority, Waiting, Action; readiness shows in the Review pop-up), a search (server-side, a partial reload of
 * "queue") and the order (Most Recent First or Longest Waiting First, by the
 * time each task arrived). Review opens a
 * pop-up with the task's facts. Rows, tags and the waiting text come from the
 * server (WorkQueue, DashboardView::queue). No SLA wording, targets or
 * colouring of time.
 */
export function WorkQueue({ queue, casesHref = null }: WorkQueueProps) {
    const search = useLiveSearch({
        url: route('dashboard'),
        applied: queue.search,
        appliedGroup: queue.filter === 'all' ? '' : queue.filter,
        groupParam: 'filter',
        only: QUEUE_PROPS,
        maxLength: SEARCH_MAX,
    });
    const [sort, setSort] = useState<SortOrder>('recent');
    const [reviewing, setReviewing] = useState<QueueRow | null>(null);

    const rows = useMemo(() => sortRows(queue.items, sort), [queue.items, sort]);

    // OVERNIGHT-3 (B2): the shared DataTable; queue rows are 64px (two lines).
    const cell = 'h-16 px-4';

    return (
        <section aria-labelledby="approval-queue-heading" className="flex min-w-0 flex-col gap-3">
            <div className="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <h2 id="approval-queue-heading" className="font-display text-xl font-semibold capitalize">
                    {/* Kyle, 2026-12-09: "To Do" (was "Approval Queue"). */}
                    To Do
                    <span className="sr-only">
                        , {queue.total} {queue.total === 1 ? 'task' : 'tasks'}
                    </span>
                </h2>
                {queue.total > 0 && (
                    <div className="flex flex-col items-stretch gap-2 sm:flex-row sm:items-center">
                        <label className={cn('input input-sm w-full sm:w-72', search.searching && 'opacity-70')}>
                            <Search className="text-base-content/70 size-4 shrink-0" aria-hidden="true" />
                            <input
                                type="search"
                                className="grow"
                                value={search.value}
                                onChange={(e) => search.setValue(e.target.value)}
                                maxLength={SEARCH_MAX}
                                placeholder="Reference, item or vendor"
                                aria-label="Search your tasks"
                            />
                        </label>
                        <div role="group" aria-label="Sort your tasks" className="join">
                            {(Object.keys(SORT_LABELS) as SortOrder[]).map((order) => (
                                <button
                                    key={order}
                                    type="button"
                                    className={cn('btn btn-sm join-item grow capitalize', sort === order && 'btn-active')}
                                    aria-pressed={sort === order}
                                    onClick={() => setSort(order)}
                                >
                                    {SORT_LABELS[order]}
                                </button>
                            ))}
                        </div>
                    </div>
                )}
            </div>

            <div className="card rounded-box bg-base-100 border-base-300 border-l-secondary min-w-0 overflow-hidden border border-l-4 shadow-lg">
                {queue.empty ? (
                    <EmptyState
                        live
                        message={queue.empty.message}
                        action={
                            queue.empty.clear ? (
                                <Link
                                    href={queue.clear_href}
                                    only={QUEUE_PROPS}
                                    preserveState
                                    preserveScroll
                                    className="btn btn-sm capitalize transition-transform active:scale-[0.97]"
                                >
                                    Clear Search
                                </Link>
                            ) : (
                                casesHref && (
                                    <Link href={casesHref} className="btn btn-sm capitalize transition-transform active:scale-[0.97]">
                                        Open Application Requests
                                    </Link>
                                )
                            )
                        }
                    />
                ) : (
                    <div className={search.searching ? 'opacity-70 transition-opacity' : 'transition-opacity'}>
                        <DataTable
                            caption={`To do, ${SORT_LABELS[sort]}`}
                            className="table-sm table min-w-[52rem] lg:min-w-0"
                            wrapperClassName="max-md:hidden"
                        >
                            <thead>
                                <tr className="capitalize">
                                    {HEADERS.map((h) => (
                                        <DataTableHeaderCell
                                            key={h}
                                            className={cn(
                                                'bg-secondary text-secondary-content border-base-300 px-4 text-xs font-semibold tracking-wide whitespace-nowrap uppercase',
                                                h === 'Medication / Supply Item' && 'w-full',
                                                h === 'Action' && 'text-right',
                                            )}
                                        >
                                            {h}
                                        </DataTableHeaderCell>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((item) => (
                                    // The reference link covers the row (rowLink); no onClick on the row.
                                    <DataTableRow key={item.id} linked>
                                        <DataTableCell className={cn(cell, 'border-base-300 whitespace-nowrap')}>
                                            <Link href={item.href} className={cn(dataTableRefClass, 'text-primary text-sm font-semibold', rowLink)}>
                                                {item.reference_no ?? '—'}
                                                <span className="sr-only">: {item.action}</span>
                                            </Link>
                                        </DataTableCell>
                                        <DataTableCell className={cn(cell, 'border-base-300 max-w-0')}>
                                            <ItemCell item={item} />
                                        </DataTableCell>
                                        <DataTableCell className={cn(cell, 'border-base-300 whitespace-nowrap')}>
                                            <TenderBadge item={item} />
                                        </DataTableCell>
                                        <DataTableCell className={cn(cell, 'border-base-300 whitespace-nowrap')}>
                                            <Priority item={item} />
                                        </DataTableCell>
                                        <DataTableCell className={cn(cell, 'border-base-300 whitespace-nowrap')}>
                                            <Waiting item={item} />
                                        </DataTableCell>
                                        <DataTableCell className={cn(cell, 'border-base-300 text-right whitespace-nowrap')}>
                                            <button type="button" className={REVIEW_BTN} onClick={() => setReviewing(item)}>
                                                Review
                                                <span className="sr-only"> {item.reference_no}</span>
                                            </button>
                                        </DataTableCell>
                                    </DataTableRow>
                                ))}
                            </tbody>
                        </DataTable>

                        {/* Phones: the same rows as a list; the reference link covers the row, Review sits at the end. */}
                        <ul className="list md:hidden" aria-label={`To do, ${SORT_LABELS[sort]}`}>
                            {rows.map((item) => (
                                <li
                                    key={item.id}
                                    className="list-row hover:bg-selected focus-within:bg-selected relative items-center transition-colors"
                                >
                                    <div className="list-col-grow min-w-0">
                                        <Link href={item.href} className={cn(dataTableRefClass, 'text-primary text-sm font-semibold', rowLink)}>
                                            {item.reference_no ?? '—'}
                                            <span className="sr-only">: {item.action}</span>
                                        </Link>
                                        <ItemCell item={item} />
                                        <div className="mt-1.5 flex flex-wrap items-center gap-2 text-xs">
                                            <TenderBadge item={item} />
                                            <Priority item={item} />
                                            <Waiting item={item} />
                                        </div>
                                    </div>
                                    <button type="button" className={REVIEW_BTN} onClick={() => setReviewing(item)}>
                                        Review
                                        <span className="sr-only"> {item.reference_no}</span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                {queue.truncated && (
                    <div className="border-base-300 text-base-content/80 flex flex-wrap items-center justify-between gap-2 border-t px-4 py-2.5 text-sm">
                        <p>Showing some tasks only. Use Application Requests for the full list.</p>
                        <Link href={route('cases.index')} className="btn btn-ghost btn-sm capitalize transition-transform active:scale-[0.97]">
                            Application Requests
                            <ArrowRight className="size-4" aria-hidden="true" />
                        </Link>
                    </div>
                )}
            </div>

            <ReviewDialog item={reviewing} onClose={() => setReviewing(null)} />
        </section>
    );
}
