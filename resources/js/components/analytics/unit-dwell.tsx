import { ApexChart, baseOptions, ChartSlot, DataTableSummary, token } from '@/components/analytics/trend-charts';
import { KpiBand, type DashboardStat } from '@/components/dashboard/kpi-band';
import { EmptyState } from '@/components/ui/empty-state';
import { Link, router } from '@inertiajs/react';
import type { ApexOptions } from 'apexcharts';
import { CalendarRange, ChartBar, Hourglass, ListOrdered, RotateCcw } from 'lucide-react';
import { useMemo, useState, type FormEvent } from 'react';

/** UnitDwell::summarise: one unit's per-case days (calendar days, Port of Spain). */
export interface DwellUnit {
    key: string;
    label: string;
    average: number | null;
    median: number | null;
    cases: number;
}

/** One of the longest single stays at one unit. */
export interface DwellStay {
    id: string;
    reference: string | null;
    item: string | null;
    href: string | null;
    unit: string;
    unit_label: string;
    days: number;
}

export interface UnitDwellData {
    /** Longest average first; units with no stays last. */
    units: DwellUnit[];
    longest: DwellStay[];
    cases: number;
    /** Slowest unit, submission to decision and cases counted, worded by the server. */
    stats: DashboardStat[];
}

/** The validated query-string filters, echoed by the server. */
export interface DwellFilters {
    from: string | null;
    to: string | null;
    type: number | null;
}

export interface RequestType {
    id: number;
    name: string;
}

/** "1 day", "2.5 days". */
function days(n: number): string {
    const text = Number.isInteger(n) ? String(n) : n.toFixed(1);
    return `${text} ${text === '1' ? 'day' : 'days'}`;
}

/** Only these props reload when the filters change. */
const RELOAD = { only: ['unitDwell', 'dwellFilters'], preserveState: true, preserveScroll: true, replace: true };

/**
 * Kyle, 2026-12-03 (Group G): Time With Each Unit. The filters (submission
 * dates and request type) live in the query string; applying them reloads
 * only this section. Every figure comes from the server (UnitDwell); this
 * component only draws it. No SLA colours.
 */
