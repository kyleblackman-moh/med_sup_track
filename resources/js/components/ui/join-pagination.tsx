import { cn } from '@/lib/utils';
import { Link, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';

interface JoinPaginationProps {
    /** Names the navigation ("Case list pages"). */
    label: string;
    from: number | null;
    to: number | null;
    total: number;
    prevUrl: string | null;
    nextUrl: string | null;
    className?: string;
}

/**
 * Blueprint pagination (daisyUI join): Previous, "Showing x–y of n", Next.
 * Real links; a missing page is a disabled button. Shared by the case list and
 * the notifications page.
 */
export function JoinPagination({ label, from, to, total, prevUrl, nextUrl, className }: JoinPaginationProps) {
    return (
        <nav aria-label={label} className={className ?? 'border-base-300 flex justify-end border-t px-3 py-2'}>
            <div className="join">
                <PageLink href={prevUrl} label="Previous" icon="prev" />
                <span className="join-item border-base-300 bg-base-100 flex items-center border px-3 text-sm tabular-nums">
                    Showing {from ?? 0}–{to ?? 0} of {total}
                </span>
                <PageLink href={nextUrl} label="Next" icon="next" />
            </div>
        </nav>
    );
}

function PageLink({ href, label, icon }: { href: string | null; label: string; icon: 'prev' | 'next' }) {
    const content = (
        <>
            {icon === 'prev' && <ChevronLeft className="size-4" aria-hidden="true" />}
            {label}
            {icon === 'next' && <ChevronRight className="size-4" aria-hidden="true" />}
        </>
    );

    return href ? (
        <Link href={href} preserveScroll preserveState className="btn btn-sm join-item capitalize">
            {content}
        </Link>
    ) : (
        <button type="button" className="btn btn-sm join-item capitalize" disabled>
            {content}
        </button>
    );
}

interface PageNumbersProps {
    label: string;
    from: number | null;
    to: number | null;
    total: number;
    current: number;
    last: number;
    prevUrl: string | null;
    nextUrl: string | null;
}

/** Previous or Next beside the page numbers: a link, or a disabled button on the first or last page. */
function StepLink({ href, label }: { href: string | null; label: string }) {
    const classes = 'btn btn-xs bg-base-100 border-base-300 capitalize';

    return href ? (
        <Link href={href} preserveScroll preserveState className={classes}>
            {label}
        </Link>
    ) : (
        <button type="button" className={classes} disabled>
            {label}
        </button>
    );
}

/** Up to five page numbers around the current one. */
function pageWindow(current: number, last: number): number[] {
    const start = Math.max(1, Math.min(current - 2, last - 4));
    const end = Math.min(last, start + 4);

    return Array.from({ length: end - start + 1 }, (_, i) => start + i);
}

/**
 * Kyle, 2026-12-08 (his spec, "Table" footer): "Showing x–y of n" on the left;
 * Previous, the page numbers (the current one navy, aria-current) and Next on
 * the right. Real links that keep the list's filters; a missing page is a
 * disabled button.
 */
export function PageNumbers({ label, from, to, total, current, last, prevUrl, nextUrl }: PageNumbersProps) {
    const url = usePage().url;
    const hrefFor = (page: number) => {
        const [path, query = ''] = url.split('?');
        const params = new URLSearchParams(query);
        params.set('page', String(page));

        return `${path}?${params.toString()}`;
    };

    return (
        <nav aria-label={label} className="border-base-300 flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3">
            <span className="text-xs font-semibold tabular-nums">
                Showing {from ?? 0}–{to ?? 0} of {total}
            </span>
            <span className="flex items-center gap-1">
                <StepLink href={prevUrl} label="Previous" />
                {pageWindow(current, last).map((page) => (
                    <Link
                        key={page}
                        href={hrefFor(page)}
                        preserveScroll
                        preserveState
                        aria-current={page === current ? 'page' : undefined}
                        aria-label={`Page ${page}`}
                        className={cn('btn btn-xs btn-square tabular-nums', page === current ? 'btn-primary' : 'bg-base-100 border-base-300')}
                    >
                        {page}
                    </Link>
                ))}
                <StepLink href={nextUrl} label="Next" />
            </span>
        </nav>
    );
}
