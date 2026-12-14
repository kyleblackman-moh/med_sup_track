import { PageContent, PageHeader } from '@/components/page-header';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { CircleCheck, FilterX, Info, Lock, Minus, Search, UserPlus, UsersRound } from 'lucide-react';
import { useMemo, useState } from 'react';

interface RoleColumn {
    value: string;
    label: string;
    description: string;
    vendor: boolean;
    members: number;
    active_members: number;
    users_url: string;
}

interface PermissionRow {
    name: string;
    label: string;
    roles: string[];
}

interface PermissionGroup {
    name: string;
    permissions: PermissionRow[];
}

interface Props {
    roles: RoleColumn[];
    groups: PermissionGroup[];
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'IT Admin', href: '/admin' },
    { title: 'Roles & Permissions', href: '/admin/roles' },
];

/**
 * Kyle, 2026-12-03: Admin > Roles & Permissions. Read-only matrix of what each
 * role may do, the roles in the order a case travels (vendor, CMO's Office,
 * Technocrats, CAB, Legal, PS, then ICT). Each column heading shows how many
 * accounts hold the role and opens Users filtered to it. "Show" narrows the
 * matrix to one role (and on phones replaces the wide table with that role's
 * column); the search narrows the rows. Roles are given in Admin > Users.
 */
