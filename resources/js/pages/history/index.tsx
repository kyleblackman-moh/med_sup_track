import { PageContent, PageHeader } from '@/components/page-header';
import { FlashMessages } from '@/components/requests/flash-messages';
import { EmptyState } from '@/components/ui/empty-state';
import { type FilterChip, FilterChips } from '@/components/ui/filter-chips';
import { PageNumbers } from '@/components/ui/join-pagination';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { type VendorHistoryEntry, type VendorHistoryKind, type VendorHistoryPage } from '@/types/requests';
import { Head, Link } from '@inertiajs/react';
import { BadgeCheck, Bell, FilePen } from 'lucide-react';

interface Props {
    chips: FilterChip[];
    show: 'all' | VendorHistoryKind;
    history: VendorHistoryPage;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'History', href: '/history' }];

/** The marker on the timeline; the word is read out, so the icon is never the only sign. */
const KINDS = {
    action: { icon: FilePen, className: 'text-primary size-4', name: 'Action' },
    notification: { icon: Bell, className: 'text-base-content/70 size-4', name: 'Notification' },
    completed: { icon: BadgeCheck, className: 'text-success size-4', name: 'Completed' },
} as const;

const EMPTY: Record<Props['show'], string> = {
    all: 'Nothing recorded yet. What your organisation does on its applications will show here.',
    action: 'No actions recorded yet. Start a request and each step will show here.',
    notification: 'You have not received any notifications yet.',
    completed: 'No applications completed yet. One shows here once the Ministry sends its decision.',
};

/**
 * Kyle, 2026-12-16: the vendor's History (sidebar). What their organisation
 * did, the notifications they received and the applications completed, newest
 * first and grouped by day (daisyUI timeline). All text is from the server.
 */
export default function HistoryIndex({ chips, show, history }: Props) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="History" />

            <PageContent className="space-y-4 px-4 py-4 md:p-4 lg:px-6">
                <PageHeader
                    title="History"
                    subtitle={<span className="capitalize">Your organisation&apos;s actions, notifications and completed applications</span>}
                />

                <FlashMessages />

                <FilterChips label="Filter the history" chips={chips} />

                <section aria-label="History, newest first" className="card card-border border-base-300 bg-base-100 min-w-0">
                    {history.days.length === 0 ? (
                        <EmptyState live message={EMPTY[show]} />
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
            </PageContent>
        </AppLayout>
    );
}

function Entry({ entry }: { entry: VendorHistoryEntry }) {
    const { icon: Icon, className, name } = KINDS[entry.kind];
    const application = [entry.reference, entry.item].filter(Boolean).join(' – ');

    return (
        <>
            <div className="timeline-middle">
                <Icon className={className} aria-hidden="true" />
            </div>
            <div className="timeline-end mb-4 min-w-0 text-sm">
                <p className="wrap-break-word font-medium">
                    <span className="sr-only">{name}: </span>
                    {entry.label}
                    {entry.detail && <span className="text-base-content/70 font-normal"> – {entry.detail}</span>}
                </p>
                <p className="text-base-content/70 wrap-break-word">
                    <time dateTime={entry.at} className="tabular-nums">
                        {entry.time_label}
                    </time>
                    {entry.actor && <> · {entry.actor}</>}
                </p>
                {entry.url && (
                    <Link href={entry.url} className="link link-hover text-primary wrap-break-word max-md:inline-block max-md:py-2">
                        {application || 'Open Draft'}
                    </Link>
                )}
            </div>
        </>
    );
}
