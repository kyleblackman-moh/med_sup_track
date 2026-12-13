import { AppShell, useAppDrawer } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { NotificationBell } from '@/components/notification-bell';
import { SwitchBanner } from '@/components/switch-banner';
import { useIsDesktop } from '@/hooks/use-is-desktop';
import { PageBellContext } from '@/hooks/use-page-bell';
import { type BreadcrumbItem } from '@/types';
import { useMemo, useState } from 'react';

interface LayoutProps {
    children: React.ReactNode;
    breadcrumbs?: BreadcrumbItem[];
}

/**
 * The Flowbite-style shell on the daisyUI drawer (Blueprint: drawer + menu +
 * navbar) in one place: a skip link, the top bar (phones only, Kyle
 * 2026-12-08), then the drawer with the page full width on the white
 * (base-100) canvas. From lg the side panel runs the full height (no top bar); on phones
 * it opens above the top bar with its own header row. Detail and form pages (two crumbs or more) get the
 * breadcrumb row.
 */
function Drawer({ children, breadcrumbs = [] }: LayoutProps) {
    const { open, setOpen, id } = useAppDrawer();
    const desktop = useIsDesktop();
    // Kyle, 2026-12-08: a PageHeader claims the bell for its right side; otherwise it sits in the first row.
    const [claimed, setClaimed] = useState(false);
    const bellSlot = useMemo(() => ({ claimed, setClaimed }), [claimed]);
    const crumbs = breadcrumbs.length > 1;
    const bell = desktop && !claimed;

    return (
        <PageBellContext.Provider value={bellSlot}>
            <div className="bg-base-100 min-h-svh">
                <a href="#main-content" className="btn btn-primary btn-sm sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50">
                    Skip to Content
                </a>
                <AppSidebarHeader />
                <div className="drawer lg:drawer-open">
                    <input
                        id={id}
                        type="checkbox"
                        className="drawer-toggle"
                        aria-label="Show navigation"
                        checked={open}
                        onChange={(e) => setOpen(e.target.checked)}
                    />
                    <div className="drawer-content flex min-w-0 flex-col">
                        <main id="main-content" tabIndex={-1} className="flex min-w-0 flex-1 flex-col outline-none">
                            <SwitchBanner />
                            {/* Kyle, 2026-12-08: no top bar from lg; the breadcrumbs and the bell share the page's first row. */}
                            {(crumbs || bell) && (
                                <div className="flex items-center justify-between gap-3 px-4 pt-4 text-xs capitalize lg:px-6 print:hidden">
                                    <div className="min-w-0">{crumbs && <Breadcrumbs breadcrumbs={breadcrumbs} />}</div>
                                    {bell && <NotificationBell />}
                                </div>
                            )}
                            {children}
                        </main>
                    </div>
                    <div className="drawer-side is-drawer-close:overflow-visible z-40 lg:z-20 print:hidden">
                        <label htmlFor={id} aria-label="Close navigation" className="drawer-overlay" />
                        <AppSidebar />
                    </div>
                </div>
            </div>
        </PageBellContext.Provider>
    );
}

export default function AppSidebarLayout({ children, breadcrumbs = [] }: LayoutProps) {
    return (
        <AppShell>
            <Drawer breadcrumbs={breadcrumbs}>{children}</Drawer>
        </AppShell>
    );
}
