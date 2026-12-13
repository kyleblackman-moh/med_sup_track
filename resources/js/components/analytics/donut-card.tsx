import { baseOptions, ChartCanvas, type Ink } from '@/components/analytics/chart-canvas';
import { EmptyState } from '@/components/ui/empty-state';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { useCallback, type ReactNode } from 'react';

export interface DonutSlice {
    key: string;
    label: string;
    count: number;
    /** The page a slice and its key line open. */
    href: string;
    /** On the viewer's own desk: bold in the key. */
    mine?: boolean;
}

/**
 * The slice colours: theme tokens (the status palette), each with its static
 * class for the key. A slice keeps its colour whatever the other counts are,
 * and the key always names it, never colour alone. The order keeps neighbours
 * apart for colour-blind readers too.
 */
const PALETTE: { ink: string; swatch: string }[] = [
    { ink: 'primary', swatch: 'bg-primary' },
    { ink: 'secondary', swatch: 'bg-secondary' }, // Kyle, 2026-12-08: navy then teal (his spec)
    { ink: 'status-violet', swatch: 'bg-status-violet' },
    { ink: 'status-orange', swatch: 'bg-status-orange' },
    { ink: 'status-fuchsia', swatch: 'bg-status-fuchsia' },
    { ink: 'status-lime', swatch: 'bg-status-lime' },
    { ink: 'info', swatch: 'bg-info' },
    { ink: 'status-slate', swatch: 'bg-status-slate' },
    { ink: 'status-purple', swatch: 'bg-status-purple' },
    { ink: 'warning', swatch: 'bg-warning' },
];

interface Props {
    id: string;
    title: string;
    icon: ReactNode;
    /** One line under the title. */
    hint: string;
    slices: DonutSlice[];
    /** The word under the total in the middle ("open"). */
    totalLabel: string;
    /** Shown instead of the chart when every count is 0. */
    emptyMessage: string;
}

/**
 * Kyle, 2026-11-29: an interactive donut with its key beside it (Chart.js,
 * 2026-12-11). Hover shows the count; a slice and its key line open the cases
 * at that stage.
 */
export function DonutCard({ id, title, icon, hint, slices, totalLabel, emptyMessage }: Props) {
    const shown = slices.map((slice, i) => ({ ...slice, ...PALETTE[i % PALETTE.length] })).filter((slice) => slice.count > 0);
    const total = shown.reduce((sum, slice) => sum + slice.count, 0);
    const data = JSON.stringify(shown);

    const build = useCallback(
        (ink: Ink) => {
            const parts = JSON.parse(data) as typeof shown;
            const base = baseOptions(ink);
            return {
                type: 'doughnut' as const,
                data: {
                    labels: parts.map((p) => p.label),
                    datasets: [
                        {
                            data: parts.map((p) => p.count),
                            backgroundColor: parts.map((p) => ink(p.ink)),
                            borderColor: ink('base-100'),
                            borderWidth: 2,
                            hoverOffset: 6,
                        },
                    ],
                },
                options: {
                    ...base,
                    cutout: '68%',
                    layout: { padding: 6 },
                    interaction: { mode: 'nearest' as const, intersect: true },
                    onClick: (_event: unknown, hit: { index: number }[]) => {
                        const part = parts[hit[0]?.index ?? -1];
                        if (part) router.visit(part.href);
                    },
                    onHover: (event: { native: Event | null }, hit: unknown[]) => {
                        const canvas = event.native?.target;
                        if (canvas instanceof HTMLElement) canvas.style.cursor = hit.length > 0 ? 'pointer' : 'default';
                    },
                    plugins: {
                        ...base.plugins,
                        tooltip: {
                            ...base.plugins?.tooltip,
                            callbacks: { label: (item: { parsed: unknown }) => ` ${item.parsed} ${item.parsed === 1 ? 'case' : 'cases'}` },
                        },
                    },
                },
            };
        },
        [data],
    );

    return (
        <section aria-labelledby={`${id}-heading`} className="card bg-base-100 border-base-300 min-w-0 border shadow-xs">
            <div className="card-body gap-3 p-4 sm:p-6">
                <div className="min-w-0">
                    <h2 id={`${id}-heading`} className="flex items-center gap-2 text-lg font-semibold capitalize">
                        {icon}
                        {title}
                    </h2>
                    <p className="text-base-content/70 text-sm">{hint}</p>
                </div>

                {total === 0 ? (
                    <EmptyState message={emptyMessage} />
                ) : (
                    <div className="grid items-center gap-6 md:grid-cols-[15rem_minmax(0,1fr)]">
                        <div className="relative">
                            <div className="pointer-events-none absolute inset-0 grid place-content-center text-center" aria-hidden="true">
                                <span className="text-3xl font-bold">{total}</span>
                                <span className="text-base-content/70 text-sm capitalize">{totalLabel}</span>
                            </div>
                            <ChartCanvas
                                className="h-60"
                                label={`Donut chart: ${shown.map((slice) => `${slice.label} ${slice.count}`).join(', ')}.`}
                                build={build}
                            />
                        </div>
                        <ul className="grid min-w-0 gap-x-6 gap-y-0.5 xl:grid-cols-2" aria-label={`${title} key`}>
                            {shown.map((slice) => (
                                <li key={slice.key} className="min-w-0">
                                    <Link
                                        href={slice.href}
                                        className="rounded-field hover:bg-base-200 flex w-full items-center gap-2 px-2 py-2 text-sm focus-visible:outline-2 motion-safe:transition-colors"
                                    >
                                        <span className={cn('size-3 shrink-0 rounded-xs', slice.swatch)} aria-hidden="true" />
                                        <span className={cn('min-w-0 flex-1 truncate', slice.mine && 'font-semibold')}>{slice.label}</span>
                                        <span className="font-medium tabular-nums">{slice.count}</span>
                                        <span className="text-base-content/70 w-10 text-right text-xs tabular-nums">
                                            {Math.round((slice.count / total) * 100)}%
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
        </section>
    );
}
