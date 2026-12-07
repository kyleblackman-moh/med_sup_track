import { PageContent, PageHeader } from '@/components/page-header';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { Check, Info, Minus, Search, UserPlus, UsersRound } from 'lucide-react';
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

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Roles & Permissions', href: '/admin/roles' }];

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

    const shown = focus === '' ? roles : roles.filter((r) => r.value === focus);
    const focused = roles.find((r) => r.value === focus);

    const visibleGroups = useMemo(() => {
        const q = query.trim().toLowerCase();
        return groups
            .map((g) => ({
                ...g,
                permissions: g.permissions.filter((p) => q === '' || p.label.toLowerCase().includes(q) || p.name.includes(q)),
            }))
            .filter((g) => g.permissions.length > 0);
    }, [groups, query]);

    const columns = shown.length + 1;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Roles & Permissions" />

            <PageContent>
                <PageHeader
                    title="Roles & Permissions"
                    subtitle={
                        <span className="capitalize tabular-nums">
                            {roles.length} roles · {groups.reduce((n, g) => n + g.permissions.length, 0)} permissions
                        </span>
                    }
                    actions={
                        <Link href={route('admin.users.index')} className="btn btn-sm capitalize">
                            <UsersRound className="size-4" aria-hidden="true" />
                            Manage Users
                        </Link>
                    }
                />

                <div role="note" className="alert alert-soft alert-info text-sm">
                    <Info className="size-4 shrink-0" aria-hidden="true" />
                    <span>
                        Each role&apos;s permissions are fixed by the system, so every account with the same role can do the same things. To give
                        someone a role, or the ICT Super Admin role, open the person in Users and use Change Role, or create a new user.
                    </span>
                </div>

                <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <fieldset className="fieldset py-0 sm:w-72">
                        <label htmlFor="permission-search" className="label text-base-content text-sm font-medium capitalize">
                            Find a Permission
                        </label>
                        <label className="input input-sm w-full">
                            <Search className="size-4 opacity-60" aria-hidden="true" />
                            <input
                                id="permission-search"
                                type="search"
                                className="grow"
                                placeholder="For example reset MFA"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                            />
                        </label>
                    </fieldset>
                    <fieldset className="fieldset py-0 sm:w-64">
                        <label htmlFor="role-focus" className="label text-base-content text-sm font-medium capitalize">
                            Show
                        </label>
                        <select id="role-focus" className="select select-sm w-full" value={focus} onChange={(e) => setFocus(e.target.value)}>
                            <option value="">All roles</option>
                            {roles.map((r) => (
                                <option key={r.value} value={r.value}>
                                    {r.label}
                                </option>
                            ))}
                        </select>
                    </fieldset>
                </div>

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
                                        No permission matches &ldquo;{query.trim()}&rdquo;.{' '}
                                        <button type="button" className="link" onClick={() => setQuery('')}>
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
                    <UserPlus className="size-4" aria-hidden="true" />
                    New accounts get one role. Changing a role signs the person out; they have the new permissions from their next sign-in.
                </p>
            </PageContent>
        </AppLayout>
    );
}

function GroupRows({ group, roles, columns }: { group: PermissionGroup; roles: RoleColumn[]; columns: number }) {
    return (
        <>
            <tr className="bg-base-200">
                <th scope="colgroup" colSpan={columns} className="bg-base-200 text-base-content/80 text-xs font-semibold capitalize">
                    {group.name}
                </th>
            </tr>
            {group.permissions.map((p) => (
                <tr key={p.name} className="hover:bg-base-200/60">
                    <th scope="row" className="bg-base-100 font-normal">
                        <span className="block">{p.label}</span>
                        <span className="text-base-content/60 font-mono text-xs">{p.name}</span>
                    </th>
                    {roles.map((r) => {
                        const held = p.roles.includes(r.value);
                        return (
                            <td key={r.value} className={cn(held ? 'text-success' : 'text-base-content/30')}>
                                {held ? <Check className="size-4" aria-hidden="true" /> : <Minus className="size-4" aria-hidden="true" />}
                                <span className="sr-only">{held ? `${r.label}: yes` : `${r.label}: no`}</span>
                            </td>
                        );
                    })}
                </tr>
            ))}
        </>
    );
}