export function UnitDwellSection({
    dwell,
    filters,
    requestTypes,
    errors,
}: {
    dwell: UnitDwellData;
    filters: DwellFilters;
    requestTypes: RequestType[];
    errors: Record<string, string>;
}) {
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const [type, setType] = useState(filters.type === null ? '' : String(filters.type));
    const [busy, setBusy] = useState(false);

    const visit = (query: Record<string, string>) =>
        router.get(route('analytics'), query, { ...RELOAD, onStart: () => setBusy(true), onFinish: () => setBusy(false) });

    const apply = (event: FormEvent) => {
        event.preventDefault();
        visit(Object.fromEntries(Object.entries({ from, to, type }).filter(([, value]) => value !== '')));
    };

    const clear = () => {
        setFrom('');
        setTo('');
        setType('');
        visit({});
    };

    return (
        <section aria-labelledby="unit-dwell-heading" className="flex min-w-0 flex-col gap-4">
            <div className="min-w-0">
                <h2 id="unit-dwell-heading" className="flex items-center gap-2 text-lg font-semibold capitalize">
                    <Hourglass className="text-base-content/50 size-5" aria-hidden="true" />
                    Time With Each Unit
                </h2>
                <p className="text-base-content/60 text-sm">
                    Calendar days a file spends with each unit, counted in Port of Spain. Open stays run to today.
                </p>
            </div>

            <form onSubmit={apply} className="card bg-base-100 border-base-300 min-w-0 border shadow-xs" aria-label="Time with each unit filters">
                <div className="card-body gap-3 p-4 sm:p-6">
                    <fieldset className="fieldset grid min-w-0 gap-x-4 gap-y-2 sm:grid-cols-3">
                        <legend className="fieldset-legend flex items-center gap-2 capitalize">
                            <CalendarRange className="text-base-content/50 size-4" aria-hidden="true" />
                            Filter Cases
                        </legend>
                        <div className="flex min-w-0 flex-col gap-1">
                            <label className="label capitalize" htmlFor="dwell-from">
                                Submitted From
                            </label>
                            <input
                                id="dwell-from"
                                type="date"
                                className={errors.from ? 'input input-sm input-error w-full' : 'input input-sm w-full'}
                                value={from}
                                max={to || undefined}
                                onChange={(e) => setFrom(e.target.value)}
                                aria-invalid={errors.from ? true : undefined}
                                aria-describedby={errors.from ? 'dwell-from-error' : undefined}
                            />
                            {errors.from && (
                                <p id="dwell-from-error" className="text-error text-xs">
                                    {errors.from}
                                </p>
                            )}
                        </div>
                        <div className="flex min-w-0 flex-col gap-1">
                            <label className="label capitalize" htmlFor="dwell-to">
                                Submitted To
                            </label>
                            <input
                                id="dwell-to"
                                type="date"
                                className={errors.to ? 'input input-sm input-error w-full' : 'input input-sm w-full'}
                                value={to}
                                min={from || undefined}
                                onChange={(e) => setTo(e.target.value)}
                                aria-invalid={errors.to ? true : undefined}
                                aria-describedby={errors.to ? 'dwell-to-error' : undefined}
                            />
                            {errors.to && (
                                <p id="dwell-to-error" className="text-error text-xs">
                                    {errors.to}
                                </p>
                            )}
                        </div>
                        <div className="flex min-w-0 flex-col gap-1">
                            <label className="label capitalize" htmlFor="dwell-type">
                                Request Type
                            </label>
                            <select
                                id="dwell-type"
                                className={errors.type ? 'select select-sm select-error w-full' : 'select select-sm w-full'}
                                value={type}
                                onChange={(e) => setType(e.target.value)}
                                aria-invalid={errors.type ? true : undefined}
                                aria-describedby={errors.type ? 'dwell-type-error' : undefined}
                            >
                                <option value="">All request types</option>
                                {requestTypes.map((t) => (
                                    <option key={t.id} value={String(t.id)}>
                                        {t.name}
                                    </option>
                                ))}
                            </select>
                            {errors.type && (
                                <p id="dwell-type-error" className="text-error text-xs">
                                    {errors.type}
                                </p>
                            )}
                        </div>
                    </fieldset>

                    <div className="border-base-300 flex flex-wrap items-center justify-end gap-2 border-t pt-3">
                        <button type="button" className="btn btn-sm btn-ghost capitalize" onClick={clear} disabled={busy}>
                            <RotateCcw className="size-4" aria-hidden="true" />
                            Clear Filters
                        </button>
                        <button type="submit" className="btn btn-sm btn-primary capitalize" disabled={busy}>
                            {busy && <span className="loading loading-spinner loading-xs" aria-hidden="true" />}
                            Apply Filters
                        </button>
                    </div>
                </div>
            </form>

            <div aria-live="polite" aria-busy={busy} className="flex min-w-0 flex-col gap-4">
                <KpiBand stats={dwell.stats} />

                <div className="grid min-w-0 items-start gap-4 2xl:grid-cols-2">
                    <UnitDaysChart units={dwell.units} />
                    <LongestStaysTable stays={dwell.longest} />
                </div>
            </div>
        </section>
    );
}

