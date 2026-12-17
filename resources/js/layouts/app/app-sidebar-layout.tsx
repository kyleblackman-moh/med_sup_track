import { AppShell, useAppDrawer } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { SwitchBanner } from '@/components/switch-banner';

/**
 * The Flowbite-style shell on the daisyUI drawer (Blueprint: drawer + menu +
 * navbar) in one place: a skip link, the top bar (phones only, Kyle
 * 2026-12-08), then the drawer with the page full width on the white
 * (base-100) canvas. From lg the side panel runs the full height (no top bar); on phones
 * it opens above the top bar with its own header row.
 *
 * Kyle, 2026-12-16 (speed stage 4): it stays in place from page to page (withAppShell);
 * only what is inside <main> changes. Each page's own first row is AppLayout's.
 */
function Drawer({ children }: { children: React.ReactNode }) {
    const { open, setOpen, id } = useAppDrawer();

    return (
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
                        {children}
                    </main>
                </div>
                <div className="drawer-side is-drawer-close:overflow-visible z-40 lg:z-20 print:hidden">
                    <label htmlFor={id} aria-label="Close navigation" className="drawer-overlay" />
                    <AppSidebar />
                </div>
            </div>
        </div>
    );
}

export default function AppSidebarLayout({ children }: { children: React.ReactNode }) {
    return (
        <AppShell>
            <Drawer>{children}</Drawer>
        </AppShell>
    );
}
