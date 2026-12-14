import { type HealthTracking } from '@/components/admin/health/types';
import { baseOptions, ChartCanvas, type Config, type Ink } from '@/components/analytics/chart-canvas';
import { EmptyState } from '@/components/ui/empty-state';
import { Link } from '@inertiajs/react';
import { ShieldAlert, UsersRound } from 'lucide-react';
import { useCallback } from 'react';

/**
 * IT-ADMIN: active accounts that signed in during the last 7 days against the
 * quiet ones, with the MFA Missing count beside it (Kyle, 2026-12-13). The key
 * names both slices, so colour is never the only cue.
 */
export function UserTracking({ tracking }: { tracking: HealthTracking }) {
    const { active_7d: active, quiet, active_total: total } = tracking;

    const build = useCallback(
        (ink: Ink): Config => {
            const base = baseOptions(ink);
            return {
                type: 'doughnut',
                data: {
                    labels: ['Active (7d)', 'Quiet'],
                    datasets: [
                        { data: [active, quiet], backgroundColor: [ink('primary'), ink('base-300')], borderColor: ink('base-100'), borderWidth: 2 },
                    ],
                },
                options: { ...base, cutout: '70%', interaction: { mode: 'nearest', intersect: true } },
            };
        },
        [active, quiet],
    );

    return (
        <section aria-labelledby="tracking-heading" className="card bg-base-100 border-base-300 min-w-0 border">
            <div className="card-body min-w-0 gap-3 p-4 sm:p-6">
                <div>
                    <h2 id="tracking-heading" className="flex items-center gap-2 text-base font-semibold capitalize">
                        <UsersRound className="text-base-content/50 size-4" aria-hidden="true" />
                        User Tracking
                    </h2>
                    <p className="text-base-content/70 text-helper">Active accounts, by sign-in in the last 7 days.</p>
                </div>

                {total === 0 ? (
                    <EmptyState message="No active accounts yet." />
                ) : (
                    <div className="grid items-center gap-4 sm:grid-cols-[9rem_minmax(0,1fr)]">
                        <div className="relative mx-auto size-36">
                            <div className="pointer-events-none absolute inset-0 grid place-content-center text-center" aria-hidden="true">
                                <span className="text-2xl font-bold tabular-nums">{total}</span>
                                <span className="text-base-content/70 text-xs capitalize">Active</span>
                            </div>
                            <ChartCanvas
                                label={`Doughnut chart: ${active} active and ${quiet} quiet of ${total} accounts.`}
                                className="size-36"
                                build={build}
                            />
                        </div>
                        <ul className="grid gap-2 text-sm">
                            <li className="flex items-center gap-2">
                                <span className="bg-primary size-2.5 rounded-full" aria-hidden="true" />
                                <span className="grow capitalize">Active (7d)</span>
                                <span className="font-semibold tabular-nums">{active}</span>
                            </li>
                            <li className="flex items-center gap-2">
                                <span className="bg-base-300 size-2.5 rounded-full" aria-hidden="true" />
                                <span className="grow capitalize">Quiet</span>
                                <span className="font-semibold tabular-nums">{quiet}</span>
                            </li>
                            <li className="border-base-300 flex items-center gap-2 border-t pt-2">
                                <ShieldAlert className="text-warning size-4" aria-hidden="true" />
                                <Link href={tracking.mfa_href} className="link link-hover grow capitalize">
                                    Authenticator Not Set Up
                                </Link>
                                <span className="font-semibold tabular-nums">{tracking.mfa_missing}</span>
                            </li>
                        </ul>
                    </div>
                )}
            </div>
        </section>
    );
}
