import { RISE } from '@/components/dashboard/motion';
import { WorkQueue, type DashboardQueue, type WorkQueueData } from '@/components/dashboard/work-queue';
import { NotificationBell } from '@/components/notification-bell';
import { FlashMessages } from '@/components/requests/flash-messages';
import { useIsDesktop } from '@/hooks/use-is-desktop';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/react';
import { CalendarDays } from 'lucide-react';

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

/** Kyle, 2026-12-08: the page title, plain text (the To Do band is gone); the side panel link says "CMO Dashboard". */
export const DASHBOARD_TITLE = 'Chief Medical Officer Dashboard';
export const DASHBOARD_SUBTITLE = 'Medical Supplies Tracking System';

/** Today in Port of Spain, as the header's date chip shows it ("Tue, 8 Dec 2026"). */
function today(): string {
    return new Intl.DateTimeFormat('en-GB', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'America/Port_of_Spain',
    }).format(new Date());
}

/**
 * Kyle, 2026-11-26: the staff landing page (Kyle, 2026-12-08: titled "CMO Dashboard"): only
 * the tasks that need the user's attention now, under who acts on them, most
 * recent first, or "No task to complete." The File Tracking board left (the
 * File Tracking page has it) and the hardcopy reference box moved to
 * Application Requests. Vendors land on their Requests list. Never shows
 * permission or role names; the routes authorise again.
 */
export default function Dashboard({ queue }: Props) {
    const { can } = usePage<SharedData>().props;
    const desktop = useIsDesktop();
    // DASH-1: the one crumb is the page itself, from the named route.
    const breadcrumbs: BreadcrumbItem[] = [{ title: DASHBOARD_TITLE, href: route('dashboard') }];

    return (
        <AppLayout breadcrumbs={breadcrumbs} bellInPage>
            <Head title={DASHBOARD_TITLE} />
            <div className="flex w-full min-w-0 flex-1 flex-col gap-5 px-4 py-4 lg:px-6">
                {/* Kyle, 2026-12-08 (his Stitch mock-up): title and subtitle, the date on the right. */}
                <header className={cn(RISE[1], 'border-base-300 flex flex-col justify-between gap-3 border-b pb-4 sm:flex-row sm:items-center')}>
                    <div>
                        <h1 className="font-display text-2xl font-bold tracking-tight capitalize">{DASHBOARD_TITLE}</h1>
                        <p className="text-base-content/70 text-sm capitalize">{DASHBOARD_SUBTITLE}</p>
                    </div>
                    <div className="flex items-center gap-2 self-start sm:self-auto">
                        <p className="border-base-300 bg-base-100 rounded-field flex h-8 items-center gap-2 border px-3 text-xs font-semibold tabular-nums">
                            <CalendarDays className="text-base-content/70 size-4" aria-hidden="true" />
                            {today()}
                        </p>
                        {/* Kyle, 2026-12-08: no top bar from lg, so the bell sits here (phones keep it in their bar). */}
                        {desktop && <NotificationBell boxed />}
                    </div>
                </header>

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
