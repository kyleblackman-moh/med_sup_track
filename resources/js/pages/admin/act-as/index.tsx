import { initials } from '@/components/admin/users/user-table';
import InputError from '@/components/input-error';
import { PageContent, PageHeader } from '@/components/page-header';
import { FlashMessages } from '@/components/requests/flash-messages';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { CircleCheck, CircleDashed, LoaderCircle, LogIn, Trash2, TriangleAlert, UserPlus } from 'lucide-react';
import { useRef, useState } from 'react';

interface Account {
    id: number;
    name: string;
    email: string;
    /** The account's organisation, from the server. */
    organisation: string | null;
    is_test: boolean;
}

interface RoleCard {
    value: string;
    label: string;
    /** Who holds the role (Role::description), display only. */
    description: string;
    /** MOH Staff or Vendor. */
    tier: string;
    /** Active accounts the Super Admin may act as; the test account first. */
    users: Account[];
    /** Create & Act As is offered (non-live servers, ICT Super Admin). */
    can_create: boolean;
}

interface Props {
    /** In the order a request travels: vendor, Registry, CMO, reviewers, Legal, PS, then Auditor. */
    roles: RoleCard[];
    /** Test accounts: null on the live server and for anyone but the ICT Super Admin. */
    test_accounts: { created: number } | null;
}

type Show = 'all' | 'ready' | 'missing';
type Confirming = 'create' | 'delete' | null;

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'IT Admin', href: '/admin' },
    { title: 'Act As Role', href: '/admin/act-as' },
];

/**
 * Kyle, 2026-12-15 (his Act As Role design): one card per role, in a two-column grid,
 * with its scope and tier. A Ready role shows its account and Act As Role; a Missing
 * one offers Create & Act As (its test account). Filter All, Ready or Missing. The
 * Acting As bar with Return To Super Admin is on every page (SwitchBanner). Every
 * action authorises itself on the server.
 */
