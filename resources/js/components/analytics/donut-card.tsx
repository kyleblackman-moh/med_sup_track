import { prefersReducedMotion, useMounted } from '@/components/dashboard/motion';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import type { ApexOptions } from 'apexcharts';
import { lazy, Suspense, useMemo, type ReactNode } from 'react';

/** ApexCharts touches `window` on import: load it on the client only, after mount. */
const ApexChart = lazy(() => import('react-apexcharts'));

export interface DonutSlice {
    key: string;
    label: string;
    count: number;
    /** A slice that opens a page (Analytics); without it the slice filters (onSelect). */
    href?: string;
    /** On the viewer's own desk: bold in the key. */
    mine?: boolean;
}

/**
 * The slice colours, in order: theme tokens (the status palette), each with
 * its static fill class for the key. A slice is always named in the key too,
 * never colour alone.
 */
const PALETTE: { token: string; fill: string }[] = [
    { token: 'primary', fill: 'bg-primary' },
    { token: 'secondary', fill: 'bg-secondary' }, // Kyle, 2026-12-08: navy then teal (his spec)
    { token: 'status-fuchsia', fill: 'bg-status-fuchsia' },
    { token: 'status-cyan', fill: 'bg-status-cyan' },
    { token: 'status-violet', fill: 'bg-status-violet' },
    { token: 'status-lime', fill: 'bg-status-lime' },
    { token: 'warning', fill: 'bg-warning' },
    { token: 'status-indigo', fill: 'bg-status-indigo' },
    { token: 'status-purple', fill: 'bg-status-purple' },
    { token: 'status-slate', fill: 'bg-status-slate' },
];

/** A daisyUI theme colour as the browser resolved it (SVG attributes cannot take var()). */
function token(name: string): string {
    try {
        return getComputedStyle(document.documentElement).getPropertyValue(`--color-${name}`).trim() || `var(--color-${name})`;
    } catch {
        return `var(--color-${name})`;
    }
}

interface Props {
    id: string;
    title: string;
    icon: ReactNode;
    /** One line under the title. */
    hint: string;
    slices: DonutSlice[];
    /** The word under the total in the middle ("open", "files"). */
    totalLabel: string;
    /** The chosen slice (filtering use); null shows every slice at full colour. */
    selected?: string | null;
    /** Choosing a slice or its key line; choosing the chosen one again clears it. */
    onSelect?: (key: string | null) => void;
    /** Shown instead of the chart when every count is 0. */
    emptyMessage: string;
}

/**
 * Kyle, 2026-11-29: an interactive donut with its key beside it. Each slice
 * and its key line either filters (onSelect: the chosen slice stays in full
 * colour, the rest fade) or opens a page (href). Hover shows the count.
 * Kept small on purpose: a title, one hint, the donut and the key.
 */
