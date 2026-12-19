import { PageContent, PageHeader } from '@/components/page-header';
import { FlashMessages } from '@/components/requests/flash-messages';
import { DatePicker, todayInPortOfSpain } from '@/components/ui/date-picker';
import { EmptyState } from '@/components/ui/empty-state';
import { type FilterChip, FilterChips } from '@/components/ui/filter-chips';
import { PageNumbers } from '@/components/ui/join-pagination';
import { Select } from '@/components/ui/select';
import { StatusPill } from '@/components/ui/status-pill';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type VendorHistoryApplication, type VendorHistoryEntry, type VendorHistoryFilters, type VendorHistoryPage } from '@/types/requests';
import { Head, Link, router } from '@inertiajs/react';
import {
    BadgeCheck,
    Bell,
    ChevronRight,
    FileDown,
    FileUp,
    type LucideIcon,
    MessageCircleQuestion,
    Printer,
    Reply,
    Search,
    Send,
    Trash2,
    Undo2,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

interface Props {
    filters: VendorHistoryFilters;
    searchMax: number;
    chips: FilterChip[];
    topics: FilterChip[];
    allApplications: { href: string; count: number };
    applications: VendorHistoryApplication[];
    history: VendorHistoryPage;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'History', href: '/history' }];

/** The kind is read out, so the icon is never the only sign. */
const KIND_NAMES = { action: 'Action', notification: 'Notification', completed: 'Completed' } as const;

const NEUTRAL = 'bg-base-200 text-base-content';
const INFO = 'bg-info/15 text-info';
const SUCCESS = 'bg-success/15 text-success';
const WARNING = 'bg-status-warning text-status-warning-foreground';

/** The entry's icon (a key from the server) and the circle behind it. */
const ICONS: Record<string, { icon: LucideIcon; className: string }> = {
    deleted: { icon: Trash2, className: NEUTRAL },
    uploaded: { icon: FileUp, className: INFO },
    downloaded: { icon: FileDown, className: NEUTRAL },
    printed: { icon: Printer, className: NEUTRAL },
    replies: { icon: Reply, className: INFO },
    queries: { icon: MessageCircleQuestion, className: WARNING },
    submitted: { icon: Send, className: SUCCESS },
    withdrawn: { icon: Undo2, className: WARNING },
    completed: { icon: BadgeCheck, className: SUCCESS },
    notice: { icon: Bell, className: NEUTRAL },
};

const visitOptions = { preserveState: true, preserveScroll: true, replace: true } as const;

