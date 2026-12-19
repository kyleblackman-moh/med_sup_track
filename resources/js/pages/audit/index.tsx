import { AuditDetailSheet } from '@/components/audit/audit-detail-sheet';
import { AuditFiltersForm, hasActiveAuditFilters } from '@/components/audit/audit-filters';
import { AuditTable } from '@/components/audit/audit-table';
import { type AuditFilters, type AuditOptions, type AuditRouteBase, type AuditRow, EMPTY_FILTERS } from '@/components/audit/types';
import { PageContent, PageHeader } from '@/components/page-header';
import { useListLoading } from '@/hooks/use-list-loading';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Lock } from 'lucide-react';
import { useCallback, useState } from 'react';

interface Props {
    /** Kyle, 2026-12-13: events matching the filters. */
    total: number;
    rows: AuditRow[];
    next_page_url: string | null;
    prev_page_url: string | null;
    filters: AuditFilters;
    options: AuditOptions;
    /** Which door the page came through: the IT Admin console or the CMO/Legal page. */
    route_base: AuditRouteBase;
}

/**
 * IT-ADMIN: the audit log viewer (/admin/audit in the console, /audit for
 * the CMO and Legal). Read-only. Filters, the cursor and every link come
 * from the server and live in the URL, so a filtered result can be shared
 * and opened again. Newest first; a row opens its redacted detail in a sheet.
 */
export default function AuditIndex({ total, rows, next_page_url: nextUrl, prev_page_url: prevUrl, filters, options, route_base: routeBase }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [open, setOpen] = useState<AuditRow | null>(null);

    const indexUrl = route(`${routeBase}.index`);
    // Kyle, 2026-12-14: skeleton rows only on a slow reload, so quick filtering does not flash.
    const loading = useListLoading(indexUrl);
    const breadcrumbs: BreadcrumbItem[] =
        routeBase === 'admin.audit'
            ? [
                  { title: 'IT Admin', href: route('admin.dashboard') },
                  { title: 'Audit Log', href: indexUrl },
              ]
            : [{ title: 'Audit Log', href: indexUrl }];

    // Empty values stay out of the URL; a new filter set starts from the newest event.
    const apply = useCallback(
        (next: AuditFilters) => {
            const query = Object.fromEntries(Object.entries(next).filter(([, value]) => value !== ''));
            router.get(indexUrl, query, { preserveState: true, preserveScroll: true, showProgress: false });
        },
        [indexUrl],
    );

    const filtersActive = hasActiveAuditFilters(filters);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Audit Log" />

            <PageContent>
                <PageHeader
                    title="Audit Log"
                    subtitle={
                        <span className="mt-1 flex flex-wrap items-center gap-2">
                            <span className="badge badge-ghost badge-sm capitalize tabular-nums" aria-live="polite">
                                {total.toLocaleString('en-US')} {total === 1 ? 'Event' : 'Events'}
                                {filtersActive ? ' Match' : ''}
                            </span>
                            <span className="text-base-content/70 text-helper inline-flex items-center gap-1.5">
                                <Lock className="size-3.5" aria-hidden="true" />
                                Read-only record of who did what, and when. Times are Port of Spain.
                            </span>
                        </span>
                    }
                />

                <AuditFiltersForm filters={filters} options={options} errors={errors} onApply={apply} />

                <AuditTable
                    rows={rows}
                    loading={loading}
                    filtersActive={filtersActive}
                    onOpen={setOpen}
                    onClearFilters={() => apply(EMPTY_FILTERS)}
                />

                {(prevUrl || nextUrl) && (
                    <nav aria-label="Audit log pages" className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-base-content/70 text-helper">Newest first, {rows.length} on this page.</p>
                        <div className="join">
                            {prevUrl ? (
                                <Link href={prevUrl} preserveScroll className="join-item btn btn-sm capitalize" rel="prev">
                                    <ChevronLeft className="size-4" aria-hidden="true" />
                                    Newer
                                </Link>
                            ) : (
                                <span className="join-item btn btn-sm btn-disabled capitalize" aria-disabled="true">
                                    <ChevronLeft className="size-4" aria-hidden="true" />
                                    Newer
                                </span>
                            )}
                            {nextUrl ? (
                                <Link href={nextUrl} preserveScroll className="join-item btn btn-sm capitalize" rel="next">
                                    Older
                                    <ChevronRight className="size-4" aria-hidden="true" />
                                </Link>
                            ) : (
                                <span className="join-item btn btn-sm btn-disabled capitalize" aria-disabled="true">
                                    Older
                                    <ChevronRight className="size-4" aria-hidden="true" />
                                </span>
                            )}
                        </div>
                    </nav>
                )}
            </PageContent>

            <AuditDetailSheet routeBase={routeBase} row={open} onClose={() => setOpen(null)} />
        </AppLayout>
    );
}

AuditIndex.layout = withAppShell;