/** "Average Days Per Unit": horizontal bars, longest first, the average beside the median. */
function UnitDaysChart({ units }: { units: DwellUnit[] }) {
    const empty = units.every((u) => u.average === null);

    const options = useMemo<ApexOptions>(() => {
        if (empty) return {};
        const base = baseOptions();
        return {
            ...base,
            colors: [token('primary'), token('secondary')],
            plotOptions: { bar: { horizontal: true, borderRadius: 3, barHeight: '70%' } },
            dataLabels: { enabled: true, formatter: (v: number) => (v > 0 ? String(v) : ''), style: { fontSize: '11px' } },
            xaxis: {
                categories: units.map((u) => u.label),
                axisBorder: { show: false },
                axisTicks: { show: false },
                labels: { formatter: (v: string) => String(Math.round(Number(v))) },
                title: { text: 'Days' },
            },
            yaxis: { labels: { maxWidth: 180 } },
            tooltip: {
                shared: true,
                intersect: false,
                y: {
                    formatter: (v: number, opts?: { dataPointIndex?: number }) => {
                        const unit = units[opts?.dataPointIndex ?? -1];
                        if (!unit || unit.average === null) return 'No stays';
                        return days(v);
                    },
                },
            },
        };
    }, [empty, units]);

    return (
        <section aria-labelledby="unit-days-heading" className="card bg-base-100 border-base-300 min-w-0 border shadow-xs">
            <div className="card-body gap-2 p-4 sm:p-6">
                <h3 id="unit-days-heading" className="flex items-center gap-2 text-base font-semibold capitalize">
                    <ChartBar className="text-base-content/50 size-5" aria-hidden="true" />
                    Average Days Per Unit
                </h3>
                <p className="text-base-content/60 text-sm">Average and median days per case, longest average first.</p>

                {empty ? (
                    <EmptyState message="No case in this period has spent time with a unit yet." />
                ) : (
                    <>
                        <ChartSlot
                            height="tall"
                            label={`Bar chart: average days per unit, longest first. ${units
                                .filter((u) => u.average !== null)
                                .map((u) => `${u.label} ${days(u.average ?? 0)}`)
                                .join(', ')}.`}
                        >
                            {() => (
                                <ApexChart
                                    type="bar"
                                    height={288}
                                    options={options}
                                    series={[
                                        { name: 'Average', data: units.map((u) => u.average ?? 0) },
                                        { name: 'Median', data: units.map((u) => u.median ?? 0) },
                                    ]}
                                />
                            )}
                        </ChartSlot>
                        <DataTableSummary
                            caption="Average and median days per unit"
                            headers={['Unit', 'Average days', 'Median days', 'Cases']}
                            rows={units.map((u) => [u.label, u.average ?? '—', u.median ?? '—', u.cases])}
                        />
                    </>
                )}
            </div>
        </section>
    );
}

/** "Longest Single Stays": the ten longest unbroken stays at one unit. */
function LongestStaysTable({ stays }: { stays: DwellStay[] }) {
    return (
        <section aria-labelledby="longest-stays-heading" className="card bg-base-100 border-base-300 min-w-0 border shadow-xs">
            <div className="card-body min-w-0 gap-2 p-4 sm:p-6">
                <h3 id="longest-stays-heading" className="flex items-center gap-2 text-base font-semibold capitalize">
                    <ListOrdered className="text-base-content/50 size-5" aria-hidden="true" />
                    Longest Single Stays
                </h3>
                <p className="text-base-content/60 text-sm">The ten longest unbroken stays with one unit.</p>

                {stays.length === 0 ? (
                    <EmptyState message="No stays to show for this period." />
                ) : (
                    <div className="max-w-full overflow-x-auto">
                        <table className="table-sm table">
                            <thead>
                                <tr>
                                    <th scope="col" className="capitalize">
                                        Reference
                                    </th>
                                    <th scope="col" className="capitalize">
                                        Item Description
                                    </th>
                                    <th scope="col" className="capitalize">
                                        Unit
                                    </th>
                                    <th scope="col" className="text-right capitalize">
                                        Days
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {stays.map((stay, i) => (
                                    <tr key={`${stay.id}-${stay.unit}-${i}`} className="hover:bg-base-200">
                                        <th scope="row" className="font-medium whitespace-nowrap">
                                            {stay.href ? (
                                                <Link href={stay.href} className="link link-hover">
                                                    {stay.reference ?? 'No reference'}
                                                </Link>
                                            ) : (
                                                (stay.reference ?? 'No reference')
                                            )}
                                        </th>
                                        <td className="max-w-64 truncate" title={stay.item ?? undefined}>
                                            {stay.item ?? '—'}
                                        </td>
                                        <td className="whitespace-nowrap">{stay.unit_label}</td>
                                        <td className="text-right tabular-nums">{stay.days}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </section>
    );
}
