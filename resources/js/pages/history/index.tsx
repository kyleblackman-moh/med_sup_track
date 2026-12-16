import { PageContent, PageHeader } from '@/components/page-header';
import { FlashMessages } from '@/components/requests/flash-messages';
import { EmptyState } from '@/components/ui/empty-state';
import { type FilterChip, FilterChips } from '@/components/ui/filter-chips';
import { PageNumbers } from '@/components/ui/join-pagination';
import { Select } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type VendorHistoryApplication, type VendorHistoryEntry, type VendorHistoryFilters, type VendorHistoryPage } from '@/types/requests';
import { Head, Link, router } from '@inertiajs/react';
import { BadgeCheck, Bell, ChevronRight, FilePen, Search } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

interface Props {
    filters: VendorHistoryFilters;
    searchMax: number;
    chips: FilterChip[];
    topics: FilterChip[];
    allApplicationsHref: string;
    applications: VendorHistoryApplication[];
    history: VendorHistoryPage;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'History', href: '/history' }];

/** The marker on the timeline; the word is read out, so the icon is never the only sign. */
const KINDS = {
    action: { icon: FilePen, className: 'text-primary size-4', name: 'Action' },
    notification: { icon: Bell, className: 'text-base-content/70 size-4', name: 'Notification' },
    completed: { icon: BadgeCheck, className: 'text-success size-4', name: 'Completed' },
} as const;

const visitOptions = { preserveState: true, preserveScroll: true, replace: true } as const;

/** The page's address with these filters; page 1 again. */
function historyUrl({ show, app, q, grouped }: VendorHistoryFilters): string {
    const params = new URLSearchParams();
    if (show !== 'all') params.set('show', show);
    if (app) params.set('app', app);
    if (q) params.set('q', q);
    if (!grouped) params.set('grouped', '0');
    const query = params.toString();

    return query ? `/history?${query}` : '/history';
}

/** The search box: the list follows the typing after a short pause. */
function useHistorySearch(filters: VendorHistoryFilters) {
    const [value, setValue] = useState(filters.q);
    const latest = useRef(filters);
    const timer = useRef<number | undefined>(undefined);

    useEffect(() => {
        latest.current = filters;
    }, [filters]);
    useEffect(() => () => window.clearTimeout(timer.current), []);

    return {
        value,
        change: (next: string) => {
            setValue(next);
            window.clearTimeout(timer.current);
            timer.current = window.setTimeout(() => {
                router.get(historyUrl({ ...latest.current, q: next.trim() }), {}, visitOptions);
            }, 350);
        },
        clear: () => {
            window.clearTimeout(timer.current);
            setValue('');
        },
    };
}

/**
 * Kyle, 2026-12-16: the vendor's History (sidebar). What their organisation
 * did, the notifications they received and the applications completed, newest
 * first and grouped by day. Repeated edits fold into one row (Group Repeated
 * Edits); the list narrows by kind, by activity, by application and by search.
 * All text, counts and links are from the server.
 */
export default function HistoryIndex({ filters, searchMax, chips, topics, allApplicationsHref, applications, history }: Props) {
    const search = useHistorySearch(filters);
    const filtered = filters.show !== 'all' || filters.app !== null || filters.q !== '';

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="History" />

            <PageContent className="space-y-4 px-4 py-4 md:p-4 lg:px-6">
                <PageHeader
                    title="History"
                    subtitle={<span className="capitalize">Your organisation&apos;s actions, notifications and completed applications</span>}
                />

                <FlashMessages />

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <label className="input bg-base-100 w-full max-w-xl">
                        <span className="sr-only">Search History</span>
                        <Search className="text-base-content/50 size-4 shrink-0" aria-hidden="true" />
                        <input
                            type="search"
                            className="grow"
                            maxLength={searchMax}
                            autoComplete="off"
                            placeholder="Search by draft ID, reference, item, activity, or person…"
                            value={search.value}
                            onChange={(e) => search.change(e.target.value)}
                        />
                    </label>
                    <label className="flex cursor-pointer items-center gap-2 text-sm font-medium max-md:min-h-11">
                        <input
                            type="checkbox"
                            role="switch"
                            className="toggle toggle-sm"
                            checked={filters.grouped}
                            onChange={(e) => router.get(historyUrl({ ...filters, grouped: e.target.checked }), {}, visitOptions)}
                        />
                        <span>Group Repeated Edits: {filters.grouped ? 'On' : 'Off'}</span>
                    </label>
                </div>

                <FilterChips label="Filter by kind" chips={chips} />
                <FilterChips label="Filter by activity" chips={topics} />

                <label className="block space-y-1 lg:hidden">
                    <span className="text-sm font-medium">Filter By Application</span>
                    <Select
                        value={applications.find((a) => a.active)?.href ?? allApplicationsHref}
                        onChange={(e) => router.get(e.target.value, {}, visitOptions)}
                    >
                        <option value={allApplicationsHref}>All Applications</option>
                        {applications.map((a) => (
                            <option key={a.id} value={a.href}>
                                {[a.number, a.item].filter(Boolean).join(' – ')} ({a.count})
                            </option>
                        ))}
                    </Select>
                </label>

                <div className="grid min-w-0 gap-4 lg:grid-cols-12">
                    <section
                        aria-label="History, newest first"
                        className="card card-border border-base-300 bg-base-100 min-w-0 self-start lg:col-span-8"
                    >
                        {history.days.length === 0 ? (
                            <EmptyState
                                live
                                message={
                                    filtered
                                        ? 'Nothing in your history matches these filters.'
                                        : 'Nothing recorded yet. What your organisation does on its applications will show here.'
                                }
                                action={
                                    filtered && (
                                        <Link href="/history" preserveState onClick={search.clear} className="btn btn-sm">
                                            Clear Filters
                                        </Link>
                                    )
                                }
                            />
                        ) : (
                            <div className="card-body min-w-0 gap-6 p-4 lg:p-6">
                                {history.days.map((day) => (
                                    <section key={day.key} aria-labelledby={`day-${day.key}`} className="min-w-0">
                                        <h2 id={`day-${day.key}`} className="mb-2 text-base font-semibold capitalize">
                                            {day.label}
                                        </h2>
                                        <ol className="timeline timeline-vertical timeline-compact timeline-snap-icon">
                                            {day.entries.map((entry, i) => (
                                                <li key={entry.id}>
                                                    {i > 0 && <hr className="bg-base-300" />}
                                                    <Entry entry={entry} />
                                                    {i < day.entries.length - 1 && <hr className="bg-base-300" />}
                                                </li>
                                            ))}
                                        </ol>
                                    </section>
                                ))}
                            </div>
                        )}

                        {history.total > 0 && (
                            <PageNumbers
                                label="History pages"
                                from={history.from}
                                to={history.to}
                                total={history.total}
                                current={history.current_page}
                                last={history.last_page}
                                prevUrl={history.prev_page_url}
                                nextUrl={history.next_page_url}
                            />
                        )}
                    </section>

                    <ApplicationRail allHref={allApplicationsHref} applications={applications} />
                </div>
            </PageContent>
        </AppLayout>
    );
}