export default function AdminRolesIndex({ roles, groups }: Props) {
    const [query, setQuery] = useState('');
    const [focus, setFocus] = useState('');
    // Kyle, 2026-12-13: narrow the rows to one category (a permission group).
    const [category, setCategory] = useState('');

    const shown = focus === '' ? roles : roles.filter((r) => r.value === focus);
    const focused = roles.find((r) => r.value === focus);

    const visibleGroups = useMemo(() => {
        const q = query.trim().toLowerCase();
        return groups
            .filter((g) => category === '' || g.name === category)
            .map((g) => ({
                ...g,
                permissions: g.permissions.filter((p) => q === '' || p.label.toLowerCase().includes(q) || p.name.includes(q)),
            }))
            .filter((g) => g.permissions.length > 0);
    }, [groups, query, category]);

    const columns = shown.length + 1;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Roles & Permissions" />

            <PageContent>
                <PageHeader
                    title="Roles & Permissions"
                    subtitle={
                        <span className="mt-1 flex flex-wrap items-center gap-2">
                            <span className="badge badge-ghost badge-sm capitalize tabular-nums">
                                {roles.length} Roles · {groups.reduce((n, g) => n + g.permissions.length, 0)} Permissions
                            </span>
                            <span className="badge badge-soft badge-info badge-sm capitalize">
                                <Lock className="size-3.5" aria-hidden="true" />
                                System-Defined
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

                <div role="note" className="alert alert-soft alert-info border-info border-0 border-l-4 text-sm">
                    <Info className="size-4 shrink-0" aria-hidden="true" />
                    <span>
                        Each role&apos;s permissions are fixed by the system, so every account with the same role can do the same things. To give
                        someone a role, or the ICT Super Admin role, go to Users, open the person (or use Manage) and tick their roles under Change
                        Role, or create a new user.
                    </span>
                </div>

                <section aria-label="Filter the matrix" className="card bg-base-100 border-base-300 border">
                    <div className="card-body grid items-end gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4">
                        <fieldset className="fieldset py-0">
                            <label htmlFor="permission-search" className="label text-base-content text-sm font-medium capitalize">
                                Find A Permission
                            </label>
                            <label className="input input-sm w-full">
                                <Search className="size-4 opacity-60" aria-hidden="true" />
                                <input
                                    id="permission-search"
                                    type="search"
                                    className="grow"
                                    placeholder="Name or key, e.g. reset MFA"
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                />
                            </label>
                        </fieldset>
                        <fieldset className="fieldset py-0">
                            <label htmlFor="role-focus" className="label text-base-content text-sm font-medium capitalize">
                                Show Role
                            </label>
                            <select id="role-focus" className="select select-sm w-full" value={focus} onChange={(e) => setFocus(e.target.value)}>
                                <option value="">All Roles</option>
                                {roles.map((r) => (
                                    <option key={r.value} value={r.value}>
                                        {r.label}
                                    </option>
                                ))}
                            </select>
                        </fieldset>
                        <fieldset className="fieldset py-0">
                            <label htmlFor="permission-category" className="label text-base-content text-sm font-medium capitalize">
                                Category
                            </label>
                            <select
                                id="permission-category"
                                className="select select-sm w-full"
                                value={category}
                                onChange={(e) => setCategory(e.target.value)}
                            >
                                <option value="">All Categories</option>
                                {groups.map((g) => (
                                    <option key={g.name} value={g.name}>
                                        {g.name}
                                    </option>
                                ))}
                            </select>
                        </fieldset>
                        <button
                            type="button"
                            className="btn btn-sm w-full capitalize"
                            disabled={query === '' && focus === '' && category === ''}
                            onClick={() => {
                                setQuery('');
                                setFocus('');
                                setCategory('');
                            }}
                        >
                            <FilterX className="size-4" aria-hidden="true" />
                            Reset Filters
                        </button>
                    </div>
                </section>

                {focused && (
                    <section
                        aria-labelledby="focused-role"
                        className="border-base-300 bg-base-100 rounded-box flex flex-col gap-2 border p-4 sm:flex-row sm:items-center"
                    >
                        <div className="min-w-0 grow">
                            <h2 id="focused-role" className="font-semibold capitalize">
                                {focused.label}
                                <span className="badge badge-ghost badge-sm ml-2 align-middle">
                                    {focused.vendor ? 'Vendor account' : 'Staff account'}
                                </span>
                            </h2>
                            <p className="text-base-content/70 text-sm">{focused.description}</p>
                        </div>
                        <Link href={focused.users_url} className="btn btn-sm capitalize">
                            <UsersRound className="size-4" aria-hidden="true" />
                            <span className="tabular-nums">{focused.members}</span> {focused.members === 1 ? 'Account' : 'Accounts'}
                        </Link>
                    </section>
                )}

                <div className="border-base-300 bg-base-100 rounded-box max-w-full min-w-0 overflow-x-auto border">
                    <table className="table-sm table-pin-cols table">
                        <caption className="sr-only">Permissions held by each role. A tick means the role holds the permission.</caption>
                        <thead>
                            <tr>
                                <th scope="col" className="bg-base-100 min-w-56 align-bottom capitalize">
                                    Permission
                                </th>
                                {shown.map((r) => (
                                    // A td, not a th: table-pin-cols pins every th to the left (daisyUI); role keeps it a column header.
                                    <td key={r.value} role="columnheader" className="min-w-28 align-bottom">
                                        <div className="flex flex-col gap-1">
                                            <span className="text-base-content font-semibold capitalize">{r.label}</span>
                                            <Link
                                                href={r.users_url}
                                                className="link link-hover text-base-content/70 text-xs tabular-nums"
                                                aria-label={`${r.members} ${r.members === 1 ? 'account' : 'accounts'} with the ${r.label} role (${r.active_members} active)`}
                                                title={r.description}
                                            >
                                                {r.members} {r.members === 1 ? 'account' : 'accounts'}
                                            </Link>
                                        </div>
                                    </td>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {visibleGroups.length === 0 && (
                                <tr>
                                    <td colSpan={columns} className="text-base-content/70 py-8 text-center">
                                        No permission matches these filters.{' '}
                                        <button
                                            type="button"
                                            className="link"
                                            onClick={() => {
                                                setQuery('');
                                                setCategory('');
                                            }}
                                        >
                                            Clear the search
                                        </button>
                                    </td>
                                </tr>
                            )}
                            {visibleGroups.map((g) => (
                                <GroupRows key={g.name} group={g} roles={shown} columns={columns} />
                            ))}
                        </tbody>
                    </table>
                </div>

                <p className="text-base-content/70 flex items-center gap-2 text-sm">
                    <UserPlus className="size-4" aria-hidden="true" />A staff account can hold several roles and gets all of their permissions
                    together. Changing roles signs the person out; they have the new permissions from their next sign-in.
                </p>
            </PageContent>
        </AppLayout>
    );
}

function GroupRows({ group, roles, columns }: { group: PermissionGroup; roles: RoleColumn[]; columns: number }) {
    return (
        <>
            <tr className="bg-base-200 border-base-300 border-y">
                <th scope="colgroup" colSpan={columns} className="bg-base-200 text-base-content text-sm font-semibold capitalize">
                    {group.name}
                </th>
            </tr>
            {group.permissions.map((p) => (
                <tr key={p.name} className="hover:bg-base-200 group">
                    <th scope="row" className="bg-base-100 group-hover:bg-base-200 font-normal">
                        <span className="block">{p.label}</span>
                        <span className="text-base-content/60 font-mono text-xs">{p.name}</span>
                    </th>
                    {roles.map((r) => {
                        const held = p.roles.includes(r.value);
                        return (
                            <td key={r.value} className={cn(held ? 'text-success' : 'text-base-content/30')}>
                                {held ? <CircleCheck className="size-5" aria-hidden="true" /> : <Minus className="size-4" aria-hidden="true" />}
                                <span className="sr-only">{held ? `${r.label}: yes` : `${r.label}: no`}</span>
                            </td>
                        );
                    })}
                </tr>
            ))}
        </>
    );
}
