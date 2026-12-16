import { Skeleton } from '@/components/ui/skeleton';
import { StatusPill } from '@/components/ui/status-pill';
import { rowLink } from '@/lib/row-link';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, FilterX, Settings2, Users } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { type AdminUserPage } from './types';

interface Props {
    page: AdminUserPage;
    loading: boolean;
    filtersActive: boolean;
    onClearFilters: () => void;
    /** Kyle, 2026-12-14: tick boxes for Delete Permanently (the server sends bulk_erase off the live system). */
    selectable: boolean;
    selected: number[];
    onSelect: (ids: number[], on: boolean) => void;
}

/** "Dev Cmo Registry" → "DC": the first letters of the first two words, for the avatar. */
export function initials(name: string): string {
    return (
        name
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((word) => word[0]?.toUpperCase())
            .join('') || '?'
    );
}

// Kyle, 2026-12-13 (design.md 6a): one combined User cell, a Manage action at the end.
const dataColumns = [
    { key: 'user', label: 'User' },
    { key: 'type', label: 'Type' },
    { key: 'org', label: 'Organisation' },
    { key: 'role', label: 'Role' },
    { key: 'status', label: 'Status' },
    { key: 'mfa', label: 'MFA' },
    { key: 'last', label: 'Last Sign-In' },
    { key: 'action', label: 'Actions' },
];

/**
 * IT-ADMIN: the Users list. Every value, label and tone is server-made
 * (UserView::row). The name link is stretched over the row (rowLink); no
 * onClick on rows. Below md the rows become stacked cards.
 */
