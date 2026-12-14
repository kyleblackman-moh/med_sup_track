import { type FailedLoginDay } from '@/components/admin/health/types';
import { axes, baseOptions, ChartCanvas, DataTableSummary, type Config, type Ink } from '@/components/analytics/chart-canvas';
import { EmptyState } from '@/components/ui/empty-state';
import { ChartColumn } from 'lucide-react';
import { useCallback, useState } from 'react';

const RANGES = [7, 14] as const;

/**
 * IT-ADMIN: successful and failed sign-ins per Port of Spain day (the server
 * sends 14 days, zero included). Kyle, 2026-12-13 (Failures & Users): two
 * series side by side, a 7d / 14d toggle, a key that names both, and the
 * numbers in a visually hidden table.
 */
export function SignInsChart({ days }: { days: FailedLoginDay[] }) {
    const [range, setRange] = useState<(typeof RANGES)[number]>(7);
    const shown = days.slice(-range);
    const failed = shown.reduce((sum, d) => sum + d.count, 0);
    const success = shown.reduce((sum, d) => sum + d.success, 0);
    const first = shown[0]?.label;
    const last = shown[shown.length - 1]?.label;
    const data = JSON.stringify(shown);

    const build = useCallback(
        (ink: Ink): Config => {
            const rows = JSON.parse(data) as FailedLoginDay[];
            const options = baseOptions(ink);
            const bar = { borderRadius: 4, maxBarThickness: 22, borderSkipped: 'start' as const };
            return {
                type: 'bar',
                data: {
                    labels: rows.map((d) => d.label),
                    datasets: [
                        {
                            ...bar,
                            label: 'Successful',
                            data: rows.map((d) => d.success),
                            backgroundColor: ink('primary'),
                            hoverBackgroundColor: ink('primary', 0.8),
                        },
                        {
                            ...bar,
                            label: 'Failed',
                            data: rows.map((d) => d.count),
                            backgroundColor: ink('error'),
                            hoverBackgroundColor: ink('error', 0.8),
                        },
                    ],
                },
                options: { ...options, interaction: { mode: 'index', intersect: false }, scales: axes(ink) },
            };
        },
        [data],
    );

    return (
        <section aria-labelledby="sign-ins-heading" className="card bg-base-100 border-base-300 min-w-0 border">
            <div className="card-body min-w-0 gap-3 p-4 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 id="sign-ins-heading" className="flex items-center gap-2 text-base font-semibold capitalize">
                            <ChartColumn className="text-base-content/50 size-4" aria-hidden="true" />
                            Sign-Ins &amp; Failures
                        </h2>
                        <p className="text-base-content/70 text-helper">Port of Spain days{first && last ? `, ${first} to ${last}` : ''}.</p>
                    </div>
                    <div className="join" role="group" aria-label="Days shown">
                        {RANGES.map((r) => (
                            <input
                                key={r}
                                type="radio"
                                name="sign-ins-range"
                                className="join-item btn btn-sm"
                                aria-label={`${r}d`}
                                checked={range === r}
                                onChange={() => setRange(r)}
                            />
                        ))}
                    </div>
                </div>

                <ul className="flex flex-wrap gap-4 text-sm" aria-label="Key">
                    <li className="flex items-center gap-2">
                        <span className="bg-primary size-2.5 rounded-full" aria-hidden="true" />
                        <span className="capitalize">Successful</span>
                        <span className="font-semibold tabular-nums">{success}</span>
                    </li>
                    <li className="flex items-center gap-2">
                        <span className="bg-error size-2.5 rounded-full" aria-hidden="true" />
                        <span className="capitalize">Failed</span>
                        <span className="font-semibold tabular-nums">{failed}</span>
                    </li>
                </ul>

                {failed + success === 0 ? (
                    <EmptyState message={`No sign-ins in the last ${range} days.`} />
                ) : (
                    <>
                        <ChartCanvas
                            label={`Bar chart: ${success} successful and ${failed} failed sign-ins from ${first} to ${last}.`}
                            className="h-60"
                            build={build}
                        />
                        <DataTableSummary
                            caption="Sign-ins per day"
                            headers={['Day', 'Successful', 'Failed']}
                            rows={shown.map((d) => [d.label, d.success, d.count])}
                        />
                    </>
                )}
            </div>
        </section>
    );
}