export default function AdminActAsIndex({ roles, test_accounts: testAccounts }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [show, setShow] = useState<Show>('all');
    const [busy, setBusy] = useState<string | null>(null);
    const [confirming, setConfirming] = useState<Confirming>(null);
    const cancelRef = useRef<HTMLButtonElement>(null);

    const ready = roles.filter((r) => r.users.length > 0);
    const missing = roles.filter((r) => r.users.length === 0);
    const shown = show === 'ready' ? ready : show === 'missing' ? missing : roles;
    const creatable = missing.filter((r) => r.can_create).length;

    const options = (key: string) => ({ preserveScroll: true, onStart: () => setBusy(key), onFinish: () => setBusy(null) });
    const actAs = (user: Account) => router.post(route('admin.users.switch', user.id), {}, options(`user-${user.id}`));
    const createAndActAs = (role: RoleCard) => router.post(route('admin.act-as.create', role.value), {}, options(`role-${role.value}`));
    const runConfirmed = () => {
        const done = {
            preserveScroll: true,
            onStart: () => setBusy(confirming),
            onFinish: () => {
                setBusy(null);
                setConfirming(null);
            },
        };
        if (confirming === 'create') router.post(route('admin.roles.test-accounts.store'), {}, done);
        if (confirming === 'delete') router.delete(route('admin.roles.test-accounts.destroy'), done);
    };

    const filters: { key: Show; label: string; count: number }[] = [
        { key: 'all', label: 'All', count: roles.length },
        { key: 'ready', label: 'Ready', count: ready.length },
        { key: 'missing', label: 'Missing', count: missing.length },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Act As Role" />
            <PageContent>
                <PageHeader
                    title="Act As Role"
                    subtitle={
                        <span className="capitalize">
                            {ready.length} Of {roles.length} Roles Ready To Act As
                        </span>
                    }
                    actions={
                        testAccounts &&
                        creatable > 0 && (
                            <button type="button" className="btn btn-sm capitalize" onClick={() => setConfirming('create')} disabled={busy !== null}>
                                <UserPlus className="size-4" aria-hidden="true" />
                                Create Missing Test Accounts
                            </button>
                        )
                    }
                />

                <FlashMessages />

                <p className="text-base-content/70 text-sm">
                    Work as a role, with everything its account can see and change. Its own profile, password and MFA stay its own. Use Return To
                    Super Admin at the top of any page to come back.
                    {testAccounts && ' Test accounts are for this server only, never the live system.'}
                </p>

                {(errors.switch || errors.test_accounts) && (
                    <div role="alert" className="alert alert-soft alert-error text-sm">
                        <TriangleAlert className="size-5" aria-hidden="true" />
                        <span>{errors.switch ?? errors.test_accounts}</span>
                    </div>
                )}

                <div role="radiogroup" aria-label="Show roles" className="join">
                    {filters.map((f) => (
                        <input
                            key={f.key}
                            type="radio"
                            name="act-as-show"
                            className="join-item btn btn-sm capitalize"
                            aria-label={`${f.label} (${f.count})`}
                            checked={show === f.key}
                            onChange={() => setShow(f.key)}
                        />
                    ))}
                </div>

                <section aria-labelledby="act-as-roles-heading">
                    <h2 id="act-as-roles-heading" className="sr-only">
                        Roles
                    </h2>
                    {shown.length === 0 ? (
                        <p className="text-base-content/70 text-sm">
                            {show === 'ready' ? 'No role has an account yet.' : 'Every role has an account.'}
                        </p>
                    ) : (
                        <ul className="grid gap-4 md:grid-cols-2">
                            {shown.map((role) => (
                                <li key={role.value} className="min-w-0">
                                    <RoleCardView
                                        role={role}
                                        busy={busy}
                                        onActAs={actAs}
                                        onCreate={() => createAndActAs(role)}
                                        anyBusy={busy !== null}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                {testAccounts && testAccounts.created > 0 && (
                    <div className="flex justify-end">
                        <button
                            type="button"
                            className="btn btn-sm btn-soft btn-error capitalize"
                            onClick={() => setConfirming('delete')}
                            disabled={busy !== null}
                        >
                            <Trash2 className="size-4" aria-hidden="true" />
                            Delete Test Accounts
                        </button>
                    </div>
                )}
            </PageContent>

            <Dialog open={confirming !== null} onOpenChange={(open) => !open && busy === null && setConfirming(null)}>
                <DialogContent
                    onOpenAutoFocus={(e) => {
                        e.preventDefault();
                        cancelRef.current?.focus();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle className="capitalize">
                            {confirming === 'delete' ? 'Delete Test Accounts?' : 'Create Missing Test Accounts?'}
                        </DialogTitle>
                        <DialogDescription>
                            {confirming === 'delete'
                                ? 'This deletes the test accounts and every case, message and history entry they made, including their audit log entries. Real accounts and their records are not touched.'
                                : 'This adds a test account for every role that does not have one yet, plus a Test Vendor user. Nobody is emailed.'}
                        </DialogDescription>
                    </DialogHeader>

                    {confirming === 'delete' && (
                        <div role="alert" className="alert alert-soft alert-error items-start text-sm">
                            <TriangleAlert className="size-5" aria-hidden="true" />
                            <span>This cannot be undone.</span>
                        </div>
                    )}
                    <InputError message={errors.test_accounts} />

                    <DialogFooter className="gap-2">
                        <button
                            ref={cancelRef}
                            type="button"
                            className="btn btn-sm capitalize"
                            onClick={() => setConfirming(null)}
                            disabled={busy !== null}
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            className={confirming === 'delete' ? 'btn btn-error btn-sm capitalize' : 'btn btn-primary btn-sm capitalize'}
                            onClick={runConfirmed}
                            disabled={busy !== null}
                            aria-busy={busy !== null || undefined}
                        >
                            {busy !== null ? 'Working…' : confirming === 'delete' ? 'Delete Test Accounts' : 'Create Test Accounts'}
                        </button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

interface RoleCardViewProps {
    role: RoleCard;
    busy: string | null;
    anyBusy: boolean;
    onActAs: (user: Account) => void;
    onCreate: () => void;
}

/** One role: its name, tier and scope, then its account and Act As Role, or Create & Act As. */
function RoleCardView({ role, busy, anyBusy, onActAs, onCreate }: RoleCardViewProps) {
    const [first, ...others] = role.users;
    const isReady = first !== undefined;
    const headingId = `act-as-role-${role.value}`;
    const spinner = <LoaderCircle className="size-4 motion-safe:animate-spin" aria-hidden="true" />;

    return (
        <article aria-labelledby={headingId} className="card card-border bg-base-100 h-full">
            <div className="card-body gap-3 p-4">
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <h3 id={headingId} className="card-title text-base capitalize">
                        {role.label}
                    </h3>
                    <div className="flex flex-wrap gap-1">
                        <span className="badge badge-ghost badge-sm capitalize">{role.tier}</span>
                        {isReady ? (
                            <span className="badge badge-soft badge-success badge-sm capitalize">
                                <CircleCheck className="size-3" aria-hidden="true" />
                                Ready
                            </span>
                        ) : (
                            <span className="badge badge-soft badge-warning badge-sm capitalize">
                                <CircleDashed className="size-3" aria-hidden="true" />
                                Missing
                            </span>
                        )}
                    </div>
                </div>
                <p className="text-base-content/70 text-sm">{role.description}</p>

                {isReady ? (
                    <>
                        <AccountLine user={first} />
                        {others.length > 0 && (
                            <ul className="list border-base-300 rounded-box border" aria-label={`Other ${role.label} accounts`}>
                                {others.map((user) => (
                                    <li key={user.id} className="list-row items-center py-2">
                                        <AccountLine user={user} compact />
                                        <button
                                            type="button"
                                            className="btn btn-sm capitalize"
                                            onClick={() => onActAs(user)}
                                            disabled={anyBusy}
                                            aria-label={`Act as ${user.name}, ${role.label}`}
                                        >
                                            {busy === `user-${user.id}` ? spinner : <LogIn className="size-4" aria-hidden="true" />}
                                            Act As
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <div className="card-actions mt-auto justify-end">
                            <button
                                type="button"
                                className="btn btn-primary btn-sm capitalize"
                                onClick={() => onActAs(first)}
                                disabled={anyBusy}
                                aria-label={`Act as ${role.label} (${first.name})`}
                            >
                                {busy === `user-${first.id}` ? spinner : <LogIn className="size-4" aria-hidden="true" />}
                                Act As Role
                            </button>
                        </div>
                    </>
                ) : (
                    <>
                        <p className="text-base-content/70 text-sm">
                            {role.can_create ? 'No account has this role yet.' : 'No account has this role yet. Create one on Users.'}
                        </p>
                        {role.can_create && (
                            <div className="card-actions mt-auto justify-end">
                                <button
                                    type="button"
                                    className="btn btn-sm capitalize"
                                    onClick={onCreate}
                                    disabled={anyBusy}
                                    aria-label={`Create a ${role.label} test account and act as it`}
                                >
                                    {busy === `role-${role.value}` ? spinner : <UserPlus className="size-4" aria-hidden="true" />}
                                    Create &amp; Act As
                                </button>
                            </div>
                        )}
                    </>
                )}
            </div>
        </article>
    );
}

/** An account: initials, name (with Test), email and organisation. */
function AccountLine({ user, compact = false }: { user: Account; compact?: boolean }) {
    return (
        <div className="flex min-w-0 items-center gap-3">
            <div className="avatar avatar-placeholder">
                <div className="bg-base-300 text-base-content w-8 rounded-full">
                    <span className="text-xs" aria-hidden="true">
                        {initials(user.name)}
                    </span>
                </div>
            </div>
            <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-2 text-sm font-medium">
                    {user.name}
                    {user.is_test && <span className="badge badge-ghost badge-sm capitalize">Test</span>}
                </div>
                <div className="text-base-content/70 truncate font-mono text-xs">{user.email}</div>
                {!compact && user.organisation && <div className="text-base-content/70 truncate text-xs">{user.organisation}</div>}
            </div>
        </div>
    );
}
