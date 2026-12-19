import InputError from '@/components/input-error';
import { PasswordChecklist, type PasswordRule } from '@/components/password-checklist';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useForm } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import { type FormEvent, useState } from 'react';

/** UserController::index `test_account_form` (TestAccounts::form). */
export interface TestAccountForm {
    roles: { value: string; label: string; vendor: boolean }[];
    organisations: { id: string; name: string }[];
    password_rules: PasswordRule[];
}

const empty = { name: '', email: '', role: '', organisation_id: '', password: '', password_confirmation: '' };

/**
 * Kyle, 2026-12-14: Users → Create Test Account. Any email, a password (8
 * characters is enough for a test account) and one role. The account is
 * active at once and nobody is emailed. Non-live servers only; POST
 * admin/users/test-account checks everything again.
 */
export function CreateTestAccountDialog({ form: options }: { form: TestAccountForm }) {
    const [open, setOpen] = useState(false);
    const form = useForm(empty);
    const role = options.roles.find((r) => r.value === form.data.role);
    const field = (key: keyof typeof empty) => ({
        value: form.data[key],
        onChange: (e: { target: { value: string } }) => form.setData(key, e.target.value),
        'aria-invalid': form.errors[key] ? true : undefined,
        'aria-describedby': form.errors[key] ? `test-account-${key}-error` : undefined,
    });
    const labelClass = 'label text-base-content text-sm font-medium capitalize';
    const error = (key: keyof typeof empty) => <InputError id={`test-account-${key}-error`} message={form.errors[key]} />;

    const close = () => {
        if (!form.processing) {
            setOpen(false);
            form.reset();
            form.clearErrors();
        }
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('admin.users.test-account.store'), { onSuccess: () => setOpen(false) });
    };

    return (
        <>
            <button type="button" className="btn btn-sm capitalize" onClick={() => setOpen(true)}>
                <FlaskConical className="size-4" aria-hidden="true" />
                Create Test Account
            </button>

            <Dialog open={open} onOpenChange={(next) => !next && close()}>
                <DialogContent>
                    <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                        <DialogHeader>
                            <DialogTitle className="capitalize">Create Test Account</DialogTitle>
                            <DialogDescription>
                                For testing before go-live. The account is active at once and no email is sent. Delete Test Accounts on the Act As
                                page removes it with everything it made.
                            </DialogDescription>
                        </DialogHeader>

                        <fieldset className="fieldset py-0">
                            <label className={labelClass} htmlFor="test-account-email">
                                Email
                            </label>
                            <input
                                type="email"
                                autoComplete="off"
                                className="input input-sm w-full"
                                required
                                id="test-account-email"
                                {...field('email')}
                            />
                            {error('email')}
                        </fieldset>

                        <fieldset className="fieldset py-0">
                            <label className={labelClass} htmlFor="test-account-role">
                                Role
                            </label>
                            <select className="select select-sm w-full" required id="test-account-role" {...field('role')}>
                                <option value="" disabled>
                                    Choose a role
                                </option>
                                {options.roles.map((r) => (
                                    <option key={r.value} value={r.value}>
                                        {r.label}
                                    </option>
                                ))}
                            </select>
                            {error('role')}
                        </fieldset>

                        {role?.vendor && (
                            <fieldset className="fieldset py-0">
                                <label className={labelClass} htmlFor="test-account-organisation_id">
                                    Vendor Organisation
                                </label>
                                <select className="select select-sm w-full" required id="test-account-organisation_id" {...field('organisation_id')}>
                                    <option value="" disabled>
                                        Choose an organisation
                                    </option>
                                    {options.organisations.map((o) => (
                                        <option key={o.id} value={o.id}>
                                            {o.name}
                                        </option>
                                    ))}
                                </select>
                                {error('organisation_id')}
                            </fieldset>
                        )}

                        <fieldset className="fieldset py-0">
                            <label className={labelClass} htmlFor="test-account-name">
                                Name (Optional)
                            </label>
                            <input
                                type="text"
                                autoComplete="off"
                                className="input input-sm w-full"
                                placeholder={role ? `Test – ${role.label}` : 'Test – Role'}
                                id="test-account-name"
                                {...field('name')}
                            />
                            {error('name')}
                        </fieldset>

                        <fieldset className="fieldset py-0">
                            <label className={labelClass} htmlFor="test-account-password">
                                Password
                            </label>
                            <input
                                type="password"
                                autoComplete="new-password"
                                className="input input-sm w-full"
                                required
                                id="test-account-password"
                                {...field('password')}
                            />
                            {error('password')}
                            <label className={labelClass} htmlFor="test-account-password_confirmation">
                                Confirm Password
                            </label>
                            <input
                                type="password"
                                autoComplete="new-password"
                                className="input input-sm w-full"
                                required
                                id="test-account-password_confirmation"
                                {...field('password_confirmation')}
                            />
                            {error('password_confirmation')}
                            <PasswordChecklist
                                id="test-account-password-rules"
                                rules={options.password_rules}
                                password={form.data.password}
                                confirmation={form.data.password_confirmation}
                            />
                        </fieldset>

                        <DialogFooter className="gap-2">
                            <button type="button" className="btn btn-sm capitalize" onClick={close} disabled={form.processing}>
                                Cancel
                            </button>
                            <button
                                type="submit"
                                className="btn btn-primary btn-sm capitalize"
                                disabled={form.processing}
                                aria-busy={form.processing || undefined}
                            >
                                {form.processing ? 'Creating…' : 'Create Test Account'}
                            </button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