export function DonutCard({ id, title, icon, hint, slices, totalLabel, selected = null, onSelect, emptyMessage }: Props) {
    const mounted = useMounted();
    const shown = slices.filter((s) => s.count > 0);
    const total = shown.reduce((sum, s) => sum + s.count, 0);
    const colourOf = (i: number) => PALETTE[i % PALETTE.length];

    const choose = (slice: DonutSlice) => {
        if (slice.href) {
            return;
        }
        onSelect?.(selected === slice.key ? null : slice.key);
    };

    const options = useMemo<ApexOptions>(() => {
        if (!mounted || total === 0) return {};
        return {
            chart: {
                fontFamily: 'inherit',
                foreColor: token('base-content'),
                parentHeightOffset: 0,
                animations: { enabled: !prefersReducedMotion(), speed: 400 },
                events: {
                    dataPointSelection: (_e, _ctx, config) => {
                        const slice = shown[config?.dataPointIndex ?? -1];
                        if (!slice) return;
                        if (slice.href) {
                            router.visit(slice.href);
                        } else {
                            choose(slice);
                        }
                    },
                },
            },
            labels: shown.map((s) => s.label),
            colors: shown.map((_, i) => token(colourOf(i).token)),
            // The chosen slice stays solid; the others fade (the key says which is chosen too).
            fill: { opacity: shown.map((s) => (selected === null || selected === s.key ? 1 : 0.25)) },
            stroke: { width: 2, colors: [token('base-100')] },
            legend: { show: false },
            dataLabels: { enabled: false },
            states: { active: { filter: { type: 'none' } }, hover: { filter: { type: 'darken' } } },
            tooltip: { y: { formatter: (v: number) => `${v} ${v === 1 ? 'case' : 'cases'}` } },
            plotOptions: {
                pie: {
                    expandOnClick: false,
                    donut: {
                        size: '68%',
                        labels: {
                            show: true,
                            name: { show: true, fontSize: '12px', offsetY: 18 },
                            value: { show: true, fontSize: '24px', fontWeight: 700, offsetY: -12 },
                            total: { show: true, showAlways: true, label: totalLabel, fontSize: '12px', formatter: () => String(total) },
                        },
                    },
                },
            },
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [mounted, total, selected, totalLabel, JSON.stringify(shown)]);

    const skeleton = <div className="skeleton mx-auto size-52 rounded-full" />;

    return (
        <section aria-labelledby={`${id}-heading`} className="card bg-base-100 border-base-300 min-w-0 border shadow-xs">
            <div className="card-body gap-3 p-4 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 id={`${id}-heading`} className="flex items-center gap-2 text-lg font-semibold capitalize">
                            {icon}
                            {title}
                        </h2>
                        <p className="text-base-content/60 text-sm">{hint}</p>
                    </div>
                    {onSelect && selected !== null && (
                        <button type="button" className="btn btn-ghost btn-sm capitalize" onClick={() => onSelect(null)}>
                            Show All
                        </button>
                    )}
                </div>

                {total === 0 ? (
                    <p className="text-base-content/60 py-6 text-center text-sm">{emptyMessage}</p>
                ) : (
                    <div className="grid items-center gap-4 sm:grid-cols-[14rem_minmax(0,1fr)]">
                        <div
                            role="img"
                            aria-label={`Donut chart: ${shown.map((s) => `${s.label} ${s.count}`).join(', ')}.`}
                            className="min-h-56 min-w-0"
                        >
                            {mounted ? (
                                <Suspense fallback={skeleton}>
                                    <ApexChart type="donut" height={224} options={options} series={shown.map((s) => s.count)} />
                                </Suspense>
                            ) : (
                                skeleton
                            )}
                        </div>
                        <ul className="flex min-w-0 flex-col gap-0.5" aria-label={`${title} key`}>
                            {shown.map((slice, i) => {
                                const pressed = selected === slice.key;
                                const faded = selected !== null && !pressed;
                                const line = (
                                    <>
                                        <span
                                            className={cn('rounded-field size-3 shrink-0', colourOf(i).fill, faded && 'opacity-30')}
                                            aria-hidden="true"
                                        />
                                        <span className={cn('min-w-0 flex-1 truncate text-left', slice.mine && 'font-semibold')}>{slice.label}</span>
                                        <span className="font-medium tabular-nums">{slice.count}</span>
                                        <span className="text-base-content/60 w-10 text-right text-xs tabular-nums">
                                            {Math.round((slice.count / total) * 100)}%
                                        </span>
                                    </>
                                );
                                const lineClass = cn(
                                    'rounded-field hover:bg-base-200 flex w-full cursor-pointer items-center gap-2 px-2 py-1.5 text-sm outline-none focus-visible:outline-2 motion-safe:transition-colors',
                                    pressed && 'bg-base-200',
                                    faded && 'text-base-content/60',
                                );

                                return (
                                    <li key={slice.key}>
                                        {slice.href ? (
                                            <Link href={slice.href} className={lineClass}>
                                                {line}
                                            </Link>
                                        ) : (
                                            <button type="button" className={lineClass} aria-pressed={pressed} onClick={() => choose(slice)}>
                                                {line}
                                            </button>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                )}
            </div>
        </section>
    );
}
