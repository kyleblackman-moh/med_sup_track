import { ExpiryFlag } from '@/components/cases/expiry-flag';
import { PriorityBadge } from '@/components/cases/priority-panel';
import { PageNumbers } from '@/components/ui/join-pagination';
import { StatusPill } from '@/components/ui/status-pill';
import { TypeBadge } from '@/components/ui/type-badge';
import { rowLink } from '@/lib/row-link';
import { cn } from '@/lib/utils';
import { type CaseFilters, type CaseListPage } from '@/types/cases';
import { Link } from '@inertiajs/react';
import { ChevronDown, ChevronsUpDown, ChevronUp, CircleAlert, FilterX, SearchX } from 'lucide-react';

/** Short labels for the seeded procurement type names; any other name shows in full. */
const TYPE_SHORT: Record<string, string> = {
    'Ad Hoc Purchase (Pharm)': 'Ad Hoc · Pharm',
    'Ad Hoc Purchase (Non-Pharm)': 'Ad Hoc · Non-Pharm',
    'Purchase in Excess of Tender': 'Excess of Tender',
};

type SortKey = CaseFilters['sort'];

interface Column {
    key: string;
    label: string;
    sort?: SortKey;
    className?: string;
}

interface Props {
    page: CaseListPage;
    sort: SortKey;
    dir: CaseFilters['dir'];
    onSort: (key: SortKey) => void;
    showOrganisation: boolean;
    loading: boolean;
    filtersActive: boolean;
    onClearFilters: () => void;
}

const typeLabel = (name: string | null) => (name ? (TYPE_SHORT[name] ?? name) : '—');

const formatDate = (iso: string | null) =>
    iso ? new Date(iso).toLocaleDateString('en-GB', { timeZone: 'America/Port_of_Spain', day: 'numeric', month: 'short', year: 'numeric' }) : '—';

