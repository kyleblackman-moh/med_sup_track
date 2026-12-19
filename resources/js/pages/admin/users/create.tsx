import { type RoleOption } from '@/components/admin/users/types';
import InputError from '@/components/input-error';
import { PageContent, PageHeader } from '@/components/page-header';
import { FlashMessages } from '@/components/requests/flash-messages';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type OptionList } from '@/types/requests';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Building2, KeyRound, Mail, MailCheck, ShieldCheck, UserPlus } from 'lucide-react';
import { type FormEventHandler, type ReactNode } from 'react';

type CreateRole = RoleOption & { access: string[]; authenticator: boolean };

interface Props {
    /** Only the roles this user may give (UserController::create); organisations only when they may invite vendor users. */
    options: { roles: CreateRole[]; organisations: OptionList };
    /** Kyle, 2026-12-13: from config (admin.activation.expire_hours, mfa.enforce), never hard-coded. */
    onboarding: { link_hours: number; mfa_required: boolean };
    /** The CMO invites vendors from here without the console: no Back To Users for them. */
    can_list: boolean;
}

const LABEL = 'label text-base-content text-sm font-medium capitalize';
const PREVIEW_MAX = 8;

function SectionHeading({ id, title, tag }: { id: string; title: string; tag: 'Required' | 'Optional' }) {
    return (
        <div className="flex items-center justify-between gap-2 sm:col-span-2">
            <h2 id={id} className="text-base font-semibold capitalize">
                {title}
            </h2>
            <span className="badge badge-ghost badge-sm capitalize">{tag === 'Required' ? '* Required' : 'Optional'}</span>
        </div>
    );
}

function RailCard({ id, title, icon, children }: { id: string; title: string; icon: ReactNode; children: ReactNode }) {
    return (
        <section aria-labelledby={id} className="card bg-base-100 border-base-300 border">
            <div className="card-body gap-3 p-4">
                <h2 id={id} className="card-title text-base capitalize">
                    {icon}
                    {title}
                </h2>
                {children}
            </div>
        </section>
    );
}

/**
 * IT-ADMIN: create a staff account or invite a vendor user. Kyle, 2026-12-13
 * (design.md 6a, Create / Edit Form): the form in 8 columns, grouped into
 * Account And Access and the optional sign-off lines, with a rail holding
 * What Happens Next and a live Role Access Preview (the role's permission
 * labels, from the server). The account type is a segmented choice that
 * narrows the roles; the server still validates the role and organisation
 * pairing. No password is entered or shown.
 */
