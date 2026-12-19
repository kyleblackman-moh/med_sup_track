import InputError from '@/components/input-error';
import { PageContent, PageHeader } from '@/components/page-header';
import { FlashMessages } from '@/components/requests/flash-messages';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/select';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import {
    Calculator,
    ChevronDown,
    CircleCheck,
    CircleDashed,
    ClipboardList,
    Eye,
    Landmark,
    LoaderCircle,
    LogIn,
    type LucideIcon,
    Scale,
    Stethoscope,
    Store,
    Trash2,
    TriangleAlert,
    UserPlus,
    UserRound,
    UsersRound,
} from 'lucide-react';
import { useId, useRef, useState } from 'react';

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

/** Each role's icon on its card (display only); a role without one gets the person. */
const ROLE_ICONS: Record<string, LucideIcon> = {
    vendor_applicant: Store,
    cmo_registry: ClipboardList,
    cmo: Stethoscope,
    technocrat: UsersRound,
    cab_officer: Calculator,
    legal_officer: Scale,
    ps_office: Landmark,
    auditor: Eye,
};

/**
 * Kyle, 2026-12-15 (his Act As Role design): one card per role, with its scope and
 * tier. Kyle, 2026-12-16: no tinted page ground; white cards, each with a tonal
 * header and its own icon; a role with several accounts has one account list to pick
 * from, so every card stays the same height. A Ready role shows its account and Act As Role; a Missing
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
            <PageContent className="flex-1 px-4 py-4 md:p-4 lg:px-6">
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
                            <button
                                type="button"
                                className="btn btn-sm bg-base-100 border-base-300 capitalize"
                                onClick={() => setConfirming('create')}
                                disabled={busy !== null}
                            >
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
                            className="join-item btn btn-sm border-base-300 not-checked:bg-base-100 capitalize"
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
                        <ul className="grid gap-4 md:grid-cols-2 2xl:grid-cols-4">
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

AdminActAsIndex.layout = withAppShell;

interface RoleCardViewProps {
    role: RoleCard;
    busy: string | null;
    anyBusy: boolean;
    onActAs: (user: Account) => void;
    onCreate: () => void;
}

/**
 * One role: a tonal header (icon, name, tier, Ready or Missing), its scope, then one
 * account row. Act As Role always acts as the account shown beside it.
 */
function RoleCardView({ role, busy, anyBusy, onActAs, onCreate }: RoleCardViewProps) {
    const [chosenId, setChosenId] = useState<number | null>(null);
    const [showAll, setShowAll] = useState(false);
    const listId = useId();
    // The test account is first, so it is the one offered until another is picked.
    const chosen = role.users.find((u) => u.id === chosenId) ?? role.users[0];
    const several = role.users.length > 1;
    const headingId = `act-as-role-${role.value}`;
    const Icon = ROLE_ICONS[role.value] ?? UserRound;
    const spinner = <LoaderCircle className="size-4 motion-safe:animate-spin" aria-hidden="true" />;

    return (
        <article aria-labelledby={headingId} className="card card-border border-base-300 bg-base-100 h-full overflow-hidden">
            <div className="bg-secondary/10 border-base-300 flex items-center gap-3 border-b px-4 py-2.5">
                <span className="bg-secondary text-secondary-content rounded-field grid size-8 shrink-0 place-items-center">
                    <Icon className="size-4" aria-hidden="true" />
                </span>
                <h3 id={headingId} className="min-w-0 grow text-base font-semibold capitalize">
                    {role.label}
                </h3>
                <div className="flex shrink-0 flex-wrap justify-end gap-1">
                    <span className="badge badge-sm bg-base-100 border-base-300 capitalize">{role.tier}</span>
                    {chosen ? (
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

            <div className="card-body gap-3 p-4">
                <p className="text-base-content/70 text-helper grow-0">{role.description}</p>

                <div className="space-y-1">
                    <div className="flex items-center gap-3">
                        <div className="min-w-0 grow">
                            {several ? (
                                <Select
                                    aria-label={`${role.label} account`}
                                    className="select-sm"
                                    value={chosen.id}
                                    onChange={(e) => setChosenId(Number(e.target.value))}
                                    disabled={anyBusy}
                                >
                                    {role.users.map((user) => (
                                        <option key={user.id} value={user.id}>
                                            {user.name}
                                        </option>
                                    ))}
                                </Select>
                            ) : (
                                <p className={cn('truncate text-sm', chosen ? 'font-semibold' : 'text-base-content/70')}>
                                    {chosen?.name ?? 'No account has this role yet.'}
                                </p>
                            )}
                        </div>
                        {chosen ? (
                            <button
                                type="button"
                                className="btn btn-primary btn-sm shrink-0 capitalize"
                                onClick={() => onActAs(chosen)}
                                disabled={anyBusy}
                                aria-label={`Act As Role: ${chosen.name} - ${role.label}`}
                            >
                                {busy === `user-${chosen.id}` ? spinner : <LogIn className="size-4" aria-hidden="true" />}
                                Act As Role
                            </button>
                        ) : (
                            role.can_create && (
                                <button
                                    type="button"
                                    className="btn btn-sm shrink-0 capitalize"
                                    onClick={onCreate}
                                    disabled={anyBusy}
                                    aria-label={`Create & Act As: a ${role.label} test account`}
                                >
                                    {busy === `role-${role.value}` ? spinner : <UserPlus className="size-4" aria-hidden="true" />}
                                    Create &amp; Act As
                                </button>
                            )
                        )}
                    </div>

                    <div className="flex min-h-6 items-center gap-2 text-xs">
                        {chosen ? (
                            <p className="text-base-content/70 min-w-0 grow truncate" title={chosen.email}>
                                <span className="font-mono">{chosen.email}</span>
                                {chosen.organisation && ` · ${chosen.organisation}`}
                            </p>
                        ) : (
                            <p className="text-base-content/70">{role.can_create ? 'Uses a test account.' : 'Create one on Users.'}</p>
                        )}
                        {chosen?.is_test && <span className="badge badge-ghost badge-sm shrink-0 capitalize">Test</span>}
                        {several && (
                            <button
                                type="button"
                                className="btn btn-ghost btn-xs shrink-0"
                                aria-expanded={showAll}
                                aria-controls={listId}
                                aria-label={`All ${role.users.length} ${role.label} accounts`}
                                onClick={() => setShowAll(!showAll)}
                            >
                                All {role.users.length}
                                <ChevronDown
                                    className={cn('size-3.5 motion-safe:transition-transform', showAll && 'rotate-180')}
                                    aria-hidden="true"
                                />
                            </button>
                        )}
                    </div>
                </div>

                {several && (
                    // About three rows, then it scrolls.
                    <ul
                        id={listId}
                        hidden={!showAll}
                        aria-label={`${role.label} accounts`}
                        className="border-base-300 divide-base-300 rounded-box max-h-44 divide-y overflow-y-auto border"
                    >
                        {role.users.map((user) => (
                            <li key={user.id} className="flex items-center gap-3 px-3 py-2">
                                <div className="min-w-0 grow">
                                    <p className="truncate text-sm font-medium">{user.name}</p>
                                    <p className="text-base-content/70 truncate font-mono text-xs">{user.email}</p>
                                </div>
                                <button
                                    type="button"
                                    className="btn btn-sm w-24 shrink-0 capitalize"
                                    onClick={() => onActAs(user)}
                                    disabled={anyBusy}
                                    aria-label={`Act As ${user.name} - ${role.label}`}
                                >
                                    {busy === `user-${user.id}` ? spinner : <LogIn className="size-4" aria-hidden="true" />}
                                    Act As
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </article>
    );
}
