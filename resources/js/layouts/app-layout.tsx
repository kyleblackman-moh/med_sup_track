import { Breadcrumbs } from '@/components/breadcrumbs';
import { NotificationBell } from '@/components/notification-bell';
import { useIsDesktop } from '@/hooks/use-is-desktop';
import { PageBellContext } from '@/hooks/use-page-bell';
import AppSidebarLayout from '@/layouts/app/app-sidebar-layout';
import { type BreadcrumbItem } from '@/types';
import { type ReactNode, useMemo, useState } from 'react';

/**
 * Kyle, 2026-12-16 (speed stage 4): the menu, header and banner around a page. Every page that uses
 * AppLayout also sets `Page.layout = withAppShell`, so Inertia keeps them in place while the page changes.
 */
export const withAppShell = (page: ReactNode) => <AppSidebarLayout>{page}</AppSidebarLayout>;

/**
 * The page's own part of the shell: its first row (breadcrumbs on detail and form pages, two crumbs
 * or more, and the bell unless a PageHeader shows it), then the page.
 */
export default function AppLayout({ children, breadcrumbs = [] }: { children: ReactNode; breadcrumbs?: BreadcrumbItem[] }) {
    const desktop = useIsDesktop();
    // Kyle, 2026-12-08: a PageHeader claims the bell for its right side; otherwise it sits in the first row.
    const [claimed, setClaimed] = useState(false);
    const bellSlot = useMemo(() => ({ claimed, setClaimed }), [claimed]);
    const crumbs = breadcrumbs.length > 1;
    const bell = desktop && !claimed;

    return (
        <PageBellContext.Provider value={bellSlot}>
            {/* Kyle, 2026-12-08: no top bar from lg; the breadcrumbs and the bell share the page's first row. */}
            {(crumbs || bell) && (
                <div className="flex items-center justify-between gap-3 px-4 pt-4 text-xs capitalize lg:px-6 print:hidden">
                    <div className="min-w-0">{crumbs && <Breadcrumbs breadcrumbs={breadcrumbs} />}</div>
                    {bell && <NotificationBell />}
                </div>
            )}
            {children}
        </PageBellContext.Provider>
    );
}