export default function AdminUserCreate({ options, onboarding, can_list: canList }: Props) {
    const { data, setData, post, processing, errors } = useForm({ name: '', email: '', role: '', organisation: '', job_title: '', division: '' });
    const role = options.roles.find((r) => r.value === data.role) ?? null;
    const needsOrganisation = role?.vendor ?? false;
    const hasStaff = options.roles.some((r) => !r.vendor);
    const hasVendor = options.roles.some((r) => r.vendor);
    const kinds = hasStaff && hasVendor;
    // The type follows the chosen role; before a role it starts on staff where staff roles exist.
    const vendorType = role ? role.vendor : !hasStaff;
    const roles = options.roles.filter((r) => r.vendor === vendorType);

    const breadcrumbs: BreadcrumbItem[] = [
        ...(canList ? [{ title: 'IT Admin', href: '/admin' }] : []),
        { title: 'Users', href: '/admin/users' },
        { title: 'New User', href: '/admin/users/create' },
    ];

    const chooseRole = (value: string) => {
        const vendor = options.roles.find((r) => r.value === value)?.vendor ?? false;
        setData((current) => ({ ...current, role: value, organisation: vendor ? current.organisation : '' }));
    };
    const chooseType = (vendor: boolean) => {
        if (vendor === vendorType) return;
        const first = options.roles.find((r) => r.vendor === vendor);
        setData((current) => ({ ...current, role: first?.value ?? '', organisation: '' }));
    };

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('admin.users.store'));
    };

    const describedBy = (field: keyof typeof errors) => (errors[field] ? `${field}-error` : undefined);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="New User" />

            <PageContent>
                <PageHeader
                    title="New User"
                    subtitle={
                        <span className="mt-1 flex flex-wrap items-center gap-2">
                            {canList && (
                                <Link href={route('admin.users.index')} className="btn btn-ghost btn-xs capitalize">
                                    <ArrowLeft className="size-3.5" aria-hidden="true" />
                                    Back To Users
                                </Link>
                            )}
                            {onboarding.mfa_required && (
                                <span className="badge badge-soft badge-info badge-sm capitalize">
                                    <ShieldCheck className="size-3.5" aria-hidden="true" />
                                    {role?.authenticator ? 'Authenticator App At First Sign-In' : 'Sign-In Code By Email'}
                                </span>
                            )}
                        </span>
                    }
                />

                <FlashMessages />

                <div className="grid items-start gap-4 lg:grid-cols-12">
                    <form onSubmit={submit} noValidate className="card bg-base-100 border-base-300 min-w-0 border lg:col-span-8">
                        <div className="card-body grid gap-x-6 gap-y-1 p-4 sm:grid-cols-2 md:p-6">
                            <SectionHeading id="account-heading" title="Account And Access" tag="Required" />

                            <fieldset className="fieldset py-0">
                                <label htmlFor="name" className={LABEL}>
                                    Full Name *
                                </label>
                                <input
                                    id="name"
                                    className="input input-sm w-full"
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    required
                                    maxLength={255}
                                    autoComplete="off"
                                    aria-invalid={errors.name ? true : undefined}
                                    aria-describedby={describedBy('name')}
                                />
                                <InputError id="name-error" message={errors.name} />
                            </fieldset>

                            <fieldset className="fieldset py-0">
                                <label htmlFor="email" className={LABEL}>
                                    Work Email *
                                </label>
                                <label className="input input-sm w-full">
                                    <Mail className="text-base-content/60 size-4" aria-hidden="true" />
                                    <input
                                        id="email"
                                        type="email"
                                        className="grow font-mono"
                                        value={data.email}
                                        onChange={(e) => setData('email', e.target.value)}
                                        required
                                        maxLength={255}
                                        autoComplete="off"
                                        aria-invalid={errors.email ? true : undefined}
                                        aria-describedby={describedBy('email')}
                                    />
                                </label>
                                <InputError id="email-error" message={errors.email} />
                            </fieldset>

                            {kinds && (
                                <fieldset className="fieldset py-0">
                                    <legend className={cn(LABEL, 'mb-1')}>Account Type *</legend>
                                    <div className="join w-full">
                                        <input
                                            type="radio"
                                            name="account-type"
                                            className="join-item btn btn-sm flex-1 capitalize"
                                            aria-label="Ministry Staff"
                                            checked={!vendorType}
                                            onChange={() => chooseType(false)}
                                        />
                                        <input
                                            type="radio"
                                            name="account-type"
                                            className="join-item btn btn-sm flex-1 capitalize"
                                            aria-label="External Vendor"
                                            checked={vendorType}
                                            onChange={() => chooseType(true)}
                                        />
                                    </div>
                                </fieldset>
                            )}

                            <fieldset className="fieldset py-0">
                                <label htmlFor="role" className={LABEL}>
                                    Assigned Role *
                                </label>
                                <select
                                    id="role"
                                    className="select select-sm w-full"
                                    value={data.role}
                                    onChange={(e) => chooseRole(e.target.value)}
                                    aria-required
                                    aria-invalid={errors.role ? true : undefined}
                                    aria-describedby={describedBy('role')}
                                >
                                    <option value="" disabled>
                                        Choose a role
                                    </option>
                                    {roles.map((r) => (
                                        <option key={r.value} value={r.value}>
                                            {r.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError id="role-error" message={errors.role} />
                            </fieldset>

                            {needsOrganisation ? (
                                <fieldset className="fieldset py-0">
                                    <label htmlFor="organisation" className={LABEL}>
                                        Vendor Organisation *
                                    </label>
                                    <select
                                        id="organisation"
                                        className="select select-sm w-full"
                                        value={data.organisation}
                                        onChange={(e) => setData('organisation', e.target.value)}
                                        aria-required
                                        aria-invalid={errors.organisation ? true : undefined}
                                        aria-describedby={describedBy('organisation')}
                                    >
                                        <option value="" disabled>
                                            Choose the vendor organisation
                                        </option>
                                        {options.organisations.map((o) => (
                                            <option key={o.value} value={o.value}>
                                                {o.label}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError id="organisation-error" message={errors.organisation} />
                                </fieldset>
                            ) : (
                                <div className="flex items-end pb-2">
                                    <p className="text-base-content/70 text-helper flex items-center gap-1.5">
                                        <Building2 className="size-4 shrink-0" aria-hidden="true" />
                                        Staff accounts belong to the Ministry of Health.
                                    </p>
                                    {/* The server assigns the Ministry of Health; an error still shows. */}
                                    <InputError id="organisation-error" message={errors.organisation} />
                                </div>
                            )}

                            {kinds && <div className="hidden sm:block" aria-hidden="true" />}

                            <div className="divider my-2 sm:col-span-2" />
                            <SectionHeading id="context-heading" title="Organisation And Role Context" tag="Optional" />
                            <p className="text-base-content/70 text-helper sm:col-span-2">
                                Shown under the name on the request letter&apos;s sign-off.
                            </p>

                            {(['job_title', 'division'] as const).map((key) => (
                                <fieldset key={key} className="fieldset py-0">
                                    <label htmlFor={key} className={LABEL}>
                                        {key === 'job_title' ? 'Job Title' : 'Division / Unit'}
                                    </label>
                                    <input
                                        id={key}
                                        aria-label={key === 'job_title' ? 'Job Title' : 'Division / Unit'}
                                        className="input input-sm w-full"
                                        value={data[key]}
                                        onChange={(e) => setData(key, e.target.value)}
                                        maxLength={key === 'job_title' ? 255 : 150}
                                        autoComplete="off"
                                        aria-invalid={errors[key] ? true : undefined}
                                        aria-describedby={describedBy(key)}
                                    />
                                    <InputError id={`${key}-error`} message={errors[key]} />
                                </fieldset>
                            ))}
                        </div>

                        <div className="border-base-300 bg-base-200 rounded-b-box flex flex-wrap items-center justify-between gap-2 border-t px-4 py-3 md:px-6">
                            <p className="text-base-content/70 text-helper">
                                The invite link works once and expires after {onboarding.link_hours} hours.
                            </p>
                            <div className="flex gap-2">
                                <Link href={canList ? route('admin.users.index') : route('dashboard')} className="btn btn-ghost btn-sm capitalize">
                                    Cancel
                                </Link>
                                <button
                                    type="submit"
                                    className="btn btn-primary btn-sm capitalize"
                                    disabled={processing}
                                    aria-busy={processing || undefined}
                                >
                                    {processing ? (
                                        <span className="loading loading-spinner loading-xs" aria-hidden="true" />
                                    ) : (
                                        <UserPlus className="size-4" aria-hidden="true" />
                                    )}
                                    {processing ? 'Creating…' : 'Create User And Send Invite'}
                                </button>
                            </div>
                        </div>
                    </form>

                    <aside className="grid min-w-0 gap-4 lg:col-span-4" aria-label="About this account">
                        <RailCard id="next-heading" title="What Happens Next" icon={<MailCheck className="size-5" aria-hidden="true" />}>
                            <ul className="steps steps-vertical">
                                <li className="step">
                                    <span className="text-left text-sm">
                                        <span className="block font-medium capitalize">Single-Use Invite Emailed</span>
                                        <span className="text-base-content/70 text-helper">
                                            Valid for {onboarding.link_hours} hours. They set their own password.
                                        </span>
                                    </span>
                                </li>
                                <li className="step">
                                    <span className="text-left text-sm">
                                        <span className="block font-medium capitalize">
                                            {!onboarding.mfa_required
                                                ? 'First Sign-In'
                                                : role?.authenticator
                                                  ? 'Authenticator Set Up At First Sign-In'
                                                  : 'Code Emailed At Each Sign-In'}
                                        </span>
                                        <span className="text-base-content/70 text-helper">
                                            {!onboarding.mfa_required
                                                ? 'They sign in with their new password.'
                                                : role?.authenticator
                                                  ? 'An authenticator app is required before they can continue.'
                                                  : 'A 6-digit code is sent to their email every time they sign in.'}
                                        </span>
                                    </span>
                                </li>
                                <li className="step">
                                    <span className="text-left text-sm">
                                        <span className="block font-medium capitalize">Role Permissions Activate</span>
                                        <span className="text-base-content/70 text-helper">They see the pages and actions their role allows.</span>
                                    </span>
                                </li>
                            </ul>
                        </RailCard>

                        <RailCard id="preview-heading" title="Role Access Preview" icon={<KeyRound className="size-5" aria-hidden="true" />}>
                            <div aria-live="polite" className="grid gap-2">
                                {role ? (
                                    <>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-semibold">{role.label}</span>
                                            <span className="badge badge-ghost badge-sm capitalize">{role.vendor ? 'Vendor' : 'Ministry Staff'}</span>
                                        </div>
                                        <p className="text-base-content/70 text-helper">{role.description}</p>
                                        {role.access.length > 0 ? (
                                            <ul className="flex flex-wrap gap-1.5" aria-label={`What ${role.label} can do`}>
                                                {role.access.slice(0, PREVIEW_MAX).map((label) => (
                                                    <li key={label} className="badge badge-ghost badge-sm h-auto py-0.5 text-left">
                                                        {label}
                                                    </li>
                                                ))}
                                                {role.access.length > PREVIEW_MAX && (
                                                    <li className="badge badge-ghost badge-sm">+{role.access.length - PREVIEW_MAX} More</li>
                                                )}
                                            </ul>
                                        ) : (
                                            <p className="text-base-content/70 text-helper">This role has no permissions.</p>
                                        )}
                                    </>
                                ) : (
                                    <p className="text-base-content/70 text-helper">Choose a role to see what this person will be able to do.</p>
                                )}
                            </div>
                        </RailCard>
                    </aside>
                </div>
            </PageContent>
        </AppLayout>
    );
}

AdminUserCreate.layout = withAppShell;
