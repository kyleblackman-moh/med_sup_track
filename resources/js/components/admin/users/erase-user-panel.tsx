import InputError from '@/components/input-error';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { router, usePage } from '@inertiajs/react';
import { Trash2, TriangleAlert } from 'lucide-react';
import { useRef, useState } from 'react';
import { type AdminUserDetail } from './types';

/** What Delete Permanently would remove (UserController::show), or why it cannot. */
export interface ErasePreview {
    cases: number;
    audit: number;
    refusal: string | null;
}

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

/**
 * Kyle, 2026-12-14: before go-live, delete a user with every case they worked
 * on (whole cases) and their audit log entries. Non-live servers only (the
 * server sends `erase` as null otherwise). The ICT Super Admin types the
 * user's email to confirm; DELETE admin/users/{user} checks everything again.
 */
export function EraseUserPanel({ user, erase }: { user: AdminUserDetail; erase: ErasePreview }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [open, setOpen] = useState(() => new URLSearchParams(window.location.search).get('delete') === '1');
    const [typed, setTyped] = useState('');
    const [busy, setBusy] = useState(false);
    const cancelRef = useRef<HTMLButtonElement>(null);
    const matches = typed.trim().toLowerCase() === user.email.toLowerCase();

    const close = () => {
        if (!busy) {
            setOpen(false);
            setTyped('');
        }
    };

    const submit = () =>
        router.delete(route('admin.users.destroy', user.id), {
            data: { confirm_email: typed },
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });

    return (
        <section aria-labelledby="user-erase-heading" className="card bg-base-100 border-base-300 border">
            <div className="card-body gap-3 p-4 md:p-6">
                <h2 id="user-erase-heading" className="card-title text-base capitalize">
                    <Trash2 className="size-5" aria-hidden="true" />
                    Delete Permanently
                </h2>
                <p className="text-base-content/70 text-helper">
                    For testing before go-live only. Deletes this account, {plural(erase.cases, 'case', 'cases')} they worked on with all their
                    history, documents and messages, and {plural(erase.audit, 'audit log entry', 'audit log entries')}.
                </p>
                {erase.refusal && (
                    <div role="alert" className="alert alert-soft alert-warning items-start text-sm">
                        <TriangleAlert className="size-5" aria-hidden="true" />
                        <span>{erase.refusal}</span>
                    </div>
                )}
                <InputError message={errors.user} role="alert" />
            </div>
            <div className="card-actions border-base-300 bg-base-200 rounded-b-box justify-end border-t px-4 py-3 md:px-6">
                <button
                    type="button"
                    className="btn btn-soft btn-error btn-sm capitalize"
                    onClick={() => setOpen(true)}
                    disabled={erase.refusal !== null}
                >
                    <Trash2 className="size-4" aria-hidden="true" />
                    Delete Permanently
                </button>
            </div>

            <Dialog open={open && erase.refusal === null} onOpenChange={(next) => !next && close()}>
                <DialogContent
                    onOpenAutoFocus={(e) => {
                        e.preventDefault();
                        cancelRef.current?.focus();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle className="capitalize">Delete {user.name} Permanently?</DialogTitle>
                        <DialogDescription>
                            This deletes {user.name}, {plural(erase.cases, 'case', 'cases')} they worked on, with all their history, documents and
                            messages, and {plural(erase.audit, 'audit log entry', 'audit log entries')}. Other people on those cases keep their
                            accounts.
                        </DialogDescription>
                    </DialogHeader>

                    <div role="alert" className="alert alert-soft alert-error items-start text-sm">
                        <TriangleAlert className="size-5" aria-hidden="true" />
                        <span>This cannot be undone.</span>
                    </div>

                    <fieldset className="fieldset py-0">
                        <label className="label text-base-content text-sm font-medium" htmlFor="erase-confirm-email">
                            Type {user.email} to confirm
                        </label>
                        <input
                            id="erase-confirm-email"
                            type="email"
                            className="input input-sm w-full"
                            autoComplete="off"
                            value={typed}
                            onChange={(e) => setTyped(e.target.value)}
                            aria-invalid={errors.confirm_email ? true : undefined}
                            aria-describedby={errors.confirm_email ? 'erase-confirm-email-error' : undefined}
                        />
                        <InputError id="erase-confirm-email-error" message={errors.confirm_email} />
                    </fieldset>

                    <DialogFooter className="gap-2">
                        <button ref={cancelRef} type="button" className="btn btn-sm capitalize" onClick={close} disabled={busy}>
                            Cancel
                        </button>
                        <button
                            type="button"
                            className="btn btn-error btn-sm capitalize"
                            onClick={submit}
                            disabled={busy || !matches}
                            aria-busy={busy || undefined}
                        >
                            {busy ? 'Deleting…' : 'Delete Permanently'}
                        </button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </section>
    );
}
