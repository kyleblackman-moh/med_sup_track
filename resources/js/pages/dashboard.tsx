import { RISE } from '@/components/dashboard/motion';
import { DESK_ICONS, WorkQueue, type DashboardQueue, type WorkQueueData } from '@/components/dashboard/work-queue';
import { FlashMessages } from '@/components/requests/flash-messages';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/react';
import { CircleCheck, ListTodo } from 'lucide-react';

interface Props {
    /** Every staff user's queue (empty without queue permissions); null only for a vendor. */
    workQueue: WorkQueueData | null;
    /** "3 tasks to complete, most recent first" (server); null without a queue. The greeting lives in the top bar. */
    summary: string | null;
    /** Case id => request type name for the queue's rows (sent by the server; DASH-1: the rows carry their own type_label). */
    requestTypes: Record<string, string>;
    /** The To Do card after the server applied the search; null without a queue. */
    queue: DashboardQueue | null;
}

/**
 * Kyle, 2026-12-07 ("too bland … the colours, text don't pop"; then "make it
 * smaller": one slim row on wide screens): the page
 * header is a primary-blue band. It holds the h1, the server's summary, the
 * task count in large type, and one chip per desk heading that jumps to that
 * desk's table. Every number is the server's (queue.total, the sections' rows);
 * the band only lays them out.
 */
function TodoHero({ summary, queue }: { summary: string | null; queue: DashboardQueue | null }) {
    const total = queue?.total ?? 0;

    return (
        <header className="card from-primary to-accent-content text-primary-content overflow-hidden bg-linear-to-br shadow-md">
            <div className="card-body flex-row flex-wrap items-center justify-between gap-x-6 gap-y-3 px-4 py-3 sm:px-5">
                <div className="flex min-w-0 items-center gap-3">
                    <div className="avatar avatar-placeholder shrink-0">
                        <div className="bg-primary-content/15 text-primary-content ring-primary-content/25 w-9 rounded-lg ring-1">
                            <ListTodo className="size-5" aria-hidden="true" />
                        </div>
                    </div>
                    <div className="min-w-0">
                        <h1 className="text-xl leading-tight font-bold tracking-tight capitalize sm:text-2xl">To Do</h1>
                        {summary && <p className="text-primary-content/85 text-sm capitalize">{summary}</p>}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    {queue && queue.sections.length > 0 && (
                        <nav aria-label="Jump to a desk" className="flex flex-wrap gap-2">
                            {queue.sections.map((section) => {
                                const Icon = DESK_ICONS[section.key];

                                return (
                                    <a
                                        key={section.key}
                                        href={`#todo-${section.key}-heading`}
                                        className="badge bg-primary-content/15 text-primary-content border-primary-content/25 hover:bg-primary-content/25 gap-1.5 font-medium capitalize transition-colors focus-visible:outline-2 focus-visible:outline-offset-2"
                                    >
                                        {Icon && <Icon className="size-3.5 shrink-0" aria-hidden="true" />}
                                        {section.label}
                                        <span className="bg-primary-content text-primary rounded-full px-1.5 text-xs font-bold tabular-nums">
                                            {section.items.length}
                                        </span>
                                    </a>
                                );
                            })}
                        </nav>
                    )}
                    {queue && (
                        <div className="flex items-baseline gap-1.5" aria-hidden="true">
                            {total === 0 ? (
                                <CircleCheck className="size-7" />
                            ) : (
                                <>
                                    <span className="text-3xl leading-none font-extrabold tabular-nums">{total}</span>
                                    <span className="text-primary-content/85 text-sm font-medium capitalize">{total === 1 ? 'task' : 'tasks'}</span>
                                </>
                            )}
                        </div>
                    )}
                </div>
            </div>
        </header>
    );
}

/**
 * Kyle, 2026-11-26: the staff landing page is "To Do" (was Dashboard): only
 * the tasks that need the user's attention now, under who acts on them, most
 * recent first, or "No task to complete." The File Tracking board left (the
 * File Tracking page has it) and the hardcopy reference box moved to
 * Application Requests. Vendors land on their Requests list. Never shows
 * permission or role names; the routes authorise again.
 */
export default function Dashboard({ summary, queue }: Props) {
    const { can } = usePage<SharedData>().props;
    // DASH-1: the one crumb is the page itself, from the named route.
    const breadcrumbs: BreadcrumbItem[] = [{ title: 'To Do', href: route('dashboard') }];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="To Do" />
            <div className="flex w-full min-w-0 flex-1 flex-col gap-5 px-4 py-4 lg:px-6">
                <div className={RISE[1]}>
                    <TodoHero summary={summary} queue={queue} />
                </div>

                {/* Kyle, 2026-11-26: a reviewer or Legal officer lands here after recording their part. */}
                <FlashMessages />

                {queue && (
                    <div className={RISE[2]}>
                        <WorkQueue queue={queue} casesHref={can?.cases ? route('cases.index') : null} />
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