/** The page's address with these filters; page 1 again. */
function historyUrl({ show, app, q, from, to }: VendorHistoryFilters): string {
    const params = new URLSearchParams();
    if (show !== 'all') params.set('show', show);
    if (app) params.set('app', app);
    if (q) params.set('q', q);
    if (from) params.set('from', from);
    if (to) params.set('to', to);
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

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

/**
 * Kyle, 2026-12-16: the vendor's History (sidebar). What their organisation
 * did, the notifications they received and the applications completed, newest
 * first, one card a day, one row an event. One filter card (search, event type,
 * dates, the four tabs); applications on the right, the named ones first. All
 * text, counts and links are from the server.
 */
export default function HistoryIndex({ filters, searchMax, chips, topics, allApplications, applications, history }: Props) {
    const search = useHistorySearch(filters);
    const filtered = filters.show !== 'all' || filters.app !== null || filters.q !== '' || filters.from !== null || filters.to !== null;
    const today = todayInPortOfSpain();
    const setDay = (key: 'from' | 'to', day: string) => router.get(historyUrl({ ...filters, [key]: day || null }), {}, visitOptions);
    const named = applications.filter((a) => a.named);
    const unnamed = applications.filter((a) => !a.named);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="History" />

            <PageContent className="space-y-4 px-4 py-4 md:p-4 lg:px-6">
                <PageHeader
                    title="History"
                    badge={
                        <span className="badge badge-soft badge-info font-mono font-semibold capitalize">
                            {plural(chips.find((c) => c.key === 'all')?.count ?? 0, 'event', 'events')}
                        </span>
                    }
                    subtitle="Your organisation's actions, notifications and completed applications."
                />

                <FlashMessages />

                <section aria-label="Filters" className="card card-border border-base-300 border-t-secondary bg-base-100 border-t-2">
                    <div className="card-body gap-3 p-4">
                        <div className="grid gap-3 lg:grid-cols-12">
                            <label className="input w-full self-end lg:col-span-5">
                                <span className="sr-only">Search History</span>
                                <Search className="text-base-content/70 size-4 shrink-0" aria-hidden="true" />
                                <input
                                    type="search"
                                    className="grow"
                                    maxLength={searchMax}
                                    autoComplete="off"
                                    placeholder="Search by draft ID, reference, item, or person…"
                                    value={search.value}
                                    onChange={(e) => search.change(e.target.value)}
                                />
                            </label>
                            <div className="self-end lg:col-span-3">
                                <Select
                                    aria-label="Event Type"
                                    value={(topics.find((t) => t.active) ?? topics[0]).href}
                                    onChange={(e) => router.get(e.target.value, {}, visitOptions)}
                                >
                                    {topics.map((t) => (
                                        <option key={t.key} value={t.href}>
                                            {t.label} ({t.count})
                                        </option>
                                    ))}
                                </Select>
                            </div>
                            <fieldset className="grid grid-cols-2 gap-3 lg:col-span-4">
                                <legend className="sr-only">Dates</legend>
                                <div className="min-w-0 space-y-1">
                                    <label htmlFor="history-from" className="text-xs font-semibold">
                                        From Date
                                    </label>
                                    <DatePicker
                                        id="history-from"
                                        value={filters.from ?? ''}
                                        max={filters.to ?? today}
                                        placeholder="Any Day"
                                        onChange={(day) => setDay('from', day)}
                                    />
                                </div>
                                <div className="min-w-0 space-y-1">
                                    <label htmlFor="history-to" className="text-xs font-semibold">
                                        To Date
                                    </label>
                                    <DatePicker
                                        id="history-to"
                                        value={filters.to ?? ''}
                                        min={filters.from}
                                        max={today}
                                        placeholder="Any Day"
                                        onChange={(day) => setDay('to', day)}
                                    />
                                </div>
                            </fieldset>
                        </div>

                        <Select
                            aria-label="Filter By Application"
                            className="lg:hidden"
                            value={applications.find((a) => a.active)?.href ?? allApplications.href}
                            onChange={(e) => router.get(e.target.value, {}, visitOptions)}
                        >
                            <option value={allApplications.href}>All Applications ({allApplications.count})</option>
                            {named.length > 0 && <ApplicationOptions label="Submitted & Named" applications={named} />}
                            {unnamed.length > 0 && <ApplicationOptions label="Unnamed Drafts" applications={unnamed} />}
                        </Select>

                        <div className="border-base-300 flex flex-wrap items-center justify-between gap-3 border-t pt-3">
                            <FilterChips label="Filter by kind" chips={chips} />
                            <div className="flex flex-wrap items-center gap-3">
                                <p className="text-base-content/70 font-mono text-xs capitalize" role="status">
                                    {plural(history.total, 'event', 'events')} found
                                </p>
                                {filtered && (
                                    <Link href="/history" preserveState onClick={search.clear} className="btn btn-sm">
                                        Clear Filters
                                    </Link>
                                )}
                            </div>
                        </div>
                    </div>
                </section>

                <div className="grid min-w-0 gap-4 lg:grid-cols-12">
                    <div className="min-w-0 space-y-4 lg:col-span-8">
                        {history.days.length === 0 && (
                            <div className="card card-border border-base-300 bg-base-100">
                                <EmptyState
                                    live
                                    message={
                                        filtered
                                            ? 'Nothing in your history matches these filters.'
                                            : 'Nothing recorded yet. What your organisation does on its applications will show here.'
                                    }
                                />
                            </div>
                        )}

                        {history.days.map((day) => (
                            <section
                                key={day.key}
                                aria-labelledby={`day-${day.key}`}
                                className="card card-border border-base-300 bg-base-100 min-w-0 overflow-hidden"
                            >
                                <div className="border-base-300 bg-base-200/50 flex flex-wrap items-center justify-between gap-x-4 gap-y-1 border-b px-4 py-3">
                                    <h2 id={`day-${day.key}`} className="text-base font-semibold capitalize">
                                        {day.label}
                                    </h2>
                                </div>
                                <ol className="divide-base-300 divide-y">
                                    {day.entries.map((entry) => (
                                        <Entry key={entry.id} entry={entry} />
                                    ))}
                                </ol>
                            </section>
                        ))}

                        {history.last_page > 1 && (
                            <div className="card card-border border-base-300 bg-base-100 [&>nav]:border-t-0">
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
                            </div>
                        )}
                    </div>

                    {/* Wide screens: one click shows only that application's history. Phones use the select in the filter card. */}
                    <nav
                        aria-labelledby="history-applications"
                        className="card card-border border-base-300 bg-base-100 hidden min-w-0 self-start overflow-hidden lg:sticky lg:top-4 lg:col-span-4 lg:flex"
                    >
                        <h2 id="history-applications" className="border-base-300 bg-base-200/50 border-b px-4 py-3 text-base font-semibold">
                            Filter By Application
                        </h2>
                        <div className="max-h-[70vh] space-y-3 overflow-y-auto p-3">
                            <Link
                                href={allApplications.href}
                                {...visitOptions}
                                aria-current={applications.some((a) => a.active) ? undefined : 'true'}
                                className={cn(
                                    'btn btn-sm w-full justify-between',
                                    applications.some((a) => a.active) ? 'border-base-300 bg-base-100' : 'btn-primary',
                                )}
                            >
                                All Applications
                                <Count n={allApplications.count} />
                            </Link>
                            <ApplicationGroup title="Submitted & Named" applications={named} />
                            <ApplicationGroup title={`Unnamed Drafts (${unnamed.length})`} applications={unnamed} />
                        </div>
                    </nav>
                </div>
            </PageContent>
        </AppLayout>
    );
}

