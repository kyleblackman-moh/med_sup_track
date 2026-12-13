import {
    axes,
    baseOptions,
    ChartCanvas,
    DataTableSummary,
    SeriesKey,
    useHiddenSeries,
    type Ink,
    type Series,
} from '@/components/analytics/chart-canvas';
import { EmptyState } from '@/components/ui/empty-state';
import { Link } from '@inertiajs/react';
import { ArrowRight, ChartColumn, TrendingUp } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';

/** AnalyticsCharts::weekly: twelve week labels and a count per week. */
export interface WeeklySeries {
    labels: string[];
    received: number[];
    granted: number[];
}

/** AnalyticsCharts::outcomes: month labels and the closing outcomes per month. */
export interface OutcomeSeries {
    labels: string[];
    granted: number[];
    rejected: number[];
    withdrawn: number[];
}

const sum = (values: number[]) => values.reduce((total, v) => total + v, 0);

/**
 * "Cases Received And Granted": two lines over the chosen weeks,
 * received in navy and granted in teal (Kyle, 2026-12-08). Empty weeks show an
 * empty state, never a flat chart.
 */
/** Kyle, 2026-11-29: how many of the last weeks the chart shows (the viewer chooses). */
const RANGES = [4, 8, 12] as const;

const WEEKLY: Series[] = [
    { key: 'received', label: 'Received', swatch: 'bg-primary', ink: 'primary' },
    { key: 'granted', label: 'Granted', swatch: 'bg-secondary', ink: 'secondary' },
];

export function WeeklyTrendCard({ weekly: all, casesHref }: { weekly: WeeklySeries; casesHref: string | null }) {
    const [range, setRange] = useState<number>(12);
    const weekly = useMemo<WeeklySeries>(
        () => ({ labels: all.labels.slice(-range), received: all.received.slice(-range), granted: all.granted.slice(-range) }),
        [all, range],
    );
    const received = sum(weekly.received);
    const granted = sum(weekly.granted);
    const empty = weekly.labels.length === 0 || received + granted === 0;
    const weeks = weekly.labels.length;

    const [hidden, toggle] = useHiddenSeries();
    const build = useCallback(
        (ink: Ink) => ({
            type: 'line' as const,
            data: {
                labels: weekly.labels,
                datasets: WEEKLY.map((s) => ({
                    label: s.label,
                    data: weekly[s.key as 'received' | 'granted'],
                    hidden: hidden.includes(s.key),
                    borderColor: ink(s.ink),
                    backgroundColor: ink(s.ink, 0.1),
                    pointBackgroundColor: ink(s.ink),
                    pointBorderColor: ink('base-100'),
                    pointBorderWidth: 2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    borderWidth: 2,
                    fill: true,
                })),
            },
            options: {
                ...baseOptions(ink),
                scales: axes(ink),
            },
        }),
        [weekly, hidden],
    );

    return (
        <section
            aria-labelledby="weekly-trend-heading"
            className="card bg-base-100 border-base-300 min-w-0 border shadow-xs transition-shadow duration-200 hover:shadow-md xl:col-span-2"
        >
            <div className="card-body gap-2 p-4 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 id="weekly-trend-heading" className="flex items-center gap-2 text-lg font-semibold capitalize">
                            <TrendingUp className="text-base-content/50 size-5" aria-hidden="true" />
                            Cases Received And Granted
                        </h2>
                        <p className="text-base-content/70 text-sm">Cases submitted and non-objections granted each week</p>
                    </div>
                    <dl className="flex gap-6 text-right">
                        <div>
                            <dt className="text-base-content/70 text-xs capitalize">Received</dt>
                            <dd className="text-2xl leading-tight font-bold tabular-nums">{received}</dd>
                        </div>
                        <div>
                            <dt className="text-base-content/70 text-xs capitalize">Granted</dt>
                            <dd className="text-2xl leading-tight font-bold tabular-nums">{granted}</dd>
                        </div>
                    </dl>
                </div>

                {empty ? (
                    <EmptyState message={`No cases were received or granted in the last ${weeks || 12} weeks.`} />
                ) : (
                    <>
                        <SeriesKey series={WEEKLY} hidden={hidden} onToggle={toggle} />
                        <ChartCanvas
                            label={`Line chart: ${received} cases received and ${granted} granted over the last ${weeks} weeks, ${weekly.labels[0]} to ${weekly.labels[weeks - 1]}.`}
                            build={build}
                        />
                        <DataTableSummary
                            caption="Cases received and granted per week"
                            headers={['Week of', 'Received', 'Granted']}
                            rows={weekly.labels.map((label, i) => [label, weekly.received[i] ?? 0, weekly.granted[i] ?? 0])}
                        />
                    </>
                )}

                <div className="border-base-300 mt-2 flex flex-wrap items-center justify-between gap-2 border-t pt-3">
                    <div className="join" role="group" aria-label="Weeks shown">
                        {RANGES.map((n) => (
                            <button
                                key={n}
                                type="button"
                                className={n === range ? 'join-item btn btn-sm btn-primary' : 'join-item btn btn-sm'}
                                aria-pressed={n === range}
                                onClick={() => setRange(n)}
                            >
                                {n} Weeks
                            </button>
                        ))}
                    </div>
                    {casesHref && (
                        <Link href={casesHref} className="btn btn-ghost btn-sm capitalize transition-transform active:scale-[0.97]">
                            Application Requests
                            <ArrowRight className="size-4" aria-hidden="true" />
                        </Link>
                    )}
                </div>
            </div>
        </section>
    );
}

