import { useAppDrawer } from '@/components/app-shell';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    ChartColumn,
    FileBadge,
    FileText,
    FolderOpen,
    History,
    Hourglass,
    KeyRound,
    LayoutDashboard,
    MessageSquareText,
    PanelLeft,
    ScrollText,
    UserRoundCog,
    UsersRound,
    X,
} from 'lucide-react';
import { AppLogoMark, SidebarBrand } from './app-logo';

const mainNavItems: NavItem[] = [
    {
        // Kyle, 2026-11-26: the staff landing page is "To Do" (was Dashboard). Kyle, 2026-12-08: "CMO Dashboard". Kyle, 2026-12-09: "To Do" again.
        title: 'To Do',
        url: '/dashboard',
        icon: LayoutDashboard,
        section: 'dashboard',
    },
];

// Shown only when the server shares can.requests (display only; the routes authorise).
const requestsNavItem: NavItem = {
    title: 'Requests',
    url: '/requests',
    icon: FileText,
    section: 'requests',
};

// 2026-11-24: shown when the server shares nav.cases (the case register; display only).
const casesNavItem: NavItem = {
    // Kyle, 2026-11-26: "Application Requests" (was Cases).
    title: 'Application Requests',
    url: '/cases',
    icon: FolderOpen,
    section: 'cases',
};

// ADMIN-1: shown when the server shares nav.users.
const usersNavItem: NavItem = { title: 'Users', url: '/admin/users', icon: UsersRound, section: 'admin' };
// Kyle, 2026-12-03: Roles & Permissions, same access (and flag) as Users.
const rolesNavItem: NavItem = { title: 'Roles & Permissions', url: '/admin/roles', icon: KeyRound, section: 'admin' };
// Kyle, 2026-12-14: Act As, shown when the server shares nav.act_as.
const actAsNavItem: NavItem = { title: 'Act As', url: '/admin/act-as', icon: UserRoundCog, section: 'admin' };

/**
 * The admin item whose path is the longest prefix of the page's path (so /admin/users/5 is Users, /admin/jobs is Health).
 * Compared by path: Health's link is a full URL, which made it look longer than /admin/users (Kyle, 2026-12-13).
 */
function longestPrefixItem(items: NavItem[], pageUrl: string): NavItem | undefined {
    const pathOf = (url: string) => new URL(url, window.location.origin).pathname.replace(/\/+$/, '') || '/';
    const path = pathOf(pageUrl);
    return items
        .filter((item) => {
            const itemPath = pathOf(item.url);
            return path === itemPath || path.startsWith(itemPath === '/' ? '/' : `${itemPath}/`);
        })
        .sort((a, b) => pathOf(b.url).length - pathOf(a.url).length)[0];
}

/**
 * The drawer side's panel (Blueprint: drawer + menu w-full); the layout places
 * it in drawer-side. White, below the top bar from lg: full width when open,
 * an icon rail with tooltips when collapsed. On phones an overlay above the
 * top bar with its own header row (pill tile, "Menu", close). One active item for the whole
 * sidebar: the item for the server's nav.section (the longest matching path in Administration).
 */