HistoryIndex.layout = withAppShell;

/** A number of events; the word is for screen readers. */
function Count({ n }: { n: number }) {
    return (
        <span className="font-mono text-xs tabular-nums">
            {n}
            <span className="sr-only"> {n === 1 ? 'event' : 'events'}</span>
        </span>
    );
}

function ApplicationOptions({ label, applications }: { label: string; applications: VendorHistoryApplication[] }) {
    return (
        <optgroup label={label}>
            {applications.map((a) => (
                <option key={a.id} value={a.href}>
                    {[a.number, a.item].filter(Boolean).join(' – ')} ({a.count})
                </option>
            ))}
        </optgroup>
    );
}

function ApplicationGroup({ title, applications }: { title: string; applications: VendorHistoryApplication[] }) {
    if (applications.length === 0) return null;

    return (
        <section aria-label={title} className="space-y-2">
            <h3 className="px-1 text-xs font-semibold tracking-wide uppercase">{title}</h3>
            <ul className="border-base-300 divide-base-300 rounded-box divide-y overflow-hidden border">
                {applications.map((a) => (
                    <li key={a.id}>
                        <Link
                            href={a.href}
                            {...visitOptions}
                            aria-current={a.active ? 'true' : undefined}
                            className={cn(
                                'hover:bg-base-200 flex items-center justify-between gap-3 px-3 py-2.5 text-sm focus-visible:outline-2 focus-visible:-outline-offset-2',
                                a.active && 'bg-secondary/10',
                            )}
                        >
                            <span className="min-w-0 space-y-0.5">
                                <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <span className="font-mono text-xs font-semibold">{a.number}</span>
                                    {a.named && <StatusPill label={a.status_label} tone={a.status_tone} className="capitalize" />}
                                </span>
                                {a.named ? (
                                    <span className="block truncate text-xs">{a.item ?? 'No Item Yet'}</span>
                                ) : (
                                    <span className="block text-xs capitalize">No Item Yet · {a.status_label}</span>
                                )}
                            </span>
                            <span className="badge badge-sm bg-base-200 border-transparent">
                                <Count n={a.count} />
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Entry({ entry }: { entry: VendorHistoryEntry }) {
    const { icon: Icon, className } = ICONS[entry.icon] ?? ICONS.notice;

    return (
        <li className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3 sm:flex-nowrap">
            <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-full', className)}>
                <Icon className="size-4" aria-hidden="true" />
            </span>
            <div className="min-w-0 flex-1 max-sm:basis-3/4">
                <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-semibold">
                    <span className="wrap-break-word min-w-0">
                        <span className="sr-only">{KIND_NAMES[entry.kind]}: </span>
                        {entry.label}
                        {entry.detail && <span className="text-base-content/70 font-normal"> – {entry.detail}</span>}
                    </span>
                    {entry.number && (
                        <span className="badge badge-sm bg-base-200 border-transparent font-mono font-medium whitespace-nowrap">{entry.number}</span>
                    )}
                </p>
                <p className="text-base-content/70 wrap-break-word text-xs">
                    {entry.actor && (
                        <>
                            By <span className="text-base-content font-medium">{entry.actor}</span> ·{' '}
                        </>
                    )}
                    <time dateTime={entry.at} className="font-mono">
                        {entry.time_label}
                    </time>
                </p>
            </div>
            {entry.url && (
                <Link
                    href={entry.url}
                    className="btn btn-sm border-base-300 bg-base-100 shrink-0 max-sm:ml-11"
                    aria-label={`${entry.url_label} ${entry.number ?? ''}`}
                >
                    {entry.url_label}
                    <ChevronRight className="size-4" aria-hidden="true" />
                </Link>
            )}
        </li>
    );
}
