import { type LucideIcon } from 'lucide-react';
import { type ReactNode } from 'react';

interface PageBandProps {
    icon: LucideIcon;
    /** The page's one h1. */
    title: string;
    /** One short line under the title (capitalised: a short line, never a sentence). */
    subtitle?: ReactNode;
    /** On the right: chips, a large count, the page's primary action (use `pageBandButton`). */
    aside?: ReactNode;
}

/** A button or link that sits on the band: white with primary text. */
export const pageBandButton = 'btn btn-sm bg-base-100 text-primary hover:bg-base-200 border-0 capitalize shadow-sm';

/** A secondary button on the band (Retract): translucent white, outlined. */
export const pageBandSecondaryButton =
    'btn btn-sm bg-primary-content/15 text-primary-content border-primary-content/40 hover:bg-primary-content/25 capitalize';

/** A chip that sits on the band (desk jump links). */
export const pageBandChip =
    'badge bg-primary-content/15 text-primary-content border-primary-content/25 hover:bg-primary-content/25 gap-1.5 font-medium capitalize transition-colors focus-visible:outline-2 focus-visible:outline-offset-2';

/** A large count on the band; `label` is "task", "requests", … Decorative: the subtitle says the same in words. */
export function PageBandCount({ value, label }: { value: number; label: string }) {
    return (
        <div className="flex items-baseline gap-1.5" aria-hidden="true">
            <span className="text-3xl leading-none font-extrabold tabular-nums">{value.toLocaleString('en-US')}</span>
            <span className="text-primary-content/85 text-sm font-medium capitalize">{label}</span>
        </div>
    );
}

/**
 * Kyle, 2026-12-07: the bold page header, first on To Do ("too bland … the
 * colours, text don't pop", then "make it smaller") and then on Application
 * Requests. A primary-to-navy band, one slim row on wide screens: an icon
 * tile, the h1 and a short line, and on the right whatever the page puts there.
 * Theme tokens only; every value shown comes from the page's props.
 */
export function PageBand({ icon: Icon, title, subtitle, aside }: PageBandProps) {
    return (
        <header className="card from-primary to-accent-content text-primary-content overflow-hidden bg-linear-to-br shadow-md">
            <div className="card-body flex-row flex-wrap items-center justify-between gap-x-6 gap-y-3 px-4 py-3 sm:px-5">
                <div className="flex min-w-0 items-center gap-3">
                    <div className="avatar avatar-placeholder shrink-0">
                        <div className="bg-primary-content/15 text-primary-content ring-primary-content/25 w-9 rounded-lg ring-1">
                            <Icon className="size-5" aria-hidden="true" />
                        </div>
                    </div>
                    <div className="min-w-0">
                        <h1 className="font-display text-xl leading-tight font-bold tracking-tight capitalize sm:text-2xl">{title}</h1>
                        {subtitle && <div className="text-primary-content/85 text-sm capitalize">{subtitle}</div>}
                    </div>
                </div>
                {aside && <div className="flex flex-wrap items-center gap-x-4 gap-y-2">{aside}</div>}
            </div>
        </header>
    );
}
