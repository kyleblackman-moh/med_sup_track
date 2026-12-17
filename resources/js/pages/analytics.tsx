import { DonutCard } from '@/components/analytics/donut-card';
import { OutcomesCard, WeeklyTrendCard, type OutcomeSeries, type WeeklySeries } from '@/components/analytics/trend-charts';
import { UnitDwellSection, type DwellFilters, type RequestType, type UnitDwellData } from '@/components/analytics/unit-dwell';
import { KpiBand, type DashboardStat } from '@/components/dashboard/kpi-band';
import { RISE } from '@/components/dashboard/motion';
import { type PipelineStage } from '@/components/dashboard/pipeline-panels';
import { PageHeader } from '@/components/page-header';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/react';
import { PieChart } from 'lucide-react';

interface Props {
    /** Open, awaiting hardcopy, ready for file; worded by the server. Null when the user has none. */
    stats: DashboardStat[] | null;
    /** A count per stage in workflow order; null without the staff case list. */
    pipeline: PipelineStage[] | null;
    /** Twelve weeks of received and granted, and the closing outcomes per month. Comes just after the page (deferred). */
    charts?: { weekly: WeeklySeries; outcomes: OutcomeSeries };
    /** Kyle, 2026-12-03: Time With Each Unit (UnitDwell), for the filters below. Comes just after the page (deferred). */
    unitDwell?: UnitDwellData;
    dwellFilters: DwellFilters;
    requestTypes: RequestType[];
}

/**
 * Analytics (the CMO's office and the PS office; the route authorises): the
 * stat row, the weekly received/granted trend beside the monthly outcomes,
 * then Cases By Stage, then Time With Each Unit. Every chart is Chart.js
 * (Kyle, 2026-12-11), drawn in the browser only.
 *
 * Kyle, 2026-11-29: interactive. Cases By Stage is a donut: each slice and
 * its key line opens the case list at that stage. The weekly chart shows the
 * last 4, 8 or 12 weeks; the legends hide or show a series.
 */
export default function Analytics({ stats, pipeline, charts, unitDwell, dwellFilters, requestTypes }: Props) {
    const { can, errors } = usePage<SharedData & { errors: Record<string, string> }>().props;
    const breadcrumbs: BreadcrumbItem[] = [{ title: 'Analytics', href: route('analytics') }];
    const casesHref = can?.cases ? route('cases.index') : null;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Analytics" />
            <div className="flex w-full min-w-0 flex-1 flex-col gap-4 px-4 py-4 lg:px-6">
                <PageHeader
                    className={RISE[0]}
                    titleClassName="capitalize"
                    title="Analytics"
                    subtitle="Case volumes, outcomes and the time files spend with each unit. Times are Port of Spain."
                />

                {stats && stats.length > 0 && (
                    <div className={RISE[1]}>
                        <KpiBand stats={stats} />
                    </div>
                )}

                <div className={RISE[4]}>
                    {charts ? (
                        <>
                            <WeeklyTrendCard weekly={charts.weekly} casesHref={casesHref} />
                            <OutcomesCard outcomes={charts.outcomes} />
                        </>
                    ) : (
                        <>
                            <CardPlaceholder label="Loading cases received and granted" className="h-122 xl:col-span-2" />
                            <CardPlaceholder label="Loading outcomes" className="h-122" />
                        </>
                    )}
                </div>

                {/* Kyle, 2026-11-26: the gate tracker is no longer shown. */}
                {pipeline && (
                    <div className={RISE[2]}>
                        <DonutCard
                            id="cases-by-stage"
                            title="Cases By Stage"
                            icon={<PieChart className="text-base-content/50 size-5" aria-hidden="true" />}
                            hint="Open cases at each stage. Choose a slice to see those cases."
                            slices={pipeline.map((stage) => ({
                                key: stage.status,
                                label: stage.label,
                                count: stage.count,
                                href: stage.href,
                                mine: stage.mine,
                            }))}
                            totalLabel="open"
                            emptyMessage="There are no open cases."
                        />
                    </div>
                )}

                <div className={RISE[2]}>
                    {unitDwell ? (
                        <UnitDwellSection dwell={unitDwell} filters={dwellFilters} requestTypes={requestTypes} errors={errors ?? {}} />
                    ) : (
                        <CardPlaceholder label="Loading time with each unit" className="h-290" />
                    )}
                </div>
            </div>
        </AppLayout>
    );
}

Analytics.layout = withAppShell;

/** A grey card the size of the one on its way, so the page does not move when it comes. */
function CardPlaceholder({ label, className }: { label: string; className: string }) {
    return (
        <div role="status" className={cn('skeleton rounded-box min-w-0', className)}>
            <span className="sr-only">{label}</span>
        </div>
    );
}
