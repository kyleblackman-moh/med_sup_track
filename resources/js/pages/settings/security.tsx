import HeadingSmall from '@/components/heading-small';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { Lock, ShieldCheck } from 'lucide-react';

interface SecurityProps {
    mfa: {
        /** Kyle, 2026-12-14: an emailed code at each sign-in, or an authenticator app (the ICT Super Admin). */
        method: 'email' | 'authenticator';
        enrolled: boolean;
        /** UTC ISO 8601; shown in America/Port_of_Spain. */
        confirmed_at: string | null;
    };
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Security Settings', href: '/settings/security' }];

function formatDateTime(iso: string): string {
    return new Date(iso).toLocaleString('en-TT', { timeZone: 'America/Port_of_Spain', dateStyle: 'long', timeStyle: 'short' });
}

/**
 * Settings > Security (Blueprint pages/security-settings): one card for the
 * authenticator. It leads with the status (dot plus words, never colour
 * alone) and when it was set up. There is no turn-off: MFA is mandatory and
 * only an administrator can reset it. Kyle, 2026-12-14: no recovery codes
 * for anyone; a lost phone is reset by another ICT Super Admin.
 */
export default function Security({ mfa }: SecurityProps) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Security Settings" />

            <SettingsLayout>
                {mfa.method === 'email' ? (
                    <section className="card bg-base-100 border-base-300 border" aria-labelledby="mfa-heading">
                        <div className="card-body gap-4 p-4">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div id="mfa-heading">
                                    <HeadingSmall
                                        title="Multi-Factor Authentication"
                                        description="Each time you sign in, a 6-digit code is emailed to you after your password."
                                    />
                                </div>
                                <span className="badge badge-soft badge-sm gap-1.5 capitalize">
                                    <span className="status status-sm status-success" aria-hidden="true" />
                                    Code By Email
                                </span>
                            </div>
                            <p className="text-helper text-base-content/70 flex items-start gap-1.5">
                                <Lock className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                Required for every account by Ministry policy, so it cannot be turned off. Nothing to set up.
                            </p>
                        </div>
                    </section>
                ) : (
                    <section className="card bg-base-100 border-base-300 border" aria-labelledby="mfa-heading">
                        <div className="card-body gap-4 p-4">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div id="mfa-heading">
                                    <HeadingSmall
                                        title="Multi-Factor Authentication"
                                        description="A 6-digit code from an authenticator app, asked for after your password."
                                    />
                                </div>
                                <span className="badge badge-soft badge-sm gap-1.5 capitalize">
                                    <span className={cn('status status-sm', mfa.enrolled ? 'status-success' : 'status-warning')} aria-hidden="true" />
                                    {mfa.enrolled ? 'On' : 'Not set up'}
                                </span>
                            </div>

                            <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[10rem_minmax(0,1fr)]">
                                <dt className="text-base-content/70 capitalize">Set Up</dt>
                                <dd className="tabular-nums">{mfa.confirmed_at ? formatDateTime(mfa.confirmed_at) : 'Not yet'}</dd>
                            </dl>

                            <p className="text-helper text-base-content/70 flex items-start gap-1.5">
                                <Lock className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                Required for every account by Ministry policy, so it cannot be turned off. If you lose your phone, ask another ICT
                                Super Admin to reset it.
                            </p>

                            {!mfa.enrolled && (
                                <div className="card-actions border-base-300 -mx-4 mt-1 -mb-1 flex-wrap items-center justify-end border-t px-4 pt-3">
                                    <Link href={route('security.mfa.setup')} className="btn btn-primary btn-sm capitalize">
                                        <ShieldCheck className="size-4" aria-hidden="true" />
                                        Set Up
                                    </Link>
                                </div>
                            )}
                        </div>
                    </section>
                )}
            </SettingsLayout>
        </AppLayout>
    );
}

Security.layout = withAppShell;