export function CaseTable({ page, sort, dir, onSort, showOrganisation, loading, filtersActive, onClearFilters }: Props) {
    const columns: Column[] = [
        // Kyle, 2026-12-08 (his spec, 4.2): Reference, Item, Organisation, Type, Status, Submitted (right-aligned).
        // The current holder stays on the phone list and the case page.
        { key: 'ref', label: 'Reference', sort: 'reference_no' },
        { key: 'item', label: 'Item', className: 'w-full' },
        ...(showOrganisation ? [{ key: 'org', label: 'Organisation', className: 'max-lg:hidden' }] : []),
        { key: 'type', label: 'Type' },
        { key: 'status', label: 'Status' },
        { key: 'submitted', label: 'Submitted', sort: 'submitted_at', className: 'text-right' },
    ];

    const rows = page.data;

    return (
        // Kyle, 2026-12-08 (his spec, "Card" and "Table"): white, a teal left edge, shadow-lg.
        <div className="card bg-base-100 border-base-300 border-l-secondary min-w-0 border border-l-4 shadow-lg">
            {!loading && rows.length === 0 ? (
                <div className="flex flex-col items-center gap-2 px-6 py-16 text-center">
                    <SearchX className="size-8 opacity-60" aria-hidden="true" />
                    <p className="text-sm font-medium">{filtersActive ? 'No cases match these filters' : 'No cases yet'}</p>
                    <p className="text-base-content/70 max-w-sm text-sm">
                        {filtersActive
                            ? 'Try another reference or remove a filter to see more cases.'
                            : 'Requests appear here once a vendor submits them.'}
                    </p>
                    {filtersActive && (
                        <button type="button" className="btn btn-sm mt-2 capitalize" onClick={onClearFilters}>
                            <FilterX className="size-4" aria-hidden="true" />
                            Clear Filters
                        </button>
                    )}
                </div>
            ) : (
                <>
                    {/* md and up: table. Below lg it scrolls sideways inside its wrapper; from lg the header pins to the page. */}
                    <div className="hidden max-w-full min-w-0 overflow-x-auto md:block lg:overflow-visible" aria-busy={loading}>
                        <table className="table-pin-rows table">
                            <caption className="sr-only">Cases. Sortable columns have buttons in their headers.</caption>
                            <thead>
                                <tr className="bg-secondary text-secondary-content text-xs font-semibold tracking-wide uppercase">
                                    {columns.map((col) => {
                                        const active = col.sort !== undefined && sort === col.sort;
                                        const Icon = active ? (dir === 'asc' ? ChevronUp : ChevronDown) : ChevronsUpDown;
                                        return (
                                            <th
                                                key={col.key}
                                                scope="col"
                                                aria-sort={active ? (dir === 'asc' ? 'ascending' : 'descending') : undefined}
                                                className={cn('whitespace-nowrap', col.className)}
                                            >
                                                {col.sort ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => onSort(col.sort!)}
                                                        className={cn(
                                                            'btn btn-ghost btn-xs text-secondary-content hover:bg-secondary-content/15 -mx-2 gap-1 tracking-wide uppercase',
                                                            active ? 'font-bold' : 'font-semibold',
                                                        )}
                                                    >
                                                        {col.label}
                                                        <Icon className="size-3.5" aria-hidden="true" />
                                                    </button>
                                                ) : (
                                                    col.label
                                                )}
                                            </th>
                                        );
                                    })}
                                </tr>
                            </thead>
                            <tbody
                                key={loading ? 'loading' : 'rows'}
                                className="motion-safe:transition-opacity motion-safe:duration-300 motion-safe:starting:opacity-0"
                            >
                                {loading
                                    ? Array.from({ length: 5 }, (_, r) => (
                                          <tr key={r}>
                                              {columns.map((col) => (
                                                  <td key={col.key} className={col.className}>
                                                      <div className="skeleton h-4 w-full min-w-12" />
                                                  </td>
                                              ))}
                                          </tr>
                                      ))
                                    : rows.map((row) => (
                                          <tr
                                              key={row.id}
                                              // The reference link covers the row (rowLink); no onClick on the row.
                                              className="even:bg-accent/30 hover:bg-selected focus-within:bg-selected border-base-300 relative transition-colors"
                                          >
                                              <td className="whitespace-nowrap">
                                                  <Link
                                                      href={route('cases.show', row.url_key)}
                                                      className={cn('font-mono text-xs font-medium', rowLink)}
                                                  >
                                                      {row.reference_no ?? '—'}
                                                  </Link>
                                              </td>
                                              <td className="max-w-0" title={row.item_description ?? undefined}>
                                                  <span className="text-base-content block truncate text-sm font-bold">
                                                      {row.item_description ?? '—'}
                                                  </span>
                                                  <ExpiryFlag flag={row.expiry_flag} className="mt-1" />
                                                  {/* Kyle, 2026-12-08: the CMO's priority, once set. */}
                                                  <PriorityBadge priority={row.priority} className="badge-sm mt-1 flex w-fit" />
                                              </td>
                                              {showOrganisation && <td className="whitespace-nowrap max-lg:hidden">{row.organisation ?? '—'}</td>}
                                              <td className="whitespace-nowrap">
                                                  {/* Kyle, 2026-12-09: each type its own colour; an emergency keeps its icon. */}
                                                  <TypeBadge tone={row.type_tone}>
                                                      {row.emergency && <CircleAlert className="size-3 shrink-0" aria-hidden="true" />}
                                                      {typeLabel(row.procurement_type)}
                                                  </TypeBadge>
                                              </td>
                                              <td className="whitespace-nowrap">
                                                  <StatusPill
                                                      label={row.status_label}
                                                      tone={row.status_tone}
                                                      openQuery={row.has_open_query}
                                                      resubmitted={row.resubmitted}
                                                      inColumn
                                                  />
                                              </td>
                                              <td className="text-right whitespace-nowrap tabular-nums">{formatDate(row.submitted_at)}</td>
                                          </tr>
                                      ))}
                            </tbody>
                        </table>
                    </div>

                    {/* Below md: stacked list rows; the reference link covers each row (rowLink). */}
                    <ul className="list md:hidden" aria-busy={loading}>
                        {loading
                            ? Array.from({ length: 5 }, (_, r) => (
                                  <li key={r} className="list-row">
                                      <div className="list-col-grow flex flex-col gap-2">
                                          <div className="skeleton h-4 w-2/5" />
                                          <div className="skeleton h-4 w-4/5" />
                                          <div className="skeleton h-3 w-1/3" />
                                      </div>
                                  </li>
                              ))
                            : rows.map((row) => (
                                  <li key={row.id} className="list-row hover:bg-selected focus-within:bg-selected relative transition-colors">
                                      <div className="list-col-grow min-w-0 space-y-1">
                                          <Link
                                              href={route('cases.show', row.url_key)}
                                              className={cn('text-primary block font-mono text-sm font-semibold', rowLink)}
                                          >
                                              {row.reference_no ?? '—'}
                                          </Link>
                                          <span className="text-base-content block truncate text-base font-bold">{row.item_description ?? '—'}</span>
                                          <ExpiryFlag flag={row.expiry_flag} />
                                          <span className="text-base-content/80 block text-xs">
                                              {row.holder_label ?? '—'} ·{' '}
                                              <span className="tabular-nums">
                                                  {row.days_since_submitted === null
                                                      ? '—'
                                                      : `${row.days_since_submitted} ${row.days_since_submitted === 1 ? 'day' : 'days'}`}
                                              </span>
                                          </span>
                                      </div>
                                      <StatusPill
                                          label={row.status_label}
                                          tone={row.status_tone}
                                          openQuery={row.has_open_query}
                                          resubmitted={row.resubmitted}
                                          inColumn
                                      />
                                      <PriorityBadge priority={row.priority} className="badge-sm" />
                                  </li>
                              ))}
                    </ul>
                </>
            )}

            {page.total > 0 && (
                <PageNumbers
                    label="Case list pages"
                    from={page.from}
                    to={page.to}
                    total={page.total}
                    current={page.current_page}
                    last={page.last_page}
                    prevUrl={page.prev_page_url}
                    nextUrl={page.next_page_url}
                />
            )}
        </div>
    );
}
