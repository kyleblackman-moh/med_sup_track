import { type TestRole, TestRolesPanel } from '@/components/admin/roles/test-roles-panel';
import { ReasonDialog } from '@/components/admin/users/reason-dialog';
import { PageContent, PageHeader } from '@/components/page-header';
import { FlashMessages } from '@/components/requests/flash-messages';
import { StatusPill } from '@/components/ui/status-pill';
import { useListLoading } from '@/hooks/use-list-loading';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type StatusTone } from '@/types/cases';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, CircleAlert, Info, Search, UserRoundX, UsersRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

interface RoleColumn {
    value: string;
    label: string;
    description: string;
    members: number;
    /** The server allows this viewer to give or take away the role. */
    grantable: boolean;
}

interface UserRow {
    id: number;
    name: string;
    email: string;
    status_label: string;
    status_tone: StatusTone;
    roles: string[];
    /** The server allows this viewer to change this account's roles. */
    editable: boolean;
    self: boolean;
}

interface Props {
    roles: RoleColumn[];
    users: {
        data: UserRow[];
        from: number | null;
        to: number | null;
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: { q: string };
    reason_max: number;
    /** Kyle, 2026-12-14: the Test Roles panel; null on the live server and for anyone but the ICT Super Admin. */
    test_accounts: TestRole[] | null;
}

interface PendingChange {
    user: UserRow;
    role: RoleColumn;
    on: boolean;
    next: string[];
}

const SEARCH_DEBOUNCE_MS = 300;
const SEARCH_MIN_CHARS = 2;

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'IT Admin', href: '/admin' },
    { title: 'Roles & Permissions', href: '/admin/roles' },
];

/**
 * Kyle, 2026-12-14: Admin > Roles & Permissions assigns roles. One row per
 * staff account, one column per staff role (CMO, CMO Registry, Technocrat…),
 * a tick box in each cell. A tick gives the role, an untick takes it away:
 * both ask for a reason, then the server saves (UserController::updateRole),
 * signs the person out and emails them. The server says which rows and
 * columns this viewer may change; the rest are read-only. An account keeps
 * at least one role, and nobody changes their own.
 */
