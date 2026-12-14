import { type TestRole, TestRolesPanel } from '@/components/admin/roles/test-roles-panel';
import { initials } from '@/components/admin/users/user-table';
import { PageContent, PageHeader } from '@/components/page-header';
import { FlashMessages } from '@/components/requests/flash-messages';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { LoaderCircle, LogIn } from 'lucide-react';
import { useState } from 'react';

interface Account {
    id: number;
    name: string;
    email: string;
    /** The account's organisation, from the server. */
    organisation: string | null;
    is_test: boolean;
}

interface RoleGroup {
    value: string;
    label: string;
    users: Account[];
}

interface Props {
    /** In the order a request travels: vendor, Registry, CMO, reviewers, Legal, PS, then Auditor. */
    roles: RoleGroup[];
    /** The Test Roles panel; null on the live server and for anyone but the ICT Super Admin. */
    test_accounts: TestRole[] | null;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'IT Admin', href: '/admin' },
    { title: 'Act As', href: '/admin/act-as' },
];

/**
 * Kyle, 2026-12-14: act as any role. Every active account the server lets
 * the ICT Super Admin act as, grouped by role. Act As (POST
 * admin/users/{user}/switch) authorises itself.
 */
export default function AdminActAsIndex({ roles, test_accounts: testAccounts }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [switching, setSwitching] = useState<number | null>(null);
    const total = new Set(roles.flatMap((r) => r.users.map((u) => u.id))).size;

    const actAs = (id: number) =>
        router.post(route('admin.users.switch', id), {}, { onStart: () => setSwitching(id), onFinish: () => setSwitching(null) });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Act As" />
            <PageContent>
                <PageHeader
                    title="Act As"
                    subtitle={
                        <span className="capitalize">
                            {total} {total === 1 ? 'Account' : 'Accounts'} You Can Act As
                        </span>
                    }
                />

                <FlashMessages />

                <p className="text-base-content/70 text-sm">
                    Work as any account below, with everything that account can see and change. Their own profile, password and MFA stay theirs. Use
                    Return To Super Admin at the top of any page to come back.
                </p>

                {errors.switch && (
                    <div role="alert" className="alert alert-soft alert-error text-sm">
                        <span>{errors.switch}</span>
                    </div>
                )}

                {testAccounts && <TestRolesPanel roles={testAccounts} />}

                <section aria-labelledby="act-as-accounts-heading" className="card bg-base-100 border-base-300 min-w-0 border">
                    <h2 id="act-as-accounts-heading" className="sr-only">
                        Accounts By Role
                    </h2>
                    <div className="max-w-full overflow-x-auto">
                        <table className="table-sm table">
                            <thead>
                                <tr>
                                    <th scope="col" className="capitalize">
                                        Account
                                    </th>
                                    <th scope="col" className="capitalize">
                                        Organisation
                                    </th>
                                    <th scope="col" className="text-end capitalize">
                                        <span className="sr-only">Action</span>
                                    </th>
                                </tr>
                            </thead>
                            {roles.map((role, index) => (
                                <tbody key={role.value}>
                                    <tr className="bg-base-200">
                                        <th scope="colgroup" colSpan={3} className="capitalize">
                                            <span className="flex items-baseline gap-2">
                                                <span className="text-base-content/60 font-mono text-xs tabular-nums">
                                                    {String(index + 1).padStart(2, '0')}
                                                </span>
                                                <span className="font-semibold">{role.label}</span>
                                                <span className="text-base-content/60 text-xs font-normal">
                                                    {role.users.length} {role.users.length === 1 ? 'Account' : 'Accounts'}
                                                </span>
                                            </span>
                                        </th>
                                    </tr>
                                    {role.users.length === 0 ? (
                                        <tr>
                                            <td colSpan={3} className="text-base-content/70 text-sm">
                                                No active account has this role. Create one on Users, or with Create Test Accounts above.
                                            </td>
                                        </tr>
                                    ) : (
                                        role.users.map((user) => (
                                            <tr key={user.id}>
                                                <td>
                                                    <div className="flex items-center gap-3">
                                                        <div className="avatar avatar-placeholder">
                                                            <div className="bg-base-300 text-base-content w-8 rounded-full">
                                                                <span className="text-xs" aria-hidden="true">
                                                                    {initials(user.name)}
                                                                </span>
                                                            </div>
                                                        </div>
                                                        <div className="min-w-0">
                                                            <div className="flex flex-wrap items-center gap-2 font-medium">
                                                                {user.name}
                                                                {user.is_test && <span className="badge badge-ghost badge-sm capitalize">Test</span>}
                                                            </div>
                                                            <div className="text-base-content/70 truncate font-mono text-xs">{user.email}</div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td className="text-sm">{user.organisation ?? '—'}</td>
                                                <td className="text-end">
                                                    <button
                                                        type="button"
                                                        className="btn btn-sm capitalize"
                                                        onClick={() => actAs(user.id)}
                                                        disabled={switching !== null}
                                                        aria-label={`Act as ${user.name}, ${role.label}`}
                                                    >
                                                        {switching === user.id ? (
                                                            <LoaderCircle className="size-4 motion-safe:animate-spin" aria-hidden="true" />
                                                        ) : (
                                                            <LogIn className="size-4" aria-hidden="true" />
                                                        )}
                                                        Act As
                                                    </button>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            ))}
                        </table>
                    </div>
                </section>
            </PageContent>
        </AppLayout>
    );
}
