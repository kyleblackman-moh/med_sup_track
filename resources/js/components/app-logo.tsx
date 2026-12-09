import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { Pill } from 'lucide-react';

/** The system name and descriptor shown next to the logo. Change them here only. */
export const APP_BRAND = {
    name: 'Medication Procurement',
    descriptor: 'Ministry of Health',
    /** V2-4: the second line of the sidebar header block. */
    country: 'Trinidad & Tobago',
} as const;

/**
 * The logo mark, used by the top bar, the phone drawer header and the sign-in
 * pages. Kyle, 2026-12-07: the Ministry's coat of arms when the server has it
 * (brand.logo: public/brand/coat-of-arms.png), else a 32px primary tile with
 * field corners holding a drug pill. Decorative: the system name beside it is
 * the text.
 */
export function AppLogoMark({ className }: { className?: string }) {
    const logo = usePage<SharedData>().props.brand?.logo;

    if (logo) {
        return <img src={logo} alt="" width={32} height={32} className={cn('size-8 shrink-0 object-contain', className)} />;
    }

    return (
        <span
            aria-hidden="true"
            className={cn('bg-primary text-primary-content rounded-field grid aspect-square size-8 shrink-0 place-items-center', className)}
        >
            <Pill className="size-5" />
        </span>
    );
}

export default function AppLogo() {
    return (
        <>
            <AppLogoMark className="bg-sidebar-primary text-sidebar-primary-foreground" />
            {/* V2-2c: the system name may wrap to two lines rather than being cut off. */}
            <div className="ml-1 grid flex-1 gap-0.5 text-left text-sm">
                <span className="leading-tight font-semibold">{APP_BRAND.name}</span>
                <span className="text-muted-foreground text-xs leading-tight">{APP_BRAND.descriptor}</span>
            </div>
        </>
    );
}

/**
 * The drawer's header block: the Ministry crest when the server supplies its
 * URL (brand.logo), else the pill tile; then "Ministry of Health" and
 * "Trinidad & Tobago". In the icon rail only the mark shows. The crest is
 * decorative here: the text beside it names the Ministry.
 */
export function SidebarBrand({ logo }: { logo?: string | null }) {
    return (
        <span className="flex items-center gap-3">
            {logo ? (
                <img src={logo} alt="" width={32} height={32} className="is-drawer-close:size-8 h-10 w-auto object-contain" />
            ) : (
                <AppLogoMark className="is-drawer-close:size-8" />
            )}
            <span className="is-drawer-close:hidden grid gap-0.5">
                <span className="font-display text-sidebar-foreground text-sm leading-tight font-semibold">{APP_BRAND.descriptor}</span>
                <span className="text-sidebar-foreground/70 text-xs leading-tight">{APP_BRAND.country}</span>
            </span>
        </span>
    );
}