/** Granted keeps the teal of the weekly chart; the three stay apart for colour-blind readers. */
const OUTCOMES: Series[] = [
    { key: 'granted', label: 'Granted', swatch: 'bg-secondary', ink: 'secondary' },
    { key: 'rejected', label: 'Rejected', swatch: 'bg-error', ink: 'error' },
    { key: 'withdrawn', label: 'Withdrawn', swatch: 'bg-neutral', ink: 'neutral' },
];

/** "Outcomes By Month": grouped bars per month; the key names each colour and hides or shows it. */
export function OutcomesCard({ outcomes }: { outcomes: OutcomeSeries }) {
    const totals = { granted: sum(outcomes.granted), rejected: sum(outcomes.rejected), withdrawn: sum(outcomes.withdrawn) };
    const months = outcomes.labels.length;
    const empty = months === 0 || totals.granted + totals.rejected + totals.withdrawn === 0;

    const [hidden, toggle] = useHiddenSeries();
    const build = useCallback(
        (ink: Ink) => ({
            type: 'bar' as const,
            data: {
                labels: outcomes.labels,
                datasets: OUTCOMES.map((s) => ({
                    label: s.label,
                    data: outcomes[s.key as 'granted' | 'rejected' | 'withdrawn'],
                    hidden: hidden.includes(s.key),
                    backgroundColor: ink(s.ink),
                    borderColor: ink('base-100'),
                    borderWidth: { left: 1, right: 1 },
                    borderRadius: { topLeft: 4, topRight: 4 },
                    maxBarThickness: 24,
                })),
            },
            options: { ...baseOptions(ink), scales: axes(ink) },
        }),
        [outcomes, hidden],
    );

    return (
        <section
            aria-labelledby="outcomes-heading"
            className="card bg-base-100 border-base-300 min-w-0 border shadow-xs transition-shadow duration-200 hover:shadow-md"
        >
            <div className="card-body gap-2 p-4 sm:p-6">
                <h2 id="outcomes-heading" className="flex items-center gap-2 text-lg font-semibold capitalize">
                    <ChartColumn className="text-base-content/50 size-5" aria-hidden="true" />
                    Outcomes By Month
                </h2>
                <p className="text-base-content/70 text-sm">
                    {empty
                        ? 'Granted, rejected and withdrawn cases each month'
                        : `${totals.granted} granted, ${totals.rejected} rejected and ${totals.withdrawn} withdrawn in ${months} months`}
                </p>

                {empty ? (
                    <EmptyState message={`No cases were closed in the last ${months || 6} months.`} />
                ) : (
                    <>
                        <SeriesKey series={OUTCOMES} hidden={hidden} onToggle={toggle} />
                        <ChartCanvas
                            label={`Bar chart: ${totals.granted} granted, ${totals.rejected} rejected and ${totals.withdrawn} withdrawn, ${outcomes.labels[0]} to ${outcomes.labels[months - 1]}.`}
                            build={build}
                        />
                        <DataTableSummary
                            caption="Case outcomes per month"
                            headers={['Month', 'Granted', 'Rejected', 'Withdrawn']}
                            rows={outcomes.labels.map((label, i) => [
                                label,
                                outcomes.granted[i] ?? 0,
                                outcomes.rejected[i] ?? 0,
                                outcomes.withdrawn[i] ?? 0,
                            ])}
                        />
                    </>
                )}
            </div>
        </section>
    );
}