/** Wide screens: every draft and application on the right; one click shows only its history. Phones use the select above. */
function ApplicationRail({ allHref, applications }: { allHref: string; applications: VendorHistoryApplication[] }) {
    const all = !applications.some((a) => a.active);

    return (
        <nav
            aria-labelledby="history-applications"
            className="card card-border border-base-300 bg-base-100 hidden min-w-0 self-start lg:sticky lg:top-4 lg:col-span-4 lg:flex"
        >
            <h2 id="history-applications" className="border-base-300 border-b px-4 py-3 text-base font-semibold">
                Filter By Application
            </h2>
            <ul className="menu max-h-[70vh] w-full flex-nowrap gap-1 overflow-y-auto">
                <li>
                    <Link href={allHref} {...visitOptions} aria-current={all ? 'true' : undefined} className={cn(all && 'menu-active')}>
                        All Applications
                    </Link>
                </li>
                {applications.map((a) => (
                    <li key={a.id}>
                        <Link href={a.href} {...visitOptions} aria-current={a.active ? 'true' : undefined} className={cn(a.active && 'menu-active')}>
                            <span className="min-w-0">
                                <span className="block font-mono text-xs font-semibold">{a.number}</span>
                                <span className="block truncate">{a.item ?? 'No Item Yet'}</span>
                                <span className="block text-xs capitalize">{a.status_label}</span>
                            </span>
                            <span className="badge badge-sm tabular-nums">
                                {a.count}
                                <span className="sr-only"> {a.count === 1 ? 'entry' : 'entries'}</span>
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}

function Entry({ entry }: { entry: VendorHistoryEntry }) {
    const { icon: Icon, className, name } = KINDS[entry.kind];

    return (
        <>
            <div className="timeline-middle">
                <Icon className={className} aria-hidden="true" />
            </div>
            <div className="timeline-end mb-4 flex w-full min-w-0 flex-wrap items-start justify-between gap-x-4 gap-y-1 text-sm sm:flex-nowrap">
                <div className="min-w-0">
                    <p className="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium">
                        <span className="wrap-break-word min-w-0">
                            <span className="sr-only">{name}: </span>
                            {entry.label}
                            {entry.detail && <span className="text-base-content/70 font-normal"> – {entry.detail}</span>}
                        </span>
                        {entry.number && <span className="badge badge-outline badge-sm font-mono whitespace-nowrap">{entry.number}</span>}
                        {entry.count > 1 && <span className="badge badge-soft badge-sm whitespace-nowrap">{entry.count}× Collapsed</span>}
                    </p>
                    <p className="text-base-content/70 wrap-break-word">
                        <time dateTime={entry.at} className="tabular-nums">
                            {entry.time_label}
                        </time>
                        {entry.actor && <> · {entry.actor}</>}
                        {entry.item && <> · {entry.item}</>}
                    </p>
                </div>
                {entry.url && (
                    <Link
                        href={entry.url}
                        className="btn btn-ghost btn-sm shrink-0 max-sm:-ml-3"
                        aria-label={`${entry.url_label} ${entry.number ?? ''}`}
                    >
                        {entry.url_label}
                        <ChevronRight className="size-4" aria-hidden="true" />
                    </Link>
                )}
            </div>
        </>
    );
}
