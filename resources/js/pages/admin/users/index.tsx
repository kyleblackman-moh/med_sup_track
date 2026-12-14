import { CreateTestAccountDialog, type TestAccountForm } from '@/components/admin/users/create-test-account-dialog';
import { ManageDrawer } from '@/components/admin/users/manage-drawer';
import {
    NO_USER_FILTERS,
    type AdminUserFilters,
    type AdminUserOptions,
    type AdminUserPage,
    type AdminUserSummary,
    type ManagedUser,
} from '@/components/admin/users/types';
import { hasActiveUserFilters, UserFilters } from '@/components/admin/users/user-filters';
import { UserTable } from '@/components/admin/users/user-table';
import { PageContent, PageHeader } from '@/components/page-header';
import { FlashMessages } from '@/components/requests/flash-messages';
import { useListLoading } from '@/hooks/use-list-loading';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ShieldAlert, UserPlus, Users } from 'lucide-react';
import { useCallback } from 'react';

interface Props {
    users: AdminUserPage;
    filters: AdminUserFilters;
    options: AdminUserOptions;
    abilities: { create: boolean };
    summary: AdminUserSummary;
    /** Kyle, 2026-12-13: the Manage drawer's user (?manage=), else null. */
    managed: ManagedUser | null;
    /** Kyle, 2026-12-14: Create Test Account; null on the live server. */
    test_account_form: TestAccountForm | null;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'IT Admin', href: '/admin' },
    { title: 'Users', href: '/admin/users' },
];

/** IT-ADMIN: Admin > Users. Search, filters and paging are server-side and live in the URL. */
export default function AdminUsersIndex({ users, filters, options, abilities, summary, managed, test_account_form: testAccountForm }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    // Kyle, 2026-12-14: skeleton rows only on a slow reload, so quick filtering does not flash.
    const loading = useListLoading(route('admin.users.index'), ['managed']);

    // Any change returns to page 1; empty values stay out of the URL.
    const visit = useCallback(
        (changes: Partial<AdminUserFilters>) => {
            const query = Object.fromEntries(Object.entries({ ...filters, ...changes }).filter(([, value]) => value !== ''));
            router.get(route('admin.users.index'), query, { preserveState: true, preserveScroll: true, replace: true, showProgress: false });
        },
        [filters],
    );

    // Kyle, 2026-12-13: Manage opens the drawer through the server (?manage=, only the drawer's data).
    const manage = (id: number | null) => {
        const url = new URL(window.location.href);
        if (id === null) url.searchParams.delete('manage');
        else url.searchParams.set('manage', String(id));
        router.get(url.pathname + url.search, {}, { only: ['managed'], preserveState: true, preserveScroll: true, replace: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Users" />

            <PageContent>
                <PageHeader
                    title="Users"
                    subtitle={
                        <span className="mt-1 flex flex-wrap items-center gap-2" aria-live="polite">
                            <span className="badge badge-ghost badge-sm capitalize tabular-nums">
                                <Users className="size-3.5" aria-hidden="true" />
                                {summary.accounts} {summary.accounts === 1 ? 'Account' : 'Accounts'}
                            </span>
                            {summary.mfa_missing > 0 && (
                                <button
                                    type="button"
                                    className="badge badge-soft badge-warning badge-sm cursor-pointer capitalize tabular-nums"
                                    onClick={() => visit({ mfa: 'no' })}
                                    aria-label={`${summary.mfa_missing} Super Admins without an authenticator app: show them`}
                                >
                                    <ShieldAlert className="size-3.5" aria-hidden="true" />
                                    {summary.mfa_missing} Authenticator Not Set Up
                                </button>
                            )}
                            {users.total !== summary.accounts && (
                                <span className="text-base-content/70 text-helper capitalize tabular-nums">{users.total} Shown</span>
                            )}
                        </span>
                    }
                    actions={
                        <>
                            {testAccountForm && <CreateTestAccountDialog form={testAccountForm} />}
                            {abilities.create && (
                                <Link href={route('admin.users.create')} className="btn btn-primary btn-sm capitalize">
                                    <UserPlus className="size-4" aria-hidden="true" />
                                    New User
                                </Link>
                            )}
                        </>
                    }
                />

                <FlashMessages />

                <UserFilters filters={filters} options={options} errors={errors} onChange={visit} />

                <UserTable
                    page={users}
                    loading={loading}
                    filtersActive={hasActiveUserFilters(filters)}
                    onClearFilters={() => visit(NO_USER_FILTERS)}
                    onManage={manage}
                />

                <ManageDrawer managed={managed} onClose={() => manage(null)} />
            </PageContent>
        </AppLayout>
    );
}
