import { APP_BRAND, AppLogoMark } from '@/components/app-logo';
import { useAppDrawer } from '@/components/app-shell';
import { NotificationBell } from '@/components/notification-bell';
import { useIsDesktop } from '@/hooks/use-is-desktop';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { Menu } from 'lucide-react';

/**
 * Kyle, 2026-12-08: phones only. From lg there is no top bar (his mock-up):
 * the side panel runs full height and the bell sits in the page.
 *
 * The full-width top bar (Blueprint: daisyUI navbar; the Flowbite admin look):
 * white, bordered below, sticky above the drawer. It holds the menu button on
 * phones (from lg the collapse button is in the sidebar, Kyle 2026-12-07),
 * then the logo mark (the coat of arms once supplied), the system name and the application name from the app
 * config (the shared `name` prop). The user menu lives at the foot of the
 * drawer. NOTIF-3: the notification bell sits at the end on phones (staff and
 * vendors alike; every user has their own rows), after the greeting and
 * live clock until 2026-12-08). Hidden in print.
 */
export function AppSidebarHeader() {
    const { name, nav } = usePage<SharedData>().props;
    const { id, open } = useAppDrawer();
    const desktop = useIsDesktop();

    return (
        <header className="navbar bg-base-100 border-base-300 sticky top-0 z-30 min-h-16 gap-2 border-b px-3 py-0 lg:hidden print:hidden">
            {/* Kyle, 2026-12-07: from lg the collapse button lives in the sidebar; on phones the menu button stays here. */}
            <label
                htmlFor={id}
                className="btn btn-ghost btn-square btn-sm motion-safe:transition-transform motion-safe:active:scale-95"
                aria-label={open ? 'Close navigation' : 'Open navigation'}
            >
                <Menu className="size-5" aria-hidden="true" />
            </label>
            <Link
                href={nav?.home ?? '/dashboard'}
                prefetch
                className="rounded-field flex min-w-0 items-center gap-2 outline-none focus-visible:ring-2"
            >
                <AppLogoMark />
                <span className="grid min-w-0 leading-tight">
                    <span className="truncate text-lg font-semibold capitalize">{APP_BRAND.name}</span>
                    {name !== APP_BRAND.name && (
                        <span data-app-title className="text-base-content/60 truncate text-xs">
                            {name}
                        </span>
                    )}
                </span>
            </Link>
            {/* Kyle, 2026-12-08: the greeting and clock left with the top bar; the bell stays on phones. */}
            <div className="ms-auto flex items-center gap-2">{!desktop && <NotificationBell />}</div>
        </header>
    );
}