export function UserTable({ page, loading, filtersActive, onClearFilters, selectable, selected, onSelect }: Props) {
    const rows = page.data;
    const columns = selectable ? [{ key: 'select', label: 'Select' }, ...dataColumns] : dataColumns;
    const erasable = rows.filter((r) => r.erasable).map((r) => r.id);
    const chosen = erasable.filter((id) => selected.includes(id)).length;
    const allRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (allRef.current) allRef.current.indeterminate = chosen > 0 && chosen < erasable.length;
    }, [chosen, erasable.length]);

    const tick = (row: (typeof rows)[number], extra = '') =>
        row.erasable ? (
            <label className="relative z-10 inline-flex">
                <span className="sr-only">Select {row.name}</span>
                <input
                    type="checkbox"
                    className={cn('checkbox checkbox-sm rounded-none', extra)}
                    checked={selected.includes(row.id)}
                    onChange={(e) => onSelect([row.id], e.target.checked)}
                />
            </label>
        ) : null;

    return (
        <section aria-label="Users" className="card bg-base-100 border-base-300 min-w-0 border">
            {!loading && rows.length === 0 ? (
                <div className="text-base-content/70 flex flex-col items-center gap-3 px-6 py-14 text-center text-sm">
                    <Users className="text-base-content/40 size-6" aria-hidden="true" />
                    <p>{filtersActive ? 'No users match these filters.' : 'No users yet.'}</p>
                    {filtersActive && (
                        <button type="button" className="btn btn-ghost btn-sm capitalize" onClick={onClearFilters}>
                            <FilterX className="size-4" aria-hidden="true" />
                            Clear Filters
                        </button>
                    )}
                </div>
            ) : (
                <>
                    <div className="hidden max-w-full overflow-x-auto md:block" aria-busy={loading}>
                        <table className="table-sm table">
                            <caption className="sr-only">Users. Each row links to the user&apos;s details.</caption>
                            <thead>
                                <tr>
                                    {columns.map((col) => (
                                        <th
                                            key={col.key}
                                            scope="col"
                                            className={cn('whitespace-nowrap capitalize', col.key === 'action' && 'text-right')}
                                        >
                                            {col.key === 'select' ? (
                                                <label className="inline-flex">
                                                    <span className="sr-only">Select every account on this page that can be deleted</span>
                                                    <input
                                                        ref={allRef}
                                                        type="checkbox"
                                                        className="checkbox checkbox-sm rounded-none"
                                                        checked={erasable.length > 0 && chosen === erasable.length}
                                                        disabled={erasable.length === 0}
                                                        onChange={(e) => onSelect(erasable, e.target.checked)}
                                                    />
                                                </label>
                                            ) : col.key === 'action' ? (
                                                <span className="sr-only">{col.label}</span>
                                            ) : (
                                                col.label
                                            )}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {loading
                                    ? Array.from({ length: 5 }, (_, r) => (
                                          <tr key={r}>
                                              {columns.map((col) => (
                                                  <td key={col.key}>
                                                      <Skeleton className="h-4 w-full min-w-12" />
                                                  </td>
                                              ))}
                                          </tr>
                                      ))
                                    : rows.map((row) => (
                                          <tr key={row.id} className="hover:bg-base-200 focus-within:bg-base-200 relative">
                                              {selectable && <td className="w-10">{tick(row)}</td>}
                                              <td>
                                                  <div className="flex min-w-0 items-center gap-3">
                                                      <div className="avatar avatar-placeholder shrink-0">
                                                          <div className="bg-base-300 text-base-content w-8 rounded-full">
                                                              <span className="text-xs font-semibold" aria-hidden="true">
                                                                  {initials(row.name)}
                                                              </span>
                                                          </div>
                                                      </div>
                                                      <div className="min-w-0">
                                                          <Link
                                                              href={route('admin.users.show', row.id)}
                                                              className={cn('block truncate font-semibold whitespace-nowrap', rowLink)}
                                                          >
                                                              {row.name}
                                                          </Link>
                                                          <span
                                                              className="text-base-content/70 block max-w-64 truncate font-mono text-xs"
                                                              title={row.email}
                                                          >
                                                              {row.email}
                                                          </span>
                                                      </div>
                                                  </div>
                                              </td>
                                              <td>
                                                  <span className="badge badge-ghost badge-sm">{row.type}</span>
                                              </td>
                                              <td className="whitespace-nowrap">{row.organisation}</td>
                                              <td className="whitespace-nowrap">{row.role}</td>
                                              <td>
                                                  <StatusPill label={row.status_label} tone={row.status_tone} inColumn />
                                              </td>
                                              <td>
                                                  <StatusPill label={row.mfa_label} tone={row.mfa_tone} inColumn />
                                              </td>
                                              <td className="whitespace-nowrap tabular-nums">{row.last_sign_in}</td>
                                              <td className="text-right">
                                                  {/* Kyle, 2026-12-14: Manage opens the user page. Above the stretched row link. */}
                                                  <Link
                                                      href={route('admin.users.show', row.id)}
                                                      className="btn btn-ghost btn-sm relative z-10 capitalize"
                                                      aria-label={`Manage ${row.name}`}
                                                  >
                                                      <Settings2 className="size-4" aria-hidden="true" />
                                                      Manage
                                                  </Link>
                                              </td>
                                          </tr>
                                      ))}
                            </tbody>
                        </table>
                    </div>

                    <ul className="divide-base-300 divide-y md:hidden" aria-busy={loading}>
                        {loading
                            ? Array.from({ length: 5 }, (_, r) => (
                                  <li key={r} className="space-y-2 p-4">
                                      <Skeleton className="h-4 w-2/5" />
                                      <Skeleton className="h-4 w-4/5" />
                                  </li>
                              ))
                            : rows.map((row) => (
                                  <li key={row.id}>
                                      <Link
                                          href={route('admin.users.show', row.id)}
                                          className="hover:bg-base-200 focus-visible:bg-base-200 block space-y-1 p-4 outline-none focus-visible:ring-2 focus-visible:ring-inset"
                                      >
                                          <span className="flex items-center justify-between gap-2">
                                              <span className="truncate font-semibold">{row.name}</span>
                                              <StatusPill label={row.status_label} tone={row.status_tone} />
                                          </span>
                                          <span className="block truncate font-mono text-xs">{row.email}</span>
                                          <span className="text-base-content/70 text-helper flex flex-wrap items-center gap-x-2 gap-y-1">
                                              <span>
                                                  {row.type} · {row.role} · {row.organisation}
                                              </span>
                                              <span>MFA: {row.mfa_label}</span>
                                          </span>
                                      </Link>
                                      <div className="flex items-center justify-between gap-2 px-4 pb-3">
                                          <span>{selectable && tick(row)}</span>
                                          <Link
                                              href={route('admin.users.show', row.id)}
                                              className="btn btn-ghost btn-sm capitalize"
                                              aria-label={`Manage ${row.name}`}
                                          >
                                              <Settings2 className="size-4" aria-hidden="true" />
                                              Manage
                                          </Link>
                                      </div>
                                  </li>
                              ))}
                    </ul>
                </>
            )}

            {page.total > 0 && (
                <nav aria-label="User list pages" className="border-base-300 flex items-center justify-between gap-3 border-t px-4 py-2.5 text-sm">
                    <span className="text-base-content/70 tabular-nums">
                        Showing {page.from}–{page.to} of {page.total}
                    </span>
                    <div className="join">
                        <PageLink href={page.prev_page_url} label="Previous" icon="prev" />
                        <PageLink href={page.next_page_url} label="Next" icon="next" />
                    </div>
                </nav>
            )}
        </section>
    );
}

function PageLink({ href, label, icon }: { href: string | null; label: string; icon: 'prev' | 'next' }) {
    const content = (
        <>
            {icon === 'prev' && <ChevronLeft className="size-4" aria-hidden="true" />}
            {label}
            {icon === 'next' && <ChevronRight className="size-4" aria-hidden="true" />}
        </>
    );

    return href ? (
        <Link href={href} preserveScroll preserveState className="join-item btn btn-sm capitalize">
            {content}
        </Link>
    ) : (
        <button type="button" className="join-item btn btn-sm capitalize" disabled>
            {content}
        </button>
    );
}
