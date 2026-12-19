import { NotificationBell } from '@/components/notification-bell';
import { useIsDesktop } from '@/hooks/use-is-desktop';
import { useClaimPageBell } from '@/hooks/use-page-bell';
import { today } from '@/lib/today';
import { cn } from '@/lib/utils';
import { CalendarDays } from 'lucide-react';
import { type ReactNode } from 'react';

interface PageHeaderProps {
    title: string;
    /** Beside the h1 (for example History's number of events). */
    badge?: ReactNode;
    /** One 13px muted line under the title (for example "Draft saved 15:08"). */
    subtitle?: ReactNode;
    /** On the right: a status pill or the page's primary list action. Never form actions. */
    actions?: ReactNode;
    /** V2-3: extra classes for the h1 (for example font-mono when the title is a reference). */
    titleClassName?: string;
    /** NEXT: "large" (vendor form and vendor Requests page): h1 22px, subtitle 14px. */
    size?: 'default' | 'large';
    /** Kyle, 2026-12-08: the date chip and the bell on the right (his spec, every page header). */
    showToday?: boolean;
    className?: string;
}

/** Kyle, 2026-12-08: the header's date chip and bell (the bell from lg; phones keep it in their bar). */
function HeaderTools() {
    const desktop = useIsDesktop();
    const owned = useClaimPageBell();

    return (
        <div className="flex items-center gap-2">
            <p className="border-base-300 bg-base-100 rounded-field flex h-8 items-center gap-2 border px-3 text-xs font-semibold tabular-nums">
                <CalendarDays className="text-base-content/70 size-4" aria-hidden="true" />
                {today()}
            </p>
            {desktop && owned && <NotificationBell boxed />}
        </div>
    );
}

/**
 * UI-4: the in-flow page header on the workspace (design.md section 6). OVERNIGHT-3 (B1):
 * the shared page header for every page that has no case hero. The breadcrumbs
 * are the shell's (AppLayout's breadcrumbs prop, the row under the header).
 * h1 20px/600, an optional subtitle, actions on the right. Not sticky. One h1
 * per page.
 */
export function PageHeader({ title, badge, subtitle, actions, titleClassName, size = 'default', showToday = true, className }: PageHeaderProps) {
    const large = size === 'large';

    return (
        // Kyle, 2026-12-08 (his spec, "Page header"): title and subtitle left, date chip and bell right, a teal rule below.
        <header className={cn('border-secondary flex flex-wrap items-start justify-between gap-3 border-b pb-6', className)}>
            <div className="min-w-0 space-y-1">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <h1
                        className={cn(
                            'font-display tracking-title font-bold capitalize',
                            large ? 'text-hero-title leading-tight' : 'text-2xl',
                            titleClassName,
                        )}
                    >
                        {title}
                    </h1>
                    {badge}
                </div>
                {subtitle && <div className="text-base-content/70 text-sm">{subtitle}</div>}
            </div>
            {(actions || showToday) && (
                <div className="flex shrink-0 flex-wrap items-center gap-2">
                    {actions}
                    {showToday && <HeaderTools />}
                </div>
            )}
        </header>
    );
}

/**
 * V2-4: the page's content area on the workspace: 24px padding (16px below md;
 * design.md section 5), fluid, and a uniform 20px between the page header and
 * the blocks after it (a progress strip, the first section). Used by the pages
 * that have a PageHeader.
 */
export function PageContent({ children, className }: { children: ReactNode; className?: string }) {
    return <div className={cn('w-full min-w-0 space-y-5 p-4 md:p-6', className)}>{children}</div>;
}
