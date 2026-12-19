import { PageContent } from '@/components/page-header';
import { DeleteDraftDialog } from '@/components/requests/delete-draft-dialog';
import { FlashMessages } from '@/components/requests/flash-messages';
import { NewRequestButton } from '@/components/requests/new-request-button';
import { HEAD_ROW } from '@/components/requests/request-details';
import { RetractRequestDialog, type RetractableCase } from '@/components/requests/retract-request-dialog';
import { WithdrawRequestDialog, type WithdrawableCase } from '@/components/requests/withdraw-request-dialog';
import { StatusPill } from '@/components/ui/status-pill';
import { TypeBadge } from '@/components/ui/type-badge';
import { useLiveSearch } from '@/hooks/use-live-search';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { rowLink } from '@/lib/row-link';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type RequestSummary } from '@/types/requests';
import { Head, Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, CircleCheck, Clock, FilePen, FileText, Hourglass, type LucideIcon, Search, Trash2 } from 'lucide-react';
import { useState } from 'react';

interface RequestGroup {
    key: string;
    label: string;
    count: number;
}

interface Props {
    /** "{organisation label} - requests", built on the server (RequestController::LIST_TITLE). */
    title: string;
    filters: { q: string; group: string };
    /** UI-4: the count cards, counted on the server for the user's own organisation (RequestGroups). */
    groups: RequestGroup[];
    requests: {
        data: RequestSummary[];
        current_page: number;
        last_page: number;
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
        /** Kyle, 2026-12-09: the first and last row numbers on this page, and every page's link. */
        from: number | null;
        to: number | null;
        pages: { page: number; url: string }[];
    };
    /** Kyle, 2026-12-09: the filter chips (All, Under Review, Hardcopy Due, Drafts, Granted); '' is All. */
    chips: RequestGroup[];
    can: { create: boolean; retract: boolean; withdraw: boolean };
    /** The Retract dialog's choices: this organisation's applications that can be retracted. */
    retractable: RetractableCase[];
    /** Kyle, 2026-12-16: the Withdraw dialog's choices: applications with a non-objection that can be withdrawn. */
    withdrawable: WithdrawableCase[];
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Requests', href: '/requests' }];

/** The longest search the server accepts (RequestController::SEARCH_MAX). */
const SEARCH_MAX = 100;

/**
 * Kyle, 2026-12-09: calm cards (no colour stripes or washes). Each card's icon, the colour of
 * its title and its short line, keyed by the server's group key (display only; unknown keys plain).
 */
const GROUP_CARDS: Record<string, { icon: LucideIcon; title: string; note: string }> = {
    drafts: { icon: FilePen, title: 'text-base-content', note: 'Saved, not submitted' },
    in_progress: { icon: Hourglass, title: 'text-base-content', note: 'Under review, hardcopy received' },
    hardcopy_due: { icon: Clock, title: 'text-warning', note: 'Awaiting physical delivery' },
    granted: { icon: CircleCheck, title: 'text-success', note: 'Approved applications' },
};

function formatDate(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString('en-TT', { timeZone: 'America/Port_of_Spain', dateStyle: 'medium', timeStyle: 'short' }) : '—';
}

/**
 * One count card (Blueprint stat): a toggle button (aria-pressed) that filters the list by the server's group.
 * Kyle, 2026-12-09: white, a thin border, the icon at the right; the applied card gets a primary
 * border and says so in text.
 */
function GroupTile({ group, active, onToggle }: { group: RequestGroup; active: boolean; onToggle: () => void }) {
    const card = GROUP_CARDS[group.key];
    const Icon = card?.icon;

    return (
        <div className="stats bg-base-100 border-accent has-[[aria-pressed=true]]:border-primary has-[[aria-pressed=true]]:ring-primary min-w-0 border shadow-sm hover:shadow-md has-[[aria-pressed=true]]:ring-1 motion-safe:transition-shadow">
            <button
                type="button"
                aria-pressed={active}
                onClick={onToggle}
                className="stat min-w-0 px-4 py-3 text-left focus-visible:outline-2 focus-visible:-outline-offset-2"
            >
                {Icon && <Icon className={cn('stat-figure size-4', card.title)} aria-hidden="true" />}
                <span className={cn('stat-title text-xs font-semibold capitalize', card?.title ?? 'text-base-content')}>{group.label}</span>
                <span className="stat-value text-3xl font-bold tabular-nums">{group.count}</span>
                <span className="stat-desc text-base-content/70">
                    {active ? <span className="text-base-content font-semibold capitalize">Filter Applied</span> : (card?.note ?? '')}
                </span>
            </button>
        </div>
    );
}

/** Kyle, 2026-12-09: the page numbers to show: the first, the last and two either side of this one (null is a gap). */
function pageWindow(current: number, last: number): (number | null)[] {
    const wanted = new Set([1, last, current - 2, current - 1, current, current + 1, current + 2].filter((n) => n >= 1 && n <= last));
    const sorted = [...wanted].sort((a, b) => a - b);
    const out: (number | null)[] = [];
    sorted.forEach((n, i) => {
        if (i > 0 && n - sorted[i - 1] > 1) {
            out.push(null);
        }
        out.push(n);
    });
    return out;
}

/**
 * The vendor's Requests list (UI-3, restyled in UI-4; Blueprint order history):
 * four count cards that filter the list, a live search, and Reference, Type,
 * Item, Status, newest updated first (server order). Results are always the
 * user's own organisation's requests. Kyle, 2026-12-07: the search is the
 * server's fuzzy search (words in any order, then typos); the rows change in
 * place as you type, with no progress bar and no fading.
 */
export default function Index({ title, filters, groups, chips, requests, can, retractable, withdrawable }: Props) {
    const [deleting, setDeleting] = useState<string | null>(null);
    const search = useLiveSearch({
        url: route('requests.index'),
        applied: filters.q,
        appliedGroup: filters.group,
        only: ['requests', 'filters'],
        maxLength: SEARCH_MAX,
    });

    const allCount = chips.find((chip) => chip.key === '')?.count ?? requests.total;
    const resultText =
        filters.q !== '' && requests.total === 0
            ? `No requests match “${filters.q}”.`
            : `Showing ${requests.total} of ${allCount} ${allCount === 1 ? 'request' : 'requests'}`;
    const pageUrl = (n: number) => requests.pages.find((p) => p.page === n)?.url ?? null;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            {/* Full width beside the drawer: px-4 py-4, lg:px-6 (PageContent's md:p-6 reset to p-4 first). */}
            <PageContent className="space-y-4 px-4 py-4 md:p-4 lg:px-6">
                {/* Kyle, 2026-12-09: the title and its line on the left; Retract, Withdraw and New Request together on the right (not on the rows). */}
                <header className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h1 className="font-display text-2xl font-semibold capitalize">Vendor Requests</h1>
                        <p className="text-base-content/70 text-sm">Track submitted applications, hardcopy deadlines, and draft requests.</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {can.retract && retractable.length > 0 && <RetractRequestDialog retractable={retractable} />}
                        {/* Kyle, 2026-12-16: Withdraw Application beside Retract (Kyle, 2026-12-19: granted non-objections only); always shown, the dialog says when there are none. */}
                        {can.withdraw && <WithdrawRequestDialog withdrawable={withdrawable} />}
                        {can.create && <NewRequestButton />}
                    </div>
                </header>

                <FlashMessages />

                <div role="group" aria-label="Filter by group" className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {groups.map((group) => (
                        <GroupTile
                            key={group.key}
                            group={group}
                            active={group.key === filters.group}
                            onToggle={() => search.toggleGroup(group.key)}
                        />
                    ))}
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <label className="input bg-base-100 border-accent w-full max-w-xl">
                        <span className="sr-only">Search Requests</span>
                        <Search className="text-base-content/50 size-4 shrink-0" aria-hidden="true" />
                        <input
                            id="requests-search"
                            type="search"
                            className="grow"
                            maxLength={SEARCH_MAX}
                            autoComplete="off"
                            placeholder="Search by reference, item, strength, DIN, or type…"
                            value={search.value}
                            onChange={(e) => search.setValue(e.target.value)}
                        />
                        {search.searching && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                    </label>
                    <p aria-live="polite" className="text-base-content/70 text-sm tabular-nums">
                        {resultText}
                    </p>
                </div>

                {/* Kyle, 2026-12-09: one-tap status chips, each with its count. */}
                <div role="group" aria-label="Filter by status" className="flex flex-wrap gap-2">
                    {chips.map((chip) => {
                        const on = chip.key === filters.group;
                        return (
                            <button
                                key={chip.key || 'all'}
                                type="button"
                                aria-pressed={on}
                                onClick={() => search.toggleGroup(chip.key)}
                                className={cn(
                                    'btn btn-xs rounded-full px-3 font-semibold capitalize',
                                    on ? 'btn-secondary' : 'bg-base-100 border-accent text-base-content',
                                )}
                            >
                                {chip.label} ({chip.count})
                            </button>
                        );
                    })}
                </div>

                {/* Kyle, 2026-12-09: a raised table (shadow for depth) with the soft-tinted Calm header. */}
                <section
                    aria-label="Requests"
                    className="bg-base-100 border-accent rounded-box shadow-base-content/10 min-w-0 overflow-hidden border shadow-xl"
                >
                    {/* Kyle, 2026-12-07: no fading while typing; the rows simply change. */}
                    <div aria-busy={search.searching}>
                        {requests.data.length === 0 ? (
                            filters.q === '' && filters.group === '' ? (
                                <div className="flex flex-col items-center gap-2 px-6 py-14 text-center">
                                    <FileText className="text-base-content/40 size-6" aria-hidden="true" />
                                    <p className="text-sm font-medium">No requests yet</p>
                                    <p className="text-base-content/70 text-sm">Start a new request to ask the Ministry for a non-objection.</p>
                                </div>
                            ) : (
                                <p className="text-base-content/70 px-6 py-10 text-center text-sm">No requests match this search or filter.</p>
                            )
                        ) : (
                            <div className="max-w-full overflow-x-auto">
                                <table className="table">
                                    <caption className="sr-only">{title}</caption>
                                    <thead>
                                        <tr className={HEAD_ROW}>
                                            <th scope="col" className="ps-5">
                                                Row
                                            </th>
                                            <th scope="col">Reference</th>
                                            <th scope="col">Type</th>
                                            <th scope="col">Item</th>
                                            <th scope="col">Status</th>
                                            <th scope="col" className="pe-5 text-right">
                                                Actions
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {requests.data.map((request, i) => (
                                            <tr
                                                key={request.id}
                                                // The Edit or View link covers the row (rowLink); no onClick on the row.
                                                className="hover:bg-base-200/50 focus-within:bg-base-200/50 border-accent/50 relative cursor-pointer motion-safe:transition-colors"
                                            >
                                                <td className="text-base-content/70 ps-5 tabular-nums">{(requests.from ?? 1) + i}</td>
                                                <td className="whitespace-nowrap">
                                                    {request.reference_no ? (
                                                        <span className="font-mono">{request.reference_no}</span>
                                                    ) : (
                                                        <span className="text-base-content/60 italic">Draft · Unassigned</span>
                                                    )}
                                                </td>
                                                <td>
                                                    {/* Kyle, 2026-12-09: each type its own colour. */}
                                                    <TypeBadge tone={request.procurement_type.tone}>{request.procurement_type.name}</TypeBadge>
                                                </td>
                                                <td className="font-medium">
                                                    {request.item_description ?? (
                                                        <span className="text-base-content/60 font-normal italic">No item selected yet</span>
                                                    )}
                                                </td>
                                                <td>
                                                    <div className="flex flex-col items-start gap-1">
                                                        <StatusPill
                                                            label={request.status_label}
                                                            tone={request.status_tone}
                                                            resubmitted={request.resubmitted}
                                                            inColumn
                                                        />
                                                        {request.hardcopy_due && (
                                                            <span className="badge badge-soft badge-warning badge-sm gap-1 font-semibold capitalize">
                                                                <Clock className="size-3" aria-hidden="true" />
                                                                Hardcopy Due
                                                            </span>
                                                        )}
                                                    </div>
                                                </td>
                                                <td className="pe-5 text-right whitespace-nowrap">
                                                    <div className="flex items-center justify-end gap-2">
                                                        {request.can.edit ? (
                                                            <Link
                                                                href={route('requests.edit', request.url_key)}
                                                                className={cn('btn btn-sm bg-base-100 border-accent capitalize', rowLink)}
                                                            >
                                                                Edit<span className="sr-only"> {request.item_description ?? 'draft'}</span>
                                                            </Link>
                                                        ) : (
                                                            <Link
                                                                href={route('requests.show', request.url_key)}
                                                                className={cn('btn btn-sm bg-base-100 border-accent capitalize', rowLink)}
                                                            >
                                                                View<span className="sr-only"> {request.item_description ?? 'request'}</span>
                                                            </Link>
                                                        )}
                                                        {/* relative z-10: above the row link's overlay, with their own focus and click. */}
                                                        {request.can.delete && (
                                                            <button
                                                                type="button"
                                                                className="btn btn-ghost btn-square btn-sm relative z-10 size-11 md:size-8"
                                                                aria-label={`Delete draft: ${request.item_description ?? 'Not described yet'}, updated ${formatDate(request.updated_at)}`}
                                                                onClick={() => setDeleting(request.id)}
                                                            >
                                                                <Trash2 className="size-4" aria-hidden="true" />
                                                            </button>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>

                    {requests.last_page > 1 && (
                        <nav
                            aria-label="Pagination"
                            className="border-accent/60 flex flex-wrap items-center justify-between gap-2 border-t px-4 py-3"
                        >
                            <p className="text-base-content/70 text-sm tabular-nums">
                                Rows {requests.from}–{requests.to} of {requests.total}
                            </p>
                            <div className="join">
                                {requests.prev_page_url ? (
                                    <Link href={requests.prev_page_url} preserveScroll className="btn btn-sm join-item" aria-label="Previous page">
                                        <ChevronLeft className="size-4" aria-hidden="true" />
                                    </Link>
                                ) : (
                                    <button type="button" className="btn btn-sm join-item" disabled aria-label="Previous page">
                                        <ChevronLeft className="size-4" aria-hidden="true" />
                                    </button>
                                )}
                                {pageWindow(requests.current_page, requests.last_page).map((n, i) =>
                                    n === null ? (
                                        <span key={`gap-${i}`} className="btn btn-sm join-item btn-disabled" aria-hidden="true">
                                            …
                                        </span>
                                    ) : n === requests.current_page ? (
                                        <span key={n} className="btn btn-sm join-item btn-active tabular-nums" aria-current="page">
                                            {n}
                                        </span>
                                    ) : (
                                        <Link
                                            key={n}
                                            href={pageUrl(n) ?? '#'}
                                            preserveScroll
                                            className="btn btn-sm join-item tabular-nums"
                                            aria-label={`Page ${n}`}
                                        >
                                            {n}
                                        </Link>
                                    ),
                                )}
                                {requests.next_page_url ? (
                                    <Link href={requests.next_page_url} preserveScroll className="btn btn-sm join-item" aria-label="Next page">
                                        <ChevronRight className="size-4" aria-hidden="true" />
                                    </Link>
                                ) : (
                                    <button type="button" className="btn btn-sm join-item" disabled aria-label="Next page">
                                        <ChevronRight className="size-4" aria-hidden="true" />
                                    </button>
                                )}
                            </div>
                        </nav>
                    )}
                </section>
            </PageContent>

            <DeleteDraftDialog caseId={deleting} onClose={() => setDeleting(null)} />
        </AppLayout>
    );
}

Index.layout = withAppShell;