export default function AdminRolesIndex({ roles, users, filters, reason_max: reasonMax, test_accounts: testAccounts }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [pending, setPending] = useState<PendingChange | null>(null);
    const [search, setSearch] = useState(filters.q);
    const loading = useListLoading(route('admin.roles.index'));

    // The search last sent: a result arriving while the user keeps typing never puts an older search back.
    const sent = useRef(filters.q);
    useEffect(() => {
        if (filters.q === sent.current) return;
        sent.current = filters.q;
        setSearch(filters.q);
    }, [filters.q]);

    useEffect(() => {
        const value = search.trim();
        if (value === sent.current || (value.length > 0 && value.length < SEARCH_MIN_CHARS)) return;
        const timer = window.setTimeout(() => {
            sent.current = value;
            router.get(route('admin.roles.index'), value === '' ? {} : { q: value }, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                showProgress: false,
            });
        }, SEARCH_DEBOUNCE_MS);
        return () => window.clearTimeout(timer);
    }, [search]);

    const labelsOf = (values: string[]) => values.map((v) => roles.find((r) => r.value === v)?.label ?? v).join(', ') || 'No role';
    const roleError = errors.roles ?? Object.entries(errors).find(([key]) => key.startsWith('roles.'))?.[1];

    const lockReason = (user: UserRow, role: RoleColumn, on: boolean): string | null => {
        if (user.self) return 'You cannot change your own roles.';
        if (!user.editable) return "You cannot change this account's roles.";
        if (!role.grantable) return `You cannot give or take away ${role.label}.`;
        if (on && user.roles.length === 1) return 'Every account keeps at least one role. Tick the new role first.';
        return null;
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Roles & Permissions" />

            <PageContent>
                <PageHeader
                    title="Roles & Permissions"
                    subtitle={
                        <span className="mt-1 flex flex-wrap items-center gap-2">
                            <span className="badge badge-ghost badge-sm capitalize tabular-nums">
                                {users.total} Staff {users.total === 1 ? 'Account' : 'Accounts'} · {roles.length} Roles
                            </span>
                        </span>
                    }
                    actions={
                        <Link href={route('admin.users.index')} className="btn btn-sm capitalize">
                            <UsersRound className="size-4" aria-hidden="true" />
                            Manage Users
                        </Link>
                    }
                />

                <FlashMessages />

                <div role="note" className="alert alert-soft text-sm">
                    <Info className="size-4 shrink-0" aria-hidden="true" />
                    <span>
                        Tick a box to give that person the role, untick it to take the role away. Each change asks for a reason, signs the person out
                        and emails them; the new roles apply from their next sign-in. Vendor accounts are not listed, as they hold only the vendor
                        role.
                    </span>
                </div>

                {testAccounts && <TestRolesPanel roles={testAccounts} />}

                {roleError && (
                    <div role="alert" className="alert alert-soft alert-error text-sm">
                        <CircleAlert className="size-4 shrink-0" aria-hidden="true" />
                        <span>{roleError}</span>
                    </div>
                )}

                <section aria-label="Staff roles" className="card bg-base-100 border-base-300 min-w-0 border">
                    <div className="border-base-300 flex flex-wrap items-end gap-3 border-b p-4">
                        <div className="grid w-full gap-1 sm:max-w-sm">
                            <label htmlFor="role-grid-search" className="label text-helper capitalize">
                                Find A Person
                            </label>
                            <label className="input input-sm w-full">
                                <Search className="size-4 opacity-60" aria-hidden="true" />
                                <input
                                    id="role-grid-search"
                                    type="search"
                                    className="grow"
                                    placeholder="Name or email"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    aria-invalid={errors.q ? true : undefined}
                                    aria-describedby={errors.q ? 'role-grid-search-error' : undefined}
                                />
                            </label>
                            {errors.q && (
                                <p id="role-grid-search-error" className="text-error text-helper">
                                    {errors.q}
                                </p>
                            )}
                        </div>
                    </div>

                    {users.data.length === 0 ? (
                        <div className="text-base-content/70 flex flex-col items-center gap-2 px-4 py-12 text-center text-sm">
                            <UserRoundX className="size-6 opacity-60" aria-hidden="true" />
                            <p>{filters.q ? `No staff account matches "${filters.q}".` : 'There are no staff accounts yet.'}</p>
                        </div>
                    ) : (
                        <div
                            className={cn('max-w-full overflow-x-auto motion-safe:transition-opacity', loading && 'opacity-60')}
                            aria-busy={loading || undefined}
                        >
                            <table className="table-sm table-pin-cols table">
                                <caption className="sr-only">
                                    Staff accounts and their roles. A ticked box means the person holds the role; change a box to give or take away
                                    the role.
                                </caption>
                                <thead>
                                    <tr>
                                        <th scope="col" className="bg-base-100 min-w-56 align-bottom capitalize">
                                            Person
                                        </th>
                                        {roles.map((r) => (
                                            // A td, not a th: table-pin-cols pins every th (daisyUI); role keeps it a column header.
                                            <td key={r.value} role="columnheader" className="min-w-28 text-center align-bottom" title={r.description}>
                                                <span className="block text-xs font-semibold capitalize">{r.label}</span>
                                                <span className="text-base-content/60 text-helper block tabular-nums">
                                                    {r.members} {r.members === 1 ? 'Holder' : 'Holders'}
                                                </span>
                                            </td>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody>
                                    {users.data.map((u) => (
                                        <tr key={u.id} className="hover:bg-base-200">
                                            <th scope="row" className="bg-base-100 font-normal">
                                                <span className="flex flex-col gap-1">
                                                    <Link href={route('admin.users.show', u.id)} className="link link-hover font-medium">
                                                        {u.name}
                                                        {u.self && <span className="text-base-content/60 font-normal"> (You)</span>}
                                                    </Link>
                                                    <span className="text-base-content/70 text-helper break-all">{u.email}</span>
                                                    <StatusPill label={u.status_label} tone={u.status_tone} className="w-fit" />
                                                </span>
                                            </th>
                                            {roles.map((r) => {
                                                const on = u.roles.includes(r.value);
                                                const locked = lockReason(u, r, on);
                                                return (
                                                    <td key={r.value} className="text-center">
                                                        <input
                                                            type="checkbox"
                                                            className="checkbox checkbox-primary checkbox-sm"
                                                            checked={on}
                                                            disabled={locked !== null}
                                                            title={locked ?? undefined}
                                                            aria-label={`${r.label} for ${u.name}`}
                                                            onChange={(e) =>
                                                                setPending({
                                                                    user: u,
                                                                    role: r,
                                                                    on: e.target.checked,
                                                                    next: e.target.checked
                                                                        ? [...u.roles, r.value].sort()
                                                                        : u.roles.filter((v) => v !== r.value).sort(),
                                                                })
                                                            }
                                                        />
                                                    </td>
                                                );
                                            })}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {users.total > 0 && (
                        <nav
                            aria-label="Staff account pages"
                            className="border-base-300 flex items-center justify-between gap-3 border-t px-4 py-2.5 text-sm"
                        >
                            <span className="text-base-content/70 tabular-nums">
                                Showing {users.from}–{users.to} of {users.total}
                            </span>
                            <div className="join">
                                <PageLink href={users.prev_page_url} label="Previous" icon="prev" />
                                <PageLink href={users.next_page_url} label="Next" icon="next" />
                            </div>
                        </nav>
                    )}
                </section>

                <ReasonDialog
                    key={pending ? `${pending.user.id}-${pending.role.value}-${pending.on}` : 'none'}
                    open={pending !== null}
                    onClose={() => setPending(null)}
                    title={
                        pending
                            ? pending.on
                                ? `Give ${pending.user.name} the ${pending.role.label} role?`
                                : `Take ${pending.role.label} from ${pending.user.name}?`
                            : ''
                    }
                    description={
                        pending && (
                            <>
                                Their roles go from <span className="font-medium">{labelsOf([...pending.user.roles].sort())}</span> to{' '}
                                <span className="font-medium">{labelsOf(pending.next)}</span>.
                            </>
                        )
                    }
                    warning="They are signed out of every session now and have the new roles from their next sign-in."
                    action={{
                        route: 'admin.users.role',
                        userId: pending?.user.id ?? 0,
                        method: 'put',
                        extra: { roles: pending?.next ?? [], return: 'roles' },
                    }}
                    confirmLabel={pending?.on ? 'Give Role' : 'Take Away Role'}
                    busyLabel="Saving…"
                    reasonMax={reasonMax}
                    reasonRequired
                    destructive={pending !== null && !pending.on}
                />
            </PageContent>
        </AppLayout>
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