export function AppSidebar() {
    const { can, nav, brand, openQueriesCount, queuedSendsCount } = usePage<SharedData>().props;
    const page = usePage();
    const { id, open } = useAppDrawer();
    // Shown only when the server shares nav.analytics; route() is called only then.
    const analyticsItems: NavItem[] = nav?.analytics
        ? [{ title: 'Analytics', url: route('analytics'), icon: ChartColumn, section: 'analytics' }]
        : [];
    // QUERIES-1: shown when the server shares nav.queries; the count is the server's.
    const queriesItems: NavItem[] = nav?.queries
        ? [{ title: 'Queries', url: route('queries.index'), icon: MessageSquareText, section: 'queries', count: openQueriesCount ?? 0 }]
        : [];
    // Kyle, 2026-12-11: shown when the server shares nav.queue; what the CMO chose to send and has not gone yet.
    const queueItems: NavItem[] = nav?.queue
        ? [{ title: 'Applications in Queue', url: route('queue.index'), icon: Hourglass, section: 'queue', count: queuedSendsCount ?? 0 }]
        : [];
    // Backlog, 2026-11-25: Dashboard, Cases, File Tracking, Queries, Analytics; each item only when the
    // server shares its flag (permissions, never roles). Vendors: Requests (their home), Queries and Non Objection Granted Letter.
    // Kyle, 2026-12-11: the vendor's applications that have their non-objection letter.
    const letterItems: NavItem[] = nav?.letters
        ? [{ title: 'Non Objection Granted Letter', url: route('letters.index'), icon: FileBadge, section: 'letters' }]
        : [];
    // Kyle, 2026-12-16: everything the vendor's organisation did, their notifications and completed applications.
    const historyItems: NavItem[] = nav?.history ? [{ title: 'History', url: route('history.index'), icon: History, section: 'history' }] : [];
    const navItems = [
        // Kyle, 2026-11-24: vendors' home is Requests, so the server hides this for them; Kyle, 2026-12-16: for the ICT Super Admin too.
        ...(nav?.dashboard === false ? [] : mainNavItems),
        ...(can?.requests ? [requestsNavItem] : []),
        ...(nav?.cases ? [casesNavItem] : []),
        ...queueItems,
        ...queriesItems,
        ...letterItems,
        ...historyItems,
        ...analyticsItems,
    ];
    // Administration: Audit, then Users, Roles & Permissions and Health (ICT), each shown only when the server shares its flag.
    const adminItems: NavItem[] = [
        ...(nav?.audit_url ? [{ title: 'Audit', url: nav.audit_url, icon: ScrollText }] : []),
        ...(nav?.users ? [usersNavItem, rolesNavItem] : []),
        ...(nav?.act_as ? [actAsNavItem] : []),
        ...(nav?.it_health ? [{ title: 'Health', url: route('admin.dashboard'), icon: Activity }] : []),
    ];

    const activeAdmin = nav?.section === 'admin' || nav?.section === 'audit' ? longestPrefixItem(adminItems, page.url) : undefined;
    const activeUrl = activeAdmin?.url ?? navItems.find((item) => item.section !== undefined && item.section === nav?.section)?.url ?? null;

    return (
        <aside className="bg-sidebar text-sidebar-foreground border-sidebar-border is-drawer-close:w-16 flex min-h-full w-64 flex-col border-r motion-safe:transition-[width] motion-safe:duration-200">
            <div className="border-sidebar-border flex h-16 shrink-0 items-center justify-between border-b px-4 lg:hidden">
                <span className="flex items-center gap-2 font-semibold capitalize">
                    <AppLogoMark />
                    Menu
                </span>
                <label
                    htmlFor={id}
                    aria-label="Close navigation"
                    className="btn btn-ghost btn-square btn-sm text-sidebar-foreground hover:bg-sidebar-accent"
                >
                    <X className="size-5" aria-hidden="true" />
                </label>
            </div>
            {/* Kyle, 2026-12-07: the collapse button sits in the sidebar, beside the brand; in the icon rail it is the only thing in the row. */}
            <div className="border-sidebar-border is-drawer-close:justify-center is-drawer-close:px-2 hidden shrink-0 items-center justify-between gap-2 border-b px-4 py-3 lg:flex">
                <Link
                    href={nav?.home ?? '/dashboard'}
                    prefetch
                    className="rounded-field is-drawer-close:hidden min-w-0 outline-none focus-visible:ring-2"
                >
                    <SidebarBrand logo={brand?.logo} />
                </Link>
                <label
                    htmlFor={id}
                    className="btn btn-ghost btn-square btn-sm text-sidebar-foreground hover:bg-sidebar-accent shrink-0 motion-safe:transition-transform motion-safe:active:scale-95"
                    aria-label={open ? 'Collapse navigation' : 'Expand navigation'}
                >
                    <PanelLeft className="size-5" aria-hidden="true" />
                </label>
            </div>
            <nav aria-label="Main" className="flex grow flex-col">
                <NavMain items={navItems} activeUrl={activeUrl} />
                <NavMain label="Administration" items={adminItems} activeUrl={activeUrl} />
            </nav>
            <div className="border-sidebar-border border-t p-2">
                <NavUser />
            </div>
        </aside>
    );
}
