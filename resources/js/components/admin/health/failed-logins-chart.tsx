import { type FailedLoginDay } from '@/components/admin/health/types';
import { axes, baseOptions, ChartCanvas, DataTableSummary, type Config, type Ink } from '@/components/analytics/chart-canvas';
import { EmptyState } from '@/components/ui/empty-state';
import { ChartColumn } from 'lucide-react';
import { useCallback } from 'react';

/**
 * IT-ADMIN Part 3: failed sign-ins per Port of Spain day over the last 14
 * days (the server sends every day, zero included). One series. Kyle,
 * 2026-12-13: drawn with Chart.js like the Analytics page (was ApexCharts);
 * the numbers are also in a visually hidden table.
 */
export function FailedLoginsChart({ days }: { days: FailedLoginDay[] }) {
    const total = days.reduce((sum, d) => sum + d.count, 0);
    const peak = days.reduce<FailedLoginDay | null>((top, d) => (top === null || d.count > top.count ? d : top), null);
    const first = days[0]?.label;
    const last = days[days.length - 1]?.label;

    const build = useCallback(
        (ink: Ink): Config => {
            const options = baseOptions(ink);
            return {
                type: 'bar',
                data: {
                    labels: days.map((d) => d.label),
                    datasets: [
                        {
                            label: 'Failed sign-ins',
                            data: days.map((d) => d.count),
                            backgroundColor: ink('primary'),
                            hoverBackgroundColor: ink('primary', 0.8),
                            borderRadius: 4,
                            maxBarThickness: 28,
                        },
                    ],
                },
                options: { ...options, interaction: { mode: 'index', intersect: false }, scales: axes(ink) },
            };
        },
        [days],
    );

    return (
        <section aria-labelledby="failed-logins-heading" className="card bg-base-100 border-base-300 min-w-0 border shadow-xs">
            <div className="card-body min-w-0 gap-3 p-4 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 id="failed-logins-heading" className="flex items-center gap-2 text-base font-semibold capitalize">
                            <ChartColumn className="text-base-content/50 size-4" aria-hidden="true" />
                            Failed Sign-Ins Per Day
                        </h2>
                        <p className="text-base-content/70 text-helper">
                            Last 14 days, Port of Spain time{first && last ? ` (${first} to ${last})` : ''}.
                        </p>
                    </div>
                    <dl className="flex gap-6 text-right">
                        <div>
                            <dt className="text-base-content/70 text-xs capitalize">Total</dt>
                            <dd className="text-2xl leading-tight font-bold tabular-nums">{total}</dd>
                        </div>
                        {peak && total > 0 && (
                            <div>
                                <dt className="text-base-content/70 text-xs capitalize">Busiest Day</dt>
                                <dd className="text-2xl leading-tight font-bold tabular-nums">
                                    {peak.count} <span className="text-base-content/70 text-sm font-normal">on {peak.label}</span>
                                </dd>
                            </div>
                        )}
                    </dl>
                </div>

                {total === 0 ? (
                    <EmptyState message="No failed sign-ins in the last 14 days." />
                ) : (
                    <>
                        <ChartCanvas label={`Bar chart: ${total} failed sign-ins from ${first} to ${last}.`} className="h-60" build={build} />
                        <DataTableSummary
                            caption="Failed sign-ins per day"
                            headers={['Day', 'Failed sign-ins']}
                            rows={days.map((d) => [d.label, d.count])}
                        />
                    </>
                )}
            </div>
        </section>
    );
}
